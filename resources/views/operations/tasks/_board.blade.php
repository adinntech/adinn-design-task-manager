<div class="ops-board">
    @foreach($columns as $key => $label)
        @php($items = $tasksByStatus->get($key, collect()))
        <div class="ops-col">
            <div class="ops-col-head"><span>{{ $label }}</span><span class="ops-count">{{ $items->count() }}</span></div>
            @forelse($items as $t)
                <a class="ops-card" href="{{ route('operations.tasks.show', $t) }}">
                    <strong style="font-size:12px">{{ $t->task_id }}</strong>
                    <small>{{ $t->display_task_name }}</small>
                    <small>{{ $t->party_name }} · {{ ucwords(str_replace('_',' ',$t->vertical)) }}</small>
                    <small>Designer: {{ $t->designer->name ?? '—' }} · Handed over {{ optional($t->operations_handed_over_at)->format('d M') }}</small>
                    <small>{{ $attachmentCounts[$t->id] ?? 0 }} attachment(s) · Due {{ optional($t->due_at)->format('d M') }} · {{ ucfirst((string) $t->priority) }}</small>
                    @if(!empty($t->wetransfer_links))<small style="color:#08784b">WeTransfer link attached</small>@endif
                </a>
            @empty
                <div class="empty-state">No tasks</div>
            @endforelse
        </div>
    @endforeach
</div>
