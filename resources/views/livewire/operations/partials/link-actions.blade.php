{{-- Copy Link and Open Link for one URL (Designer WeTransfer links). Expects $url. --}}
<span class="rv-link-acts" x-data="{ copied: false }">
    <button type="button" class="rv-btn rv-btn-ghost rv-btn-sm" @click="opsCopy(@js($url)).then(() => { copied = true; setTimeout(() => copied = false, 1800); })" data-testid="opsr-link-copy">
        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="9" width="11" height="11" rx="2"/><path d="M5 15V6a2 2 0 0 1 2-2h9"/></svg><span x-text="copied ? 'Copied' : 'Copy Link'">Copy Link</span>
    </button>
    <a class="rv-btn rv-btn-ghost rv-btn-sm" href="{{ $url }}" target="_blank" rel="noopener noreferrer" data-testid="opsr-link-open">
        <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/></svg>Open Link
    </a>
</span>
