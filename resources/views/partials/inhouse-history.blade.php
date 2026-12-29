{{--
    In-house project history, grouped by phase: Request & Approval, Design Work, Print File (Designer -> BD review
    -> Print File). Used by the Designer Head overview and the BD In-house Review History tab.
    $history: DesignTaskStatusHistory rows (oldest first). $rounds (optional): BD correction rounds keyed by review_no.
--}}
@php
    $hLabel = fn ($v) => \Illuminate\Support\Str::headline(str_replace('_', ' ', (string) $v));
    $hStatusLabels = \App\Services\DesignTaskStatusService::STATUSES + \App\Models\DesignTask::INHOUSE_STATUS_LABELS
        + ['pending_bd_approval' => 'Awaiting BD Approval', 'bd_rejected' => 'Rejected by BD', 'draft' => 'Draft', 'prepare_printing_file' => 'Prepare Printing File', 'operations' => 'Operations', 'completed' => 'Completed'];
    $hStatusOf = fn ($s) => $s === null ? null : ($hStatusLabels[$s] ?? $hLabel($s));
    $hSourceLabels = [
        'task_created' => 'Created', 'designer_task_created' => 'Created by Designer', 'designer' => 'Moved by Designer', 'draft_created' => 'Saved as draft', 'bd_approval' => 'BD decision',
        'designer_head_approved' => 'Approved by Designer Head', 'designer_head_rejected' => 'Rejected by Designer Head', 'designer_head_aborted' => 'Aborted by Designer Head',
        'bd_action' => 'BD review', 'bd_rework' => 'Rework by BD',
        'inhouse_sent_to_bd' => 'Moved to BD by Designer', 'inhouse_print_rework' => 'Returned to Correction by BD', 'inhouse_moved_to_print_file' => 'Approved by BD · Moved to Print File',
        'printing_attachment_added' => 'Printing file uploaded', 'printing_attachment_removed' => 'Printing file removed', 'printing_attachment_superseded' => 'Printing file replaced (kept in history)',
        'wetransfer_link_added' => 'WeTransfer link added', 'wetransfer_link_edited' => 'WeTransfer link edited', 'wetransfer_link_removed' => 'WeTransfer link removed',
    ];
    $printStatuses = ['prepare_printing_file', \App\Models\DesignTask::STATUS_INHOUSE_PRINT_REVIEW, \App\Models\DesignTask::STATUS_INHOUSE_PRINT_REWORK];
    $approvalSources = ['task_created', 'designer_task_created', 'draft_created', 'bd_approval', 'designer_head_approved', 'designer_head_rejected', 'designer_head_aborted', 'task_assigned'];
    $phaseOf = function ($h) use ($printStatuses, $approvalSources) {
        $source = (string) $h->change_source;
        if (in_array($source, $approvalSources, true)) {
            return 'approval';
        }
        if (str_starts_with($source, 'inhouse_') || str_starts_with($source, 'printing_attachment') || str_starts_with($source, 'wetransfer_link')
            || in_array($h->to_status, $printStatuses, true) || in_array($h->from_status, $printStatuses, true)) {
            return 'print';
        }

        return 'design';
    };
    $phases = ['approval' => 'Request & Approval', 'design' => 'Design Work', 'print' => 'Print File'];
    $grouped = collect($history)->groupBy($phaseOf);
    $rounds = $rounds ?? collect();
    $roundNo = 0;
    // $style 'cards' (Designer Head overview): one short card per step, latest first, in the BD task page's Pipeline History look.
    $asCards = ($style ?? null) === 'cards';
@endphp
@if($asCards)
@php
    $rowsAll = collect($history)->values();
    $roundOf = []; $n = 0;
    foreach ($rowsAll as $i => $h) { if ($h->change_source === 'inhouse_print_rework') { $roundOf[$i] = ++$n; } }
    // Who did each step, by role (the rows may come with the name only).
    $roleOf = \App\Models\User::query()->whereIn('id', $rowsAll->pluck('changed_by')->filter()->unique()->values())->pluck('role', 'id');
    $cardsList = $rowsAll->map(function ($h, $i) use ($hSourceLabels, $hLabel, $hStatusOf, $roundOf, $rounds, $roleOf) {
        $role = $roleOf[$h->changed_by] ?? null;
        $move = $h->to_status && $h->from_status !== $h->to_status ? trim(($h->from_status ? $hStatusOf($h->from_status).' → ' : '').$hStatusOf($h->to_status)) : null;
        $fixes = isset($roundOf[$i]) && $rounds->has($roundOf[$i]) ? $rounds[$roundOf[$i]]->count() : 0;
        $note = $fixes ? $fixes.' '.\Illuminate\Support\Str::plural('correction', $fixes).' sent to the Designer' : (filled($h->note) ? \Illuminate\Support\Str::limit(trim((string) $h->note), 110) : null);

        return [
            'title' => $hSourceLabels[$h->change_source] ?? $hLabel($h->change_source),
            'role' => in_array($role, ['bd', 'designer', 'designer_head', 'admin'], true) ? $role : 'default',
            'badge' => $role ? (\App\Models\User::ROLE_LABELS[$role] ?? $hLabel($role)) : 'System',
            'meta' => collect([$move, $note, $h->changedBy?->name ?? 'System', $h->created_at?->format('d M Y · h:i A')])->filter()->join(' · '),
            'bad' => $h->change_source === 'inhouse_print_rework',
        ];
    })->reverse()->values();
