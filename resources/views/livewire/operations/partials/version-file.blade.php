<li class="rv-file {{ $file['error'] ? 'is-error' : '' }}" data-file="{{ $file['name'] }}">
    <span class="rv-file-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/></svg></span>
    <span class="rv-file-main">
        <span class="rv-file-name" title="{{ $file['name'] }}">{{ $file['name'] }}</span>
        <small>{{ $file['error'] ?? collect([$file['size'], 'Uploaded '.($file['uploaded_at'] ?? $dash), $file['uploaded_by'] ? 'by '.$file['uploaded_by'] : null])->filter()->join(' · ') }}</small>
    </span>
    <span class="rv-file-type">{{ $fileType($file) }}</span>
    @if($file['error'] || ! empty($readonly))
        {{-- Earlier submission: name only, no download from the review page. --}}
        <span class="rv-file-act {{ ! empty($readonly) ? 'is-off' : '' }}" aria-hidden="true"></span>
    @else
        <a class="rv-file-act" href="{{ $file['download_url'] }}" data-review-safe aria-label="Download {{ $file['name'] }}" title="Download"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4v11M7 10l5 5 5-5M5 20h14"/></svg></a>
    @endif
</li>
