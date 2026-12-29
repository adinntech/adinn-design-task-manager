{{--
    Header of an allocation step inside the job popup. $step: 1 Machine Selection, 2 Number of Passes,
    3 Allocation Confirmation. $back: [url, label] loaded in the same popup (data-pop).
--}}
@php $steps = [1 => 'Machine Selection', 2 => 'Number of Passes', 3 => 'Allocation Confirmation']; @endphp
<header class="pjm-head pjf-head">
    <div class="pjm-title">
        <p class="pjm-id" data-testid="pjm-print-id">{{ $task->print_id ?: $task->task_id }} &middot; {{ $task->task_id }}</p>
        <h2 id="pjmTitle">{{ $title }}</h2>
        <div class="pjm-badges">
            <span class="pjm-badge pjm-{{ $status['tone'] }}"><i aria-hidden="true"></i>{{ $status['label'] }}</span>
            <span class="pjf-job" title="{{ $task->task_name }}">{{ $task->task_name }}</span>
        </div>
    </div>
    <div class="pjm-head-act">
        <button type="button" class="pjm-x" @click="$dispatch('pjm-close')" aria-label="Close" data-testid="pjm-close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg></button>
    </div>
</header>
<nav class="pjf-bar" aria-label="Allocation steps">
    <a class="pjf-back" href="{{ $back[0] }}" data-pop data-testid="pjf-back"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg>{{ $back[1] }}</a>
    @if($step)
        <ol class="pjf-steps">
            @foreach($steps as $n => $label)
                <li class="{{ $n < $step ? 'is-done' : ($n === $step ? 'is-on' : '') }}" @if($n === $step) aria-current="step" @endif><b>{{ $n }}</b>{{ $label }}</li>
            @endforeach
        </ol>
    @endif
</nav>
