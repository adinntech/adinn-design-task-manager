<?php

namespace App\Services\Operations;

use App\Http\Controllers\Operations\SubmissionFileController;
use App\Models\DesignTask;
use App\Models\OperationsReviewCycle;
use App\Models\User;
use App\Services\TaskAttachmentCatalog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Read-only data for the Screen 03 Overview and the Review tab's Submitted Attachments, taken from
 * what already exists on the ticket (BD's requirements, the Designer's handover and printing files).
 * Nothing is invented: a value that was never captured is returned as null and shown as a dash.
 */
class SubmissionOverview
{
    public function __construct(private readonly TaskAttachmentCatalog $catalog) {}

    public function sections(DesignTask $task, ?OperationsReviewCycle $cycle): array
    {
        $req = $task->requirements ?? [];
        $value = fn (string $key) => is_scalar($req[$key] ?? null) && trim((string) $req[$key]) !== '' ? trim((string) $req[$key]) : null;
        $unit = $value('size_unit') ?? 'ft';

        $width = $value('creative_width') ?? $value('screen_width');
        $height = $value('creative_height') ?? $value('screen_height');

        return [
            'job' => [
                'Print Job ID' => $task->task_id,
                'Project Number' => $task->zoho_project_number,
                'Submission Date & Time' => $task->operations_handed_over_at?->format('d-M-Y g:i A'),
                'Client Name' => $task->party_name,
                'Vertical' => User::OPERATION_VERTICALS[$task->vertical] ?? ucwords(str_replace('_', ' ', (string) $task->vertical)),
                'Designer Name' => $task->designer?->name,
                'Task Name' => $task->task_name,
                'Rework Count' => (string) (int) $task->operations_rework_count,
            ],
            'printing' => [
                'Print Type' => $task->printTypeLabel(),
                'Selected Media / Material' => $task->print_material,
                'Material-wise Sq. Ft.' => $task->print_sq_ft !== null ? rtrim(rtrim(number_format((float) $task->print_sq_ft, 2, '.', ','), '0'), '.').' sq. ft.' : null,
                'Quantity' => $value('vehicle_quantity') ?? ($task->total_creatives ? $task->total_creatives.' creative'.((int) $task->total_creatives === 1 ? '' : 's') : null),
                'Width' => $width !== null ? $width.' '.$unit : null,
                'Height' => $height !== null ? $height.' '.$unit : null,
                'Dimensions' => $this->dimensions($req),
                'Printing Specifications' => $value('other_details') ?? $value('creative_content_details'),
                'Designer Instructions / Remarks' => $cycle?->resubmission_note ?? $value('reference_notes'),
                'Operations Team' => $task->operations_team_label,
            ],
            'delivery' => [
                'Deliver To' => $value('location') ?? $task->party_name,
                'Contact Person' => $value('creative_contact_person') ?? $task->contact_person,
                'Contact Number' => $value('creative_mobile_number') ?? $task->mobile_number,
                'Delivery Address' => $value('address'),
                'Designer-requested Delivery Date & Time' => $task->requested_delivery_at?->format('d-M-Y g:i A'),
            ],
        ];
    }

    /** Total Square Feet shown in the Overview (designer's printing Sq. Ft., else the board size), or null. */
    public static function squareFeet(DesignTask $task): ?float
    {
        $req = $task->requirements ?? [];

        return $task->print_sq_ft !== null ? (float) $task->print_sq_ft : (is_array($req['board_size'] ?? null) && isset($req['board_size']['square_feet']) ? (float) $req['board_size']['square_feet'] : null);
    }

