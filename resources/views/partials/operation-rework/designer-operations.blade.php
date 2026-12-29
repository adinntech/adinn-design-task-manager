{{-- Designer's Operations tab while the ticket is in Operation Rework: what happens now, the rework rounds, the files
     Operations has, and the last submission (collapsed). Expects $task and $rounds (OperationsReworkRecord). --}}
@include('partials.operation-rework.styles')
@php
    $bd = $task->assigner?->name ?? 'BD';
    $mine = $task->awaitsOperationsRework(); // else: with BD for review
    $round = collect($rounds)->firstWhere('open', true);
    $sent = $round['submission'] ?? null;
    $sentBack = $mine ? ($round['returned'][0] ?? null) : null;
    $deadline = \App\Services\Operations\OperationsReworkService::reworkDeadline($task);
    $failed = (int) ($round['failed'] ?? 0);
    // Newest version first; the keys stay, the download address needs them.
    $versions = collect($task->printing_attachments ?? [])->groupBy(fn ($f) => \App\Services\Operations\OperationsReworkService::fileVersion((array) $f), true)->sortKeysDesc();
@endphp
<div class="orw">
    <section class="orw-now" data-testid="{{ $mine ? 'ops-rework-first' : 'designer-rework-with-bd' }}">
        <div class="orw-now-top">
            <div>
                @if($mine)
                    <h3>{{ $sentBack ? $bd.' sent your corrections back' : 'Operations returned this ticket' }}</h3>
                    <p>Correct {{ $failed === 1 ? 'the failed check' : ($failed ? 'the '.$failed.' failed checks' : 'the failed checks') }} on Progress Updates and submit to {{ $bd }}. Once approved, you upload the new printing file on this tab.</p>
                @else
                    <h3>Your corrections are with {{ $bd }}</h3>
                    <p>Nothing to do now. Once {{ $bd }} approves them, you upload the new printing file on this tab.</p>
                @endif
            </div>
            @if($mine)<button type="button" class="btn btn-primary" @click="tab = 'eod'" data-testid="ops-go-progress">Go to Progress Updates</button>@endif
        </div>
        <dl class="orw-facts">
            @if($round)<div><dt>Returned by Operations</dt><dd>{{ $round['sent_at']?->format('d M Y, g:i A') ?? 'Not recorded' }}@if($round['sent_by'])<small>{{ $round['sent_by'] }}</small>@endif</dd></div>@endif
            @if(! $mine && $sent)<div><dt>Submitted to {{ $bd }}</dt><dd>{{ $sent['at']?->format('d M Y, g:i A') }}@if($sent['by'])<small>{{ $sent['by'] }}</small>@endif</dd></div>@endif
            @if($deadline)<div @class(['is-late' => $mine && $deadline->isPast()])><dt>Rework deadline</dt><dd>{{ $deadline->format('d M Y, g:i A') }}@if($mine && $deadline->isPast())<small>This deadline has passed</small>@endif</dd></div>@endif
            <div><dt>Operations team</dt><dd>{{ $task->operations_team_label ?: 'Not recorded' }}</dd></div>
        </dl>
    </section>

    @if($rounds)
        <h3 class="orw-sec">Rework details</h3>
        <div data-testid="designer-rework-history">@include('partials.operation-rework.history', ['rounds' => $rounds, 'open' => ! $mine])</div>
    @endif

    <h3 class="orw-sec">Sent to Operations</h3>
    <section class="orw-card" data-testid="orw-ops-files">
        <div class="orw-head"><h3>Printing Files</h3></div>
        <div class="orw-body">
            @forelse($versions as $version => $files)
                <div class="{{ $loop->first ? '' : 'orw-old' }}">
                    <div class="orw-label">Version {{ $version }}{{ $versions->count() > 1 ? ($loop->first ? ' (latest)' : ' (replaced)') : '' }}</div>
                    <ul class="orw-list">
                        @foreach($files as $i => $file)
                            <li><span>{{ $file['name'] }}</span><a href="{{ route('tasks.printing-attachments.download', [$task, $i]) }}" aria-label="Download {{ $file['name'] }}">Download</a></li>
                        @endforeach
                    </ul>
                </div>
            @empty
                <p class="orw-note" style="margin:0">No printing file was uploaded.</p>
            @endforelse
            @if($task->wetransfer_links)
                <div class="orw-label">WeTransfer {{ count($task->wetransfer_links) === 1 ? 'link' : 'links' }}</div>
                <ul class="orw-list">
                    @foreach($task->wetransfer_links as $url)<li><a class="is-link" href="{{ $url }}" target="_blank" rel="noopener noreferrer">{{ $url }}</a></li>@endforeach
                </ul>
            @endif
        </div>
    </section>
    <details class="orw-card orw-round" wire:ignore.self>
        <summary><svg class="orw-chev" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg><span class="orw-sum">Your last submission</span>@if($task->operations_handed_over_at) <span class="orw-tag">{{ $task->operations_handed_over_at->format('d M Y, g:i A') }}</span>@endif</summary>
        <div class="orw-body">@include('partials.operations-submission', ['task' => $task])</div>
    </details>
</div>
