{{-- One job on the calendar: its Task ID and Task Name in the colour of its status. Month cells ($row): one line, a status dot, the Task ID, then the Task Name. --}}
@php $todayJob = auth()->user()->role === 'printer' && ($ev['date'] ?? null) === now()->toDateString(); @endphp
@if($row ?? false)
<button type="button" class="gcal-row gcal-t-{{ $ev['tone'] }}{{ $todayJob ? ' is-today-job' : '' }}" @click.stop="show({{ $ev['id'] }})" data-testid="cal-event" data-task="{{ $ev['task_id'] }}" title="{{ $ev['task_id'] }} - {{ $ev['task_name'] }} ({{ $ev['status'] }})"><i class="gcal-dot" aria-hidden="true"></i><b>{{ $ev['task_id'] }}</b><span>{{ $ev['task_name'] }}</span><span class="sr-only"> ({{ $ev['status'] }})</span></button>
@else
<button type="button" class="gcal-tag gcal-t-{{ $ev['tone'] }}{{ $todayJob ? ' is-today-job' : '' }}" @click.stop="show({{ $ev['id'] }})" data-testid="cal-event" data-task="{{ $ev['task_id'] }}" title="{{ $ev['task_id'] }} - {{ $ev['task_name'] }} ({{ $ev['status'] }})"><b>{{ $ev['task_id'] }}</b><span>{{ $ev['task_name'] }}</span></button>
@endif
