{{-- Overview > files of the latest Designer resubmission (active), then every earlier submission (history). Expects $resubmission, $fileType, $dash, $showWorkspace. --}}
<section class="rv-card rv-resub" aria-labelledby="rvResubTitle" data-testid="opsr-resubmitted-files">
    <header class="rv-card-head">
        <div><h2 id="rvResubTitle">Designer Resubmitted Files</h2><p>Latest corrected files. Use these for this review.</p></div>
        <span class="rv-chip">{{ $resubmission['label'] }}</span>
    </header>
    <ul class="rv-files">
        @forelse($resubmission['latest'] as $file)
            @include('livewire.operations.partials.version-file', ['file' => $file])
        @empty
            <li class="rv-hint">No files were uploaded with this resubmission.</li>
        @endforelse
    </ul>
</section>
@if($resubmission['previous'] !== [])
    <details class="rv-card rv-resub rv-prev" wire:ignore.self @if(! $showWorkspace) open @endif data-testid="opsr-previous-files">
        <summary class="rv-card-head">
            <div><h2>Previous Submission Files</h2><p>For reference only. Not used in this review.</p></div>
            <span class="rv-chip">{{ collect($resubmission['previous'])->flatten(1)->count() }}</span>
        </summary>
        @foreach($resubmission['previous'] as $label => $previousFiles)
            <h3 class="rv-prev-round">{{ $label }}</h3>
            <ul class="rv-files">
                @foreach($previousFiles as $file)
                    @include('livewire.operations.partials.version-file', ['file' => $file])
                @endforeach
            </ul>
        @endforeach
    </details>
@endif
