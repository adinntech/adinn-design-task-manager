{{-- Final approval: the deadline of the job, chosen in the calendar. The popup's "Select deadline" button opens it; this row shows the
     chosen one. One choice for Outsource: the vendor's Outsource Deadline is the same date. $method: Alpine expression of the method. --}}
<div class="rv-final-edit" x-show="$wire.confirmAt" @if($confirmAt === '') style="display:none" @endif data-testid="opsr-deadline"
     x-data="deadlineField({
        url: @js(route('operations.calendar', ['deadline' => $task->task_id])),
        params: () => ({ method: {{ $method }}, ...({{ $method }} === 'outsource' ? { vendor: $wire.outVendorCode, vendor_name: $wire.outVendorName } : {}) }),
        get: () => $wire.confirmAt,
        set: (v) => { $wire.$set('confirmAt', v, false); if ({{ $method }} === 'outsource') $wire.$set('outDeadline', v, false); },
     })" @open-deadline.window="open()" @message.window="done($event)" @keydown.escape.window.capture="escape($event)">
    @include('operations.partials.deadline-field', ['label' => 'Flex Ready Deadline'])
    <input type="hidden" wire:model="confirmAt" data-testid="opsr-confirm-at">
    @foreach(['flexDeadline', 'outsource_deadline'] as $key)@error($key)<div class="opsr-error" role="alert">{{ $message }}</div>@enderror @endforeach
    <p class="rv-help">When the print should be ready for collection by the Operational Team. This is not the campaign date.</p>
</div>
