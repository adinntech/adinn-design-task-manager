{{--
    Pipeline History (grouped): one card per activity, latest first; each card expands to its stages and
    every original record in sequence. Shared by the Operational Team job page and the Printing job popup.
    $cards (JobHistoryService::pipeline), $shown (null = all), $more (Livewire action for Load more, or null),
    $xshow (optional Alpine x-show), $testid (optional).
--}}
@php
    $shown = $shown ?? null;
    $visible = $shown === null ? $cards : $cards->take($shown);
    $recorded = $cards->sum(fn ($c) => count($c['events']));
@endphp
<link rel="stylesheet" href="{{ asset('css/pipeline-history.css') }}?v={{ @filemtime(public_path('css/pipeline-history.css')) }}">
<section class="ph-card" @if(! empty($xshow)) x-show="{{ $xshow }}" @endif data-testid="{{ $testid ?? 'opsr-history-list' }}">
    <header class="ph-head">
        <div><h2 class="ph-title">Pipeline History</h2><p class="ph-sub">Related records are grouped into one activity, latest first. Expand an activity to see every recorded event.</p></div>
        <span class="ph-count" data-testid="opsr-history-count" title="{{ $cards->count() }} grouped activities from {{ $recorded }} recorded events">{{ $cards->count() }} {{ $cards->count() === 1 ? 'Activity' : 'Activities' }} &middot; {{ $recorded }} Recorded {{ $recorded === 1 ? 'Event' : 'Events' }}</span>
    </header>
    <div class="ph-body">
        @forelse($visible as $card)
            <details class="ph-item ph-role-{{ $card['role'] }}" data-role="{{ $card['role'] }}" data-key="{{ \Illuminate\Support\Str::before($card['key'], ':') }}" data-testid="opsr-history-event">
                <summary class="ph-item-head">
                    <div class="ph-item-main">
                        <b class="ph-item-title">{{ $card['title'] }}</b>
                        @if($card['summary'] !== [])
                            <ul class="ph-summary">@foreach($card['summary'] as $line)<li>{{ $line }}</li>@endforeach</ul>
                        @endif
                        <p class="ph-meta">{{ $card['at']->format('d M Y') }} &middot; {{ $card['at']->format('h:i A') }} &middot; By {{ $card['user'] }} &middot; {{ count($card['events']) }} recorded {{ count($card['events']) === 1 ? 'event' : 'events' }}</p>
                    </div>
                    <span class="ph-badge ph-role-{{ $card['role'] }}">{{ $card['role_label'] }}</span>
                    <span class="ph-chev" aria-hidden="true"></span>
                </summary>
                <div class="ph-detail">
                    @foreach($card['sections'] as $sec)
                        <div class="ph-sec" data-testid="ph-stage">
                            <div class="ph-sec-head"><b>{{ $sec['title'] }}</b><span class="ph-state ph-{{ $sec['tone'] }}">{{ $sec['state'] }}</span></div>
                            <ul class="ph-rows">
                                @foreach($sec['rows'] as $row)
                                    <li class="ph-row ph-mark-{{ $row['mark'] }}"><span class="ph-mark" aria-label="{{ ['pass' => 'Passed', 'fail' => 'Failed', 'none' => 'Not checked'][$row['mark']] }}">{!! ['pass' => '&#10003;', 'fail' => '&#10005;', 'none' => '&ndash;'][$row['mark']] !!}</span><span>{{ $row['text'] }}@if($row['note'])<small>{{ $row['note'] }}</small>@endif</span></li>
                                @endforeach
                            </ul>
                            @if(filled($sec['remarks']))<p class="ph-sec-note">Remarks: {{ $sec['remarks'] }}</p>@endif
                        </div>
                    @endforeach
                    <h4 class="ph-events-title">Recorded events ({{ count($card['events']) }}) &middot; in the order they happened</h4>
                    <ol class="ph-events">
                        @foreach($card['events'] as $e)
                            <li>
                                <span class="ph-ev-time">{{ $e['at']->format('d M Y, h:i A') }}</span>
                                <span class="ph-ev-body"><b>{{ $e['title'] }}</b>@if($e['description']) &mdash; {{ $e['description'] }}@endif @if($e['code'])<span class="ph-code">{{ $e['code'] }}</span>@endif
                                    @if($e['status'])<small>Status: {{ $e['status'] }}</small>@endif
                                    @if($e['remarks'])<small>Remarks: {{ $e['remarks'] }}</small>@endif
                                    <small>By {{ $e['user'] }} &middot; {{ $e['role_label'] }}</small></span>
                            </li>
                        @endforeach
                    </ol>
                </div>
            </details>
        @empty
            <p class="ph-none">No activity has been recorded for this job yet.</p>
        @endforelse
        @if($shown !== null && ! empty($more) && $cards->count() > $shown)
            <button type="button" class="ph-more" wire:click="{{ $more }}" wire:loading.attr="disabled" data-testid="opsr-history-more">Load more <span>({{ $cards->count() - $shown }} more)</span></button>
        @endif
    </div>
</section>
