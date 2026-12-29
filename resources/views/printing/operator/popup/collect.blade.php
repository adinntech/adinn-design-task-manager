{{-- Printing Operator, inside the job popup: Handover entry. Tick the artworks handed over, then an optional remark and voice note for the whole handover. The Collection Person of the vertical (set by the Operational Team) is shown read-only; typed only when none is set. --}}
@php $oldItems = array_map('strval', (array) ($old['items'] ?? [])); $editing = $editing ?? null; @endphp
<div class="pjm pjo pjf" data-testid="pjw-step-collect">
    @include('printing.allocation.popup.head', ['title' => 'Handover', 'step' => null, 'back' => [route('printing.job.panel', $task->task_id), 'Back to Job Overview']])
    <div class="pjm-body pjo-body">
        @include('printing.operator.popup.problems')
        <form class="pjw-form" method="POST" action="{{ route('printing.op.collect', $task->task_id) }}" enctype="multipart/form-data" data-pop>@csrf
            @if($editing)<input type="hidden" name="entry" value="{{ $editing->id }}"><p class="pjf-lead" data-testid="pjw-editing">Editing your submitted entry. It stays open until you confirm it.</p>@endif
            <div class="pjw-row" data-testid="pjw-employee" @unless($collector) x-data="pjwEmployee(@js(route('printing.employees')), @js($old['employee_id'] ?? ''), @js($old['employee_name'] ?? ''))" @endunless>
                @if($collector)
                    <label class="pjw-field"><span>Employee ID</span><input type="text" value="{{ $collector['employee_id'] }}" readonly aria-readonly="true" class="is-readonly" data-testid="pjw-emp-id"></label>
                    <label class="pjw-field"><span>Employee Name</span><input type="text" value="{{ $collector['employee_name'] }}" readonly aria-readonly="true" class="is-readonly" data-testid="pjw-emp-name"></label>
                @else
                    <label class="pjw-field pjw-emp-field"><span>Employee ID <i>*</i></span>
                        <input type="text" name="employee_id" maxlength="40" required value="{{ $old['employee_id'] ?? '' }}" autocomplete="off" x-model="id" @input="find('id')" @keydown="key($event)" @blur="setTimeout(() => { if (open === 'id') open = null }, 150)" role="combobox" :aria-expanded="(open === 'id').toString()" data-testid="pjw-emp-id">
                        <div class="pjw-emp-menu" x-show="open === 'id'" x-cloak role="listbox" data-testid="pjw-emp-suggestions">
                            <template x-for="(e, i) in list" :key="e.id"><button type="button" role="option" class="pjw-emp-opt" :class="i === active && 'is-active'" @mousedown.prevent="pick(e)"><b x-text="e.name"></b><small x-text="'Employee ID: ' + e.id"></small></button></template>
                        </div>
                    </label>
                    <label class="pjw-field pjw-emp-field"><span>Employee Name <i>*</i></span>
                        <input type="text" name="employee_name" maxlength="120" required value="{{ $old['employee_name'] ?? '' }}" autocomplete="off" x-model="name" @input="find('name')" @keydown="key($event)" @blur="setTimeout(() => { if (open === 'name') open = null }, 150)" role="combobox" :aria-expanded="(open === 'name').toString()" data-testid="pjw-emp-name">
                        <div class="pjw-emp-menu" x-show="open === 'name'" x-cloak role="listbox" data-testid="pjw-emp-suggestions">
                            <template x-for="(e, i) in list" :key="e.id"><button type="button" role="option" class="pjw-emp-opt" :class="i === active && 'is-active'" @mousedown.prevent="pick(e)"><b x-text="e.name"></b><small x-text="'Employee ID: ' + e.id"></small></button></template>
                        </div>
                    </label>
                    <p class="pjw-emp-note" x-show="note" x-text="note" x-cloak role="status" data-testid="pjw-emp-note"></p>
                    <p class="pjw-emp-ok" x-show="matched" x-cloak data-testid="pjw-emp-ok">Employee found: <b x-text="name"></b> &middot; <span x-text="id"></span></p>
                @endif
            </div>
            @if($collector)<p class="pjw-note" data-testid="pjw-collector">Set by the Operational Team for this vertical.</p>@endif
            @if($checklist['total'] > 0)
                <p class="pjf-lead">Tick the artworks you hand over. <b>{{ $checklist['collected'] }} of {{ $checklist['total'] }}</b> handed over so far.</p>
                <div class="pt-rows-wrap">
                    <table class="pt-rows-table" data-testid="pjw-checklist">
                        <thead><tr><th class="pt-rows-tick"></th><th>File Name</th><th>Print Type</th><th>Size (in)</th><th class="is-num">Sq. Ft.</th><th>Handed Over</th></tr></thead>
                        <tbody>
                            @foreach($checklist['items'] as $it)
                                <tr>
                                    <td class="pt-rows-tick">@if($it['collected'])<input type="checkbox" checked disabled aria-label="Already handed over">@else<input type="checkbox" name="items[]" value="{{ $it['row'] }}" @checked(in_array((string) $it['row'], $oldItems, true)) aria-label="Handed over: {{ $it['file_name'] }}" data-testid="pjw-item">@endif</td>
                                    <td class="pt-rows-name" title="{{ $it['file_name'] }}">{{ $it['file_name'] }}</td>
                                    <td>{{ $it['print_type'] ?: '—' }}</td>
                                    <td>{{ $it['size'] ?: '—' }}</td>
                                    <td class="is-num">{{ $it['sq_ft'] !== null ? number_format($it['sq_ft'], 2) : '—' }}</td>
                                    <td>@if($it['collected'])<span class="pjw-emp-cell">Employee ID: {{ $it['collected_by_id'] ?? '—' }}<br>Employee Name: {{ $it['collected_by'] }}<br><small>{{ $it['collected_at'] }}</small></span>@else — @endif</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @else
                <label class="pjw-field"><span>Handover Status <i>*</i></span>
                    <select name="status" required data-testid="pjw-status"><option value="">Select</option>@foreach($statuses as $k => $l)<option value="{{ $k }}" @selected(($old['status'] ?? '') === $k)>{{ \App\Services\Printing\JobStatus::handover($l) }}</option>@endforeach</select>
                </label>
            @endif
            {{-- Remark (optional) with the voice-note microphone button in its corner (also optional). --}}
            @include('printing.operator.popup.voice', [
                'label' => 'Remark (optional)',
                'field' => '<textarea name="remark" rows="2" maxlength="1000" placeholder="Add a remark for this handover, or tap the microphone to record a voice note" aria-label="Remark" data-testid="pjw-remark">'.e($old['remark'] ?? '').'</textarea>',
                'voiceUrl' => $editing && $editing->voice_path ? route('printing.voice.handover', [$task->task_id, $editing->id]) : null,
            ])
            <div class="pjf-foot">
                <a class="pjm-btn" href="{{ route('printing.job.panel', $task->task_id) }}" data-pop>Cancel</a>
                <button type="submit" class="pjo-alloc-btn" data-testid="pjw-collect-submit">{{ $editing ? 'Save Changes' : 'Submit' }}</button>
            </div>
        </form>
    </div>
</div>
