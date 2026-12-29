{{-- Allocation step 3 inside the job popup: Allocation Confirmation. Confirm posts in place; the server checks everything again. --}}
@php
    $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8');
    $num = fn ($v) => \App\Support\Printing\Duration::number($v);
    $passesText = $passes.' '.($passes === 1 ? 'Pass' : 'Passes');
    // One short summary, in this order (no machine model).
    $fields = [
        'Task ID' => $task->task_id,
        'Task Name' => $task->task_name,
        'Machine' => $machine['name'],
        'Media Type' => $printing['Media Type'] ?? null,
        'Width' => $printing['Width'] ?? null,
        'Height' => $printing['Height'] ?? null,
        'Quantity' => $printing['Quantity'] ?? null,
        'Total Sq. Ft.' => $printing['Total Sq. Ft.'] ?? null,
        'Existing Queue Count' => (string) $machine['jobs'],
        'Occupied Sq. Ft.' => $num($machine['sq_ft']),
        'Number of Passes' => $passesText,
    ];
    $back = route('printing.allocation.passes', ['printJobId' => $task->task_id, 'machine' => $machine['key'], 'passes' => $passes]);
@endphp
<div class="pjm pjo pjf" data-testid="pjf-confirm">
    @include('printing.allocation.popup.head', ['title' => 'Allocation Confirmation', 'step' => 3, 'back' => [$back, 'Back']])
    <div class="pjm-body pjo-body">
        <dl class="pjo-grid pjf-sum">
            @foreach($fields as $label => $value)<div class="pjo-kv {{ in_array($label, ['Machine', 'Number of Passes'], true) ? 'is-key' : '' }}" data-testid="pjf-sum-field"><dt>{{ $label }}</dt><dd>{{ filled($value) ? $value : $dash }}</dd></div>@endforeach
        </dl>
        <form class="pjf-foot" method="POST" action="{{ route('printing.allocation.confirm', $task->task_id) }}" data-pop data-testid="pjf-confirm-form">
            @csrf
            <input type="hidden" name="machine" value="{{ $machine['key'] }}">
            <input type="hidden" name="passes" value="{{ $passes }}">
            @if($warnings)
                <div class="pjf-confirm-warn" data-testid="pjf-confirm-warn">
                    <ul class="pjf-why">@foreach($warnings as $w)<li><svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="12" r="9"/><path d="M12 8v4"/><path d="M12 16h.01"/></svg>{{ $w }}</li>@endforeach</ul>
                    @if($needsNote)
                        <label class="pjf-note-label" for="pjf-note">How will it be printed on {{ $machine['name'] }}?</label>
                        <textarea id="pjf-note" name="note" rows="2" maxlength="2000" required class="pjf-note" data-testid="pjf-note" placeholder="For example: printed in two panels"></textarea>
                    @endif
                </div>
            @endif
            <a class="pjm-btn" href="{{ route('printing.job.panel', $task->task_id) }}" data-pop data-testid="pjf-cancel">Cancel</a>
            <button type="submit" class="pjo-alloc-btn" data-testid="pjf-confirm-btn">Confirm Allocation</button>
        </form>
    </div>
</div>
