{{-- Allocation step 2 inside the job popup: Number of Passes for this job's allocation only (not copies, not queue position, not a machine setting). 1 by default, 1 to 10. --}}
<div class="pjm pjo pjf" x-data="{ passes: @js($passes), min: 1, max: @js(max(\App\Models\PrintingAllocation::PASSES)) }" data-testid="pjf-passes">
    @include('printing.allocation.popup.head', ['title' => 'Number of Passes', 'step' => 2, 'back' => [route('printing.allocation.select', $task->task_id), 'Back']])
    <div class="pjm-body pjo-body">
        <div class="pjf-pass-row">
            <p class="pjf-lead">Machine <b data-testid="pjf-pass-machine">{{ $machine['name'] }}</b></p>
            <div class="pjf-stepper" role="group" aria-label="Number of passes">
                <button type="button" class="pjf-step-btn" @click="passes = Math.min(max, passes + 1)" :disabled="passes >= max" aria-label="More passes" data-testid="pjf-plus"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14"/><path d="M12 5v14"/></svg></button>
                <output class="pjf-step-val" aria-live="polite" data-testid="pjf-pass-value"><b x-text="passes">{{ $passes }}</b><span x-text="passes === 1 ? 'Pass' : 'Passes'">{{ $passes === 1 ? 'Pass' : 'Passes' }}</span></output>
                <button type="button" class="pjf-step-btn" @click="passes = Math.max(min, passes - 1)" :disabled="passes <= min" aria-label="Fewer passes" data-testid="pjf-minus"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14"/></svg></button>
            </div>
        </div>
        <div class="pjf-foot">
            <a class="pjm-btn" href="{{ route('printing.allocation.select', $task->task_id) }}" data-pop>Back</a>
            <a class="pjo-alloc-btn" :href="@js(route('printing.allocation.summary', ['printJobId' => $task->task_id, 'machine' => $machine['key']])) + '&passes=' + passes"
               href="{{ route('printing.allocation.summary', ['printJobId' => $task->task_id, 'machine' => $machine['key'], 'passes' => $passes]) }}" data-pop data-testid="pjf-continue">Continue</a>
        </div>
    </div>
</div>
