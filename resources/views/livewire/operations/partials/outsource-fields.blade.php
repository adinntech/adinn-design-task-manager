{{-- Outsource Printing Details fields (final approval). $job: saved details or null. --}}
@php $fileErr = fn ($keys) => collect($keys)->map(fn ($k) => $errors->first($k))->filter()->first(); @endphp
<div class="jr-out-form" data-testid="opsr-outsource-fields">
    {{-- General information --}}
    <section class="jr-sec" aria-labelledby="outGeneral-{{ $ctx }}">
        <h4 class="jr-sec-title" id="outGeneral-{{ $ctx }}">General Information</h4>
        <div class="jr-sec-grid">
            <div class="jr-field">
                <label for="outReason-{{ $ctx }}">Reason <span class="opsr-req-mark">*</span></label>
                <select id="outReason-{{ $ctx }}" class="ops-control" wire:model="outReason" data-testid="opsr-out-reason">
                    <option value="">Select the reason</option>
                    @foreach($outsourceReasons as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                </select>
                @error('outsource_reason')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
            </div>
            <div class="jr-field">
                <label for="outMedia-{{ $ctx }}">Media Type <span class="opsr-req-mark">*</span>@if($overviewMediaType) <small>From Job Overview</small>@endif</label>
                @if($overviewMediaType)
                    {{-- Taken from the job Overview, like Square Feet; the server uses the same value. --}}
                    <input id="outMedia-{{ $ctx }}" class="ops-control" type="text" value="{{ $mediaTypes[$overviewMediaType] ?? $overviewMediaType }}" readonly aria-readonly="true" title="Taken from the job Overview" data-testid="opsr-out-media">
                @else
                    {{-- The job Overview names no media type, so it is chosen here. --}}
                    <select id="outMedia-{{ $ctx }}" class="ops-control" wire:model="outMediaType" data-testid="opsr-out-media">
                        <option value="">Select the media type</option>
                        @foreach($mediaTypes as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                    </select>
                    <small class="jr-field-note">Not mentioned in the job Overview.</small>
                @endif
                @error('media_type')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
            </div>
            <div class="jr-field">
                <label for="outSqft-{{ $ctx }}">Square Feet <span class="opsr-req-mark">*</span>@if($overviewSqFt) <small>From Job Overview</small>@endif</label>
                @if($overviewSqFt)
                    <input id="outSqft-{{ $ctx }}" class="ops-control" type="text" value="{{ $outSqFt }}" readonly aria-readonly="true" title="Taken from the job Overview" data-testid="opsr-out-sqft">
                @else
                    <input id="outSqft-{{ $ctx }}" class="ops-control" type="number" min="0.01" step="0.01" inputmode="decimal" wire:model="outSqFt" placeholder="e.g. 240" data-testid="opsr-out-sqft">
                @endif
                @error('square_feet')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
            </div>
        </div>
    </section>

    {{-- Zoho Purchase Order: the URL or the document (either one is required) --}}
    <section class="jr-sec" aria-labelledby="outZoho-{{ $ctx }}" data-testid="opsr-out-zoho">
        <h4 class="jr-sec-title" id="outZoho-{{ $ctx }}">Zoho Purchase Order <span class="opsr-req-mark">*</span></h4>
        <p class="jr-sec-help">Provide either the Zoho PO URL or the Zoho PO Document. One of them is required; you do not need both.</p>
        <div class="jr-field">
            <label for="outUrl-{{ $ctx }}">Zoho PO URL</label>
            <input id="outUrl-{{ $ctx }}" class="ops-control" type="url" maxlength="1000" wire:model="outZohoUrl" placeholder="https://" data-testid="opsr-out-url">
            @error('zoho_url')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
        </div>
        <div class="jr-or" aria-hidden="true"><span>or</span></div>
        <div class="jr-field">
            <span class="jr-label">Zoho PO Document</span>
            @include('livewire.operations.partials.upload-card', [
                'id' => 'outPo-'.$ctx, 'model' => 'outPoDocument', 'testid' => 'opsr-out-po', 'file' => $outPoDocument,
                'saved' => $job?->zoho_po_document ? ['name' => $job->zoho_po_document['name'], 'url' => route('operations.outsource.files', [$task->task_id, 'po', 0])] : null,
                'error' => $fileErr(['zoho_po_document', 'outPoDocument']),
            ])
        </div>
    </section>

    {{-- Printing File --}}
    <section class="jr-sec" aria-labelledby="outPrintTitle-{{ $ctx }}">
        <h4 class="jr-sec-title" id="outPrintTitle-{{ $ctx }}">Printing File <span class="opsr-req-mark">*</span></h4>
        <p class="jr-sec-help">The final file the vendor prints from.</p>
        @include('livewire.operations.partials.upload-card', [
            'id' => 'outPrint-'.$ctx, 'model' => 'outPrintingFile', 'testid' => 'opsr-out-printing', 'file' => $outPrintingFile,
            'saved' => $job?->design_file ? ['name' => $job->design_file['name'], 'url' => route('operations.outsource.files', [$task->task_id, 'design', 0])] : null,
            'error' => $fileErr(['printing_file', 'outPrintingFile']),
        ])
    </section>

    {{-- Printing Vendor Details --}}
    <section class="jr-sec" role="group" aria-labelledby="outVendorTitle-{{ $ctx }}" data-testid="opsr-out-vendor">
        <h4 class="jr-sec-title" id="outVendorTitle-{{ $ctx }}">Printing Vendor Details <span class="opsr-req-mark">*</span></h4>
        <p class="jr-sec-help">Name, phone number and address of the external printing vendor.</p>
        <div class="jr-sec-grid">
            <div class="jr-field">
                <label for="outVname-{{ $ctx }}">Vendor Name <span class="opsr-req-mark">*</span></label>
                <input id="outVname-{{ $ctx }}" class="ops-control" type="text" minlength="2" maxlength="191" wire:model="outVendorName" placeholder="e.g. ABC Print Solutions" autocomplete="off" data-testid="opsr-out-vname">
                @error('vendor_name')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
            </div>
            <div class="jr-field">
                <label for="outVphone-{{ $ctx }}">Phone Number <span class="opsr-req-mark">*</span></label>
                <input id="outVphone-{{ $ctx }}" class="ops-control" type="tel" inputmode="tel" maxlength="16" wire:model="outVendorPhone"
                    x-on:beforeinput="if ($event.data && /[^0-9+ -]/.test($event.data)) $event.preventDefault()"
                    placeholder="e.g. 98765 43210" autocomplete="off" data-testid="opsr-out-vphone">
                <small class="jr-hint">Mobile (10 digits) or landline with STD code.</small>
                @error('vendor_contact')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
            </div>
            <div class="jr-field jr-span-2">
                <label for="outVaddr-{{ $ctx }}">Address <span class="opsr-req-mark">*</span></label>
                <textarea id="outVaddr-{{ $ctx }}" class="ops-control" rows="3" minlength="10" maxlength="500" wire:model="outVendorAddress" placeholder="Door no, street, area, city, PIN code" data-testid="opsr-out-vaddr"></textarea>
                <small class="jr-hint">Include the street or area and the city (10&ndash;500 characters).</small>
                @error('vendor_address')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
            </div>
        </div>
    </section>
</div>
<p class="jr-hint">Files up to 50 MB each. Scripts and executable files are not accepted.</p>
