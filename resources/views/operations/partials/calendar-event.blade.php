{{-- One job on the calendar: its Task ID and Task Name in the colour of its status. Month cells ($row): one line, a status dot, the Task ID, then the Task Name. --}}
@php $todayJob = auth()->user()->role === 'printer' && ($ev['date'] ?? null) === now()->toDateString(); @endphp
{{-- Focus and atelier looks: client, size and priority of the job, drawn by its stylesheet from these attributes (the text stays Task ID and Task Name). --}}
@php $facts = (($isFocus ?? false) || ($isAtelier ?? false)) ? '<small class="gcal-facts" data-client="'.e($ev['client'] ?? '').'" data-size="'.(($ev['sq_ft'] ?? null) ? number_format((float) $ev['sq_ft']).' sq ft' : '').'" aria-hidden="true"></small>'.(in_array($ev['priority'] ?? '', ['urgent', 'high'], true) ? '<small class="gcal-pri" data-pri="'.ucfirst($ev['priority']).'" aria-hidden="true"></small>' : '') : ''; @endphp
{{-- Atelier look: a leading tag such as [DEMO] is kept in the tooltip and the popup, but not shown in the calendar. --}}
@php $label = ($isAtelier ?? false) ? (preg_replace('/^(\[[^\]]{1,20}\]\s*)(?=\S)/u', '<i class="at-tag">$1</i>', e($ev['task_name'])) ?? e($ev['task_name'])) : e($ev['task_name']); @endphp
{{-- Atelier look: the job stands on a thin line in the colour of its status, drawn as far as the job is (machine, printing, printed, collected). $fold: a finished job of the month, counted there instead of named. --}}
@php
    $isPrinting = ($ev['progress'] ?? '') === 'Printing' && in_array($ev['key'] ?? '', ['in_progress', 'yet_to_print', 'allocated'], true); // allocated: Printing Manager / Operator calendars
    $done = (($ev['collect'] ?? null) === 'partial' ? 3.5 : null) ?? ['collected' => 4, 'fully_collected' => 4, 'printed' => 3][$ev['key'] ?? ''] ?? (collect($ev['timeline'] ?? [])->contains('label', 'Printing Started') ? 2 : (($ev['machine'] ?? null) ? 1 : 0));
    $fill = ($isAtelier ?? false) ? ' style="--done:'.(25 * $done).'%" data-key="'.e($ev['key'] ?? '').'"'.(($fold ?? false) ? ' data-fold' : '').($isPrinting ? ' data-run' : '') : '';
@endphp
@if($row ?? false)
<button type="button" class="gcal-row gcal-t-{{ $ev['tone'] }}{{ $todayJob ? ' is-today-job' : '' }}" data-state="{{ ($ev['late'] ?? false) ? 'late' : (($ev['waiting'] ?? '') === 'done' ? 'done' : 'open') }}" data-note="{{ $ev['note'] ?? '' }}" @click.stop="show({{ $ev['id'] }})" {!! $fill !!} data-testid="cal-event" data-task="{{ $ev['task_id'] }}" title="{{ $ev['task_id'] }} - {{ $ev['task_name'] }} ({{ $ev['status'] }})">{!! $icons[$ev['vertical'] ?? ''] ?? $icons['all'] !!}<i class="gcal-dot" aria-hidden="true"></i><b>{{ $ev['task_id'] }}</b><span>{!! $label !!}</span><span class="sr-only"> ({{ $ev['status'] }})</span>{!! $facts !!}</button>
@else
<button type="button" class="gcal-tag gcal-t-{{ $ev['tone'] }}{{ $todayJob ? ' is-today-job' : '' }}" data-state="{{ ($ev['late'] ?? false) ? 'late' : (($ev['waiting'] ?? '') === 'done' ? 'done' : 'open') }}" data-note="{{ $ev['note'] ?? '' }}" @click.stop="show({{ $ev['id'] }})" {!! $fill !!} data-testid="cal-event" data-task="{{ $ev['task_id'] }}" title="{{ $ev['task_id'] }} - {{ $ev['task_name'] }} ({{ $ev['status'] }})">{!! $icons[$ev['vertical'] ?? ''] ?? $icons['all'] !!}<b>{{ $ev['task_id'] }}</b><span>{!! $label !!}</span>{!! $facts !!}</button>
@endif
