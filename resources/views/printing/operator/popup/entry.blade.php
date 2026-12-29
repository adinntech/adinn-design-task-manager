{{-- Printing Operator, inside the job popup: the submitted collection entry. Edit changes it (until it is confirmed); Confirm locks it for good (time set by the server); Discard saves nothing. --}}
@php $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8'); @endphp
<div class="pjm pjo pjf" data-testid="pjw-step-entry">
    @include('printing.allocation.popup.head', ['title' => 'Confirm Handover', 'step' => null, 'back' => [route('printing.job.panel', $task->task_id), 'Back to Job Overview']])
    <div class="pjm-body pjo-body">
        @include('printing.operator.popup.problems')
        <p class="pjf-lead">Check the entry. <b>Edit</b> changes it; <b>Confirm</b> saves it for good with the current time; <b>Discard</b> saves nothing.</p>
        <dl class="pjo-grid pjf-sum">
            <div class="pjo-kv"><dt>Task ID</dt><dd>{{ $task->task_id }}</dd></div>
            <div class="pjo-kv"><dt>Task Name</dt><dd>{{ $task->task_name }}</dd></div>
            <div class="pjo-kv is-key"><dt>Handover Status</dt><dd data-testid="pjw-entry-status">{{ \App\Services\Printing\JobStatus::handover($entry->statusLabel()) }}</dd></div>
            <div class="pjo-kv"><dt>Employee ID</dt><dd data-testid="pjw-entry-emp-id">{{ $entry->employee_id }}</dd></div>
            <div class="pjo-kv"><dt>Employee Name</dt><dd data-testid="pjw-entry-emp-name">{{ $entry->employee_name }}</dd></div>
            @if($entry->collected_items)<div class="pjo-kv is-wide" data-testid="pjw-entry-items"><dt>Artworks handed over</dt><dd><ul class="pjw-entry-items">@foreach($entry->collected_items as $it)<li><b>{{ $it['file_name'] }}</b>@if(filled($it['remark'] ?? null)) <span data-testid="pjw-entry-remark">&middot; {{ $it['remark'] }}</span>@endif</li>@endforeach</ul></dd></div>@endif
            <div class="pjo-kv is-wide"><dt>Remark</dt><dd data-testid="pjw-entry-note">{{ filled($entry->remarks) ? $entry->remarks : $dash }}</dd></div>
            <div class="pjo-kv is-wide"><dt>Voice Note</dt><dd>@if($entry->voice_path)<audio class="pjv-audio" controls preload="none" src="{{ route('printing.voice.handover', [$task->task_id, $entry->id]) }}" data-testid="pjw-entry-voice"></audio>@else{{ $dash }}@endif</dd></div>
        </dl>
        <div class="pjf-foot">
            <form method="POST" action="{{ route('printing.op.entry', [$task->task_id, $entry->id, 'discard']) }}" data-pop>@csrf<button type="submit" class="pjm-btn" data-testid="pjw-entry-discard">Discard</button></form>
            <a class="pjm-btn" href="{{ route('printing.op.step', [$task->task_id, 'collect', 'edit' => 1]) }}" data-pop data-testid="pjw-entry-edit">Edit</a>
            <form method="POST" action="{{ route('printing.op.entry', [$task->task_id, $entry->id, 'confirm']) }}" data-pop>@csrf<button type="submit" class="pjo-alloc-btn" data-testid="pjw-entry-confirm">Confirm</button></form>
        </div>
    </div>
</div>
