{{-- Preview of one printing file or Progress Update file: the picture as uploaded, or the JPGs inside a ZIP. Opened by any [data-ppf-preview] button. --}}
<div wire:ignore>
    <style>
        .ppv{width:min(1240px,calc(100vw - 32px));max-width:none;height:calc(100dvh - 32px);max-height:none;margin:auto;padding:0;border:0;border-radius:16px;background:#fff;color:#101828;box-shadow:0 24px 60px rgba(0,0,0,.3);overflow:hidden}
        .ppv[open]{display:flex;flex-direction:column}
        .ppv::backdrop{background:rgba(23,23,23,.55)}
        .ppv-head{display:flex;align-items:center;gap:12px;padding:12px 16px;border-bottom:1px solid #e7e9ef}
        .ppv-title{flex:1;min-width:0}
        .ppv-title h3{margin:0;font-size:14px;font-weight:850;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
        .ppv-title p{margin:3px 0 0;font-size:11px;color:#667085}
        .ppv-kind{flex:0 0 auto;padding:4px 10px;border-radius:999px;font-size:10px;font-weight:850;background:#ecfdf3;color:#067647}
        .ppv-kind.is-zip{background:#eff6ff;color:#1d4ed8}
        .ppv-kind:empty{display:none}
        .ppv-close{flex:0 0 36px;height:36px;border:0;border-radius:50%;background:#f2f4f7;color:#344054;font-size:20px;line-height:1;cursor:pointer}
        .ppv-bar{display:flex;align-items:center;gap:8px;padding:8px 16px;border-bottom:1px solid #f0f1f4;font-size:11px;color:#475467}
        .ppv-bar[hidden]{display:none}
        .ppv-bar span{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:700}
        .ppv-bar [hidden]{display:none}
        .ppv-body{flex:1;min-height:0;overflow:auto;overscroll-behavior:contain;background:#f2f4f7;padding:16px;outline-offset:-3px}
        .ppv-state{height:100%;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:10px;text-align:center;font-size:12px;color:#475467}
        .ppv-state b{font-size:14px;color:#101828}
        .ppv-state p{margin:0;max-width:460px;line-height:1.5}
        .ppv-spin{width:30px;height:30px;border:3px solid #e4e7ec;border-top-color:#e30613;border-radius:50%;animation:ppv-spin .8s linear infinite}
        @keyframes ppv-spin{to{transform:rotate(360deg)}}
        .ppv-page{display:block;max-width:100%;height:auto;margin:0 auto;background:#fff;box-shadow:0 2px 12px rgba(16,24,40,.14)}
        .ppv-page.is-actual{max-width:none}
        .ppv-page.is-loading{visibility:hidden;height:0}
        .ppv-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(170px,1fr));gap:12px}
        .ppv-item{display:flex;flex-direction:column;padding:0;border:1px solid #e4e7ec;border-radius:11px;background:#fff;overflow:hidden;font:inherit;text-align:left;cursor:pointer}
        .ppv-item:hover,.ppv-item:focus-visible{border-color:#e30613;outline:0;box-shadow:0 0 0 3px rgba(227,6,19,.09)}
        .ppv-item img{width:100%;height:150px;object-fit:contain;background:#f9fafb}
        .ppv-item i{height:150px;display:flex;align-items:center;justify-content:center;background:#fef2f2;color:#b4232f;font-size:11px;font-style:normal;font-weight:700}
        .ppv-item small{padding:8px 10px;font-size:11px;font-weight:700;color:#344054;overflow-wrap:anywhere}
        @media(max-width:640px){.ppv{width:100vw;height:100dvh;border-radius:0}.ppv-head{flex-wrap:wrap}.ppv-title{flex-basis:calc(100% - 60px)}.ppv-kind{order:3}.ppv-body{padding:10px}.ppv-grid{grid-template-columns:repeat(2,minmax(0,1fr))}.ppv-item img,.ppv-item i{height:120px}}
        @media(prefers-reduced-motion:reduce){.ppv-spin{animation-duration:3s}}
    </style>
    <dialog class="ppv" id="ppfPreview" aria-labelledby="ppvName" data-testid="ppf-preview">
        <div class="ppv-head">
            <div class="ppv-title"><h3 id="ppvName"></h3><p id="ppvMeta"></p></div>
            <span class="ppv-kind" id="ppvKind"></span>
            <button type="button" class="ppv-close" id="ppvClose" aria-label="Close preview">&times;</button>
        </div>
        <div class="ppv-bar" id="ppvBar" hidden>
            <button type="button" class="btn btn-secondary ppf-btn" id="ppvAll" hidden>All images</button>
            <span id="ppvInfo" aria-live="polite"></span>
            <button type="button" class="btn btn-secondary ppf-btn" id="ppvZoom" hidden>Actual size</button>
            <button type="button" class="btn btn-secondary ppf-btn" id="ppvPrev" hidden>Previous</button>
            <button type="button" class="btn btn-secondary ppf-btn" id="ppvNext" hidden>Next</button>
        </div>
        <div class="ppv-body" id="ppvBody" tabindex="0"></div>
    </dialog>
    <script>
        (function () {
            var $ = function (id) { return document.getElementById(id); }, box = $('ppfPreview');
            if (!box) return;
            var base = '{{ url('/tasks/'.$task->id.'/printing-previews') }}', picked = {}, turn = 0, ref = '', data = null, at = -1, url = null, request = null;
            function make(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text) e.textContent = text; return e; }
            function bytes(n) { return n >= 1048576 ? (n / 1048576).toFixed(1) + ' MB' : Math.max(1, Math.round(n / 1024)) + ' KB'; }
            function show(id, on) { $(id).hidden = !on; }
            function release() { if (request) request.abort(); request = null; if (url) URL.revokeObjectURL(url); url = null; }

            function state(title, text, retry) {
                var s = make('div', 'ppv-state');
                s.setAttribute('role', 'status');
                if (title === 'loading') { s.append(make('div', 'ppv-spin'), make('p', '', text)); }
                else {
                    s.append(make('b', '', title), make('p', '', text));
                    if (retry) { var again = make('button', 'btn btn-secondary ppf-btn', 'Try again'); again.type = 'button'; again.onclick = retry; s.append(again); }
                    if (data && data.download) { var a = make('a', 'btn btn-secondary ppf-btn', 'Download file'); a.href = data.download; a.target = '_blank'; a.rel = 'noopener'; s.append(a); }
                }
                $('ppvBody').replaceChildren(s);
            }
            // One picture, scrollable; shown when it has been decoded, so a large one does not hold up the page.
            function picture(src, name) {
                var mine = turn, img = make('img', 'ppv-page is-loading');
                img.alt = name; img.decoding = 'async';
                state('loading', 'Loading preview…');
                show('ppvBar', true);
                img.onload = function () {
                    if (mine !== turn) return;
                    img.classList.remove('is-loading');
                    $('ppvBody').replaceChildren(img);
                    $('ppvBody').scrollTop = 0;
                    $('ppvZoom').textContent = 'Actual size';
                    show('ppvZoom', img.naturalWidth > $('ppvBody').clientWidth - 32);
                };
                img.onerror = function () { if (mine === turn) state('Preview failed', 'This image is damaged or could not be read.', at >= 0 ? function () { open(at); } : null); };
                img.src = src;
            }
            function gallery() {
                turn++; at = -1;
                show('ppvAll', false); show('ppvPrev', false); show('ppvNext', false); show('ppvZoom', false); show('ppvBar', true);
                $('ppvInfo').textContent = data.items.length + (data.items.length === 1 ? ' JPG image' : ' JPG images') + ' in this ZIP' + (data.skipped ? ' · ' + data.skipped + ' other file(s) not shown' : '');
                var grid = make('div', 'ppv-grid');
                data.items.forEach(function (item, i) {
                    var b = make('button', 'ppv-item'), img = make('img');
                    b.type = 'button'; img.loading = 'lazy'; img.decoding = 'async'; img.alt = '';
                    img.onerror = function () { img.replaceWith(make('i', '', 'Could not be read')); };
                    img.src = item.thumb;
                    b.append(img, make('small', '', item.name));
                    b.onclick = function () { open(i); };
                    grid.append(b);
                });
                $('ppvBody').replaceChildren(grid);
            }
            function open(i) {
                turn++; at = i;
                var many = data.items.length > 1;
                show('ppvAll', true); show('ppvZoom', false); show('ppvPrev', many); show('ppvNext', many);
                $('ppvPrev').disabled = i === 0; $('ppvNext').disabled = i === data.items.length - 1;
                $('ppvInfo').textContent = (i + 1) + ' of ' + data.items.length + ' · ' + data.items[i].name;
                picture(data.items[i].view, data.items[i].name);
            }
            function head(name, meta, kind) {
                $('ppvName').textContent = name; $('ppvName').title = name; $('ppvMeta').textContent = [meta, ref].filter(Boolean).join(' · ');
                $('ppvKind').textContent = kind === 'zip' ? 'Images extracted from ZIP' : kind === 'original' ? 'Original file' : kind === 'reduced' ? 'Original file, reduced for preview' : '';
                $('ppvKind').classList.toggle('is-zip', kind === 'zip');
            }
            function start(key, name, reference) {
                release(); turn++; ref = reference ? 'Progress Updates: ' + reference : ''; at = -1; data = null;
                ['ppvBar', 'ppvAll', 'ppvZoom', 'ppvPrev', 'ppvNext'].forEach(function (id) { show(id, false); });
                var file = picked[name], ext = name.indexOf('.') < 0 ? 'File' : name.split('.').pop().toUpperCase();
                if (!box.open) box.showModal();
                if (!key) { // not saved yet: straight from the browser
                    head(name, file ? ext + ' · ' + bytes(file.size) + ' · not saved yet' : ext, file ? 'original' : '');
                    if (!file) { state('File not available', 'This file is no longer attached to the ticket, so there is nothing to preview. Its artwork rows are kept.'); return; }
                    url = URL.createObjectURL(file);
                    $('ppvInfo').textContent = 'Exact view of the uploaded file';
                    picture(url, name);
                    return;
                }
                head(name, ext, '');
                state('loading', ext === 'ZIP' ? 'Opening the ZIP…' : 'Preparing preview…');
                var mine = turn, retry = function () { start(key, name, reference); };
                request = new AbortController();
                fetch(base + '/' + key, { headers: { Accept: 'application/json' }, credentials: 'same-origin', signal: request.signal }).then(function (r) {
                    if (!r.ok) throw new Error(r.status === 404 ? 'This file is no longer attached to the ticket.' : 'The server could not make the preview.');
                    return r.json();
                }).then(function (d) {
                    if (mine !== turn) return;
                    data = d;
                    head(d.name, [d.type, d.size].filter(Boolean).join(' · '), d.state !== 'ok' ? '' : d.reduced ? 'reduced' : d.kind);
                    if (d.state !== 'ok') { state({ unsupported: 'Preview not supported', too_large: 'Too large to preview' }[d.state] || 'Preview failed', d.message, d.state === 'error' ? retry : null); return; }
                    if (d.kind === 'zip') { gallery(); return; }
                    $('ppvInfo').textContent = d.reduced ? 'Reduced picture of the uploaded file, same layout' : 'Exact view of the uploaded file';
                    picture(d.items[0].view, d.name);
                }).catch(function (e) { if (mine === turn && e.name !== 'AbortError') state('Preview failed', e.message || 'Check the connection and try again.', retry); });
            }

            // The tab can be drawn again by Livewire: one listener for the page, always to the current dialog.
            if (window.ppfPreviewOff) window.ppfPreviewOff();
            var off = new AbortController();
            window.ppfPreviewOff = function () { off.abort(); release(); };
            document.addEventListener('click', function (e) {
                var b = e.target.closest('[data-ppf-preview]');
                if (b) start(b.dataset.ppfPreview, b.dataset.name, b.dataset.reference);
            }, { signal: off.signal });
            window.addEventListener('ppf-picked', function (e) { e.detail.forEach(function (f) { picked[f.name] = f; }); }, { signal: off.signal });
            window.addEventListener('ppf-cleared', function () { picked = {}; }, { signal: off.signal });
            $('ppvClose').onclick = function () { box.close(); };
            $('ppvAll').onclick = gallery;
            $('ppvPrev').onclick = function () { if (at > 0) open(at - 1); };
            $('ppvNext').onclick = function () { if (data && at < data.items.length - 1) open(at + 1); };
            $('ppvZoom').onclick = function () { var img = $('ppvBody').querySelector('.ppv-page'); if (img) this.textContent = img.classList.toggle('is-actual') ? 'Fit width' : 'Actual size'; };
            box.addEventListener('click', function (e) { if (e.target === box) box.close(); });
            box.addEventListener('close', function () { if (box.open) return; turn++; // it comes late: another file may be open by now
                release(); $('ppvBody').replaceChildren(); });
            box.addEventListener('keydown', function (e) {
                if (at < 0 || !data) return;
                if (e.key === 'ArrowLeft') $('ppvPrev').click();
                if (e.key === 'ArrowRight') $('ppvNext').click();
            });
        })();
    </script>
</div>
