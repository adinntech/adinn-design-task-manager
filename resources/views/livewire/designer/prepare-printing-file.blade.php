<div class="ppf" x-data="{ uploading: false }" x-on:printing-upload-state.window="uploading = $event.detail.busy">
    <style>
        .ppf{display:grid;grid-template-columns:minmax(0,1fr);gap:12px;width:100%;max-width:1680px}
        .ppf-grid{display:grid;grid-template-columns:minmax(0,1fr);gap:12px;min-width:0}
        .ppf-card{background:#fff;border:1px solid #e7e9ef;border-radius:14px;box-shadow:0 1px 3px rgba(16,24,40,.04)}
        .ppf-head{display:flex;align-items:center;gap:11px;padding:10px 14px;border-bottom:1px solid #f0f1f4}
        .ppf-icon{width:34px;height:34px;flex:0 0 34px;border-radius:10px;background:#fff1f2;color:#e30613;display:flex;align-items:center;justify-content:center}
        .ppf-icon svg{width:17px;height:17px}
        .ppf-head-text{flex:1;min-width:0}
        .ppf-title{margin:0;font-size:12px;font-weight:900;color:#101828;letter-spacing:-.01em}
        .ppf-sub{margin-top:2px;font-size:10px;color:#667085;line-height:1.45}
        .ppf-count{flex:0 0 auto;padding:4px 9px;border-radius:999px;font-size:9px;font-weight:850;background:#f2f4f7;color:#667085}
        .ppf-count.is-ok{background:#ecfdf3;color:#067647}
        .ppf-body{padding:12px 14px}
        .ppf-field{display:flex;gap:8px;align-items:stretch}
        .ppf-field .premium-input{flex:1;min-width:0;min-height:40px}
        .ppf-field .btn{flex:0 0 auto;min-height:40px;white-space:nowrap}
        .ppf-error{display:flex;gap:6px;align-items:flex-start;color:#b4232f;font-size:11px;font-weight:600;margin-top:8px;line-height:1.45}
        .ppf-error::before{content:'!';flex:0 0 15px;height:15px;border-radius:999px;background:#b4232f;color:#fff;font-size:10px;font-weight:900;display:flex;align-items:center;justify-content:center}
        .ppf-empty{margin-top:10px;padding:11px;border:1px dashed #e4e7ec;border-radius:10px;text-align:center;font-size:10px;color:#667085;background:#fcfcfd}
        .ppf-row{display:flex;align-items:center;gap:10px;border:1px solid #e7e9ef;border-radius:10px;padding:9px 10px;margin-top:8px;font-size:11px;background:#fff}
        .ppf-row:hover{border-color:#d9dde5}
        .ppf-row .ppf-main{flex:1;min-width:0;word-break:break-all}
        .ppf-row a.ppf-main{color:#101828;font-weight:650;text-decoration:none}
        .ppf-row a.ppf-main:hover{color:#e30613;text-decoration:underline}
        .ppf-file-meta{display:block;margin-top:2px;font-size:9px;font-weight:600;color:#667085}
        .ppf-file-meta b{color:#067647;font-weight:800}
        .ppf-badge{width:34px;height:34px;flex:0 0 34px;border-radius:9px;background:#f5f6f8;color:#475467;display:flex;align-items:center;justify-content:center;font-size:8px;font-weight:900;letter-spacing:.02em;overflow:hidden}
        .ppf-badge svg{width:16px;height:16px}
        .ppf-btn{padding:6px 10px!important;font-size:10px!important;min-height:32px!important}
        .ppf-drop{display:flex;flex-direction:column;align-items:center;justify-content:center;gap:4px;padding:16px 12px;border:1.5px dashed #d0d5dd;border-radius:12px;background:#fcfcfd;text-align:center;cursor:pointer;transition:border-color .15s,background-color .15s}
        .ppf-drop:hover,.ppf-drop.is-over,.ppf-drop:focus-within{border-color:#e30613;background:#fff8f8}
        .ppf-drop:focus-within{box-shadow:0 0 0 3px rgba(227,6,19,.09)}
        .ppf-drop svg{width:24px;height:24px;color:#e30613}
        .ppf-drop strong{font-size:12px;color:#101828}
        .ppf-drop strong em{font-style:normal;color:#e30613}
        .ppf-drop span{font-size:10px;color:#667085}
        .ppf-file-input{position:absolute;width:1px;height:1px;opacity:0;overflow:hidden;clip:rect(0 0 0 0)}
        .ppf-help{font-size:10px;color:#667085;margin-top:6px;line-height:1.55}
        .ppf-help summary{cursor:pointer;font-weight:750;color:#475467;width:max-content;max-width:100%}
        .ppf-help summary+div{margin-top:4px}
        .ppf #ppfUploadList .mf-row{border-radius:10px;padding:10px 40px 10px 54px;min-height:54px}
        .ppf #ppfUploadList .mf-row::before{content:attr(data-ext);position:absolute;left:10px;top:10px;width:34px;height:34px;border-radius:9px;background:#f5f6f8;color:#475467;display:flex;align-items:center;justify-content:center;font-size:8px;font-weight:900;overflow:hidden}
        .ppf #ppfUploadList .mf-fill{background:#e30613}
        .ppf #ppfUploadList .mf-done .mf-fill{background:#12b76a}
        .ppf #ppfUploadList .mf-done{border-color:#abefc6}
        .ppf #ppfUploadList .mf-remove{top:8px;right:8px;width:28px;height:28px;border-radius:8px;font-size:19px}
        .ppf #ppfUploadList .mf-remove:hover{background:#fff1f2}
        .ppf-team{position:relative}
        .ppf-team .premium-input{display:block;box-sizing:border-box;width:100%;height:40px;min-height:40px;margin:0;padding-right:36px;border-radius:10px}
        .ppf-team.is-open .premium-input{border-color:#e30613;box-shadow:0 0 0 3px rgba(227,6,19,.08)}
        .ppf-team-wrap.has-error .premium-input{border-color:#f04438;box-shadow:0 0 0 3px rgba(240,68,56,.09)}
        .ppf-team-caret{position:absolute;right:12px;top:12px;width:16px;height:16px;color:#667085;pointer-events:none}
        .ppf-options{position:absolute;box-sizing:border-box;z-index:60;left:0;right:0;top:calc(100% + 5px);margin:0;padding:5px;list-style:none;background:#fff;border:1px solid #e4e7ec;border-radius:10px;box-shadow:0 10px 28px rgba(16,24,40,.12);overflow-y:auto;overscroll-behavior:contain}
        .ppf-team.is-up .ppf-options{top:auto;bottom:calc(100% + 5px)}
        .ppf-option{display:flex;justify-content:space-between;align-items:center;gap:8px;padding:9px 10px;border-radius:8px;font-size:11px;font-weight:650;color:#344054;cursor:pointer}
        .ppf-option.is-active{background:#f5f6f8;color:#101828}
        .ppf-option[aria-selected=true]{background:#fff1f2;color:#b42318;font-weight:850}
        .ppf-option[aria-selected=true]::after{content:'✓'}
        .ppf-nomatch{padding:10px;font-size:10px;color:#667085;text-align:center}
        .ppf-footer{display:flex;align-items:center;justify-content:flex-end;gap:9px;flex-wrap:wrap;padding:11px 14px;background:#fff;border:1px solid #e7e9ef;border-radius:13px;box-shadow:0 6px 20px rgba(16,24,40,.08)}
        .ppf-footer .btn{min-height:40px;display:inline-flex;align-items:center;justify-content:center}
        .ppf-footer .btn-primary{min-width:180px}
        .ppf-footer-note{flex:1 1 220px;min-width:0;font-size:10px;color:#667085}
        .ppf-footer-note .ppf-error{margin-top:0}
        @media(min-width:1200px){
            .ppf-grid{grid-template-columns:minmax(0,1fr) minmax(0,1fr);grid-template-rows:auto 1fr;grid-template-areas:'links files' 'team files';align-items:start}
            .ppf-links{grid-area:links}
            .ppf-files{grid-area:files}
            .ppf-teamcard{grid-area:team}
            .ppf-footer{position:sticky;bottom:8px;z-index:30}
        }
        @media(max-width:640px){
            .ppf-field{flex-direction:column}
            .ppf-row{flex-wrap:wrap}
            .ppf-row .ppf-main{flex-basis:calc(100% - 46px)}
            .ppf-row .ppf-btn{flex:1;text-align:center;justify-content:center}
            .ppf-footer{padding:9px}
            .ppf-footer-note{flex-basis:100%}
            .ppf-footer-note:empty{display:none}
            .ppf-footer .btn-primary{min-width:0;flex:2}
            .ppf-footer .btn-secondary{flex:1}
        }
        @media(prefers-reduced-motion:reduce){.ppf *{transition:none!important}}
    </style>

    <div class="ppf-grid">
    <section class="ppf-card ppf-links" aria-labelledby="ppfLinksTitle">
        <div class="ppf-head">
            <span class="ppf-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/></svg></span>
            <div class="ppf-head-text">
                <h3 class="ppf-title" id="ppfLinksTitle">WeTransfer Link(s)</h3>
                <div class="ppf-sub">Add the download links Operations will need. Links are saved as you add them.</div>
            </div>
            <span class="ppf-count {{ $links !== [] ? 'is-ok' : '' }}" role="status">{{ count($links) }} saved</span>
        </div>
        <div class="ppf-body">
            <div class="ppf-field">
                <input class="premium-input" type="text" placeholder="https://we.tl/…" aria-label="WeTransfer link" wire:model="linkInput" wire:keydown.enter.prevent="addLink" @error('linkInput') aria-invalid="true" @enderror>
                <button type="button" class="btn btn-secondary" wire:click="addLink" wire:loading.attr="disabled">Add Link</button>
            </div>
            @error('linkInput')<div class="ppf-error" role="alert">{{ $message }}</div>@enderror

            @foreach($links as $i => $url)
                <div class="ppf-row" wire:key="ppf-link-{{ $i }}-{{ md5($url) }}">
                    <span class="ppf-badge" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/></svg></span>
                    @if($editingIndex === $i)
                        <input class="premium-input ppf-main" type="text" aria-label="Edit WeTransfer link" wire:model="editingValue" wire:keydown.enter.prevent="updateLink">
                        <button type="button" class="btn btn-primary ppf-btn" wire:click="updateLink" wire:loading.attr="disabled">Save</button>
                        <button type="button" class="btn btn-secondary ppf-btn" wire:click="cancelEdit">Cancel</button>
                    @else
                        <a class="ppf-main" href="{{ $url }}" target="_blank" rel="noopener noreferrer">{{ $url }}</a>
                        <button type="button" class="btn btn-secondary ppf-btn" wire:click="editLink({{ $i }})">Edit</button>
                        <button type="button" class="btn btn-danger ppf-btn" wire:click="removeLink({{ $i }})" wire:confirm="Remove this link?" wire:loading.attr="disabled">Remove</button>
                    @endif
                </div>
            @endforeach
            @error('editingValue')<div class="ppf-error" role="alert">{{ $message }}</div>@enderror
            @if($links === [])<div class="ppf-empty">No WeTransfer link added yet.</div>@endif
        </div>
    </section>

    <section class="ppf-card ppf-files" aria-labelledby="ppfFilesTitle">
        <div class="ppf-head">
            <span class="ppf-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m21.4 11-9.2 9.2a6 6 0 0 1-8.5-8.5l9.2-9.2a4 4 0 0 1 5.7 5.7l-9.2 9.2a2 2 0 0 1-2.8-2.8L15 6.1"/></svg></span>
            <div class="ppf-head-text">
                <h3 class="ppf-title" id="ppfFilesTitle">Attachments</h3>
                <div class="ppf-sub">Printing files and supporting documents for Operations.</div>
            </div>
            <span class="ppf-count {{ $files !== [] ? 'is-ok' : '' }}" role="status">{{ count($files) }} saved</span>
        </div>
        <div class="ppf-body">
            {{-- Outside wire:ignore, so the picker always validates against the current saved files. --}}
            <span id="ppfSavedFiles" hidden data-files="{{ json_encode(array_map(fn ($f) => ['name' => $f['name'], 'size' => (int) ($f['size'] ?? 0)], $files)) }}"></span>
            <div wire:ignore>
                <label class="ppf-drop" id="ppfDrop" for="ppfUploadInput">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><path d="m17 8-5-5-5 5"/><path d="M12 3v12"/></svg>
                    <strong>Drag and drop files here, or <em>browse</em></strong>
                    <span>Up to {{ \App\Services\PrintingFileUploadPolicy::MAX_FILES }} files, 350 MB in total. Larger uploads: one ZIP file, up to 6 GB.</span>
                    <input type="file" id="ppfUploadInput" class="ppf-file-input" multiple>
                </label>
                <details class="ppf-help">
                    <summary>Supported formats and limits</summary>
                    <div>The 350 MB total includes files already saved. For more than 350 MB, upload one ZIP file on its own, up to 6 GB.<br>
                    {{ strtoupper(implode(', ', \App\Services\PrintingFileUploadPolicy::EXTENSIONS)) }}</div>
                </details>
                <div id="ppfUploadNotice" class="mf-notice" role="alert"></div>
                <div id="ppfUploadList"></div>
            </div>
            @if(trim((string) $uploadIds) !== '')
                <div style="margin-top:12px">
                    <button type="button" class="btn btn-secondary" wire:click="saveAttachments" wire:loading.attr="disabled" wire:target="saveAttachments">Save uploaded files</button>
                </div>
            @endif
            @error('uploadIds')<div class="ppf-error" role="alert">{{ $message }}</div>@enderror

            @foreach($files as $i => $file)
                <div class="ppf-row" wire:key="ppf-file-{{ $i }}-{{ md5($file['path']) }}">
                    <span class="ppf-badge">{{ strtoupper(pathinfo($file['name'], PATHINFO_EXTENSION) ?: 'FILE') }}</span>
                    <span class="ppf-main">
                        {{ $file['name'] }}
                        <span class="ppf-file-meta">@if(! empty($file['size'])){{ $file['size'] >= 1073741824 ? round($file['size'] / 1073741824, 2).' GB' : ($file['size'] >= 1048576 ? round($file['size'] / 1048576, 1).' MB' : ($file['size'] >= 1024 ? round($file['size'] / 1024).' KB' : $file['size'].' B')) }} · @endif<b>✓ Saved</b></span>
                    </span>
                    <a class="btn btn-secondary ppf-btn" href="{{ route('tasks.printing-attachments.download', [$task, $i]) }}">Download</a>
                    <button type="button" class="btn btn-danger ppf-btn" wire:click="removeAttachment({{ $i }})" wire:confirm="Remove this file?" wire:loading.attr="disabled">Remove</button>
                </div>
            @endforeach
            @if($files === [])<div class="ppf-empty">No printing files saved yet. The original task attachments stay on the task.</div>@endif
        </div>
    </section>

    <section class="ppf-card ppf-teamcard" aria-labelledby="ppfTeamTitle">
        <div class="ppf-head">
            <span class="ppf-icon" aria-hidden="true"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.9"/><path d="M16 3.1a4 4 0 0 1 0 7.8"/></svg></span>
            <div class="ppf-head-text">
                <h3 class="ppf-title" id="ppfTeamTitle">Select Operations Team <span style="color:#b4232f" aria-hidden="true">*</span></h3>
                <div class="ppf-sub">This ticket will be handed over to the team you choose.</div>
            </div>
        </div>
        <div class="ppf-body">
            <div class="ppf-team-wrap @error('operationsTeam') has-error @enderror">
                <div class="ppf-team" wire:ignore
                    x-data="{
                        teams: @js($teams),
                        value: @js($operationsTeam),
                        query: '',
                        open: false,
                        active: 0,
                        up: false,
                        maxH: 230,
                        init() { this.query = this.teams[this.value] || ''; },
                        get matches() {
                            const q = this.query.trim().toLowerCase();
                            const all = Object.entries(this.teams);
                            return (!q || this.query === this.teams[this.value]) ? all : all.filter(([, label]) => label.toLowerCase().includes(q));
                        },
                        // Opens towards whichever side has room, between the viewport edge and the action footer.
                        place() {
                            if (!this.open) return;
                            const input = this.$refs.input.getBoundingClientRect();
                            const footer = this.$root.closest('.ppf').querySelector('.ppf-footer').getBoundingClientRect();
                            const bottom = footer.top >= input.bottom ? Math.min(footer.top, innerHeight) : innerHeight;
                            const below = bottom - input.bottom - 11, above = input.top - 11;
                            const want = Math.min(Math.max(this.matches.length, 1) * 40 + 12, 230);
                            this.up = below < want && above > below;
                            this.maxH = Math.max(48, Math.min(230, this.up ? above : below));
                        },
                        reveal() {
                            this.place();
                            requestAnimationFrame(() => requestAnimationFrame(() => {
                                const list = this.$refs.list, el = list.querySelectorAll('.ppf-option')[this.active];
                                if (!el) return;
                                if (el.offsetTop < list.scrollTop) list.scrollTop = el.offsetTop;
                                else if (el.offsetTop + el.offsetHeight > list.scrollTop + list.clientHeight) list.scrollTop = el.offsetTop + el.offsetHeight - list.clientHeight;
                            }));
                        },
                        show() {
                            if (!this.open) this.active = Math.max(0, this.matches.findIndex(([k]) => k === this.value));
                            this.open = true;
                            this.reveal();
                        },
                        choose(key) {
                            this.value = key; this.query = this.teams[key]; this.open = false;
                            $wire.operationsTeam = key;
                            const wrap = this.$root.closest('.ppf-team-wrap');
                            wrap.classList.remove('has-error');
                            wrap.querySelectorAll('.ppf-error').forEach(e => e.style.display = 'none');
                        },
                        typed() { this.open = true; this.active = 0; if (this.value) { this.value = ''; $wire.operationsTeam = ''; } this.reveal(); },
                        move(step) {
                            if (!this.open) return this.show();
                            const n = this.matches.length;
                            if (n) this.active = (this.active + step + n) % n;
                            this.reveal();
                        },
                        close() { this.open = false; this.query = this.teams[this.value] || ''; },
                    }"
                    :class="{ 'is-open': open, 'is-up': open && up }"
                    @click.outside="if (open) close()"
                    @scroll.window.capture="place()" @resize.window="place()">
                    <input class="premium-input" id="ppfTeamInput" x-ref="input" type="text" role="combobox" autocomplete="off"
                        aria-labelledby="ppfTeamTitle" aria-autocomplete="list" aria-controls="ppfTeamList" aria-required="true"
                        :aria-expanded="open" :aria-activedescendant="open && matches.length ? 'ppfTeam-' + matches[active]?.[0] : null"
                        placeholder="Search or select a team…"
                        x-model="query" @input="typed()" @focus="show(); $el.select()" @click="show()"
                        @keydown.arrow-down.prevent="move(1)" @keydown.arrow-up.prevent="move(-1)"
                        @keydown.enter.prevent="if (open && matches[active]) choose(matches[active][0])"
                        @keydown.escape="close()" @keydown.tab="close()">
                    <svg class="ppf-team-caret" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                    <ul class="ppf-options" id="ppfTeamList" x-ref="list" :style="{ maxHeight: maxH + 'px' }" role="listbox" aria-labelledby="ppfTeamTitle" x-show="open" x-cloak style="display:none">
                        <template x-for="([key, label], i) in matches" :key="key">
                            <li class="ppf-option" role="option" :id="'ppfTeam-' + key" :data-team="key" :aria-selected="key === value" :class="{ 'is-active': i === active }" @mousemove="active = i" @click="choose(key)" x-text="label"></li>
                        </template>
                        <li class="ppf-nomatch" x-show="!matches.length">No team matches your search.</li>
                    </ul>
                </div>
                @error('operationsTeam')<div class="ppf-error" role="alert">{{ $message }}</div>@enderror
            </div>
            <noscript>{{ implode(', ', $teams) }}</noscript>
        </div>
    </section>
    </div>

    <div class="ppf-footer">
        <div class="ppf-footer-note">@error('handover')<div class="ppf-error" role="alert">{{ $message }}</div>@else<span x-show="uploading" x-cloak style="display:none">Files are still uploading…</span>@enderror</div>
        <a class="btn btn-secondary" href="{{ $cancelUrl }}">Cancel</a>
        <button type="button" class="btn btn-primary" wire:click="moveToOperations" wire:loading.attr="disabled" wire:target="moveToOperations" :disabled="uploading">
            <span wire:loading.remove wire:target="moveToOperations">Move to Operations</span>
            <span wire:loading wire:target="moveToOperations">Moving…</span>
        </button>
    </div>

    <script>
        (function () {
            if (typeof AdinnMultiFileUpload === 'undefined') return;
            var input = document.getElementById('ppfUploadInput');
            if (!input || input.dataset.ready) return;
            input.dataset.ready = '1';
            var rules = @js([
                'maxFiles' => \App\Services\PrintingFileUploadPolicy::MAX_FILES,
                'maxCombined' => \App\Services\PrintingFileUploadPolicy::MAX_COMBINED_BYTES,
                'maxZip' => \App\Services\PrintingFileUploadPolicy::MAX_ZIP_BYTES,
                'extensions' => \App\Services\PrintingFileUploadPolicy::EXTENSIONS,
                'blockedMimes' => \App\Services\PrintingFileUploadPolicy::BLOCKED_MIME_TYPES,
            ]);
            function validate(picked) {
                var ext = function (f) { return (f.name.indexOf('.') < 0 ? '' : f.name.split('.').pop()).toLowerCase(); };
                for (var i = 0; i < picked.length; i++) {
                    var f = picked[i], e = ext(f);
                    if (rules.extensions.indexOf(e) < 0) return '"' + f.name + '" is not a supported file type. See the supported types listed above.';
                    if (f.type && rules.blockedMimes.indexOf(f.type.toLowerCase()) >= 0) return '"' + f.name + '" is not a valid file of its type (detected ' + f.type + ').';
                    if (f.size < 1) return '"' + f.name + '" is empty.';
                    if (e === 'zip' && f.size > rules.maxZip) return '"' + f.name + '" is larger than the 6 GB maximum for a ZIP file.';
                    if (e !== 'zip' && f.size > rules.maxCombined) return '"' + f.name + '" is larger than 350 MB. Files over 350 MB must be uploaded as one ZIP file (up to 6 GB).';
                }
                var all = JSON.parse(document.getElementById('ppfSavedFiles').dataset.files).concat(picked);
                if (all.length > rules.maxFiles) return 'You can attach up to ' + rules.maxFiles + ' files to a handover.';
                var total = all.reduce(function (sum, x) { return sum + x.size; }, 0);
                if (total > rules.maxCombined && !(all.length === 1 && ext(all[0]) === 'zip')) return 'Attachments can total up to 350 MB, including files already saved. For more than 350 MB, upload one ZIP file on its own (up to 6 GB).';
                return null;
            }
            // Presentation only: dropped files go through the same input and change handler as browsed ones.
            var drop = document.getElementById('ppfDrop');
            ['dragenter', 'dragover'].forEach(function (name) {
                drop.addEventListener(name, function (e) { e.preventDefault(); drop.classList.add('is-over'); });
            });
            drop.addEventListener('dragleave', function (e) { if (!drop.contains(e.relatedTarget)) drop.classList.remove('is-over'); });
            drop.addEventListener('drop', function (e) {
                e.preventDefault();
                drop.classList.remove('is-over');
                if (!e.dataTransfer || !e.dataTransfer.files.length) return;
                input.files = e.dataTransfer.files;
                input.dispatchEvent(new Event('change'));
            });
            var list = document.getElementById('ppfUploadList');
            new MutationObserver(function () {
                list.querySelectorAll('.mf-row:not([data-ext])').forEach(function (row) {
                    var name = row.querySelector('.mf-name').textContent;
                    row.dataset.ext = name.indexOf('.') < 0 ? 'FILE' : name.split('.').pop().toUpperCase();
                });
            }).observe(list, { childList: true });
            AdinnMultiFileUpload.init({
                input: input,
                list: document.getElementById('ppfUploadList'),
                notice: document.getElementById('ppfUploadNotice'),
                purpose: 'printing_file',
                validate: validate,
                taskId: {{ (int) $task->id }},
                resetEvent: 'printing-files-saved',
                onChange: function (ids, busy) {
                    window.dispatchEvent(new CustomEvent('printing-upload-state', { detail: { busy: busy } }));
                    var root = input.closest('[wire\\:id]');
                    var component = root && window.Livewire ? window.Livewire.find(root.getAttribute('wire:id')) : null;
                    if (component) component.set('uploadIds', ids);
                },
                urls: {
                    initiate: '{{ route('designer.uploads.initiate') }}',
                    active: '{{ route('designer.uploads.active') }}',
                    partUrl: function (id) { return '{{ url('/designer/uploads') }}/' + id + '/part-url'; },
                    parts: function (id) { return '{{ url('/designer/uploads') }}/' + id + '/parts'; },
                    complete: function (id) { return '{{ url('/designer/uploads') }}/' + id + '/complete'; },
                },
            });
        })();
    </script>
</div>
