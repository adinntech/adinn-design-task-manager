@extends('layouts.app')
@section('title', 'Printing Team - Outsource Details')
@section('workspace-title', 'Outsource Details')
@section('workspace-subtitle', 'Printing Team')
@section('ops-crumbs')
    <a href="{{ route('printing.incoming.index') }}">Incoming Jobs</a>
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
    <span aria-current="page">Outsource Details</span>
@endsection
@include('printing.partials.head')

@section('content')
@php $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8'); @endphp
<div class="rv pt-job pt-narrow" x-data="{
        f: { reason: @js(old('outsource_reason', '')), vendor: @js(old('vendor_name', '')), phone: @js(old('vendor_contact', '')), address: @js(old('vendor_address', '')), url: @js(old('zoho_url', '')), deadline: @js(old('outsource_deadline', '')), file: '' },
        reasons: @js($reasons), open: false, sending: false,
        review() { if (this.$refs.form.reportValidity()) this.open = true; },
    }" @keydown.escape.window="open = false">
    <a class="rv-back" href="{{ route('printing.job.show', $row['task_id']) }}"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg>Back to the job</a>
    <header class="rv-head">
        <h1 class="rv-title">Outsource Details</h1>
        <p class="rv-sub">{{ $row['print_id'] }} &middot; {{ $row['client'] }} &middot; {{ $row['task_name'] }}</p>
    </header>
    @include('printing.partials.flash')

    <form class="rv-card" method="POST" action="{{ route('printing.job.outsource.store', $row['task_id']) }}" enctype="multipart/form-data" x-ref="form" @submit="sending = true" data-testid="pt-outsource-form">
        @csrf
        <header class="rv-card-head"><div><h2>Move from In-house to Outsource</h2><p>Operations approved this job for In-house. The original route, your name and the reason are kept in its history.</p></div></header>
        <div class="pt-form">
            <label class="pt-field"><span>Reason <i>*</i></span>
                <select name="outsource_reason" x-model="f.reason" required><option value="">Select the reason</option>@foreach($reasons as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select>
            </label>
            <label class="pt-field"><span>Zoho PO URL <i>*</i></span><input type="url" name="zoho_url" x-model.trim="f.url" maxlength="1000" required placeholder="https://"></label>
            <label class="pt-field"><span>Outsource Deadline <i>*</i></span><input type="datetime-local" name="outsource_deadline" x-model="f.deadline" min="{{ now()->format('Y-m-d\TH:i') }}" required data-testid="pt-out-deadline"></label>
            <fieldset class="pt-vendor pt-wide" data-testid="pt-out-vendor">
                <legend>Printing Vendor Details <i>*</i></legend>
                <label class="pt-field"><span>Vendor Name <i>*</i></span><input type="text" name="vendor_name" x-model.trim="f.vendor" minlength="2" maxlength="191" required placeholder="e.g. ABC Print Solutions" autocomplete="off" data-testid="pt-out-vname">
                    @error('vendor_name')<small class="pt-err" role="alert">{{ $message }}</small>@enderror</label>
                <label class="pt-field"><span>Phone No <i>*</i></span><input type="tel" name="vendor_contact" x-model.trim="f.phone" inputmode="tel" maxlength="16" required placeholder="e.g. 98765 43210" autocomplete="off"
                        @beforeinput="if ($event.data && /[^0-9+ -]/.test($event.data)) $event.preventDefault()" data-testid="pt-out-vphone">
                    <small>Mobile (10 digits) or landline with STD code.</small>
                    @error('vendor_contact')<small class="pt-err" role="alert">{{ $message }}</small>@enderror</label>
                <label class="pt-field pt-wide"><span>Address <i>*</i></span><textarea name="vendor_address" x-model="f.address" rows="3" minlength="10" maxlength="500" required placeholder="Door no, street, area, city, PIN code" data-testid="pt-out-vaddr"></textarea>
                    <small>Include the street or area and the city (10&ndash;500 characters).</small>
                    @error('vendor_address')<small class="pt-err" role="alert">{{ $message }}</small>@enderror</label>
            </fieldset>
            <label class="pt-field"><span>Zoho Document (optional)</span><input type="file" name="zoho_document" accept="{{ collect($types)->map(fn ($t) => '.'.$t)->join(',') }}" @change="f.file = $event.target.files[0]?.name || ''"><small>PDF, Word, Excel, image or ZIP, up to 50 MB.</small></label>
        </div>
        <footer class="pt-actions"><a class="rv-btn rv-btn-ghost" href="{{ route('printing.job.show', $row['task_id']) }}">Cancel</a><button type="button" class="rv-btn rv-btn-red" @click="review()" data-testid="pt-out-review">Review and Confirm</button></footer>

        <div class="pt-back" x-show="open" x-cloak :data-open="open" @click.self="open = false">
            <div class="rv-modal rv-modal-lg" role="dialog" aria-modal="true" aria-labelledby="ptOutTitle" data-testid="pt-out-dialog">
                <header class="rv-modal-head"><h2 id="ptOutTitle">Confirm Outsource</h2><button type="button" class="rv-x" @click="open = false" aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>
                <div class="rv-modal-body">
                    <dl class="pt-summary">
                        <div><dt>Print Job ID</dt><dd>{{ $row['print_id'] }}</dd></div>
                        <div><dt>Project Number</dt><dd>{{ $row['project_number'] ?: $dash }}</dd></div>
                        <div><dt>Client</dt><dd>{{ $row['client'] ?: $dash }}</dd></div>
                        <div><dt>Outsource Reason</dt><dd x-text="reasons[f.reason]"></dd></div>
                        <div><dt>Vendor Name</dt><dd x-text="f.vendor"></dd></div>
                        <div><dt>Vendor Phone No</dt><dd x-text="f.phone"></dd></div>
                        <div><dt>Vendor Address</dt><dd class="pt-pre" x-text="f.address"></dd></div>
                        <div><dt>Zoho PO URL</dt><dd x-text="f.url"></dd></div>
                        <div><dt>Outsource Deadline</dt><dd x-text="f.deadline ? new Date(f.deadline).toLocaleString('en-GB', { day: 'numeric', month: 'short', year: 'numeric', hour: '2-digit', minute: '2-digit' }) : ''"></dd></div>
                        <div><dt>Attached Document</dt><dd x-text="f.file || 'None'"></dd></div>
                    </dl>
                </div>
                <footer class="rv-modal-foot"><button type="button" class="rv-btn rv-btn-ghost" @click="open = false">Back</button><button type="submit" class="rv-btn rv-btn-red" :disabled="sending" data-testid="pt-out-confirm">Confirm</button></footer>
            </div>
        </div>
    </form>
</div>
@endsection
