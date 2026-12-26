{{-- Overview > files and links of the latest Designer resubmission (active, can be opened), then every
     earlier submission (history: plain text only, nothing to click). Expects $resubmission, $fileType, $dash, $showWorkspace. --}}
@php $compare = $resubmission['previous_links'] !== []; @endphp
<section class="rv-card rv-resub" aria-labelledby="rvResubTitle" data-testid="opsr-resubmitted-files">
    <header class="rv-card-head">
        <div><h2 id="rvResubTitle">Designer Resubmitted Files</h2><p>New files and links from the Designer. Use these for this review.</p></div>
        <span class="rv-chip rv-chip-new">{{ $resubmission['label'] }}</span>
    </header>
    <ul class="rv-files">
        @forelse($resubmission['latest'] as $file)
            @include('livewire.operations.partials.version-file', ['file' => $file])
        @empty
            <li class="rv-hint">No files were uploaded with this resubmission.</li>
        @endforelse
        @foreach($resubmission['links'] as $link)
            <li class="rv-file is-link" data-testid="opsr-new-link">
                <span class="rv-file-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/></svg></span>
                <span class="rv-file-main">
                    <a class="rv-file-name rv-file-link" href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer" title="{{ $link['url'] }}">{{ $link['url'] }}</a>
                    <small>WeTransfer link @if($compare)&middot; {{ $link['new'] ? 'New in this resubmission' : 'Same link as before' }}@endif</small>
                </span>
                <span class="rv-file-type">LINK</span>
                <a class="rv-file-act" href="{{ $link['url'] }}" target="_blank" rel="noopener noreferrer" aria-label="Open link"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M14 4h6v6M20 4l-9 9M18 14v5a1 1 0 0 1-1 1H5a1 1 0 0 1-1-1V7a1 1 0 0 1 1-1h5"/></svg></a>
            </li>
        @endforeach
    </ul>
</section>
@if($resubmission['previous'] !== [] || $compare)
    @php $roundLabels = collect(array_keys($resubmission['previous']))->merge(array_keys($resubmission['previous_links']))->unique()->sortBy(fn ($l) => $l === 'Original Submission' ? 0 : (int) preg_replace('/\D/', '', $l))->values(); @endphp
    <details class="rv-card rv-resub rv-prev" wire:ignore.self @if(! $showWorkspace) open @endif data-testid="opsr-previous-files">
        <summary class="rv-card-head">
            <div><h2>Previous Submission Files</h2><p>For reference only. Earlier files and links are shown as text and cannot be opened.</p></div>
            <span class="rv-chip">{{ collect($resubmission['previous'])->flatten(1)->count() + collect($resubmission['previous_links'])->flatten()->count() }}</span>
        </summary>
        @foreach($roundLabels as $label)
            <h3 class="rv-prev-round">{{ $label }}</h3>
            <ul class="rv-files">
                @foreach($resubmission['previous'][$label] ?? [] as $file)
                    @include('livewire.operations.partials.version-file', ['file' => $file, 'readonly' => true])
                @endforeach
                @foreach($resubmission['previous_links'][$label] ?? [] as $url)
                    <li class="rv-file is-old" data-testid="opsr-previous-link">
                        <span class="rv-file-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/></svg></span>
                        <span class="rv-file-main">
                            <span class="rv-file-name rv-old-text" title="{{ $url }}">{{ $url }}</span>
                            <small>WeTransfer link &middot; earlier link, shown as text only</small>
                        </span>
                        <span class="rv-file-type">LINK</span>
                        <span class="rv-file-act is-off" aria-hidden="true"></span>
                    </li>
                @endforeach
            </ul>
        @endforeach
    </details>
@endif
