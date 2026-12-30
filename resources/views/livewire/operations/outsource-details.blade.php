@php $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8'); @endphp
<div class="jr">
    <header class="jr-head">
        <h1>Outsource Details</h1>
        <dl class="jr-idbar" aria-label="Job identification">
            <div><dt>Task ID</dt><dd>{{ $task->task_id }}</dd></div>
            <div><dt>Print ID</dt><dd>{{ $printId }}</dd></div>
            <div><dt>Client Name</dt><dd>{{ $task->party_name ?: $dash }}</dd></div>
            <div><dt>Project Number</dt><dd>{{ $task->zoho_project_number ?: $dash }}</dd></div>
            <div><dt>Verification</dt><dd class="opsr-ok">All review stages completed</dd></div>
            <div><dt>Status</dt><dd><span class="ops-badge ops-badge-{{ $task->operationsStageBadge()['tone'] }}" data-testid="od-status">{{ $task->operationsStageBadge()['label'] }}</span></dd></div>
        </dl>
    </header>

    @if($job)
        {{-- Saved outsource task (read-only) --}}
        <div class="jr-grid" data-testid="od-saved">
            <section class="ops-card jr-card">
                <h2>Outsource Task</h2>
                <dl class="jr-kv">
                    <div><dt>Outsource Reason</dt><dd>{{ $job->reasonLabel() }}</dd></div>
                    <div><dt>Media Type</dt><dd>{{ $job->mediaTypeLabel() }}</dd></div>
                    <div><dt>Square Feet</dt><dd>{{ rtrim(rtrim(number_format((float) $job->square_feet, 2, '.', ','), '0'), '.') }}</dd></div>
                    <div><dt>Outsource Status</dt><dd>{{ $job->statusLabel() }}</dd></div>
                    <div><dt>Confirmed</dt><dd>{{ $job->creator?->name ?? $dash }} &middot; {{ $job->confirmed_at?->format('d M Y, h:i A') }}</dd></div>
                    <div><dt>Operational Approval</dt><dd>{{ $cycle?->verified_at?->format('d M Y, h:i A') ?? $dash }}</dd></div>
                </dl>
            </section>
            <section class="ops-card jr-card">
                <h2>Vendor Details</h2>
                <dl class="jr-kv">
                    <div><dt>Vendor Code</dt><dd>{{ $job->vendor_code ?: $dash }}</dd></div>
                    <div><dt>Vendor Name</dt><dd>{{ $job->vendor_name }}</dd></div>
                    <div><dt>Contact</dt><dd>{{ $job->vendor_contact ?: $dash }}</dd></div>
                    <div><dt>Address</dt><dd>{{ $job->vendor_address ?: $dash }}</dd></div>
                    <div><dt>Other Information</dt><dd>{{ $job->vendor_info ?: $dash }}</dd></div>
                </dl>
            </section>
            <section class="ops-card jr-card">
                <h2>Zoho &amp; Design File</h2>
                <dl class="jr-kv">
                    <div><dt>Outsource Deadline</dt><dd>{{ $job->outsource_deadline_at?->format('d M Y, h:i A') ?? $dash }}</dd></div>
                    <div><dt>Zoho URL</dt><dd>@if($job->zoho_url)<a href="{{ $job->zoho_url }}" target="_blank" rel="noopener noreferrer">{{ \Illuminate\Support\Str::limit($job->zoho_url, 60) }}</a>@else{{ $dash }}@endif</dd></div>
                    <div><dt>Zoho PO Document</dt><dd>@if($job->zoho_po_document)<a href="{{ route('operations.outsource.files', [$task->task_id, 'po', 0]) }}">{{ $job->zoho_po_document['name'] }}</a>@else{{ $dash }}@endif</dd></div>
                    <div><dt>Verified Design File</dt><dd><a href="{{ route('operations.outsource.files', [$task->task_id, 'design', 0]) }}" data-testid="od-design-link">{{ $job->design_file['name'] ?? 'Download' }}</a>
                        <small class="opsr-muted">{{ ($job->design_file['version'] ?? null) ? 'Version '.$job->design_file['version'] : 'Uploaded by Operations' }}</small></dd></div>
                </dl>
            </section>
            <section class="ops-card jr-card">
                <h2>Vendor Attachments</h2>
                <ul class="jr-files">
                    @forelse($job->vendor_attachments ?? [] as $i => $file)
                        <li class="jr-file"><span class="jr-ftype jr-ftype-{{ \App\Services\Operations\SubmissionOverview::iconFor($file['name']) }}" aria-hidden="true">FILE</span>
                            <span class="jr-fmain"><strong>{{ $file['name'] }}</strong><small>{{ \App\Services\Operations\SubmissionOverview::size((int) ($file['size'] ?? 0)) }}</small></span>
                            <a class="jr-dl" href="{{ route('operations.outsource.files', [$task->task_id, 'vendor', $i]) }}">&#8615; Download</a></li>
                    @empty
                        <li class="opsr-muted">No vendor attachments.</li>
                    @endforelse
                </ul>
            </section>
        </div>
        <div class="jr-overview-actions"><a class="ops-btn-ghost opsr-btn" href="{{ route('operations.submissions.show', $task->task_id) }}">Back to Job Review</a></div>
    @elseif(! $editable)
        <div class="ops-card jr-card opsr-empty-state"><strong>Outsource details have not been submitted yet.</strong>
            <span>An Operations Executive of this vertical fills them in.</span></div>
    @else
        <form wire:submit="confirm" class="jr-form" data-testid="od-form" novalidate>
            <div class="jr-grid">
                <section class="ops-card jr-card">
                    <h2>Outsource Information</h2>
                    <div class="opsr-field">
                        <label for="odReason">Outsource Reason <span class="opsr-req-mark">*</span></label>
                        <select id="odReason" class="ops-control" wire:model="outsourceReason" data-testid="od-reason">
                            <option value="">Select reason</option>
                            @foreach($reasons as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                        </select>
                        @error('outsourceReason')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                    </div>
                    <div class="jr-two">
                        <div class="opsr-field">
                            <label for="odMedia">Media Type <span class="opsr-req-mark">*</span></label>
                            <select id="odMedia" class="ops-control" wire:model="mediaType" data-testid="od-media">
                                <option value="">Select media type</option>
                                @foreach($mediaTypes as $key => $label)<option value="{{ $key }}">{{ $label }}</option>@endforeach
                            </select>
                            @error('mediaType')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                        </div>
                        <div class="opsr-field">
                            <label for="odSqft">Square Feet <span class="opsr-req-mark">*</span></label>
                            <input id="odSqft" class="ops-control" type="text" inputmode="decimal" wire:model="squareFeet" placeholder="e.g. 120.5" data-testid="od-sqft">
                            @error('squareFeet')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                        </div>
                    </div>
                </section>

                <section class="ops-card jr-card">
                    <h2>Vendor Details</h2>
                    <div class="jr-two">
                        <div class="opsr-field">
                            <label for="odVcode">Vendor Code <span class="opsr-req-mark">*</span></label>
                            <input id="odVcode" class="ops-control" type="text" maxlength="30" wire:model="vendorCode" style="text-transform:uppercase" data-testid="od-vcode">
                            @error('vendorCode')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                        </div>
                        <div class="opsr-field">
                            <label for="odVendor">Vendor Name <span class="opsr-req-mark">*</span></label>
                            <input id="odVendor" class="ops-control" type="text" maxlength="191" wire:model="vendorName" data-testid="od-vendor">
                            @error('vendorName')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                        </div>
                        <div class="opsr-field">
                            <label for="odContact">Vendor Contact</label>
                            <input id="odContact" class="ops-control" type="text" maxlength="191" wire:model="vendorContact" placeholder="Phone or email">
                            @error('vendorContact')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                        </div>
                    </div>
                    <div class="opsr-field">
                        <label for="odAddress">Vendor Address</label>
                        <textarea id="odAddress" class="ops-control opsr-textarea" rows="2" maxlength="1000" wire:model="vendorAddress"></textarea>
                    </div>
                    <div class="opsr-field">
                        <label for="odInfo">Other Vendor Information</label>
                        <textarea id="odInfo" class="ops-control opsr-textarea" rows="2" maxlength="2000" wire:model="vendorInfo"></textarea>
                    </div>
                    <div class="opsr-field">
                        <label for="odVendorFiles">Vendor Attachments <small>up to 10 files, 50 MB each</small></label>
                        <input id="odVendorFiles" class="ops-control jr-file-input" type="file" multiple wire:model="vendorFiles">
                        <div wire:loading wire:target="vendorFiles" class="opsr-muted">Uploading&hellip;</div>
                        @foreach($vendorFiles as $i => $f)
                            <div class="jr-chosen">{{ $f->getClientOriginalName() }} <button type="button" wire:click="removeVendorFile({{ $i }})">Remove</button></div>
                        @endforeach
                        @error('vendorFiles')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                    </div>
                </section>

                <section class="ops-card jr-card">
                    <h2>Outsource Deadline <small>required</small></h2>
                    <div class="opsr-field">
                        <label for="odDeadline">Deadline date and time</label>
                        <input id="odDeadline" class="ops-control" type="datetime-local" wire:model="outsourceDeadline" min="{{ now()->format('Y-m-d\TH:i') }}" required data-testid="od-deadline">
                        @error('outsourceDeadline')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                    </div>
                </section>

                <section class="ops-card jr-card">
                    <h2>Zoho Documents <small>Zoho URL or PO document is required</small></h2>
                    <div class="opsr-field">
                        <label for="odZoho">Zoho URL</label>
                        <input id="odZoho" class="ops-control" type="url" maxlength="1000" wire:model="zohoUrl" placeholder="https://" data-testid="od-zoho-url">
                        @error('zohoUrl')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                    </div>
                    <div class="opsr-field">
                        <label for="odPo">Zoho PO Document</label>
                        <input id="odPo" class="ops-control jr-file-input" type="file" wire:model="zohoPo" data-testid="od-po">
                        <div wire:loading wire:target="zohoPo" class="opsr-muted">Uploading&hellip;</div>
                        @error('zohoPo')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                    </div>
                </section>

                <section class="ops-card jr-card">
                    <h2>Verified Design File <span class="opsr-req-mark">*</span></h2>
                    <div class="jr-radios" role="radiogroup" aria-label="Verified design file">
                        @foreach($approvedFiles as $file)
                            <label class="jr-radio"><input type="radio" wire:model.live="designFile" value="creative:{{ $file['index'] }}" data-testid="od-design-{{ $file['index'] }}">
                                <span><b>{{ $file['name'] }}</b><small>Approved Version {{ $file['version'] }}@if($file['size']) &middot; {{ $file['size'] }}@endif</small></span>
                                <a href="{{ route('operations.submissions.files.creative', [$task->task_id, $file['index'], 'download']) }}" class="jr-dl">&#8615;</a></label>
                        @endforeach
                        <label class="jr-radio"><input type="radio" wire:model.live="designFile" value="upload" data-testid="od-design-upload">
                            <span><b>Upload a different file</b><small>Only when the verified file is not listed above</small></span></label>
                    </div>
                    @if($designFile === 'upload')
                        <input class="ops-control jr-file-input" type="file" wire:model="designUpload" aria-label="Verified design file">
                        <div wire:loading wire:target="designUpload" class="opsr-muted">Uploading&hellip;</div>
                        @error('designUpload')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                    @endif
                    @error('designFile')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
                </section>
            </div>

            @error('outsource')<div class="opsr-error" role="alert">{{ $message }}</div>@enderror
            <div class="jr-overview-actions">
                <a class="ops-btn-ghost opsr-btn" href="{{ route('operations.submissions.show', $task->task_id) }}">Cancel</a>
                <button type="submit" class="ops-btn-red opsr-btn" wire:loading.attr="disabled" wire:target="confirm,zohoPo,vendorFiles,designUpload" data-testid="od-confirm">Confirm Outsource Details</button>
            </div>
        </form>
    @endif
</div>
