<div class="orwf" data-testid="operation-rework-form" x-data="{ total: {{ (int) ($round['failed'] ?? 0) }}, fixed() { return Object.values($wire.rework || {}).filter((r) => r.corrected).length }, files() { return !! $wire.uploadIds }, ready() { return this.fixed() >= this.total && this.files() && $wire.creatives > 0 } }">
    @include('partials.operation-rework.styles')
    <style>
        .orwf{margin-bottom:16px}
        .orwf-top{border:1px solid #e4e7ec;background:#fff;border-radius:12px;padding:16px;margin-bottom:14px;font-size:13px;line-height:1.5;color:#475467;box-shadow:0 1px 2px rgba(16,24,40,.04)}
        .orwf-top h3{margin:0;font-size:16px;font-weight:800;color:#101828}.orwf-top p{margin:3px 0 0;max-width:75ch}
        .orwf-steps{list-style:none;display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin:16px 0 0;padding:0}
        .orwf-steps li{display:flex;gap:9px;align-items:center;padding-top:10px;border-top:3px solid #e4e7ec;color:#667085;font-weight:600}
        .orwf-steps li.is-now{border-color:#e30613;color:#101828;font-weight:700}.orwf-steps li.is-done{border-color:#067647;color:#05603a}
        .orwf-intro{display:flex;align-items:flex-start;justify-content:space-between;gap:12px 20px;flex-wrap:wrap}.orwf-intro>div:first-child{flex:1 1 320px;min-width:0}
        .orwf-facts{display:flex;gap:10px;flex-wrap:wrap}
        .orwf-time{padding:8px 12px;border-radius:10px;background:#fffaeb;color:#7a2e0e}
        .orwf-time strong{display:block;font-size:14px;color:#7a2e0e}
        .orwf-time.is-late,.orwf-time.is-late strong{background:#fef3f2;color:#b42318}
        .orwf-drop{position:relative;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:2px;min-height:112px;padding:14px;text-align:center;border:1.5px dashed #d0d5dd;border-radius:12px;background:#fcfcfd;color:#667085;font-size:12px;transition:border-color .15s,background-color .15s}
        .orwf-drop:hover,.orwf-drop.is-over{border-color:#e30613;background:#fff8f8}.orwf-drop:focus-within{outline:2px solid #e30613;outline-offset:2px}
        .orwf-drop input{position:absolute;inset:0;width:100%;height:100%;opacity:0;cursor:pointer}
        .orwf-drop svg{width:24px;height:24px;fill:none;stroke:#e30613;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}.orwf-drop b{color:#101828;font-size:13px}.orwf-drop u{color:#c9000b;text-decoration:none}
        .orwf .muted{font-size:12px}
        .orwf-hint{margin:0;color:#667085;font-size:12px}
        .orwf-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.3fr);gap:20px;align-items:start}
        .orwf-foot{display:flex;justify-content:flex-end;align-items:center;gap:12px;flex-wrap:wrap;margin-top:14px}
        @media(max-width:700px){.orwf-steps{grid-template-columns:repeat(2,minmax(0,1fr))}.orwf-grid{grid-template-columns:minmax(0,1fr)}.orwf-foot .btn{width:100%}}
    </style>

    <div class="orwf-top" data-testid="ops-corrections">
        <div class="orwf-intro">
        <div>
            <h3>Operations sent corrections</h3>
            <p>Correct the {{ ($n = (int) ($round['failed'] ?? 0)) === 1 ? 'failed check' : ($n ? $n.' failed checks' : 'failed checks') }} below, add the new creatives and submit them to {{ $task->assigner?->name ?? 'BD' }}.</p>
        </div>
        <div class="orwf-facts">
        @if($deadline)
            <div class="orwf-time {{ $deadline->isPast() ? 'is-late' : '' }}" role="note" data-testid="ops-rework-deadline">Rework deadline <strong>{{ $deadline->format('d M Y, g:i A') }}</strong>@if($deadline->isPast()) This deadline has passed.@endif</div>
        @endif
        @if($task->printing_method === 'in_house' && $task->flex_ready_deadline_at)
            <div class="orwf-time" role="note" data-testid="ops-flex-deadline">Flex Ready Deadline <strong>{{ $task->flex_ready_deadline_at->format('d M Y, g:i A') }}</strong></div>
        @elseif($task->printing_method === 'outsource')
            <div class="orwf-time" role="note" data-testid="ops-flex-deadline">Production method <strong>Outsource</strong></div>
        @endif
        </div>
        </div>
        <ol class="orwf-steps">
            <li class="is-now" :class="{ 'is-done': fixed() >= total, 'is-now': fixed() < total }">1. Correct the failed checks</li>
            <li :class="files() ? 'is-done' : (fixed() >= total ? 'is-now' : '')">2. Add new creatives</li>
            <li :class="ready() ? 'is-now' : ''">3. BD review</li>
            <li>4. Upload the printing file</li>
        </ol>
    </div>

    @if($round)
        @if($sentBack = $round['returned'][0] ?? null)
            <div class="orw orw-returned" role="note" data-testid="orw-bd-reason">
                <b>Sent back by {{ $sentBack['returned_by'] ?? 'BD' }} · {{ $sentBack['returned_at']->format('d M Y, g:i A') }}</b>
                <p class="orw-note">{{ $sentBack['return_reason'] }}</p>
                <small>Correct this, mark every failed check as corrected again, add the new creatives and submit.</small>
            </div>
        @endif
        @include('partials.operation-rework.operations-checklist', ['round' => $round, 'answer' => true])
        @include('partials.operation-rework.returned', ['round' => $round])
    @endif

    <section class="orw orw-card" aria-labelledby="orwfTitle">
        <div class="orw-head"><h3 id="orwfTitle">Add New Creatives<small>Upload only the corrected creatives. The earlier ones stay in the progress history.</small></h3></div>
        <div class="orw-body">
            <div class="orwf-grid">
                <div>
                    <label class="label" for="orwfCount">Number of creatives corrected *</label>
                    <input class="premium-input" id="orwfCount" type="number" min="1" max="{{ (int) $task->total_creatives }}" wire:model="creatives" placeholder="e.g. 1">
                    @error('creatives')<div class="orw-err" role="alert">{{ $message }}</div>@enderror
                    <label class="label" for="orwfNote" style="display:block;margin-top:14px">Remark for BD (optional)</label>
                    <textarea class="premium-input" id="orwfNote" rows="3" maxlength="1000" wire:model="note" placeholder="e.g. Corrected the event name and phone number." style="width:100%;min-height:76px"></textarea>
                    @error('note')<div class="orw-err" role="alert">{{ $message }}</div>@enderror
                </div>
                <div>
                    <div wire:ignore>
                        <label class="label" for="orwfUploadInput">New creative files *</label>
                        <div class="orwf-drop" x-data="{ over: false }" :class="over && 'is-over'" @dragenter="over = true" @dragleave="over = false" @drop="over = false">
                            <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 15V4m-4 4 4-4 4 4M4 15v3a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-3"/></svg>
                            <b>Drag and drop files here, or <u>browse</u></b>
                            <input type="file" id="orwfUploadInput" multiple>
                        </div>
                        <div class="muted" style="margin-top:5px">JPG, PNG, CDR and other files, under 350 MB in total. For more, upload one ZIP (up to 6 GB).</div>
                        <div class="mf-notice" id="orwfUploadNotice"></div>
                        <div id="orwfUploadList"></div>
                    </div>
                    @error('uploadIds')<div class="orw-err" role="alert">{{ $message }}</div>@enderror
                </div>
            </div>
            <div class="orwf-foot">
                @error('resubmit')<div class="orw-err" role="alert" style="margin:0">{{ $message }}</div>@enderror
                <p class="orwf-hint" x-show="! ready()" x-text="fixed() < total ? 'Mark every failed check as corrected to submit.' : (! ($wire.creatives > 0) ? 'Enter the number of creatives corrected to submit.' : 'Add the new creative files to submit.')"></p>
                <button type="button" class="btn btn-primary" id="orwfSubmitBtn" wire:click="submit" wire:loading.attr="disabled" wire:target="submit" @disabled(! $uploadIds) data-testid="orwf-submit">
                    <span wire:loading.remove wire:target="submit">Submit for BD Review</span>
                    <span wire:loading wire:target="submit">Submitting…</span>
                </button>
            </div>
        </div>
    </section>

<div hidden wire:ignore x-data x-init="
(function () {
    if (typeof AdinnMultiFileUpload === 'undefined') return;
    AdinnMultiFileUpload.init({
        input: document.getElementById('orwfUploadInput'),
        list: document.getElementById('orwfUploadList'),
        notice: document.getElementById('orwfUploadNotice'),
        submitBtn: document.getElementById('orwfSubmitBtn'),
        purpose: 'rework',
        taskId: {{ (int) $task->id }},
        wireProp: 'uploadIds',
        urls: {
            initiate: '{{ route('designer.uploads.initiate') }}',
            active: '{{ route('designer.uploads.active') }}',
            partUrl: function (id) { return '{{ url('/designer/uploads') }}/' + id + '/part-url'; },
            parts: function (id) { return '{{ url('/designer/uploads') }}/' + id + '/parts'; },
            complete: function (id) { return '{{ url('/designer/uploads') }}/' + id + '/complete'; },
        },
    });
})();
"></div>
</div>
