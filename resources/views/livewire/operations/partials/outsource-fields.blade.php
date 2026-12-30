{{-- Outsource Printing Details fields (Start Review and final approval). $job: saved details or null. --}}
@php $fileErr = fn ($keys) => collect($keys)->map(fn ($k) => $errors->first($k))->filter()->first(); @endphp
<div class="jr-out-grid" data-testid="opsr-outsource-fields">
    <div class="jr-field">
        <label for="outReason-{{ $ctx }}">Reason <span class="opsr-req-mark">*</span></label>
        <select id="outReason-{{ $ctx }}" class="ops-control" wire:model="outReason" data-testid="opsr-out-reason">
            <option value="">Select the reason</option>
            @foreach($outsourceReasons as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
        </select>
        @error('outsource_reason')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
    </div>
    <div class="jr-field">
        <label for="outMedia-{{ $ctx }}">Media Type <span class="opsr-req-mark">*</span></label>
        <select id="outMedia-{{ $ctx }}" class="ops-control" wire:model="outMediaType" data-testid="opsr-out-media">
            <option value="">Select the media type</option>
            @foreach($mediaTypes as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
        </select>
        @error('media_type')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
    </div>
    <div class="jr-field">
        <label for="outSqft-{{ $ctx }}">Sq/Ft <span class="opsr-req-mark">*</span>@if($overviewSqFt) <small>from job Overview</small>@endif</label>
        @if($overviewSqFt)
            <input id="outSqft-{{ $ctx }}" class="ops-control" type="text" value="{{ $outSqFt }}" readonly aria-readonly="true" title="Taken from the job Overview" data-testid="opsr-out-sqft">
        @else
            <input id="outSqft-{{ $ctx }}" class="ops-control" type="number" min="0.01" step="0.01" inputmode="decimal" wire:model="outSqFt" placeholder="e.g. 240" data-testid="opsr-out-sqft">
        @endif
        @error('square_feet')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
    </div>
    <div class="jr-field">
        <label for="outUrl-{{ $ctx }}">Zoho PO URL <span class="opsr-req-mark">*</span></label>
        <input id="outUrl-{{ $ctx }}" class="ops-control" type="url" maxlength="1000" wire:model="outZohoUrl" placeholder="https://" data-testid="opsr-out-url">
        @error('zoho_url')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
    </div>
    <div class="jr-field">
        <label for="outPo-{{ $ctx }}">Zoho PO Document <small>optional</small></label>
        @if($job?->zoho_po_document)
            <p class="jr-saved-file">Saved: <a href="{{ route('operations.outsource.files', [$task->task_id, 'po', 0]) }}" data-review-safe>{{ $job->zoho_po_document['name'] }}</a> <small>Attach a file only to replace it.</small></p>
        @endif
        <input id="outPo-{{ $ctx }}" class="ops-control jr-file-input" type="file" wire:model="outPoDocument" data-testid="opsr-out-po">
        <div class="jr-uploading" wire:loading wire:target="outPoDocument">Uploading&hellip;</div>
        @if($msg = $fileErr(['zoho_po_document', 'outPoDocument']))<div class="opsr-error" role="alert">{{ $msg }}</div>@endif
    </div>
    <div class="jr-field">
        <label for="outPrint-{{ $ctx }}">Printing File <span class="opsr-req-mark">*</span></label>
        @if($job?->design_file)
            <p class="jr-saved-file">Saved: <a href="{{ route('operations.outsource.files', [$task->task_id, 'design', 0]) }}" data-review-safe>{{ $job->design_file['name'] }}</a> <small>Attach a file only to replace it.</small></p>
        @endif
        <input id="outPrint-{{ $ctx }}" class="ops-control jr-file-input" type="file" wire:model="outPrintingFile" data-testid="opsr-out-printing">
        <div class="jr-uploading" wire:loading wire:target="outPrintingFile">Uploading&hellip;</div>
        @if($msg = $fileErr(['printing_file', 'outPrintingFile']))<div class="opsr-error" role="alert">{{ $msg }}</div>@endif
    </div>
    <div class="jr-vendor" role="group" aria-labelledby="outVendorTitle-{{ $ctx }}" data-testid="opsr-out-vendor"
         x-data="{ vendors: @js((object) $vendors), fill(code) { const v = this.vendors[code.replace(/\s+/g, '').toUpperCase()]; if (v) [['outVendorName', v.name], ['outVendorPhone', v.phone], ['outVendorAddress', v.address]].forEach(([k, x]) => this.$wire.$set(k, x, false)); } }">
        <div class="jr-vendor-head">
            <h4 id="outVendorTitle-{{ $ctx }}">Printing Vendor Details <span class="opsr-req-mark">*</span></h4>
            <p>A code used before fills in the vendor's name, phone number and address.</p>
        </div>
        <div class="jr-field">
            <label for="outVcode-{{ $ctx }}">Vendor Code <span class="opsr-req-mark">*</span></label>
            <input id="outVcode-{{ $ctx }}" class="ops-control" type="text" maxlength="30" wire:model="outVendorCode" list="outVendors-{{ $ctx }}" @change="fill($event.target.value)" placeholder="e.g. V-101" autocomplete="off" style="text-transform:uppercase" data-testid="opsr-out-vcode">
            <datalist id="outVendors-{{ $ctx }}">@foreach($vendors as $code => $v)<option value="{{ $code }}">{{ $v['name'] }}</option>@endforeach</datalist>
            @error('vendor_code')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
        </div>
        <div class="jr-field">
            <label for="outVname-{{ $ctx }}">Vendor Name <span class="opsr-req-mark">*</span></label>
            <input id="outVname-{{ $ctx }}" class="ops-control" type="text" minlength="2" maxlength="191" wire:model="outVendorName" placeholder="e.g. ABC Print Solutions" autocomplete="off" data-testid="opsr-out-vname">
            @error('vendor_name')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
        </div>
        <div class="jr-field">
            <label for="outVphone-{{ $ctx }}">Phone No <span class="opsr-req-mark">*</span></label>
            <input id="outVphone-{{ $ctx }}" class="ops-control" type="tel" inputmode="tel" maxlength="16" wire:model="outVendorPhone"
                x-on:beforeinput="if ($event.data && /[^0-9+ -]/.test($event.data)) $event.preventDefault()"
                placeholder="e.g. 98765 43210" autocomplete="off" data-testid="opsr-out-vphone">
            <small class="jr-hint">Mobile (10 digits) or landline with STD code.</small>
            @error('vendor_contact')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
        </div>
        <div class="jr-field jr-vendor-address">
            <label for="outVaddr-{{ $ctx }}">Address <span class="opsr-req-mark">*</span></label>
            <textarea id="outVaddr-{{ $ctx }}" class="ops-control" rows="3" minlength="10" maxlength="500" wire:model="outVendorAddress" placeholder="Door no, street, area, city, PIN code" data-testid="opsr-out-vaddr"></textarea>
            <small class="jr-hint">Include the street or area and the city (10&ndash;500 characters).</small>
            @error('vendor_address')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
        </div>
    </div>
</div>
<p class="jr-hint">Files up to 50 MB each. Scripts and executable files are not accepted.</p>