@endphp
<style>
    .ihh-cards{display:flex;flex-direction:column;gap:8px}
    .ihh-cards .ihh-card{border:1px solid #e7e9ee;border-left:4px solid #98a2b3;border-radius:11px;background:#fff;padding:11px 13px}
    .ihh-cards .ihh-card.role-bd{border-left-color:#e30613;background:linear-gradient(90deg,#fff7f7 0,#fff 72px)}
    .ihh-cards .ihh-card.role-designer{border-left-color:#2563eb;background:linear-gradient(90deg,#f7fbff 0,#fff 72px)}
    .ihh-cards .ihh-card.role-designer_head{border-left-color:#7c3aed;background:linear-gradient(90deg,#faf8ff 0,#fff 72px)}
    .ihh-cards .ihh-card.role-admin{border-left-color:#111827}
    .ihh-cards .ihh-card-top{display:flex;justify-content:space-between;align-items:flex-start;gap:10px;min-width:0}
    .ihh-cards .ihh-card-title{font-size:13px;font-weight:800;color:#101828;overflow-wrap:anywhere}
    .ihh-cards .ihh-card.is-bad .ihh-card-title{color:#B42318}
    .ihh-cards .ihh-card-meta{margin-top:4px;font-size:12px;line-height:1.45;color:#667085;overflow-wrap:anywhere}
    .ihh-cards .ihh-badge{display:inline-flex;align-items:center;min-height:21px;padding:2px 8px;border-radius:999px;font-size:11px;font-weight:700;white-space:nowrap;background:#f2f4f7;color:#667085;border:1px solid #e4e7ec}
    .ihh-cards .ihh-badge.role-bd{background:#fff1f1;color:#b42318;border-color:#fecaca}
    .ihh-cards .ihh-badge.role-designer{background:#eff6ff;color:#1d4ed8;border-color:#bfdbfe}
    .ihh-cards .ihh-badge.role-designer_head{background:#f5f3ff;color:#6d28d9;border-color:#ddd6fe}
    .ihh-cards .ihh-badge.role-admin{background:#111827;color:#fff;border-color:#111827}
    .ihh-cards .ihh-more{align-self:flex-start;margin-top:2px;padding:6px 12px;border:1px solid #E5E5E5;border-radius:8px;background:#fff;color:#171717;font:inherit;font-size:12px;font-weight:700;cursor:pointer}
    .ihh-cards .ihh-more:hover{background:#F5F5F5}
</style>
<div class="ihh-cards" x-data="{ all: false }" data-testid="inhouse-history">
    @forelse($cardsList as $i => $c)
        <div class="ihh-card role-{{ $c['role'] }} {{ $c['bad'] ? 'is-bad' : '' }}" @if($i >= 6) x-show="all" x-cloak @endif data-testid="ihh-card">
            <div class="ihh-card-top"><span class="ihh-card-title">{{ $c['title'] }}</span><span class="ihh-badge role-{{ $c['role'] }}">{{ $c['badge'] }}</span></div>
            <div class="ihh-card-meta">{{ $c['meta'] }}</div>
        </div>
    @empty
        <p class="ihv-muted">No history yet.</p>
    @endforelse
    @if($cardsList->count() > 6)
        <button type="button" class="ihh-more" @click="all = !all" x-text="all ? 'Show less' : 'Show all {{ $cardsList->count() }} steps'" data-testid="ihh-more">Show all {{ $cardsList->count() }} steps</button>
    @endif
</div>
@else
<div class="ihh" data-testid="inhouse-history">
    @forelse(array_filter($phases, fn ($k) => $grouped->has($k), ARRAY_FILTER_USE_KEY) as $phase => $title)
        @php $rows = $grouped[$phase]; @endphp
        <details class="ihh-group" open data-testid="ihh-group" data-phase="{{ $phase }}">
            <summary>
                <span class="ihh-title">{{ $title }}</span>
                <span class="ihh-count">{{ $rows->count() }}</span>
                <span class="ihh-range">{{ $rows->first()->created_at?->format('d M') }}@if($rows->count() > 1 && $rows->last()->created_at?->format('d M') !== $rows->first()->created_at?->format('d M')) &ndash; {{ $rows->last()->created_at?->format('d M') }}@endif</span>
            </summary>
            <ol class="ihv-timeline">
                @foreach($rows as $h)
                    <li class="{{ $h->change_source === 'inhouse_print_rework' ? 'is-bad' : '' }}">
                        <span class="ihv-dot"></span>
                        <div>
                            <b>{{ $hSourceLabels[$h->change_source] ?? $hLabel($h->change_source) }}</b>
                            @if($h->to_status && $h->from_status !== $h->to_status)<span class="ihv-move">@if($h->from_status){{ $hStatusOf($h->from_status) }} &rarr; @endif{{ $hStatusOf($h->to_status) }}</span>@endif
                            <small>{{ $h->changedBy?->name ?? 'System' }} &middot; {{ $h->created_at?->format('d M Y, h:i A') }}</small>
                            @if($h->change_source === 'inhouse_print_rework' && $rounds->has(++$roundNo))
                                <div class="ihh-corr" data-testid="ihh-correction">
                                    @foreach($rounds[$roundNo]->groupBy('stage_key') as $stageKey => $items)
                                        <div><b>{{ \App\Support\Operations\ReviewChecklist::stageLabel($stageKey) }}</b>
                                            @foreach($items as $item)<span>&#10005; {{ $item->item_label }} <em>{{ $item->issue }}</em></span>@endforeach
                                            <span class="ihh-remark">Remarks: {{ $items->first()->instruction }}</span></div>
                                    @endforeach
                                </div>
                            @elseif(filled($h->note))
                                <p>{{ $h->note }}</p>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ol>
        </details>
    @empty
        <p class="ihv-muted">No history yet.</p>
    @endforelse
</div>
@endif
