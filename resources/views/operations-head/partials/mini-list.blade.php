<ul class="oh-mini">
    @forelse($list as $row)
        <li>
            <a href="{{ route('ops-head.jobs.show', $row['task_id']) }}" data-testid="oh-mini-row">
                <span><b>{{ $row['task_id'] }}</b><small>{{ $row['task_name'] }} &middot; {{ $row['client'] ?: $dash }}</small></span>
                <span class="oh-mini-side">@include('operations-head.partials.status', ['status' => $row['status']])<small>{{ $row['stage']['label'] }}</small></span>
            </a>
        </li>
    @empty
        <li class="oh-none">{{ $empty }}</li>
    @endforelse
</ul>
