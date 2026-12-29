{{-- Every Operations rework round, newest first, collapsed. Expects $rounds; optional $open (expand the newest). --}}
@include('partials.operation-rework.styles')
@foreach($rounds as $round)
    <details class="orw orw-card orw-round" data-testid="orw-round" @if(($open ?? false) && $loop->first) open @endif>
        <summary><svg class="orw-chev" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg><span class="orw-sum">Operation {{ $round['label'] }}</span> <span class="orw-tag is-bad">{{ $round['failed'] }} {{ $round['failed'] === 1 ? 'failed check' : 'failed checks' }}</span>
            <span class="orw-tag">{{ match (true) { ! $round['submission'] => $round['open'] ? ($round['returned'] ? 'Sent back to Designer' : 'With Designer') : 'Resubmitted', ! $round['submission']['verified_at'] => 'With BD for review', $round['open'] => 'Verified by BD', default => 'Resubmitted to Operations' } }}</span></summary>
        <div class="orw-body">
            <div @class(['orw-compare' => $round['submission']])>
                @include('partials.operation-rework.operations-checklist', ['round' => $round, 'answer' => false])
                @if($round['submission'])<div>@include('partials.operation-rework.designer-checklist', ['round' => $round])</div>@endif
            </div>
            @include('partials.operation-rework.returned', ['round' => $round])
            @if($round['submission']['previous_handover'] ?? null)
                <details class="orw-card orw-round"><summary><svg class="orw-chev" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>Submission to Operations before this rework</summary><div class="orw-body">@include('partials.operations-submission', ['sub' => $round['submission']['previous_handover']])</div></details>
            @endif
        </div>
    </details>
@endforeach
