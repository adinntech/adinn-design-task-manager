{{-- The artwork of a printing file beside a Progress Update preview, for deciding by eye. Opened by [data-pvc-compare]. --}}
<div wire:ignore>
    <dialog class="ppv" id="pvcDialog" aria-labelledby="pvcName" data-testid="ppf-compare">
        <div class="ppv-head">
            <div class="ppv-title"><h3 id="pvcName"></h3><p id="pvcFile"></p></div>
            <button type="button" class="ppv-close" id="pvcClose" aria-label="Close comparison">&times;</button>
        </div>
        <div class="ppv-bar pvc-choose">
            <label for="pvcPick">Preview</label>
            <select id="pvcPick" class="premium-input"></select>
            <button type="button" class="btn btn-secondary ppf-btn" id="pvcPrev">Previous</button>
            <button type="button" class="btn btn-secondary ppf-btn" id="pvcNext">Next</button>
            <button type="button" class="btn btn-secondary ppf-btn" id="pvcTurn">Turn preview</button>
        </div>
        <div class="ppv-body pvc-sides">
            <figure><figcaption>Printing file</figcaption><div><img id="pvcLeft" alt="Artwork in the printing file"></div></figure>
            <figure><figcaption>Progress Update preview</figcaption><div><img id="pvcRight" alt="Progress Update preview"><p id="pvcNone">There are no preview images in the Progress Updates of this ticket.</p></div></figure>
        </div>
        <div class="pvc-foot">
            <span id="pvcNote" role="status"></span>
            <button type="button" class="btn btn-primary" id="pvcSame" data-testid="ppf-compare-same">Same artwork</button>
        </div>
    </dialog>
    <script>
        (function () {
            var $ = function (id) { return document.getElementById(id); }, box = $('pvcDialog'), run = '{{ route('tasks.preview-check.run', $task) }}', pictures = '{{ url('/tasks/'.$task->id.'/printing-previews') }}';
            var list = null, key = '', turn = 0, busy = false, again = false, token = @js(csrf_token());
            function component() { var root = $('ppfPreviewCheck') && $('ppfPreviewCheck').closest('[wire\\:id]'); return root && window.Livewire ? window.Livewire.find(root.getAttribute('wire:id')) : null; }

            // ---- The comparison itself: short requests until nothing is left, then the list is drawn again.
            window.ppfCheckPreviews = function () {
                if (busy) { again = true; return; }
                busy = true; again = false;
                var last = '', still = 0;
                function text(t, failed) { var p = $('pvcProgress'), r = $('pvcRetry'); if (p) p.textContent = t; if (r) r.hidden = !failed; }
                function end() { busy = false; if (again) window.ppfCheckPreviews(); }
                (function step() {
                    fetch(run, { method: 'POST', headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token }, credentials: 'same-origin' }).then(function (r) {
                        if (!r.ok) throw new Error();
                        return r.json();
                    }).then(function (d) {
                        text('Comparing the printing files with the Progress Update previews… ' + d.done + ' of ' + d.total);
                        still = d.done + '/' + d.total === last ? still + 1 : 0; last = d.done + '/' + d.total;
                        if (d.pending > 0 && still > 3) throw new Error();
                        if (d.pending > 0) return step();
                        var c = component();
                        return Promise.resolve(c && c.$refresh()).then(end);
                    }).catch(function () { busy = false; text('The comparison stopped. The artworks not compared yet are not counted as matched.', true); });
                })();
            };

            // ---- Side by side
            function show() {
                var id = $('pvcPick').value, any = !!id;
                turn = 0; $('pvcRight').style.transform = ''; $('pvcRight').classList.remove('is-turned');
                $('pvcRight').hidden = !any; $('pvcNone').hidden = any; $('pvcSame').disabled = !any;
                if (any) $('pvcRight').src = pictures + '/' + id.split('-')[0] + '/' + id.split('-')[1] + '/view';
                var i = $('pvcPick').selectedIndex;
                $('pvcPrev').disabled = i < 1; $('pvcNext').disabled = i >= $('pvcPick').options.length - 1; $('pvcTurn').disabled = !any;
            }
            function fill(chosen) {
                $('pvcPick').replaceChildren.apply($('pvcPick'), list.map(function (c) { var o = new Option(c.name + ' · ' + c.reference, c.key); o.selected = c.key === chosen; return o; }));
                show();
            }
            if (window.pvcOff) window.pvcOff.abort();
            window.pvcOff = new AbortController();
            document.addEventListener('click', function (e) {
                var b = e.target.closest('[data-pvc-compare]');
                if (!b) return;
                key = b.dataset.pvcCompare;
                $('pvcName').textContent = b.dataset.label; $('pvcFile').textContent = 'Print file: ' + b.dataset.file;
                $('pvcLeft').src = b.dataset.picture;
                $('pvcNote').textContent = b.dataset.settled === '1' ? 'This artwork is settled.' : 'Confirm only when both pictures show the same artwork, including names, numbers and products.';
                $('pvcSame').hidden = b.dataset.settled === '1';
                $('pvcPick').replaceChildren(); $('pvcRight').hidden = true; $('pvcNone').hidden = true; $('pvcSame').disabled = true;
                if (!box.open) box.showModal();
                var c = component();
                if (c) Promise.resolve(c.call('previewCandidates')).then(function (l) { list = l || []; fill(b.dataset.candidate); }).catch(function () { $('pvcNote').textContent = 'The previews could not be loaded. Close and try again.'; });
            }, { signal: window.pvcOff.signal });
            $('pvcPick').onchange = show;
            $('pvcPrev').onclick = function () { $('pvcPick').selectedIndex--; show(); };
            $('pvcNext').onclick = function () { $('pvcPick').selectedIndex++; show(); };
            $('pvcTurn').onclick = function () { turn = (turn + 90) % 360; $('pvcRight').style.transform = 'rotate(' + turn + 'deg)'; $('pvcRight').classList.toggle('is-turned', turn % 180 > 0); };
            $('pvcClose').onclick = function () { box.close(); };
            box.addEventListener('click', function (e) { if (e.target === box) box.close(); });
            $('pvcSame').onclick = function () {
                var c = component(), pick = $('pvcPick').value;
                if (!c || !pick) return;
                $('pvcSame').disabled = true;
                Promise.resolve(c.call('confirmPreview', key, pick)).then(function () { box.close(); }).catch(function () { $('pvcSame').disabled = false; });
            };
        })();
    </script>
</div>
