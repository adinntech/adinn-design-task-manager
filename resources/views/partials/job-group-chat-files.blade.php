{{-- Job Chat: the files shared in this job's conversation (JobChatController::show). --}}
@forelse($files as $row)
    <div class="cb-filerow">
        <span class="cb-filerow-ico"><svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21.44 11.05-9.19 9.19a6 6 0 0 1-8.49-8.49l8.57-8.57A4 4 0 1 1 18 8.84l-8.59 8.57a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg></span>
        <div class="cb-filerow-main">
            <div class="cb-filerow-name" title="{{ $row['file']->original_name }}">{{ $row['file']->original_name }}</div>
            <div class="cb-filerow-meta">{{ $row['by'] }} · {{ $row['at']?->format('d M · h:i A') }}</div>
        </div>
        <div class="cb-filerow-actions">
            <a target="_blank" rel="noopener" href="{{ $row['file']->url }}">Open</a>
            <a href="{{ $row['file']->url }}" download>Download</a>
        </div>
    </div>
@empty
    <div class="cb-empty"><strong>No shared files yet</strong>Files attached in the chat will be listed here.</div>
@endforelse
