{{--
    Printing Manager, inside the job popup: Move to Outsource, before a machine is allocated. The details, then
    a review of them in the same popup; Confirm saves with PrintingWorkflowService::routeToOutsource. The
    Operations approval stays as it is; the original route, the reason, your name and the time are kept in the history.
--}}
@php
    $o = fn (string $k) => is_string($old[$k] ?? null) ? $old[$k] : '';
    $err = fn (string $k) => $fail[$k][0] ?? null;
    $overview = route('printing.job.panel', $task->task_id);
@endphp
<div class="pjm pjo pjf" data-testid="pjf-outsource"
     x-data="{ review: false, reasons: @js($reasons),
        f: { reason: @js($o('outsource_reason')), url: @js($o('zoho_url')), deadline: @js($o('outsource_deadline')), vendor: @js($o('vendor_name')), phone: @js($o('vendor_contact')), address: @js($o('vendor_address')), file: '' },
        check() { if (this.$refs.form.reportValidity()) { this.review = true; this.$nextTick(() => { const s = this.$root.querySelector('.pjm-body'); if (s) s.scrollTop = 0; }); } } }">
    @include('printing.allocation.popup.head', ['title' => 'Move to Outsource', 'step' => null, 'back' => [$overview, 'Back to Job Overview']])
    <div class="pjm-body pjo-body">
        @if(! $inHouse)
            <p class="pjm-empty" data-testid="pjf-out-done">This job is already an Outsource job.</p>
        @elseif($allocation)
            <p class="pjm-empty" data-testid="pjf-out-allocated">A machine is already allocated to this job ({{ $allocation->machineName() }}). Move it to Outsource only before a machine is allocated.</p>
        @else
            @if($fail !== [])
                <div class="pjf-problem" role="alert" data-testid="pjf-out-problems"><b>Not saved.</b><ul>@foreach($fail as $messages)<li>{{ $messages[0] }}</li>@endforeach</ul></div>
            @endif
            <form class="pjw-form" method="POST" action="{{ route('printing.allocation.outsource.store', $task->task_id) }}" enctype="multipart/form-data" data-pop x-ref="form" @keydown.enter="if ($event.target.tagName !== 'TEXTAREA' && $event.target.type !== 'submit') { $event.preventDefault(); if (! review) check(); }">@csrf
                <div x-show="! review" class="pjw-form" style="padding-top:0">
                    <p class="pjf-lead">Operations approved <b>{{ $task->print_id ?: $task->task_id }}</b> for In-house. Moving it to Outsource keeps that approval; the original route, the reason and your name are kept in its history.</p>
                    <label class="pjw-field"><span>Reason <i>*</i></span>
                        <select name="outsource_reason" x-model="f.reason" required data-testid="pjf-out-reason"><option value="">Select the reason</option>@foreach($reasons as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
                        @if($err('outsource_reason'))<small class="pjw-err">{{ $err('outsource_reason') }}</small>@endif
                    </label>
                    <div class="pjw-row">
                        <label class="pjw-field"><span>Zoho PO URL <i>*</i></span><input type="url" name="zoho_url" x-model.trim="f.url" maxlength="1000" required placeholder="https://" data-testid="pjf-out-url">
                            @if($err('zoho_url'))<small class="pjw-err">{{ $err('zoho_url') }}</small>@endif</label>
                        <label class="pjw-field"><span>Outsource Deadline <i>*</i></span><input type="datetime-local" name="outsource_deadline" x-model="f.deadline" min="{{ now()->format('Y-m-d\TH:i') }}" required data-testid="pjf-out-deadline">
                            @if($err('outsource_deadline'))<small class="pjw-err">{{ $err('outsource_deadline') }}</small>@endif</label>
                    </div>
                    <h4 class="pjo-h pjf-out-h">Printing Vendor Details</h4>
                    <div class="pjw-row">
                        <label class="pjw-field"><span>Vendor Name <i>*</i></span><input type="text" name="vendor_name" x-model.trim="f.vendor" minlength="2" maxlength="191" required placeholder="e.g. ABC Print Solutions" autocomplete="off" data-testid="pjf-out-vname">
                            @if($err('vendor_name'))<small class="pjw-err">{{ $err('vendor_name') }}</small>@endif</label>
                        <label class="pjw-field"><span>Phone No <i>*</i></span><input type="tel" name="vendor_contact" x-model.trim="f.phone" inputmode="tel" maxlength="16" required placeholder="e.g. 98765 43210" autocomplete="off"
                                @beforeinput="if ($event.data && /[^0-9+ -]/.test($event.data)) $event.preventDefault()" data-testid="pjf-out-vphone">
                            <small>Mobile (10 digits) or landline with STD code.</small>
                            @if($err('vendor_contact'))<small class="pjw-err">{{ $err('vendor_contact') }}</small>@endif</label>
                    </div>
                    <label class="pjw-field"><span>Address <i>*</i></span><textarea name="vendor_address" x-model="f.address" rows="3" minlength="10" maxlength="500" required placeholder="Door no, street, area, city, PIN code" data-testid="pjf-out-vaddr"></textarea>
                        <small>Include the street or area and the city (10&ndash;500 characters).</small>
                        @if($err('vendor_address'))<small class="pjw-err">{{ $err('vendor_address') }}</small>@endif</label>
                    <label class="pjw-field"><span>Zoho Document (optional)</span><input type="file" name="zoho_document" accept="{{ collect($types)->map(fn ($t) => '.'.$t)->join(',') }}" @change="f.file = $event.target.files[0]?.name || ''" data-testid="pjf-out-file">
                        <small>PDF, Word, Excel, image or ZIP, up to 50 MB.@if($fail !== []) Attach it again if you had chosen one.@endif</small>
                        @if($err('zoho_document'))<small class="pjw-err">{{ $err('zoho_document') }}</small>@endif</label>
                    <div class="pjf-foot">
                        <a class="pjm-btn" href="{{ $overview }}" data-pop>Cancel</a>
                        <button type="button" class="pjo-alloc-btn" @click="check()" data-testid="pjf-out-review">Review</button>
                    </div>
                </div>
                <div x-show="review" x-cloak data-testid="pjf-out-summary">
                    <h3 class="pjo-h">Confirm Outsource</h3>
                    <dl class="pjo-grid pjf-sum">
                        <div class="pjo-kv"><dt>Print Job ID</dt><dd>{{ $task->print_id ?: $task->task_id }}</dd></div>
                        <div class="pjo-kv"><dt>Task Name</dt><dd>{{ $task->task_name }}</dd></div>
                        <div class="pjo-kv is-key"><dt>Outsource Reason</dt><dd x-text="reasons[f.reason] || ''"></dd></div>
                        <div class="pjo-kv"><dt>Outsource Deadline</dt><dd x-text="f.deadline ? new Date(f.deadline).toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : ''"></dd></div>
                        <div class="pjo-kv"><dt>Vendor Name</dt><dd x-text="f.vendor"></dd></div>
                        <div class="pjo-kv"><dt>Vendor Phone No</dt><dd x-text="f.phone"></dd></div>
                        <div class="pjo-kv is-wide"><dt>Vendor Address</dt><dd x-text="f.address" style="white-space:pre-line"></dd></div>
                        <div class="pjo-kv is-wide"><dt>Zoho PO URL</dt><dd x-text="f.url" style="overflow-wrap:anywhere"></dd></div>
                        <div class="pjo-kv"><dt>Zoho Document</dt><dd x-text="f.file || 'None'"></dd></div>
                    </dl>
                    <div class="pjf-foot">
                        <button type="button" class="pjm-btn" @click="review = false" data-testid="pjf-out-edit">Back</button>
                        <button type="submit" class="pjo-alloc-btn" data-testid="pjf-out-confirm">Confirm Move to Outsource</button>
                    </div>
                </div>
            </form>
        @endif
    </div>
</div>
