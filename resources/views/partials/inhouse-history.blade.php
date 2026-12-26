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
@endphp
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
