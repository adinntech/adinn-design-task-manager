{{-- Printing Operator, inside the job popup: Start Printing. The start time and your name are recorded by the server. --}}
<div class="pjm pjo pjf" data-testid="pjw-step-start">
    @include('printing.allocation.popup.head', ['title' => 'Start Printing', 'step' => null, 'back' => [route('printing.job.panel', $task->task_id), 'Back to Job Overview']])
    <div class="pjm-body pjo-body">
        @include('printing.operator.popup.problems')
        <p class="pjf-lead"><b>{{ $task->print_id ?: $task->task_id }}</b> on <b>{{ $allocation->machineName() }}</b>@if($allocation->passesLabel()) with <b>{{ $allocation->passesLabel() }}</b>@endif. The start time is recorded with your name.</p>
        <form class="pjf-foot" method="POST" action="{{ route('printing.op.operate', [$task->task_id, 'start']) }}" data-pop>@csrf
            <a class="pjm-btn" href="{{ route('printing.job.panel', $task->task_id) }}" data-pop>Cancel</a>
            <button type="submit" class="pjo-alloc-btn" data-testid="pjw-start-confirm">Start Printing</button>
        </form>
    </div>
</div>
