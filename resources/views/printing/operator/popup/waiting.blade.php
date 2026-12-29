{{-- Printing Operator, job popup: a job with no machine yet. Its details open once the Printing Manager allocates a machine. --}}
<div class="pjm pjo" data-testid="pjm">
    <header class="pjm-head">
        <div class="pjm-title">
            <p class="pjm-id" data-testid="pjm-print-id">{{ $task->print_id ?: $task->task_id }} &middot; {{ $task->task_id }}</p>
            <h2 id="pjmTitle">{{ $task->task_name }}</h2>
            <div class="pjm-badges"><span class="pjm-badge pjm-{{ $status['tone'] }}"><i aria-hidden="true"></i>{{ $status['label'] }}</span></div>
        </div>
        <div class="pjm-head-act">
            <button type="button" class="pjm-x" @click="$dispatch('pjm-close')" aria-label="Close" data-testid="pjm-close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg></button>
        </div>
    </header>
    <div class="pjm-body pjo-body">
        <section class="pjo-sec pjo-work" data-testid="pjo-work">
            <p class="pjm-empty" data-testid="pjo-wait">Waiting for the Printing Manager to allocate a machine. The job details and printing actions open here once it is allocated.</p>
        </section>
    </div>
</div>