    /** Job Review > Overview > Job Information: only the fields the submission has. @return array<string, string> */
    public function jobInformation(DesignTask $task): array
    {
        $req = $task->requirements ?? [];
        $value = fn (string $key) => is_scalar($req[$key] ?? null) && trim((string) $req[$key]) !== '' ? trim((string) $req[$key]) : null;
        $unit = $value('size_unit') ?? 'ft';
        $width = $value('creative_width') ?? $value('screen_width') ?? $value('width') ?? (is_array($req['board_size'] ?? null) ? ($req['board_size']['width'] ?? null) : null);
        $height = $value('creative_height') ?? $value('screen_height') ?? $value('height') ?? (is_array($req['board_size'] ?? null) ? ($req['board_size']['height'] ?? null) : null);
        $sqFt = self::squareFeet($task);

        return array_filter([
            'Job ID' => $task->task_id,
            'Print ID' => IncomingSubmissionService::printIdOf($task),
            'Project Number' => $task->zoho_project_number,
            'Client Name' => $task->party_name,
            'Dealer Name' => $value('dealer_details') ?? $value('dealer_name'),
            'Vertical' => IncomingSubmissionService::verticalLabel($task->vertical),
            'Job Date' => $task->created_at?->format('d M Y'),
            'Assigned Date' => $task->assigned_at?->format('d M Y, h:i A'), // when BD assigned the job to the Designer
            'Submission Date' => $task->operations_handed_over_at?->format('d M Y, h:i A'),
            'Media Type' => $task->jobMediaTypeText(),
            'Width' => $width !== null ? $width.' '.$unit : null,
            'Height' => $height !== null ? $height.' '.$unit : null,
            'Total Square Feet' => $sqFt !== null ? rtrim(rtrim(number_format($sqFt, 2, '.', ','), '0'), '.').' sq. ft.' : null,
            'Quantity' => $value('vehicle_quantity') ?? ($task->total_creatives ? (string) $task->total_creatives : null),
            'Design Deadline' => $task->due_at?->format('d M Y, h:i A'),
            'Designer Name' => $task->designer?->name,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** Job Review > Overview > Design Details. @return array<string, string> */
    public function designDetails(DesignTask $task, ?OperationsReviewCycle $cycle = null): array
    {
        $req = $task->requirements ?? [];
        $value = fn (string $key) => is_scalar($req[$key] ?? null) && trim((string) $req[$key]) !== '' ? trim((string) $req[$key]) : null;
        $colour = collect($req)->filter(fn ($v, $k) => is_string($k) && preg_match('/colou?r/i', $k) && is_scalar($v) && trim((string) $v) !== '')
            ->map(fn ($v, $k) => Str::headline($k).': '.trim((string) $v))->join('; ');

        return array_filter([
            'Design Description' => $value('description') ?? $value('creative_content_details') ?? $task->task_name,
            'Design Specifications' => $value('other_details') ?? $this->dimensions($req),
            'Print Type' => $task->printTypeLabel(),
            'Colour Details' => $colour !== '' ? $colour : null,
            'Material Details' => trim(implode(' · ', array_filter([$task->print_material, $value('material_specifications')])), ' ·') ?: null,
            'Special Instructions' => $cycle?->resubmission_note ?? $value('reference_notes'),
            'Reference Information' => $value('reference_links') ?? $value('reference'),
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** Job Review > Overview > Campaign & Delivery. @return array<string, string> */
    public function campaignDelivery(DesignTask $task): array
    {
        $req = $task->requirements ?? [];
        $value = fn (string $key) => is_scalar($req[$key] ?? null) && trim((string) $req[$key]) !== '' ? trim((string) $req[$key]) : null;

        return array_filter([
            'Campaign Date' => $task->requested_delivery_at?->format('d M Y, h:i A'),
            'Delivery Location' => $value('location'),
            'Delivery Address' => $value('address'),
            'Contact Person' => $value('creative_contact_person') ?? $task->contact_person,
            'Contact Number' => $value('creative_mobile_number') ?? $task->mobile_number,
            'Operations Team' => $task->operations_team_label,
        ], fn ($v) => $v !== null && $v !== '');
    }

    /** Every downloadable file of the job (Designer creatives, every version, then BD references) with its icon type. */
    public function downloadFiles(DesignTask $task): array
    {
        return collect($this->attachmentGroups($task))
            ->flatMap(fn ($files, $group) => collect($files)->map(fn ($f) => $f + ['group' => $group, 'icon' => self::iconFor((string) ($f['name'] ?? ''), ! empty($f['link']))]))
            ->values()
            ->all();
    }

    /** Audio attachments (voice messages / call recordings), played in the page. */
    public function voiceMessages(DesignTask $task): array
    {
        return collect($this->downloadFiles($task))->filter(fn ($f) => ! empty($f['playable']) && empty($f['error']) && empty($f['link']))->values()->all();
    }

    /** pdf | image | doc | sheet | archive | audio | video | design | link | file */
    public static function iconFor(string $name, bool $link = false): string
    {
        if ($link) {
            return 'link';
        }

        return match (strtolower(pathinfo($name, PATHINFO_EXTENSION))) {
            'pdf' => 'pdf',
            'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'tif', 'tiff', 'svg', 'heic' => 'image',
            'doc', 'docx', 'txt', 'rtf', 'odt' => 'doc',
            'xls', 'xlsx', 'csv', 'ods' => 'sheet',
            'zip', 'rar', '7z', 'tar', 'gz' => 'archive',
            'mp3', 'wav', 'm4a', 'aac', 'ogg', 'oga', 'webm', 'opus' => 'audio',
            'mp4', 'mov', 'avi', 'mkv' => 'video',
            'ai', 'psd', 'cdr', 'eps', 'indd', 'fig', 'xd', 'sketch' => 'design',
            default => 'file',
        };
    }

    /** Width x Height when both were given, otherwise the board sizes. */
    public function printingDimensions(DesignTask $task): ?string
    {
        $info = $this->jobInformation($task);

        return isset($info['Width'], $info['Height']) ? $info['Width'].' x '.$info['Height'] : $this->dimensions($task->requirements ?? []);
    }

    /**
     * Job Review > Overview: the board sizes of Design Specifications as separate fields, one entry per
     * item (Item Name, Width, Height, Total Area), with the units as submitted. Empty when the job
     * has no sizes or its Design Specifications is the Designer's own text (other_details), which
     * then stays one field. The joined text of dimensions() is unchanged for the other screens and the API.
     *
     * @return list<array<string, string>>
     */
    public function specificationItems(DesignTask $task): array
    {
        $req = $task->requirements ?? [];
        if (is_scalar($req['other_details'] ?? null) && trim((string) $req['other_details']) !== '') {
            return [];
        }
        $num = fn ($v) => $v === null || $v === '' ? null : (is_numeric($v) ? rtrim(rtrim(number_format((float) $v, 2, '.', ''), '0'), '.') : trim((string) $v));
        $item = fn (?string $name, $width, $height, string $unit, $area) => array_filter([
            'Item Name' => $name !== null && trim($name) !== '' ? Str::title(trim($name)) : null,
            'Width' => $num($width) !== null ? $num($width).' '.$unit : null,
            'Height' => $num($height) !== null ? $num($height).' '.$unit : null,
            'Total Area' => $num($area) !== null ? $num($area).' sq. ft.' : null,
        ], fn ($v) => $v !== null);

        $rows = collect($req['board_details'] ?? [])->filter(fn ($r) => is_array($r))
            ->map(fn (array $r) => $item(isset($r['name']) ? (string) $r['name'] : null, $r['width'] ?? null, $r['height'] ?? null, (string) ($r['unit'] ?? 'ft'), $r['area'] ?? null))
            ->filter(fn (array $r) => isset($r['Width']) || isset($r['Height']))
            ->values()->all();
        if ($rows !== []) {
            return $rows;
        }

        $board = $req['board_size'] ?? null;

        return is_array($board) && isset($board['width'], $board['height'])
            ? [$item(null, $board['width'], $board['height'], 'ft', $board['square_feet'] ?? null)]
            : [];
    }

    private function dimensions(array $req): ?string
    {
        $rows = collect($req['board_details'] ?? [])->filter(fn ($r) => is_array($r))->map(function (array $r) {
            $size = rtrim(rtrim((string) ($r['width'] ?? ''), '0'), '.').' x '.rtrim(rtrim((string) ($r['height'] ?? ''), '0'), '.').' '.($r['unit'] ?? 'ft');
            $area = isset($r['area']) ? ' ('.$r['area'].' sq. ft.)' : '';

            return (trim((string) ($r['name'] ?? '')) !== '' ? trim((string) $r['name']).': ' : '').$size.$area; // "Main Board: 8.5 x 8.5 feet"
        });

        if ($rows->isNotEmpty()) {
            return $rows->join('; ');
        }

        $board = $req['board_size'] ?? null;

        if (is_array($board) && isset($board['width'], $board['height'])) {
            return $board['width'].' x '.$board['height'].' ft'.(isset($board['square_feet']) ? ' ('.$board['square_feet'].' sq. ft.)' : '');
        }

        return null;
    }

    /** Task Information: what BD and the Designer submitted (read-only). @return array<string, ?string> */
    public function taskInformation(DesignTask $task): array
    {
        return [
            'Zoho Project Number' => $task->zoho_project_number,
            'Client / Agency' => trim(ucfirst((string) $task->party_type).' · '.$task->party_name, ' ·'),
            'Contact Person' => $task->contact_person,
            'Mobile Number' => $task->mobile_number,
            'Vertical' => IncomingSubmissionService::verticalLabel($task->vertical),
            'Task Nature' => $task->task_nature ? Str::headline($task->task_nature) : null,
            'Priority' => $task->priority ? ucfirst($task->priority) : null,
            'Due Date' => $task->due_at?->format('d M Y · h:i A'),
            'Assigned By' => $task->assigner?->name,
            'Assigned At' => $task->assigned_at?->format('d M Y'),
            'Total Creatives' => $task->total_creatives !== null ? (string) $task->total_creatives : null,
        ];
    }

    /**
     * Task Requirements exactly as submitted: every filled requirement field (files are listed under
     * attachments), the board sizes, and the Designer's printing details from the handover.
     *
     * @return array<string, string>
     */
    public function requirements(DesignTask $task, ?OperationsReviewCycle $cycle = null): array
    {
        $rows = [];

        foreach ($task->requirements ?? [] as $key => $value) {
            if (! is_string($key) || str_starts_with($key, '_') || ! is_scalar($value) || trim((string) $value) === '') {
                continue;
            }
            $value = trim((string) $value);
            if (str_contains($value, '/') && pathinfo($value, PATHINFO_EXTENSION) !== '' && ! filter_var($value, FILTER_VALIDATE_URL)) {
                continue; // a stored file path
            }
            $rows[Str::headline($key)] = $value;
        }

        $rows['Dimensions'] = $this->dimensions($task->requirements ?? []);
        $rows['Print Type (Designer)'] = $task->printTypeLabel();
        $rows['Material (Designer)'] = $task->print_material;
        $rows['Sq. Ft. (Designer)'] = $task->print_sq_ft !== null ? rtrim(rtrim(number_format((float) $task->print_sq_ft, 2, '.', ','), '0'), '.') : null;
        $rows['Requested Delivery (Designer)'] = $task->requested_delivery_at?->format('d M Y · h:i A');
        $rows['Operations Team'] = $task->operations_team_label;
        $rows['Designer Resubmission Note'] = $cycle?->resubmission_note;

        return array_filter($rows, fn ($v) => $v !== null && $v !== '');
    }

    /**
     * Submitted attachments in four groups. Design files are only downloaded; audio can also be
     * played in the page; external links open the original link.
     *
     * @return array<string, array<int, array>>
     */
    public function attachmentGroups(DesignTask $task): array
    {
        $groups = ['Client Call Recording' => [], 'Creative' => [], 'Company Details Upload' => [], 'Other Attachments' => []];
        $bd = $task->assigner?->name;

        foreach ($this->referenceFiles($task) as $file) {
            $g = strtolower($file['group']);
            $group = match (true) {
                $file['playable'] || str_contains($g, 'audio') || str_contains($g, 'recording') => 'Client Call Recording',
                str_contains($g, 'company') => 'Company Details Upload',
                str_contains($g, 'creative') || str_contains($g, 'reference') => 'Creative',
                default => 'Other Attachments',
            };
            $groups[$group][] = $file + ['size' => null, 'version' => 1, 'uploaded_by' => $bd, 'uploaded_at' => $task->created_at?->format('d-M-Y g:i A'), 'error' => null, 'source' => $file['group']];
        }

        foreach ($this->creativeFiles($task) as $file) {
            $groups['Creative'][] = $file + ['source' => 'Designer creative'];
        }

        foreach ($this->externalLinks($task) as $url) {
            $groups['Creative'][] = ['link' => $url, 'name' => parse_url($url, PHP_URL_HOST) ?: $url, 'format' => 'External link', 'source' => 'Designer'];
        }

        return $groups;
    }

    /**
     * Overview > Designer Resubmitted Files / Previous Submission Files. Null until the Designer has
     * resubmitted. `latest` are the active files of the next review; `previous` is grouped by round.
     *
     * Links: `links` are the current WeTransfer links (each marked new or unchanged against earlier
     * rounds); `previous_links` are the links Operations reviewed in earlier rounds, grouped by round,
     * shown as plain text only.
     *
     * @return array{label: string, latest: array<int, array>, previous: array<string, array<int, array>>, links: array<int, array{url: string, new: bool}>, previous_links: array<string, array<int, string>>}|null
     */
    public function resubmission(DesignTask $task): ?array
    {
        $rework = (int) $task->operations_rework_count;

        if ($rework < 1) {
            return null;
        }

        [$latest, $previous] = collect($this->creativeFiles($task))->partition(fn ($f) => $f['version'] === OperationsReworkService::submittedVersion($task));

        $previousLinks = OperationsReviewCycle::query()->where('design_task_id', $task->id)->whereNotNull('reviewed_links')
            ->orderBy('cycle_no')->get(['rework_no', 'reviewed_links'])
            ->mapWithKeys(fn (OperationsReviewCycle $c) => [OperationsReviewCycle::labelFor((int) $c->rework_no) => collect($c->reviewed_links)
                ->map(fn ($l) => is_array($l) ? ($l['url'] ?? null) : $l)->filter(fn ($l) => is_string($l) && trim($l) !== '')->values()->all()])
            ->filter()
            ->all();
        $seen = collect($previousLinks)->flatten()->map(fn ($l) => strtolower(trim($l)))->all();

        return [
            'label' => OperationsReviewCycle::labelFor($rework),
            'latest' => $latest->values()->all(),
            'previous' => $previous->groupBy(fn ($f) => OperationsReviewCycle::labelFor($f['version'] - 1))->map->all()->all(),
            'links' => collect($this->externalLinks($task))->map(fn ($url) => ['url' => $url, 'new' => ! in_array(strtolower(trim($url)), $seen, true)])->all(),
            'previous_links' => $previousLinks,
        ];
    }

    /** Designer creative files Operations received, every version, newest first (not files still being corrected). */
    public function creativeFiles(DesignTask $task): array
    {
        $designer = $task->operations_handed_over_by ? User::query()->find($task->operations_handed_over_by, ['id', 'name']) : null;

        return collect(array_values($task->printing_attachments ?? []))
            ->map(function (array $file, int $index) use ($task, $designer) {
                $name = (string) ($file['name'] ?? basename((string) ($file['path'] ?? '')));

                return [
                    'index' => $index,
                    'name' => $name,
                    'format' => strtoupper(pathinfo($name, PATHINFO_EXTENSION)) ?: 'FILE',
                    'size' => self::size((int) ($file['size'] ?? 0)),
                    'version' => OperationsReworkService::fileVersion($file),
                    'uploaded_by' => $file['uploaded_by_name'] ?? $designer?->name,
                    'uploaded_at' => isset($file['uploaded_at']) ? Carbon::parse($file['uploaded_at'])->format('d-M-Y g:i A') : null,
                    'playable' => SubmissionFileController::canPreview($name),
                    'error' => trim((string) ($file['path'] ?? '')) === '' ? 'File unavailable: it was not found in storage.' : null,
                    'download_url' => route('operations.submissions.files.creative', [$task->task_id, $index, 'download']),
                    'preview_url' => route('operations.submissions.files.creative', [$task->task_id, $index, 'preview']),
                    // PDF or image of any version, opened in a new tab (earlier versions: preview only).
                    'viewable' => \App\Services\Printing\AllocationFlow::previewKind($name) !== null,
                    'version_url' => route('operations.submissions.files.creative', [$task->task_id, $index, 'version']),
                ];
            })
            ->filter(fn (array $file) => $file['version'] <= OperationsReworkService::submittedVersion($task))
            ->sortByDesc('version')
            ->values()
            ->all();
    }

    /**
     * BD Attachments grouped by the ticket field they were uploaded to (Creative, Material Specifications, ...),
     * the same groups as the BD task page. $urls may replace download_url / preview_url (the Printing pages
     * serve the files through their own route).
     *
     * @return array<string, array<int, array>>
     */
    public function referenceGroups(DesignTask $task, ?callable $urls = null): array
    {
        return collect($this->referenceFiles($task))
            ->map(fn (array $f) => $urls ? array_merge($f, $urls($f)) : $f)
            ->groupBy('group')
            ->map(fn ($files) => $files->values()->all())
            ->all();
    }

    /** Original BD References: files BD attached to the ticket. */
    public function referenceFiles(DesignTask $task): array
    {
        return collect($this->catalog->referenceFiles($task))
            ->map(fn (array $file, int $index) => [
                'index' => $index,
                'group' => $file['group'],
                'name' => $file['name'],
                'format' => strtoupper(pathinfo($file['name'], PATHINFO_EXTENSION)) ?: 'FILE',
                'playable' => SubmissionFileController::canPreview($file['name']),
                'download_url' => route('operations.submissions.files.reference', [$task->task_id, $index, 'download']),
                'preview_url' => route('operations.submissions.files.reference', [$task->task_id, $index, 'preview']),
            ])
            ->all();
    }

    /** External links (WeTransfer etc.): only well-formed http(s) URLs are shown as links. */
    public function externalLinks(DesignTask $task): array
    {
        return collect($task->wetransfer_links ?? [])
            ->map(fn ($l) => is_array($l) ? ($l['url'] ?? null) : $l)
            ->filter(fn ($url) => is_string($url) && preg_match('#^https?://\S+$#i', $url) && filter_var($url, FILTER_VALIDATE_URL))
            ->values()
            ->all();
    }

    public static function size(int $bytes): ?string
    {
        return match (true) {
            $bytes <= 0 => null,
            $bytes >= 1073741824 => round($bytes / 1073741824, 2).' GB',
            $bytes >= 1048576 => round($bytes / 1048576, 1).' MB',
            $bytes >= 1024 => round($bytes / 1024).' KB',
            default => $bytes.' B',
        };
    }
}
