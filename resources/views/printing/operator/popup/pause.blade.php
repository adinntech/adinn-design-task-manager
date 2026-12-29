{{-- Printing Operator, inside the job popup: Pause Printing with its reason. "Shift time over" opens after the shift ends and hands the job over. --}}
@php $so = $shiftOver ?? ['available' => true, 'from' => null, 'shift' => null]; @endphp
<div class="pjm pjo pjf" data-testid="pjw-step-pause">
    @include('printing.allocation.popup.head', ['title' => 'Pause Printing', 'step' => null, 'back' => [route('printing.job.panel', $task->task_id), 'Back to Job Overview']])
    <div class="pjm-body pjo-body">
        @include('printing.operator.popup.problems')
        <form class="pjw-form" method="POST" action="{{ route('printing.op.operate', [$task->task_id, 'stop']) }}" enctype="multipart/form-data" data-pop
              x-data="{ why: @js($old['reason_key'] ?? ''), soAt: @js($so['available'] ? 0 : $so['from']->getTimestampMs()), soOk: @js($so['available']), t0: @js(now()->getTimestampMs()), p0: performance.now(),
                init() { if (! this.soOk) { const tick = () => { this.soOk = this.t0 + performance.now() - this.p0 >= this.soAt; if (! this.soOk) setTimeout(tick, 5000); }; tick(); } } }">@csrf
            <label class="pjw-field"><span>Reason <i>*</i></span>
                <select name="reason_key" x-model="why" required data-testid="pjw-reason">
                    <option value="">Select the reason</option>
                    @foreach($pauseReasons as $rk => $rl)<option value="{{ $rk }}" @if($rk === 'shift_over') @disabled(! $so['available']) :disabled="! soOk" @endif>{{ $rl }}</option>@endforeach
                </select>
                @if($so['shift'])<small x-show="! soOk">Shift time over is available from {{ $so['from']->format('g:i A') }} (your shift: {{ $so['shift'] }}).</small>@endif
            </label>
            <template x-if="why === 'shift_over'">
                <label class="pjw-field"><span>Hand over to <i>*</i></span>
                    <select name="hand_over_to" required data-testid="pjw-hand-over"><option value="">Select the Printing Operator who continues</option>@foreach($printers as $pid => $pname)<option value="{{ $pid }}" @selected((string) ($old['hand_over_to'] ?? '') === (string) $pid)>{{ $pname }}</option>@endforeach</select>
                    <small>The job still counts for the Printing Operator who started it.</small>
                    @if($printers === [])<small class="pjw-err">No other active Printing Operator. Ask the Printing Manager.</small>@endif
                </label>
            </template>
            <label class="pjw-field" x-show="why !== ''"><span x-text="why === 'other' ? 'Details *' : (why === 'shift_over' ? 'Remark (optional)' : 'Details (optional)')">Details</span>
                <textarea name="reason" rows="2" maxlength="2000" :required="why === 'other'" :placeholder="why === 'shift_over' ? 'Remark for the Printing Operator who continues the job' : 'Add any detail for the next Printing Operator'" data-testid="pjw-details">{{ $old['reason'] ?? '' }}</textarea>
            </label>
            <div x-show="why !== ''">@include('printing.operator.popup.voice')</div>
            <div class="pjf-foot">
                <a class="pjm-btn" href="{{ route('printing.job.panel', $task->task_id) }}" data-pop>Cancel</a>
                <button type="submit" class="pjo-alloc-btn" data-testid="pjw-pause-confirm">Pause Printing</button>
            </div>
        </form>
    </div>
</div>
