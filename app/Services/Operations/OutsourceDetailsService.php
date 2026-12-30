<?php

namespace App\Services\Operations;

use App\Models\DesignTask;
use App\Models\OperationsOutsourceJob;
use App\Models\OperationsReviewCycle;
use App\Models\User;
use App\Services\Printing\DeadlinePlanner;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use App\Support\Operations\OperationsTaskWriter;

/**
 * Outsource Printing Details. Current flow: entered in the Start Review popup (validateDetails,
 * storeDetailFiles, writeDetails), editable in the final approval popup, confirmed at approval.
 *
 * Earlier flow, kept for jobs verified before it changed: after an Outsource job passed all seven stages (operations_status
 * outsource_details_pending) Operations records the reason, media type, square feet, vendor, Zoho
 * URL or PO document and the verified design file. Confirming creates the job's one outsource task
 * (operations_outsource_jobs, unique per job) and moves the job to Outsource Pending. The Printing
 * Head screens are a later phase; the task is stored for them and listed in the Operations pages.
 */
class OutsourceDetailsService
{
    /** Private disk for Operations-uploaded files (streamed only through the Operations routes). */
    public const DISK = 'local';

    public const FILE_MAX_KB = 51200;

    public const MAX_VENDOR_FILES = 10;

    public function __construct(
        private readonly IncomingSubmissionService $submissions,
        private readonly OperationsActivityLogger $activity,
    ) {}

    public function awaitsDetails(DesignTask $task): bool
    {
        return $task->printing_method === 'outsource' && $task->operationsStage() === 'outsource_details_pending';
    }

    public function forTask(DesignTask $task): ?OperationsOutsourceJob
    {
        return OperationsOutsourceJob::query()->where('design_task_id', $task->id)->first();
    }

    /** The verified cycle (its approved_version decides which creative files may be sent). */
    public function verifiedCycle(DesignTask $task): ?OperationsReviewCycle
    {
        return OperationsReviewCycle::query()->where('design_task_id', $task->id)
            ->where('status', OperationsReviewCycle::STATUS_VERIFIED)->orderByDesc('cycle_no')->first();
    }

    /**
     * The Designer creative files of the approved version: the only files that can be picked as the
     * verified design file (an outdated version can never be sent to the vendor).
     *
     * @return array<int, array{index: int, name: string, version: int, size: ?string}>
     */
    public function approvedFiles(DesignTask $task): array
    {
        $files = array_values($task->printing_attachments ?? []);
        $version = $this->verifiedCycle($task)?->approved_version
            ?? collect($files)->map(fn ($f) => OperationsReworkService::fileVersion((array) $f))->max();

        return collect($files)
            ->map(fn ($f, $i) => [
                'index' => $i,
                'name' => (string) ($f['name'] ?? basename((string) ($f['path'] ?? ''))),
                'version' => OperationsReworkService::fileVersion((array) $f),
                'size' => SubmissionOverview::size((int) ($f['size'] ?? 0)),
                'path' => (string) ($f['path'] ?? ''),
            ])
            ->filter(fn ($f) => $f['version'] === (int) $version && $f['path'] !== '')
            ->map(fn ($f) => collect($f)->except('path')->all())
            ->values()
            ->all();
    }

    // ---------------------------------------------------------------- Outsource Printing Details (Start Review / final approval)

    /** Extensions never accepted as an outsource attachment (scripts and executables). */
    public const BLOCKED_EXTENSIONS = ['php', 'phtml', 'phar', 'php3', 'php4', 'php5', 'php7', 'php8', 'exe', 'msi', 'bat', 'cmd', 'com', 'sh', 'js', 'mjs', 'vbs', 'ps1', 'jar', 'html', 'htm', 'svg', 'dll', 'scr'];

    /** Fields of the Outsource Printing Details popup, in display order (History and change logs). */
    public const DETAIL_LABELS = [
        'outsource_reason' => 'Reason', 'media_type' => 'Media Type', 'square_feet' => 'Sq/Ft',
        'zoho_po_document' => 'Zoho PO Document', 'zoho_url' => 'Zoho PO URL',
        'vendor_attachments' => 'Vendor Attachments', 'design_file' => 'Printing File', 'vendor_code' => 'Vendor Code', 'vendor_name' => 'Vendor Name',
        'vendor_contact' => 'Vendor Phone No', 'vendor_address' => 'Vendor Address', 'outsource_deadline' => 'Outsource Deadline',
    ];

