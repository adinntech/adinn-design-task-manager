{{-- Inside the job popup: the allocation cannot go ahead (checked again on the server). --}}
<div class="pjm pjo pjf" data-testid="pjf-problem">
    @include('printing.allocation.popup.head', ['title' => 'Allocation not possible', 'step' => null, 'back' => [route('printing.job.panel', $task->task_id), 'Back to Job Overview']])
    <div class="pjm-body pjo-body">
        <div class="pjf-problem" role="alert"><b>The machine could not be allocated.</b><ul>@foreach($reasons as $e)<li>{{ $e }}</li>@endforeach</ul></div>
        <div class="pjf-foot">
            <a class="pjm-btn" href="{{ route('printing.allocation.select', $task->task_id) }}" data-pop>Back to Machine Selection</a>
            <a class="pjm-btn pjm-btn-dark" href="{{ route('printing.job.panel', $task->task_id) }}" data-pop>Back to Job Overview</a>
        </div>
    </div>
</div>
