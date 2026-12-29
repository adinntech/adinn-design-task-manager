{{-- Printing Operator, inside the job popup: Printing Complete. With Print Details, untick what was not printed; otherwise the quantity (and Sq. Ft. when the job has none). --}}
@php
    $rows = $plan['rows'];
    $picked = array_map('strval', (array) ($old['printed_rows'] ?? array_keys($rows)));
@endphp
<div class="pjm pjo pjf" data-testid="pjw-step-complete">
    @include('printing.allocation.popup.head', ['title' => 'Printing Complete', 'step' => null, 'back' => [route('printing.job.panel', $task->task_id), 'Back to Job Overview']])
    <div class="pjm-body pjo-body">
        @include('printing.operator.popup.problems')
        <form class="pjw-form" method="POST" action="{{ route('printing.op.operate', [$task->task_id, 'complete']) }}" data-pop
              x-data="{ prows: @js(collect($rows)->map(fn ($r, $k) => ['k' => $k, 'sq_ft' => $r['sq_ft']])->values()), picked: @js($picked),
                pickedSq() { return this.prows.filter(r => this.picked.includes(String(r.k))).reduce((s, r) => s + r.sq_ft, 0).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 }); } }">@csrf
            @if($rows !== [])
                <p class="pjf-lead">Untick any artwork that was not printed. The quantity and Sq. Ft. are worked out from the ticked rows.</p>
                @include('printing.partials.print-rows', ['rows' => $rows, 'pick' => true])
                <small class="pjw-err" role="alert" x-show="! picked.length" x-cloak>Tick at least one printed artwork.</small>
            @else
                <label class="pjw-field"><span>Actual Printed Quantity <i>*</i></span>
                    <input type="number" name="printed_quantity" min="1" max="1000000" step="1" value="{{ $old['printed_quantity'] ?? $plan['quantity'] }}" required inputmode="numeric" data-testid="pjw-qty">
                    @if($plan['quantity'])<small>Job quantity: {{ $plan['quantity'] }}. Change it only if a different quantity was printed.</small>@endif
                </label>
                @if($plan['sq_ft'] === null)
                    <label class="pjw-field"><span>Actual Printed Sq. Ft. <i>*</i></span>
                        <input type="number" name="printed_sq_ft" min="0.01" max="9999999" step="0.01" value="{{ $old['printed_sq_ft'] ?? '' }}" required inputmode="decimal"><small>The job has no Sq. Ft., so enter what was printed.</small></label>
                @endif
            @endif
            <label class="pjw-field"><span>Completion Remarks (optional)</span><textarea name="completion_remarks" rows="2" maxlength="2000">{{ $old['completion_remarks'] ?? '' }}</textarea></label>
            <div class="pjf-foot">
                <a class="pjm-btn" href="{{ route('printing.job.panel', $task->task_id) }}" data-pop>Cancel</a>
                <button type="submit" class="pjo-alloc-btn pjw-green" @if($rows !== []) :disabled="! picked.length" @endif data-testid="pjw-complete-confirm">Confirm Complete</button>
            </div>
        </form>
    </div>
</div>
