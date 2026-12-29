{{-- Inside the job popup: the active queue of one machine (ready, printing, paused; never completed or cancelled). The job being allocated is not in it. --}}
@php
    $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8');
    $num = fn ($v) => \App\Support\Printing\Duration::number($v);
@endphp
<div class="pjm pjo pjf" data-testid="pjf-queue">
    @include('printing.allocation.popup.head', ['title' => $machine['name'].' Queue', 'step' => 1, 'back' => [route('printing.allocation.select', $task->task_id), 'Back to Machine Selection']])
    <div class="pjm-body pjo-body">
        <dl class="pjo-grid pjf-queue-sum">
            <div class="pjo-kv"><dt>Machine Name</dt><dd>{{ $machine['name'] }}</dd></div>
            <div class="pjo-kv"><dt>Availability</dt><dd><span class="pjf-avail is-{{ $machine['availability']['key'] }}"><i aria-hidden="true"></i>{{ $machine['availability']['label'] }}</span></dd></div>
            <div class="pjo-kv"><dt>Total Active Jobs</dt><dd data-testid="pjf-queue-count">{{ count($jobs) }}</dd></div>
            <div class="pjo-kv"><dt>Total Occupied Sq. Ft.</dt><dd data-testid="pjf-queue-sqft">{{ $num(collect($jobs)->sum('sq_ft')) }}</dd></div>
        </dl>
        <div class="pt-rows-wrap pjf-table">
            <table class="pt-rows-table" data-testid="pjf-queue-table">
                <thead><tr><th>Queue Position</th><th>Task ID</th><th>Task Name</th><th>Client</th><th>Media Type</th><th>Dimensions</th><th class="is-num">Total Sq. Ft.</th><th>Passes</th><th>Status</th></tr></thead>
                <tbody>
                    @forelse($jobs as $j)
                        <tr data-testid="pjf-queue-row">
                            <td>{{ $j['position'] }}</td>
                            <td>{{ $j['task_id'] }}</td>
                            <td class="pt-rows-name" title="{{ $j['task_name'] }}">{{ $j['task_name'] }}</td>
                            <td>{{ $j['client'] ?: $dash }}</td>
                            <td>{{ $j['media'] ?: $dash }}</td>
                            <td class="pjf-dims">{{ $j['dimensions'] ?: $dash }}</td>
                            <td class="is-num"><b>{{ $num($j['sq_ft']) }}</b></td>
                            <td>{{ $j['passes'] ?: $dash }}</td>
                            <td><span class="pjf-qstatus is-{{ $j['status_key'] }}">{{ $j['status'] }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="pjf-none">No active jobs on this machine.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
