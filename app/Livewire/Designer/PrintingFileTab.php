<?php

namespace App\Livewire\Designer;

use App\Models\AllUsersMail;
use App\Models\DesignTask;
use App\Models\DesignTaskPrintingFileMail;
use App\Models\FileUpload;
use App\Services\CloudMultipartUploadService;
use App\Services\DesignTaskStatusService;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Component;
use Throwable;

/**
 * Designer-only "Printing File" tab — compose + send the printing-handoff
 * mail (WeTransfer link + cloud attachments) for a task in the
 * prepare_printing_file status, with per-task send history and resend.
 * Sending calls the external mail API directly (no local Mailable/SMTP);
 * on success the task auto-completes via DesignTaskStatusService.
 */
class PrintingFileTab extends Component
{
    private const MAIL_API_URL = 'https://adinndigital.com/api/printing_request_mail/index.php';

    /** Always prefilled in the visible To field on a fresh compose. */
    private const DEFAULT_TO_NAME = 'Printfil .';

    private const DEFAULT_TO_MAIL = 'printfiles@adinn.co.in';

    /** Always sent in cc[], but intentionally never shown in the visible CC field. */
    private const DEFAULT_CC_MAILS = ['srbedev@adinn.co.in', 'automation-executive@adinn.co.in'];

    public DesignTask $task;

    /** @var array<int, string> */
    public array $weTransferLinks = [];

    public string $weTransferLinkInput = '';

    /** @var array<int, array{id:?int, name:string, size_bytes:int, url?:string, reused?:bool}> */
    public array $attachments = [];

    public string $toQuery = '';

    public string $ccQuery = '';

    /** @var array<int, array{id:int,name:string,mail:string}> */
    public array $toResults = [];

    /** @var array<int, array{id:int,name:string,mail:string}> */
    public array $ccResults = [];

    /** @var array<int, array{name:string,mail:string}> **/
    public array $toRecipients = [];

    /** @var array<int, array{name:string,mail:string}> */
    public array $ccRecipients = [];

    public string $subject = '';

    public string $body = '';

    public bool $sending = false;

    public bool $sent = false;

    public ?string $sentAtLabel = null;

    public ?int $viewingHistoryId = null;

    public ?string $mailError = null;

    public function mount(DesignTask $task): void
    {
        abort_unless(
            Auth::user()?->role === 'designer'
            && (int) $task->designer_id === (int) Auth::id(),
            403
        );
        // 'completed' stays reachable so Mail History/Resend keep working
        // after the auto-completion sendMail() now performs (see below).
        abort_unless(in_array($task->status, ['prepare_printing_file', 'completed'], true), 403);

        $this->task = $task;
        $this->subject = $this->buildDefaultSubject();
        $this->body = $this->buildDefaultBody();

        // Only for a fresh compose — an already-completed task with no Resend
        // in progress must stay in history-only view (toRecipients empty).
        if ($task->status === 'prepare_printing_file') {
            $this->toRecipients = [['name' => self::DEFAULT_TO_NAME, 'mail' => self::DEFAULT_TO_MAIL]];
        }
    }

    /**
     * Adds one or more WeTransfer links from the current input buffer —
     * splitting on whitespace/commas so a multi-URL paste (or Enter/comma/
     * space typed between pasted URLs) captures each as its own link.
     * Invalid URLs are rejected with a validation error; duplicates
     * (case-insensitive) are silently skipped.
     */
    public function addWeTransferLink(): void
    {
        $raw = $this->weTransferLinkInput;
        $this->weTransferLinkInput = '';
        $this->resetErrorBag('weTransferLinkInput');

        $tokens = array_filter(preg_split('/[\s,]+/', trim($raw)) ?: []);

        foreach ($tokens as $token) {
            $this->addSingleWeTransferLink($token);
        }

        $this->body = $this->buildDefaultBody();
    }

    private function addSingleWeTransferLink(string $value): void
    {
        $value = trim($value);
        if ($value === '') {
            return;
        }

        if (! filter_var($value, FILTER_VALIDATE_URL)) {
            $this->addError('weTransferLinkInput', 'Please enter a valid WeTransfer URL.');

            return;
        }

        $exists = collect($this->weTransferLinks)->contains(fn ($link) => strtolower($link) === strtolower($value));
        if (! $exists) {
            $this->weTransferLinks[] = $value;
        }
    }

    public function removeWeTransferLink(int $index): void
    {
        $list = $this->weTransferLinks;
        unset($list[$index]);
        $this->weTransferLinks = array_values($list);
        $this->body = $this->buildDefaultBody();
    }