    /** Validator hook: the deadline's error is reported together with the other field errors. */
    public static function deadlineCheck(array $data, ?DesignTask $task = null): \Closure
    {
        return function ($validator) use ($data, $task) {
            try {
                $at = self::deadline($data['outsource_deadline'] ?? null);
                if ($task) {
                    DeadlinePlanner::ensureBeforeCampaign($task, $at, 'outsource_deadline', 'Outsource Deadline');
                }
            } catch (ValidationException $e) {
                foreach ($e->errors() as $key => $messages) {
                    $validator->errors()->add($key, $messages[0]);
                }
            }
        };
    }

    /** The outsource deadline (date and time, "2026-12-25T18:00"): mandatory and in the future. Returns it as a date. */
    public static function deadline(?string $value, string $field = 'outsource_deadline'): \Illuminate\Support\Carbon
    {
        $value = trim((string) $value);
        if ($value === '') {
            throw ValidationException::withMessages([$field => 'Select the Outsource Deadline date and time.']);
        }
        $at = preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $value) ? \Illuminate\Support\Carbon::createFromFormat('Y-m-d\TH:i', $value) : false;
        if (! $at) {
            throw ValidationException::withMessages([$field => 'Enter a valid Outsource Deadline date and time.']);
        }
        if ($at->lte(now())) {
            throw ValidationException::withMessages([$field => 'The Outsource Deadline must be a future date and time.']);
        }

