{{--
    Printing Manager only, on the Printing calendar: a job click (the calendar's own "ev") opens this centered
    popup in place of the calendar's small popup. It starts on the Job Overview (printing.job.panel). Links and
    forms marked data-pop (Allocate Machine, the allocation steps, Back) load inside the same popup, so the
    calendar never reloads. Placed inside the calendar's x-data, so it reads and clears "ev" itself.
    One popup at a time. A job from the status list opens in the list's own box (same size and place, the list
    hidden meanwhile with its search and filters kept); "Back to the list" shows the list again. From the day
    panel, the panel is hidden while the job is open and comes back when it closes. "stack" holds the screens
    shown, so Back returns to the previous one.
--}}
<div class="pjm-wrap" x-data="pmJobPopup(@js(route('printing.job.panel', '__ID__')))" x-effect="sync(ev)" @pjm-close.window="ev = null" @pjm-back.window="back()" @job-chat-docked.window="if ($event.detail.dock === 'pjm') chat = $event.detail.open" data-testid="pjm-wrap">
    <div class="pjm-back" x-show="ev" x-cloak x-transition.opacity.duration.200ms @click="ev = null"></div>
    <div class="pjm-dialog" :class="{ 'has-chat': chat }" x-show="ev" x-cloak role="dialog" aria-modal="true" aria-labelledby="pjmTitle"
         x-transition:enter="pjm-in" x-transition:enter-start="pjm-from" x-transition:enter-end="pjm-to"
         x-transition:leave="pjm-out" x-transition:leave-start="pjm-to" x-transition:leave-end="pjm-from" data-testid="pjm-dialog">
        <div class="pjm-loading" x-show="busy" aria-live="polite"><span class="pjm-spin" aria-hidden="true"></span>Loading&hellip;</div>
        <div class="pjm-error" x-show="error" x-cloak role="alert"><p x-text="error"></p><div><button type="button" class="pjm-btn pjm-btn-dark" @click="retry()">Try again</button><button type="button" class="pjm-btn" @click="ev = null">Close</button></div></div>
        <p class="pjf-flash" x-show="flash && !busy && !error" x-cloak role="status" data-testid="pjf-flash"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg><span x-text="flash"></span><button type="button" @click="flash = ''" aria-label="Dismiss">&times;</button></p>
        <div x-ref="body" class="pjm-holder" x-show="!busy && !error" @click="nav($event)" @submit="send($event)"></div>
        {{-- Job Chat of this job: the shared panel (partials.job-group-chat) moves in here, on the right, from the popup's Chat button. --}}
        <aside class="jgc-dock" data-jgc-dock="pjm" aria-label="Job Chat" data-testid="pjm-chat-dock"></aside>
    </div>
</div>
<script>
    function pmJobPopup(panel) {
        return {
            busy: false, error: '', req: 0, shown: null, url: null, flash: '', sending: false, stack: [], from: null, chat: false,
            host() { const cal = this.$root.closest('[data-testid=cal-page]'); return cal && window.Alpine ? Alpine.$data(cal) : null; },
            sync(job) {
                if (this.chat && (!job || this.shown !== job.task_id)) window.dispatchEvent(new CustomEvent('job-chat-close')); // the chat belongs to the job shown
                if (!job) {
                    if (this.shown !== null) {
                        this.shown = null; this.req++; this.busy = false; this.error = ''; this.flash = ''; this.stack = []; document.documentElement.classList.remove('pjm-lock');
                        const from = this.from; this.from = null;
                        // Back to where the job was opened: the list shows again in the same box, or the day panel comes back.
                        this.$nextTick(() => { document.documentElement.classList.remove('pjm-over-list'); const h = this.host(); if (h && from && from.panel) h.panel = true; });
                    }
                    return;
                }
                if (this.shown === job.task_id) return; // the calendar's live refresh replaces "ev": keep the open job and step as they are
                const first = this.shown === null;
                this.shown = job.task_id; this.flash = ''; this.stack = [];
                document.documentElement.classList.add('pjm-lock');
                // One popup: a status list gives its box to the job (hidden, kept as it is); the day panel is hidden (restored on close).
                const h0 = this.host();
                if (first && h0 && h0.list) {
                    const box = this.$root.closest('[data-testid=cal-page]').querySelector('.gcal-list'), r = box && box.getBoundingClientRect(), html = document.documentElement;
                    if (r && r.width) { html.style.setProperty('--pjm-lw', r.width + 'px'); html.style.setProperty('--pjm-lh', r.height + 'px'); }
                    html.classList.add('pjm-over-list');
                }
                this.$nextTick(() => { const h = this.host(); if (!h) return; if (first) this.from = (h.list || h.panel) ? { list: h.list || null, panel: !! h.panel } : null; h.panel = false; });
                this.go(panel.replace('__ID__', encodeURIComponent(job.task_id)));
            },
            backLabel() { return this.from ? (this.from.list ? 'Back to the list' : 'Back to the day') : 'Back to Calendar'; },
            // Back: the previous screen of this popup; from the first one, close (the day panel / list comes back).
            back() {
                if (this.busy) { this.req++; this.busy = false; } // Back always works, also while a screen is still loading
                const top = this.stack[this.stack.length - 1];
                if (top && this.url !== top) { this.flash = ''; this.go(top, '', 'back'); return; } // a screen shown after a save: back to the last one
                if (this.stack.length > 1) { this.stack.pop(); this.flash = ''; this.go(this.stack[this.stack.length - 1], '', 'back'); return; }
                window.dispatchEvent(new CustomEvent('pjm-close')); // the same close as the × button
            },
            // A data-pop link: load its step in place.
            nav(e) {
                const a = e.target.closest('a[data-pop]');
                if (!a || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey) return;
                e.preventDefault();
                if (a.getAttribute('aria-disabled') === 'true' || !a.getAttribute('href')) return;
                this.flash = '';
                this.go(a.href);
            },
            // A data-pop form (Confirm Allocation): post in place; success returns to the Job Overview.
            send(e) {
                const form = e.target.closest('form[data-pop]');
                if (!form) return;
                e.preventDefault();
                if (this.sending) return;
                this.sending = true;
                const id = ++this.req, btn = form.querySelector('[type=submit]');
                if (btn) btn.disabled = true;
                fetch(form.action, { method: 'POST', body: new FormData(form), headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'application/json, text/html' }, credentials: 'same-origin' })
                    .then(async (r) => {
                        if (id !== this.req) return;
                        const type = r.headers.get('Content-Type') || '';
                        if (r.ok && type.includes('application/json')) { const d = await r.json(); this.go(d.overview, d.message, 'reset'); this.refreshCalendar(); return; } // saved: Back never reopens the sent form
                        if ((r.ok || r.status === 422) && type.includes('text/html')) { if (r.ok) this.url = null; this.put(await r.text()); return; } // the next step (200) or the same step with the reasons (422)
                        throw new Error(r.status);
                    })
                    .catch(() => { if (id === this.req) { this.busy = false; this.error = 'This could not be saved. Check the job and try again.'; } })
                    .finally(() => { this.sending = false; if (btn) btn.disabled = false; });
            },
            // Saved: the calendar behind reloads its cards and job colours now (its own in-place refresh), not at its next 15 s check.
            refreshCalendar() {
                const cal = this.$root.closest('[data-testid=cal-page]'), data = cal && window.Alpine ? Alpine.$data(cal) : null;
                if (data && typeof data.refreshData === 'function') data.refreshData();
            },
            // mode: 'push' a new screen (a link to an earlier screen goes back to it), 'back', or 'reset' (after a save).
            go(url, flash = '', mode = 'push') {
                this.url = url; this.busy = true; this.error = '';
                const id = ++this.req;
                fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest', 'Accept': 'text/html' }, credentials: 'same-origin' })
                    .then(async (r) => {
                        if (id !== this.req) return;
                        if (r.ok || r.status === 422) {
                            if (mode === 'reset') this.stack = [url];
                            else if (mode === 'push') { const at = this.stack.indexOf(url); this.stack = at >= 0 ? this.stack.slice(0, at + 1) : [...this.stack, url]; }
                            this.put(await r.text()); this.flash = flash; return;
                        }
                        throw new Error(r.status);
                    })
                    .catch(() => { if (id === this.req) { this.busy = false; this.error = 'The job details could not be loaded. Try again.'; } });
            },
            put(html) {
                const body = this.$refs.body;
                if (body.firstElementChild) window.Alpine.destroyTree(body.firstElementChild);
                body.innerHTML = html;
                window.Alpine.initTree(body);
                this.busy = false;
                this.$nextTick(() => {
                    const scroller = body.querySelector('.pjm-body'); if (scroller) scroller.scrollTop = 0;
                    const x = body.querySelector('[data-testid=pjf-back], [data-testid=pjm-close]'); if (x) x.focus({ preventScroll: true });
                });
            },
            retry() { if (this.url) this.go(this.url); },
        };
    }
    // Optional voice note of a popup step (printing.operator.popup.voice): records into the form's "voice_note" field.
    // Handover form (printing.operator.popup.collect): Employee ID and Employee Name, each typed or picked from the
    // suggestions (Admin user records, printing.employees). An exact Employee ID fills the name; a name that matches
    // one employee fills the ID. The server checks both again (CollectionService).
    window.pjwEmployee = function (url, id, name) {
        return {
            id: id || '', name: name || '', list: [], open: null, active: 0, note: '', matched: false, req: 0, timer: null,
            find(field) {
                const term = (field === 'id' ? this.id : this.name).trim();
                this.matched = false; this.note = '';
                clearTimeout(this.timer);
                if (term === '') { this.list = []; this.open = null; return; }
                this.timer = setTimeout(async () => {
                    const n = ++this.req;
                    try {
                        const res = await fetch(url + '?q=' + encodeURIComponent(term), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
                        if (n !== this.req || !res.ok) return;
                        const list = (await res.json()).employees || [];
                        this.list = list; this.active = 0; this.open = list.length ? field : null;
                        const low = term.toLowerCase();
                        const exact = field === 'id' ? list.filter((e) => e.id.toLowerCase() === low) : list.filter((e) => e.name.toLowerCase() === low);
                        if (exact.length === 1) { this.pick(exact[0]); return; }
                        if (!list.length) this.note = field === 'id' ? 'No employee has this Employee ID.' : 'No employee has this name.';
                        else if (field === 'name' && exact.length > 1) this.note = 'More than one employee has this name. Pick one by Employee ID.';
                    } catch (e) { /* offline: the server checks on save */ }
                }, 220);
            },
            pick(e) { this.id = e.id; this.name = e.name; this.matched = true; this.note = ''; this.open = null; },
            key(ev) {
                if (!this.open || !this.list.length) return;
                if (ev.key === 'ArrowDown') { this.active = (this.active + 1) % this.list.length; ev.preventDefault(); }
                else if (ev.key === 'ArrowUp') { this.active = (this.active + this.list.length - 1) % this.list.length; ev.preventDefault(); }
                else if (ev.key === 'Enter') { this.pick(this.list[this.active]); ev.preventDefault(); }
                else if (ev.key === 'Escape') { this.open = null; }
            },
        };
    };
    window.pjwVoice = function (saved) {
        return {
            src: saved || null, removed: false, recording: false, playing: false, error: '',
            secs: 0, pos: 0, dur: 0, timer: null, rec: null, audio: null, chunks: [], field: () => null,
            // The file field is kept from init(): the buttons sit in x-if templates that are replaced while recording.
            init() { const input = this.$refs.voiceFile; this.field = () => input; },
            destroy() { clearInterval(this.timer); if (this.rec && this.rec.state !== 'inactive') this.rec.stop(); if (this.audio) this.audio.pause(); },
            supported: !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia && window.MediaRecorder),
            fmt(s) { s = Math.max(0, Math.floor(s || 0)); return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0'); },
            pct() { return this.dur ? Math.min(100, (this.pos / this.dur) * 100) : 0; },
            canRecord() { return this.supported && window.isSecureContext; },
            player() {
                if (this.audio && this.audio.dataset.src === this.src) return this.audio;
                if (this.audio) this.audio.pause();
                const a = new Audio(this.src);
                a.dataset.src = this.src; a.preload = 'metadata';
                const setDur = () => { if (isFinite(a.duration) && a.duration > 0) this.dur = a.duration; };
                a.addEventListener('loadedmetadata', setDur); a.addEventListener('durationchange', setDur);
                a.addEventListener('timeupdate', () => { this.pos = a.currentTime; });
                a.addEventListener('ended', () => { this.playing = false; this.pos = 0; });
                return (this.audio = a);
            },
            toggle() {
                const a = this.player();
                if (this.playing) { a.pause(); this.playing = false; return; }
                a.play().then(() => { this.playing = true; }).catch(() => { this.error = 'The voice note could not be played.'; });
            },
            seek(e) {
                const a = this.player();
                if (!this.dur) return;
                const r = e.currentTarget.getBoundingClientRect();
                a.currentTime = Math.max(0, Math.min(1, (e.clientX - r.left) / r.width)) * this.dur;
            },
            use(file, seconds) {
                if (this.audio) { this.audio.pause(); this.audio = null; }
                this.playing = false;
                if (this.src && this.src.startsWith('blob:')) URL.revokeObjectURL(this.src);
                this.src = URL.createObjectURL(file); this.pos = 0; this.dur = seconds || 0; this.removed = false;
                this.player();
            },
            attach(e) {
                this.error = '';
                const file = e.target.files && e.target.files[0];
                if (!file) return;
                if (!/^audio\//.test(file.type) && !/\.(webm|weba|ogg|oga|opus|mp3|mpga|m4a|mp4|aac|wav)$/i.test(file.name)) { e.target.value = ''; this.error = 'Choose an audio file (MP3, M4A, WAV, OGG or WEBM).'; return; }
                if (file.size > 10 * 1024 * 1024) { e.target.value = ''; this.error = 'The voice note may not be larger than 10 MB.'; return; }
                this.use(file, 0);
            },
            async start() {
                this.error = '';
                if (!this.canRecord()) { this.field().click(); return; }
                let stream;
                try { stream = await navigator.mediaDevices.getUserMedia({ audio: true }); }
                catch (e) { this.error = 'Microphone access was denied. Allow the microphone to record.'; return; }
                if (this.audio) { this.audio.pause(); this.playing = false; }
                const type = ['audio/webm;codecs=opus', 'audio/webm', 'audio/ogg;codecs=opus', 'audio/mp4'].find((t) => MediaRecorder.isTypeSupported(t)) || '';
                this.rec = new MediaRecorder(stream, type ? { mimeType: type } : {});
                this.chunks = [];
                this.rec.ondataavailable = (e) => { if (e.data && e.data.size) this.chunks.push(e.data); };
                this.rec.onstop = () => {
                    stream.getTracks().forEach((t) => t.stop());
                    const mime = (this.rec.mimeType || 'audio/webm').split(';')[0];
                    const ext = mime.includes('ogg') ? 'ogg' : (mime.includes('mp4') ? 'm4a' : 'webm');
                    const file = new File([new Blob(this.chunks, { type: mime })], 'voice-note.' + ext, { type: mime });
                    if (file.size > 10 * 1024 * 1024) { this.error = 'The voice note is larger than 10 MB. Record a shorter one.'; return; }
                    const dt = new DataTransfer();
                    dt.items.add(file);
                    this.field().files = dt.files;
                    this.use(file, this.secs);
                };
                this.rec.start();
                this.recording = true; this.secs = 0;
                this.timer = setInterval(() => { this.secs++; if (this.secs >= 300) this.stop(); }, 1000);
            },
            stop() { clearInterval(this.timer); this.recording = false; if (this.rec && this.rec.state !== 'inactive') this.rec.stop(); },
            remove() {
                if (this.audio) { this.audio.pause(); this.audio = null; }
                if (this.src && this.src.startsWith('blob:')) URL.revokeObjectURL(this.src);
                this.playing = false; this.src = null; this.pos = this.dur = 0; this.field().value = '';
                this.removed = !!saved; // a saved note is cleared on Save Changes
            },
        };
    };
</script>