    public function updatedToQuery(): void
    {
        $this->toResults = $this->searchRecipients($this->toQuery, $this->toRecipients);
    }

    public function updatedCcQuery(): void
    {
        $this->ccResults = $this->searchRecipients($this->ccQuery, $this->ccRecipients);
    }

    /** @return array<int, array{id:int,name:string,mail:string}> */
    private function searchRecipients(string $query, array $exclude): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }

        $excludeMails = array_map(fn ($r) => strtolower($r['mail']), $exclude);

        return AllUsersMail::query()
            ->where(fn ($q) => $q->where('name', 'like', "%{$query}%")->orWhere('mail', 'like', "%{$query}%"))
            ->limit(10)
            ->get(['id', 'name', 'mail'])
            ->filter(fn ($u) => ! in_array(strtolower($u->mail), $excludeMails, true))
            ->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'mail' => $u->mail])
            ->values()
            ->all();
    }

    /** @param array<int, array{name:string,mail:string}> $recipients */
    private function withDefaultToRecipient(array $recipients): array
    {
        $hasDefault = collect($recipients)->contains(fn ($r) => strtolower($r['mail']) === self::DEFAULT_TO_MAIL);

        return $hasDefault
            ? $recipients
            : array_merge([['name' => self::DEFAULT_TO_NAME, 'mail' => self::DEFAULT_TO_MAIL]], $recipients);
    }

    /** @param array<int, array{name:string,mail:string}> $recipients */
    private function withoutDefaultCcRecipients(array $recipients): array
    {
        $hidden = array_map('strtolower', self::DEFAULT_CC_MAILS);

        return array_values(array_filter($recipients, fn ($r) => ! in_array(strtolower($r['mail']), $hidden, true)));
    }

    /**
     * The full CC list actually sent (hidden defaults + Designer-chosen),
     * for storing in history — the visible $ccRecipients stays user-only.
     *
     * @return array<int, array{name:string,mail:string}>
     */
    private function actualCcRecipients(): array
    {
        $defaults = array_map(fn ($mail) => ['name' => $mail, 'mail' => $mail], self::DEFAULT_CC_MAILS);

        return $this->dedupeRecipients(array_merge($defaults, $this->ccRecipients));
    }

    /** @param array<int, array{name:string,mail:string}> $recipients */
    private function dedupeRecipients(array $recipients): array
    {
        $seen = [];
        $result = [];

        foreach ($recipients as $recipient) {
            $key = strtolower($recipient['mail']);
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $result[] = $recipient;
            }
        }

        return $result;
    }

    /** @param array<int, string> $emails */
    private function dedupeEmails(array $emails): array
    {
        $seen = [];
        $result = [];

        foreach ($emails as $email) {
            $key = strtolower($email);
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $result[] = $email;
            }
        }

        return $result;
    }

    public function addRecipient(string $type, int $id): void
    {
        $user = AllUsersMail::query()->find($id, ['id', 'name', 'mail']);
        if (! $user) {
            return;
        }

        $property = $type === 'cc' ? 'ccRecipients' : 'toRecipients';
        $existing = array_map(fn ($r) => strtolower($r['mail']), $this->{$property});

        if (! in_array(strtolower($user->mail), $existing, true)) {
            $this->{$property}[] = ['name' => $user->name, 'mail' => $user->mail];
        }

        if ($type === 'cc') {
            $this->ccQuery = '';
            $this->ccResults = [];
        } else {
            $this->toQuery = '';
            $this->toResults = [];
        }
    }

    /**
     * Enter / comma in the To or CC box: a typed address is added even when it
     * is not in the directory (named from the directory when it is); otherwise
     * the first suggestion is taken.
     */
    public function addTypedRecipient(string $type, string $value): void
    {
        $type = $type === 'cc' ? 'cc' : 'to';
        $value = trim($value, " \t\n\r\0\x0B,;");
        $this->resetErrorBag($type.'Query');

        if ($value === '') {
            return;
        }

        if (filter_var($value, FILTER_VALIDATE_EMAIL)) {
            $this->pushRecipient($type, $value);

            return;
        }

        $results = $this->searchRecipients($value, $type === 'cc' ? $this->ccRecipients : $this->toRecipients);
        if ($results !== []) {
            $this->addRecipient($type, $results[0]['id']);

            return;
        }

        $this->{$type.'Query'} = $value;
        $this->addError($type.'Query', "\"{$value}\" is not a valid email address.");
    }

    private function pushRecipient(string $type, string $mail): void
    {
        $known = AllUsersMail::query()->where('mail', $mail)->first(['name', 'mail']);
        $property = $type === 'cc' ? 'ccRecipients' : 'toRecipients';
        $existing = array_map(fn ($r) => strtolower($r['mail']), $this->{$property});

        if (! in_array(strtolower($mail), $existing, true)) {
            $this->{$property}[] = ['name' => $known?->name ?? $mail, 'mail' => $known?->mail ?? $mail];
        }

        $this->{$type.'Query'} = '';
        $this->{$type.'Results'} = [];
    }

    public function removeRecipient(string $type, int $index): void
    {
        $property = $type === 'cc' ? 'ccRecipients' : 'toRecipients';
        $list = $this->{$property};
        unset($list[$index]);
        $this->{$property} = array_values($list);
    }

    public function addAttachment(array $upload): void
    {
        $id = (int) ($upload['id'] ?? 0);
        if ($id <= 0 || collect($this->attachments)->contains('id', $id)) {
            return;
        }

        $this->attachments[] = [
            'id' => $id,
            'name' => (string) ($upload['name'] ?? 'file'),
            'size_bytes' => (int) ($upload['size'] ?? 0),
            // Staging-key URL, display-only (View/Download in the compose
            // list) — sendMail()'s resolveAttachment() always re-promotes
            // from the FileUpload id and computes its own final URL, so
            // this has no effect on what actually gets sent/stored.
            'url' => $upload['url'] ?? null,
        ];
    }

    public function removeAttachment(int $id): void
    {
        $this->attachments = array_values(array_filter($this->attachments, fn ($a) => (int) $a['id'] !== $id));
    }

    public function viewHistory(int $historyId): void
    {
        // Scoped to this task so a designer can never view another task's
        // (or another designer's) mail history by guessing/changing the id.
        DesignTaskPrintingFileMail::query()
            ->where('design_task_id', $this->task->id)
            ->findOrFail($historyId);

        $this->viewingHistoryId = $historyId;
    }

    public function closeHistoryModal(): void
    {
        $this->viewingHistoryId = null;
    }

    public function resendFrom(int $historyId): void
    {
        $history = DesignTaskPrintingFileMail::query()
            ->where('design_task_id', $this->task->id)
            ->findOrFail($historyId);

        $this->toRecipients = $this->withDefaultToRecipient($history->to_recipients ?? []);
        // History may have stored the hidden CC defaults (they were actually
        // sent) — strip them back out so the visible CC field only ever shows
        // recipients the Designer explicitly chose, same as a fresh compose.
        $this->ccRecipients = $this->withoutDefaultCcRecipients($history->cc_recipients ?? []);
        $this->subject = $history->subject;
        $this->body = $history->body;
        // Old single-link rows never had transfer_urls populated — fall back
        // to wrapping the legacy transfer_url so Resend keeps working for them.
        $this->weTransferLinks = $history->transfer_urls ?? array_values(array_filter([$history->transfer_url]));
        $this->attachments = collect($history->attachments ?? [])
            ->map(fn ($a) => [
                'id' => $a['id'] ?? null,
                'name' => $a['name'],
                'size_bytes' => $a['size_bytes'] ?? 0,
                'url' => $a['url'] ?? null,
                'reused' => true,
            ])
            ->all();
        $this->sent = false;

        // See startNewMail() — the compose block (and its file input) is
        // only now being added to the DOM by this very Livewire update.
        $this->dispatch('printing-file-compose-ready');
    }

    /**
     * "Send New Mail" for an already-Completed task — opens the same
     * compose UI as the original send, reset to fresh defaults (not loaded
     * from any history record, unlike resendFrom()). sendMail() already
     * skips the status transition whenever the task isn't
     * prepare_printing_file, so a task completed this way stays Completed
     * with no extra status-history row.
     */
    public function startNewMail(): void
    {
        abort_unless($this->task->status === 'completed', 403);

        $this->weTransferLinks = [];
        $this->weTransferLinkInput = '';
        $this->attachments = [];
        $this->toRecipients = $this->withDefaultToRecipient([]);
        $this->ccRecipients = [];
        $this->subject = $this->buildDefaultSubject();
        $this->body = $this->buildDefaultBody();
        $this->sent = false;
        $this->mailError = null;

        // The compose block (and its file input) is only now being added to
        // the DOM by this very Livewire update — tells the upload widget to
        // (re-)bind once that DOM update lands (see the <script> in the view).
        $this->dispatch('printing-file-compose-ready');
    }

    /**
     * Bails out of an in-progress Resend / Send New Mail back to the
     * Completed history-only view — no API call, no history row, no status
     * change. Only meaningful once the task is Completed; the original
     * compose (still prepare_printing_file) has no history view to return to.
     */
    public function cancelCompose(): void
    {
        abort_unless($this->task->status === 'completed', 403);

        $this->toRecipients = [];
        $this->ccRecipients = [];
        $this->attachments = [];
        $this->mailError = null;
    }

    public function sendMail(): void
    {
        if ($this->sending) {
            return;
        }

        $this->task->refresh();
        abort_unless(in_array($this->task->status, ['prepare_printing_file', 'completed'], true), 403);

        // A complete address still sitting in the To/CC box (typed, Enter not
        // pressed) is sent too rather than silently dropped.
        foreach (['to', 'cc'] as $type) {
            $typed = trim($this->{$type.'Query'}, " \t\n\r\0\x0B,;");
            if ($typed !== '' && filter_var($typed, FILTER_VALIDATE_EMAIL)) {
                $this->pushRecipient($type, $typed);
            }
        }

        $this->validate([
            'toRecipients' => ['required', 'array', 'min:1'],
            'toRecipients.*.mail' => ['required', 'email'],
            'ccRecipients.*.mail' => ['nullable', 'email'],
            'subject' => ['required', 'string', 'max:255'],
            'body' => ['required', 'string'],
            'weTransferLinks' => ['required', 'array', 'min:1'],
            'weTransferLinks.*' => ['url'],
        ], [
            'weTransferLinks.required' => 'WeTransfer Link is required.',
            'weTransferLinks.min' => 'WeTransfer Link is required.',
            'weTransferLinks.*.url' => 'Please enter a valid WeTransfer URL.',
        ]);

        $this->sending = true;
        $this->mailError = null;

        try {
            $attachmentMeta = array_map(fn ($a) => $this->resolveAttachment($a), $this->attachments);
            $wasPreparePrintingFile = $this->task->status === 'prepare_printing_file';

            if (! $this->callPrintingRequestApi($attachmentMeta)) {
                return;
            }

            $sentAt = now();

            DesignTaskPrintingFileMail::create([
                'design_task_id' => $this->task->id,
                'sender_id' => Auth::id(),
                'to_recipients' => $this->dedupeRecipients($this->toRecipients),
                'cc_recipients' => $this->actualCcRecipients(),
                'subject' => $this->subject,
                'body' => $this->body,
                // transfer_url keeps the first link for backward-compatible
                // single-link readers; transfer_urls is the authoritative
                // full list going forward.
                'transfer_url' => $this->weTransferLinks[0] ?? null,
                'transfer_urls' => $this->weTransferLinks,
                'attachments' => $attachmentMeta,
                'sent_at' => $sentAt,
            ]);

            // Auto-complete on the first successful send only — a resend
            // against an already-completed task must never repeat/replay
            // this transition (moveAsDesigner() would reject it anyway
            // since 'completed' is terminal, but this avoids the call).
            if ($wasPreparePrintingFile) {
                app(DesignTaskStatusService::class)->moveAsDesigner(
                    $this->task, Auth::user(), 'completed', 'printing_file_mail'
                );
                $this->task->refresh();

                // Notify the parent Ticket Details component (task-status-changed
                // is already the app-wide convention for this) so its own status
                // pill/tabs refresh without a browser reload.
                $this->dispatch('task-status-changed', message: 'Mail sent. Task marked as Completed.');
            }

            $this->sentAtLabel = $sentAt->format('d M Y').' • '.$sentAt->format('h:i A');
            $this->sent = true;
            $this->attachments = [];

            // Once the task is Completed, the compose form must give way to the
            // history-only view immediately (not just after a refresh). The view's
            // visibility check keys off count($toRecipients), so it must be cleared
            // here — resendFrom() repopulates it explicitly when Resend is used.
            if ($this->task->status === 'completed') {
                $this->toRecipients = [];
                $this->ccRecipients = [];
            }
        } finally {
            $this->sending = false;
        }
    }

    /** @param array<int, array{url:string}> $attachmentMeta */
    private function callPrintingRequestApi(array $attachmentMeta): bool
    {
        $sender = Auth::user();

        try {
            $response = Http::timeout(30)->post(self::MAIL_API_URL, [
                'mailtype' => 'printing_request',
                'to' => $this->dedupeEmails(array_column($this->toRecipients, 'mail')),
                'cc' => $this->dedupeEmails(array_merge(self::DEFAULT_CC_MAILS, array_column($this->ccRecipients, 'mail'))),
                'subject' => $this->subject,
                'mail_content' => $this->body,
                'attachments' => array_column($attachmentMeta, 'url'),
                'username' => $sender->name,
                'email' => $sender->email,
                'rolename' => $sender->role_name,
                'phone' => $sender->phone_number,
            ]);
        } catch (Throwable $e) {
            Log::error('Printing request mail API request failed', [
                'design_task_id' => $this->task->id,
                'error' => $e->getMessage(),
            ]);
            $this->mailError = 'Could not send the printing request mail — please try again.';

            return false;
        }

        if (! $response->successful() || $response->json('status') !== 'success') {
            Log::warning('Printing request mail API returned failure', [
                'design_task_id' => $this->task->id,
                'status_code' => $response->status(),
                'body' => $response->body(),
            ]);
            $this->mailError = 'Could not send the printing request mail — please try again.';

            return false;
        }

        return true;
    }

    /** @return array{id: ?int, name: string, size_bytes: int, url: string} */
    private function resolveAttachment(array $attachment): array
    {
        // Reused from a Resend — already a permanent cloud URL, nothing to promote.
        if (! empty($attachment['reused']) && ! empty($attachment['url'])) {
            return [
                'id' => $attachment['id'] ?? null,
                'name' => $attachment['name'],
                'size_bytes' => (int) ($attachment['size_bytes'] ?? 0),
                'url' => $attachment['url'],
            ];
        }

        $upload = FileUpload::query()
            ->where('id', $attachment['id'])
            ->where('user_id', Auth::id())
            ->where('design_task_id', $this->task->id)
            ->where('purpose', 'mail_attachment')
            ->where('status', 'completed')
            ->whereNull('consumed_at')
            ->firstOrFail();

        $root = trim((string) env('DO_SPACES_ROOT', 'design_task_manager'), '/');
        $extension = strtolower(pathinfo($upload->original_filename, PATHINFO_EXTENSION)) ?: 'zip';
        $directory = implode('/', [
            $root,
            now()->format('Y'),
            $this->task->vertical,
            $this->task->task_id.'_'.Str::slug($this->task->task_name),
            Str::slug($this->task->task_nature),
            'printing-file-mail',
        ]);
        $filename = $this->task->task_id.'__mail-attachment__'
            .Str::slug(pathinfo($upload->original_filename, PATHINFO_FILENAME))
            .'__'.now()->format('Ymd-His-v').'.'.$extension;
        $path = $directory.'/'.$filename;

        app(CloudMultipartUploadService::class)->promoteToFinalPath($upload, $path);

        return [
            'id' => $upload->id,
            'name' => $upload->original_filename,
            'size_bytes' => (int) $upload->size_bytes,
            'url' => Storage::disk('spaces')->url($path),
        ];
    }

    private function buildDefaultSubject(): string
    {
        $parts = [];

        if (filled($this->task->zoho_project_number)) {
            $parts[] = 'Project no : '.$this->task->zoho_project_number;
        }
        if (filled($this->task->vertical)) {
            $parts[] = ucwords(str_replace('_', ' ', $this->task->vertical));
        }
        if (filled($this->task->party_name)) {
            $parts[] = $this->task->party_name;
        }
        if (filled($this->task->display_task_name)) {
            $parts[] = $this->task->display_task_name;
        }

        return implode(' || ', $parts);
    }

    private function buildDefaultBody(): string
    {
        $linksBlock = collect($this->weTransferLinks)->map(fn ($link) => $link.',')->implode("\n");

        return "Hi team,\n\nPlease process the following URL to proceed printing.\n\n{$linksBlock}";
    }

    /**
     * Display-only "Thanks and regards" block for the Mail Preview. The
     * external API generates the real signature itself from the
     * username/email/rolename/phone payload fields, so this must never be
     * written into $body — $body is sent verbatim as mail_content.
     */
    public function previewSignature(): string
    {
        $user = Auth::user();

        return "Thanks and regards\n"
            .($user->name ?? '').' ('.($user->email ?? '').'),'."\n"
            .($user->role_name ?? '').",\n"
            .($user->phone_number ?? '');
    }

    public function render()
    {
        $history = DesignTaskPrintingFileMail::query()
            ->with('sender')
            ->where('design_task_id', $this->task->id)
            ->latest('sent_at')
            ->get();

        // Always queried fresh (never taken from a client-side snapshot) so
        // the modal shows the exact record as currently stored, including
        // one that was only just created by sendMail() in this same request.
        $viewingRecord = $this->viewingHistoryId
            ? $history->firstWhere('id', $this->viewingHistoryId)
            : null;

        return view('livewire.designer.printing-file-tab', [
            'history' => $history,
            'viewingRecord' => $viewingRecord,
        ]);
    }
}