        return $at->seconds(0);
    }

    /**
     * Validates the Outsource Printing Details on the server. The Zoho PO Document and vendor attachments
     * are optional; the printing vendor's name, phone number and address are mandatory text. Sq/Ft comes
     * from the job's Overview ($task) when it has one. When the job already has saved details ($existing),
     * a file field may be left empty to keep the saved file. $files: zoho_po_document (file),
     * vendor_attachments (files, optional), printing_file (file).
     *
     * @return array{outsource_reason: string, media_type: string, square_feet: float, zoho_url: string, vendor_name: string, vendor_contact: string, vendor_address: string}
     */
    public function validateDetails(array $data, array $files, ?OperationsOutsourceJob $existing, ?DesignTask $task = null): array
    {
        $data = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $data);
        if ($task && ($overviewSqFt = SubmissionOverview::squareFeet($task)) !== null && $overviewSqFt > 0) {
            $data['square_feet'] = $overviewSqFt;
        }
        $vendor = array_values(array_filter((array) ($files['vendor_attachments'] ?? []), fn ($f) => $f instanceof UploadedFile));
        $po = ($files['zoho_po_document'] ?? null) instanceof UploadedFile ? $files['zoho_po_document'] : null;
        $printing = ($files['printing_file'] ?? null) instanceof UploadedFile ? $files['printing_file'] : null;
        $safe = function ($attr, $value, $fail) {
            if ($value instanceof UploadedFile && in_array(strtolower($value->getClientOriginalExtension()), self::BLOCKED_EXTENSIONS, true)) {
                $fail('This file type is not allowed.');
            }
        };

        $valid = validator([
            'outsource_reason' => $data['outsource_reason'] ?? null,
            'media_type' => $data['media_type'] ?? null,
            'square_feet' => $data['square_feet'] ?? null,
            'zoho_url' => $data['zoho_url'] ?? null,
            'vendor_code' => self::vendorCode($data['vendor_code'] ?? null),
            'vendor_name' => ($data['vendor_name'] ?? '') ?: null,
            'vendor_contact' => ($data['vendor_contact'] ?? '') ?: null,
            'vendor_address' => ($data['vendor_address'] ?? '') ?: null,
            'zoho_po_document' => $po,
            'vendor_attachments' => $vendor,
            'printing_file' => $printing,
        ], [
            'outsource_reason' => ['required', 'string', Rule::in(array_keys(OperationsOutsourceJob::REASONS))],
            'media_type' => ['required', 'string', Rule::in(array_keys(DesignTask::MEDIA_TYPES))],
            'square_feet' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'zoho_url' => ['required', 'string', 'max:1000', 'url:http,https'],
            ...self::vendorRules(),
            'zoho_po_document' => ['nullable', 'file', 'max:'.self::FILE_MAX_KB, $safe],
            'vendor_attachments' => ['array', 'max:'.self::MAX_VENDOR_FILES],
            'vendor_attachments.*' => ['file', 'max:'.self::FILE_MAX_KB, $safe],
            'printing_file' => [Rule::requiredIf(empty($existing?->design_file)), 'nullable', 'file', 'max:'.self::FILE_MAX_KB, $safe],
        ], [
            'outsource_reason.required' => 'Select the reason.',
            'outsource_reason.in' => 'Select a reason from the list.',
            'media_type.required' => 'Select the media type.',
            'media_type.in' => 'Select a media type from the list.',
            'square_feet.required' => 'Enter the Sq/Ft.',
            'square_feet.numeric' => 'Sq/Ft must be a number, for example 120 or 120.5.',
            'square_feet.gt' => 'Sq/Ft must be more than 0.',
            'square_feet.max' => 'Sq/Ft is too large.',
            'zoho_url.required' => 'Enter the Zoho PO URL.',
            'zoho_url.url' => 'Enter a valid Zoho PO URL starting with http:// or https://.',
            'zoho_url.max' => 'The Zoho PO URL may not be longer than 1000 characters.',
            ...self::vendorMessages(),
            'zoho_po_document.file' => 'Attach the Zoho PO document as a file.',
            'zoho_po_document.max' => 'The Zoho PO document may not be larger than 50 MB.',
            'vendor_attachments.max' => 'Attach at most '.self::MAX_VENDOR_FILES.' vendor files.',
            'vendor_attachments.*.file' => 'Attach the printing vendor details as files.',
            'vendor_attachments.*.max' => 'Each vendor file may not be larger than 50 MB.',
            'printing_file.required' => 'Attach the printing file.',
            'printing_file.file' => 'Attach the printing file as a file.',
            'printing_file.max' => 'The printing file may not be larger than 50 MB.',
        ])->after(self::deadlineCheck($data, $task))->validate();
        $deadline = self::deadline($data['outsource_deadline'] ?? null);

        return [
            'outsource_deadline_at' => $deadline,
            'outsource_reason' => $valid['outsource_reason'],
            'media_type' => $valid['media_type'],
            'square_feet' => round((float) $valid['square_feet'], 2),
            'zoho_url' => $valid['zoho_url'],
            'vendor_code' => $valid['vendor_code'] ?? null,
            'vendor_name' => $valid['vendor_name'],
            'vendor_contact' => preg_replace('/\s+/', ' ', $valid['vendor_contact']),
            'vendor_address' => preg_replace('/[ \t]+/', ' ', $valid['vendor_address']),
        ];
    }

    /**
     * Printing vendor details, shared by the Operations approval popup and the Printing Manager's Move to
     * Outsource form: name, phone number (validPhone) and address, all required.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function vendorRules(): array
    {
        return [
            // Mandatory on the web forms. An installed app that does not send it yet can still approve.
            'vendor_code' => ['bail', request()->is('api/*') ? 'nullable' : 'required', 'string', 'max:30', 'regex:/^[A-Z0-9][A-Z0-9\/_-]*$/'],
            'vendor_name' => ['bail', 'required', 'string', 'min:2', 'max:191', 'regex:/\p{L}/u'],
            'vendor_contact' => ['bail', 'required', 'string', 'max:20', function ($attr, $value, $fail) {
                if (! self::validPhone((string) $value)) {
                    $fail('Enter a valid phone number: a 10-digit mobile starting with 6–9, or a landline with STD code.');
                }
            }],
            'vendor_address' => ['bail', 'required', 'string', 'min:10', 'max:500', function ($attr, $value, $fail) {
                $value = (string) $value;
                if (preg_match('/[^\p{L}\p{M}\p{N}\s,.\/#&()\'":;-]/u', $value)) {
                    $fail('The address may contain only letters, numbers, spaces and , . / # - & ( ) \' : ;');
                } elseif (preg_match_all('/\p{L}/u', $value) < 5 || preg_match_all('/[\p{L}\p{N}]+/u', $value) < 2) {
                    $fail('Enter a complete address with the street or area and the city.');
                }
            }],
        ];
    }

    /** One spelling of a vendor code: "v 101" and "V101" are the same vendor. */
    public static function vendorCode(mixed $value): ?string
    {
        return is_string($value) ? (mb_strtoupper(preg_replace('/\s+/', '', $value)) ?: null) : null;
    }

    /**
     * The vendors used so far with their latest details, so that a known code fills in the rest of the form.
     *
     * @return array<string, array{name: string, phone: string, address: string}>
     */
    public function vendors(): array
    {
        return OperationsOutsourceJob::query()->whereIn('id', OperationsOutsourceJob::query()->selectRaw('MAX(id)')->whereNotNull('vendor_code')->groupBy('vendor_code'))
            ->orderBy('vendor_code')->get(['vendor_code', 'vendor_name', 'vendor_contact', 'vendor_address'])
            ->mapWithKeys(fn ($v) => [$v->vendor_code => ['name' => (string) $v->vendor_name, 'phone' => (string) $v->vendor_contact, 'address' => (string) $v->vendor_address]])->all();
    }

    /** @return array<string, string> */
    public static function vendorMessages(): array
    {
        return [
            'vendor_code.required' => 'Enter the vendor code.',
            'vendor_code.regex' => 'The vendor code may contain only letters, numbers, - / and _.',
            'vendor_code.max' => 'The vendor code may not be longer than 30 characters.',
            'vendor_name.required' => 'Enter the vendor name.',
            'vendor_name.min' => 'The vendor name must be at least 2 characters.',
            'vendor_name.regex' => 'The vendor name must contain letters.',
            'vendor_name.max' => 'The vendor name may not be longer than 191 characters.',
            'vendor_contact.required' => 'Enter the vendor phone number.',
            'vendor_contact.max' => 'The phone number is too long.',
            'vendor_address.required' => 'Enter the vendor address.',
            'vendor_address.min' => 'The address must be at least 10 characters.',
            'vendor_address.max' => 'The address may not be longer than 500 characters.',
        ];
    }

    /**
     * Indian phone number: a 10-digit mobile starting 6-9 (optionally +91 / 91 / 0 in front), or a
     * landline with its STD code (0 + 9 or 10 digits, or +91 without the 0). Spaces and hyphens are
     * allowed between digits; a number made of one repeated digit is refused.
     */
    public static function validPhone(string $value): bool
    {
        $value = trim($value);
        if (! preg_match('/^\+?[0-9][0-9 -]*[0-9]$/', $value) || preg_match('/[ -]{2,}/', $value)) {
            return false;
        }
        $digits = preg_replace('/\D/', '', $value);
        $plus = str_starts_with($value, '+');
        if ($plus && ! str_starts_with($digits, '91')) {
            return false;
        }
        $local = match (true) {
            $plus, strlen($digits) === 12 && str_starts_with($digits, '91') => substr($digits, 2),
            default => $digits,
        };
        if (preg_match('/^(\d)\1+$/', ltrim($local, '0'))) {
            return false;
        }

        return (bool) (preg_match('/^0?[6-9]\d{9}$/', $local)      // mobile
            || preg_match('/^0[1-9]\d{8,9}$/', $local)            // landline with STD code
            || ($plus && preg_match('/^[1-9]\d{8,9}$/', $local)));  // +91 landline without the 0
    }

    /**
     * Stores the uploaded files on the private disk before the database write. The returned paths are
     * removed with discard() if the write fails. Earlier files are never overwritten (new names).
     *
     * @return array{files: array<string, mixed>, paths: array<int, string>}
     */
    public function storeDetailFiles(DesignTask $task, array $files): array
    {
        $paths = [];
        $store = function (UploadedFile $file, string $folder) use ($task, &$paths): array {
            $name = Str::limit(str_replace(['/', '\\', "\r", "\n", '"'], '', $file->getClientOriginalName()), 180, '') ?: 'file';
            $path = $file->storeAs('operations/outsource/'.$task->task_id.'/'.$folder, Str::uuid().'-'.$name, self::DISK);
            $paths[] = $path;

            return ['name' => $name, 'path' => $path, 'disk' => self::DISK, 'size' => (int) $file->getSize(), 'uploaded_at' => now()->toIso8601String()];
        };

        $out = [];
        try {
            if (($files['zoho_po_document'] ?? null) instanceof UploadedFile) {
                $out['zoho_po_document'] = $store($files['zoho_po_document'], 'zoho-po');
            }
            $vendor = array_values(array_filter((array) ($files['vendor_attachments'] ?? []), fn ($f) => $f instanceof UploadedFile));
            if ($vendor !== []) {
                $out['vendor_attachments'] = array_map(fn ($f) => $store($f, 'vendor'), $vendor);
            }
            if (($files['printing_file'] ?? null) instanceof UploadedFile) {
                $out['design_file'] = ['source' => 'upload', 'version' => null] + $store($files['printing_file'], 'printing-file');
            }
        } catch (\Throwable $e) {
            $this->discard($paths);

            throw $e;
        }

        return ['files' => $out, 'paths' => $paths];
    }

    /** @param  array<int, string>  $paths */
    public function discard(array $paths): void
    {
        foreach ($paths as $path) {
            Storage::disk(self::DISK)->delete($path);
        }
    }

    /**
     * Creates or updates the job's outsource details inside the caller's transaction (the Print Job is
     * already locked). $confirm: final approval (status Outsource Pending, confirmed_at, approved_by).
     * Every change is written to History with the fields that changed.
     */
    public function writeDetails(DesignTask $locked, User $user, ?OperationsReviewCycle $cycle, array $data, array $files, bool $confirm): OperationsOutsourceJob
    {
        $job = OperationsOutsourceJob::query()->where('design_task_id', $locked->id)->lockForUpdate()->first();
        $before = $job ? $this->detailSnapshot($job) : null;
        $values = $data + $files + [
            'review_cycle_id' => $cycle?->id,
            'updated_by' => $user->id,
        ];

        if ($confirm) {
            $values += ['status' => OperationsOutsourceJob::STATUS_PENDING, 'confirmed_at' => now(), 'approved_by' => $user->id];
        }

        if ($job) {
            $job->update($values);
        } else {
            $job = OperationsOutsourceJob::query()->create($values + [
                'design_task_id' => $locked->id,
                'status' => OperationsOutsourceJob::STATUS_DRAFT,
                'created_by' => $user->id,
            ]);
        }

        $job->refresh();
        $after = $this->detailSnapshot($job);

        if ($before === null) {
            $this->activity->log($locked, 'setup', 'outsource_details_entered', 'Outsource printing details entered. '.$this->describeDetails($job), $user, $cycle);
        } elseif ($changed = array_keys(array_diff_assoc($after, $before))) {
            $this->activity->log($locked, $confirm ? 'approval' : 'setup', 'outsource_details_modified', 'Outsource printing details modified'.($confirm ? ' at final approval' : '').': '
                .implode(', ', array_map(fn ($k) => self::DETAIL_LABELS[$k], $changed)).'. '.$this->describeDetails($job), $user, $cycle);
        }

        return $job;
    }

    /** One line of the saved details, for History. */
    public function describeDetails(OperationsOutsourceJob $job): string
    {
        return 'Reason: '.$job->reasonLabel().'. Media Type: '.$job->mediaTypeLabel().'. Sq/Ft: '.rtrim(rtrim(number_format((float) $job->square_feet, 2, '.', ''), '0'), '.')
            .'. Zoho PO URL: '.$job->zoho_url.'. Zoho PO Document: '.($job->zoho_po_document['name'] ?? '-')
            .'. Vendor Code: '.($job->vendor_code ?: '-').'. Vendor Name: '.($job->vendor_name ?: '-').'. Vendor Phone No: '.($job->vendor_contact ?: '-').'. Vendor Address: '.($job->vendor_address ?: '-')
            .($job->vendor_attachments ? '. Vendor Attachments: '.collect($job->vendor_attachments)->pluck('name')->join(', ') : '')
            .'. Printing File: '.($job->design_file['name'] ?? '-')
            .'. Outsource Deadline: '.($job->outsource_deadline_at?->format('d M Y, h:i A') ?? '-').'.';
    }

    /** @return array<string, string> */
    private function detailSnapshot(OperationsOutsourceJob $job): array
    {
        return [
            'outsource_reason' => (string) $job->outsource_reason,
            'media_type' => (string) $job->media_type,
            'square_feet' => number_format((float) $job->square_feet, 2, '.', ''),
            'zoho_po_document' => (string) ($job->zoho_po_document['path'] ?? ''),
            'zoho_url' => (string) $job->zoho_url,
            'vendor_attachments' => collect($job->vendor_attachments ?? [])->pluck('path')->join('|'),
            'design_file' => (string) ($job->design_file['path'] ?? ''),
            'vendor_code' => (string) $job->vendor_code,
            'vendor_name' => (string) $job->vendor_name,
            'vendor_contact' => (string) $job->vendor_contact,
            'vendor_address' => (string) $job->vendor_address,
            'outsource_deadline' => (string) $job->outsource_deadline_at?->format('Y-m-d H:i'),
        ];
    }

    /**
     * $data: outsource_reason, media_type, square_feet, vendor_name, vendor_contact, vendor_address,
     * vendor_info, zoho_url, design_file ("creative:<index>" of the approved version, or "upload").
     *
     * @param  array<int, UploadedFile>  $vendorFiles
     */
    public function confirm(DesignTask $task, User $user, array $data, ?UploadedFile $poDocument = null, array $vendorFiles = [], ?UploadedFile $designUpload = null): OperationsOutsourceJob
    {
        if (! $this->submissions->canReview($user, $task)) {
            throw new AuthorizationException('You are not allowed to submit outsource details for this job.');
        }

        $data = array_map(fn ($v) => is_string($v) ? trim($v) : $v, $data);
        $data['vendor_code'] = self::vendorCode($data['vendor_code'] ?? null);
        $vendorFiles = array_values(array_filter($vendorFiles, fn ($f) => $f instanceof UploadedFile));
        $approved = collect($this->approvedFiles($task))->keyBy('index');

        validator([...$data, 'zoho_po_document' => $poDocument, 'vendor_attachments' => $vendorFiles, 'design_upload' => $designUpload], [
            'outsource_reason' => ['required', 'string', Rule::in(array_keys(OperationsOutsourceJob::REASONS))],
            'media_type' => ['required', 'string', Rule::in(array_keys(DesignTask::MEDIA_TYPES))],
            'square_feet' => ['required', 'numeric', 'gt:0', 'max:9999999'],
            'vendor_code' => self::vendorRules()['vendor_code'],
            'vendor_name' => ['required', 'string', 'max:191'],
            'vendor_contact' => ['nullable', 'string', 'max:191'],
            'vendor_address' => ['nullable', 'string', 'max:1000'],
            'vendor_info' => ['nullable', 'string', 'max:2000'],
            'zoho_url' => ['nullable', 'required_without:zoho_po_document', 'string', 'max:1000', 'url:http,https'],
            'zoho_po_document' => ['nullable', 'required_without:zoho_url', 'file', 'max:'.self::FILE_MAX_KB],
            'vendor_attachments' => ['array', 'max:'.self::MAX_VENDOR_FILES],
            'vendor_attachments.*' => ['file', 'max:'.self::FILE_MAX_KB],
            'design_file' => ['required', 'string', function ($attr, $value, $fail) use ($approved) {
                if ($value === 'upload') {
                    return;
                }
                if (! preg_match('/^creative:(\d+)$/', (string) $value, $m) || ! $approved->has((int) $m[1])) {
                    $fail('Select the verified design file of the approved version.');
                }
            }],
            'design_upload' => [Rule::requiredIf(($data['design_file'] ?? '') === 'upload'), 'nullable', 'file', 'max:'.self::FILE_MAX_KB],
        ], [
            'outsource_reason.required' => 'Select the outsource reason.',
            'outsource_reason.in' => 'Select an outsource reason from the list.',
            'media_type.required' => 'Select the media type.',
            'media_type.in' => 'Select a media type from the list.',
            'square_feet.required' => 'Enter the square feet.',
            'square_feet.numeric' => 'Square feet must be a number, for example 120 or 120.5.',
            'square_feet.gt' => 'Square feet must be more than 0.',
            ...array_intersect_key(self::vendorMessages(), array_flip(['vendor_code.required', 'vendor_code.regex', 'vendor_code.max'])),
            'vendor_name.required' => 'Enter the vendor name.',
            'zoho_url.required_without' => 'Enter the Zoho URL or upload the Zoho PO document.',
            'zoho_url.url' => 'Enter a valid Zoho URL starting with http:// or https://.',
            'zoho_po_document.required_without' => 'Upload the Zoho PO document or enter the Zoho URL.',
            'zoho_po_document.max' => 'The Zoho PO document may not be larger than 50 MB.',
            'vendor_attachments.max' => 'Attach at most '.self::MAX_VENDOR_FILES.' vendor files.',
            'vendor_attachments.*.max' => 'Each vendor attachment may not be larger than 50 MB.',
            'design_file.required' => 'Select the verified design file.',
            'design_upload.required' => 'Upload the verified design file.',
            'design_upload.max' => 'The design file may not be larger than 50 MB.',
        ])->after(self::deadlineCheck($data, $task))->validate();
        $deadline = self::deadline($data['outsource_deadline'] ?? null);

        // Files are stored first; if the confirmation fails they are removed again.
        $stored = [];
        $store = function (UploadedFile $file, string $folder) use ($task, &$stored): array {
            $name = Str::limit(str_replace(['/', '\\', "\r", "\n", '"'], '', $file->getClientOriginalName()), 180, '') ?: 'file';
            $path = $file->storeAs('operations/outsource/'.$task->task_id.'/'.$folder, Str::uuid().'-'.$name, self::DISK);
            $stored[] = $path;

            return ['name' => $name, 'path' => $path, 'disk' => self::DISK, 'size' => (int) $file->getSize(), 'uploaded_at' => now()->toIso8601String()];
        };

        try {
            $po = $poDocument ? $store($poDocument, 'zoho-po') : null;
            $vendor = array_map(fn ($f) => $store($f, 'vendor'), $vendorFiles);

            if (($data['design_file'] ?? '') === 'upload') {
                $design = ['source' => 'upload', 'version' => null] + $store($designUpload, 'design');
            } else {
                $index = (int) substr((string) $data['design_file'], strlen('creative:'));
                $raw = array_values($task->printing_attachments ?? [])[$index];
                $design = [
                    'source' => 'creative', 'index' => $index, 'name' => $approved[$index]['name'], 'path' => (string) $raw['path'],
                    'disk' => $raw['disk'] ?? 'spaces', 'size' => (int) ($raw['size'] ?? 0), 'version' => $approved[$index]['version'],
                ];
            }

            return DB::transaction(function () use ($task, $user, $data, $po, $vendor, $design, $deadline) {
                $locked = DesignTask::query()->lockForUpdate()->findOrFail($task->id);

                if (! $this->submissions->canReview($user, $locked)) {
                    throw new AuthorizationException('You are not allowed to submit outsource details for this job.');
                }

                if ($block = $locked->headControlBlock()) {
                    throw ValidationException::withMessages(['outsource' => $block]);
                }

                if (OperationsOutsourceJob::query()->where('design_task_id', $locked->id)->exists()) {
                    throw ValidationException::withMessages(['outsource' => 'The outsource task for this job has already been created.']);
                }

                if (! $this->awaitsDetails($locked)) {
                    throw ValidationException::withMessages(['outsource' => 'Outsource details can be submitted only after an Outsource job passes operational verification.']);
                }

                $cycle = $this->verifiedCycle($locked);
                $job = OperationsOutsourceJob::query()->create([
                    'design_task_id' => $locked->id,
                    'review_cycle_id' => $cycle?->id,
                    'outsource_reason' => $data['outsource_reason'],
                    'media_type' => $data['media_type'],
                    'square_feet' => round((float) $data['square_feet'], 2),
                    'vendor_name' => $data['vendor_name'],
                    'vendor_contact' => ($data['vendor_contact'] ?? '') ?: null,
                    'vendor_address' => ($data['vendor_address'] ?? '') ?: null,
                    'vendor_info' => ($data['vendor_info'] ?? '') ?: null,
                    'vendor_attachments' => $vendor,
                    'zoho_url' => ($data['zoho_url'] ?? '') ?: null,
                    'zoho_po_document' => $po,
                    'design_file' => $design,
                    'status' => OperationsOutsourceJob::STATUS_PENDING,
                    'created_by' => $user->id,
                    'confirmed_at' => now(),
                    'outsource_deadline_at' => $deadline,
                ]);

                OperationsTaskWriter::update($locked, ['operations_status' => 'outsource_pending']);

                $this->activity->log($locked, 'approval', 'outsource_details_submitted', 'Outsource details submitted. Reason: '.$job->reasonLabel().' Media type: '.$job->mediaTypeLabel()
                    .'. Square feet: '.rtrim(rtrim(number_format((float) $job->square_feet, 2, '.', ''), '0'), '.').'. Vendor: '.$job->vendor_name.'. Design file: '.$design['name']
                    .($design['version'] ? ' (Version '.$design['version'].')' : ' (uploaded by Operations)').'.', $user, $cycle);
                $this->activity->log($locked, 'approval', 'moved_to_outsource', 'Outsource task created and sent to the Printing Head. Status: Outsource Pending (Approved Jobs > Outsource Printing).', $user, $cycle);

                return $job;
            });
        } catch (\Throwable $e) {
            foreach ($stored as $path) {
                Storage::disk(self::DISK)->delete($path);
            }

            throw $e;
        }
    }
}
