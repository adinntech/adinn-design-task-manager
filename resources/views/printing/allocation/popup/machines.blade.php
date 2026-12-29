{{-- Allocation step 1 inside the job popup: Machine Selection (config/printing.php machines, live queue figures). --}}
@php
    $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8');
    $num = fn ($v) => \App\Support\Printing\Duration::number($v);
@endphp
<div class="pjm pjo pjf" data-testid="pjf-machines">
    @include('printing.allocation.popup.head', ['title' => 'Select a Machine', 'step' => 1, 'back' => [route('printing.job.panel', $task->task_id), 'Back to Job Overview']])
    <div class="pjm-body pjo-body">
        @if($allocation)
            <p class="pjm-empty" data-testid="pjf-already">This job is already allocated to {{ $allocation->machineName() }}.</p>
        @elseif($blockers !== [])
            <div class="pjf-problem" role="alert" data-testid="pjf-blocked"><b>This job cannot be allocated yet.</b><ul>@foreach($blockers as $b)<li>{{ $b }}</li>@endforeach</ul></div>
        @else
            {{-- A suggestion only: the recommended card says so under its name; nothing is selected until the Printing Manager picks a machine. --}}
            @unless($recommended)
                <p class="pjf-rec is-none" data-testid="pjf-no-machine">No machine can take this job: check the reasons on each machine below.</p>
            @endunless
            <div class="pjf-machines">
                @foreach($machines as $m)
                    <article class="pjf-machine {{ $m['eligible'] ? '' : 'is-off' }} {{ $recommended && $recommended['key'] === $m['key'] ? 'is-rec' : '' }}" data-testid="pjf-machine" data-machine="{{ $m['key'] }}">
                        <header>
                            <div><h3>{{ $m['name'] }}</h3>@if($recommended && $recommended['key'] === $m['key'])<p class="pjf-rec-flag" data-testid="pjf-recommended" data-machine="{{ $m['key'] }}" title="{{ $recommended['reason'] }}">Recommended</p>@endif</div>
                            <span class="pjf-avail is-{{ $m['availability']['key'] }}" data-testid="pjf-avail"><i aria-hidden="true"></i>{{ $m['availability']['label'] }}</span>
                        </header>
                        <dl>
                            <div class="is-wide"><dt>Supported Media</dt><dd>{{ $m['media'] ? implode(', ', $m['media']) : $dash }}</dd></div>
                            <div><dt>Maximum Print Width</dt><dd>{{ $m['max_width'] ?? $dash }}</dd></div>
                            <div><dt>Jobs in Queue</dt><dd><a class="pjf-count" href="{{ route('printing.allocation.queue', ['machine' => $m['key'], 'job' => $task->task_id]) }}" data-pop data-testid="pjf-queue-link" title="View the queue of {{ $m['name'] }}">{{ $m['jobs'] }}</a></dd></div>
                            <div><dt>Occupied Sq. Ft.</dt><dd data-testid="pjf-sqft">{{ $num($m['sq_ft']) }}</dd></div>
                        </dl>
                        @if($m['problems'] || $m['notes'])
                            <ul class="pjf-why" data-testid="pjf-why">
                                @foreach($m['problems'] as $p)<li class="is-bad"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg>{{ $p }}</li>@endforeach
                                @foreach($m['notes'] as $n)<li class="is-warn"><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v4"/><path d="M12 16h.01"/></svg>{{ $n }}</li>@endforeach
                            </ul>
                        @endif
                        @if($m['eligible'])
                            <a class="pjo-alloc-btn pjf-pick" href="{{ route('printing.allocation.passes', ['printJobId' => $task->task_id, 'machine' => $m['key']]) }}" data-pop data-testid="pjf-pick">Select Machine</a>
                        @else
                            <span class="pjo-alloc-btn pjf-pick is-off" aria-disabled="true">{{ $m['availability']['key'] === 'offline' ? 'Offline' : 'Not compatible' }}</span>
                        @endif
                    </article>
                @endforeach
            </div>
        @endif
    </div>
</div>
