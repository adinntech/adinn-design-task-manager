@extends('layouts.app')
@section('title', $task->task_id.' - Job Review')
@section('workspace-title', 'Job Review')
@section('ops-crumbs')
    <a href="{{ route('operations.submissions.index') }}">Submission Job</a>
    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6"/></svg>
    <span aria-current="page">Review</span>
@endsection
@section('workspace-subtitle', 'Operational Team')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/operations.css') }}?v={{ @filemtime(public_path('css/operations.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/operations-review.css') }}?v={{ @filemtime(public_path('css/operations-review.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/operations-job-review.css') }}?v={{ @filemtime(public_path('css/operations-job-review.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/operations-review-page.css') }}?v={{ @filemtime(public_path('css/operations-review-page.css')) }}">
    <link rel="stylesheet" href="{{ asset('css/bd-attachments.css') }}?v={{ @filemtime(public_path('css/bd-attachments.css')) }}">
@endpush

@section('topbar-center')
    <form class="ops-global-search" role="search" action="{{ route('operations.submissions.index') }}" method="GET">
        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
        <input type="search" name="search" placeholder="Search by Task ID, Print ID, Zoho Project Number or Client..." aria-label="Search by Task ID, Print ID, Zoho Project Number or Client" maxlength="100" autocomplete="off">
    </form>
@endsection

@section('content')
<script>
    /*
     * Job Review page state (Alpine, on the Livewire root): the active tab (switched in the browser, so
     * unsaved review input is never lost by changing tabs), the open popup and the unsaved-changes
     * guard for stage changes, links and page unload.
     */
    window.opsReview = function (initialTab, initialModal, initialPane) {
        return {
            tab: initialTab,
            // Overview tab: 'details' (the job as submitted) or 'review' (the checklist, shown as the Review tab).
            pane: initialPane || 'details',
            dirty: false,
            dialog: false,
            modal: initialModal || null,
            pending: null,
            toast: '',
            toastBad: false,
            toastTimer: null,
            init() {
                window.addEventListener('beforeunload', (e) => { if (this.dirty) { e.preventDefault(); e.returnValue = ''; } });
                document.addEventListener('click', (e) => {
                    const a = e.target.closest('a[href]');
                    if (!a || !this.dirty || a.target === '_blank' || a.hasAttribute('download') || a.closest('[data-review-safe]') || a.getAttribute('href').startsWith('#')) return;
                    e.preventDefault();
                    this.ask(() => { window.location.href = a.href; });
                }, true);
            },
            showTab(t) {
                this.tab = t;
                const url = new URL(window.location.href);
                t === 'overview' ? url.searchParams.delete('tab') : url.searchParams.set('tab', t);
                history.replaceState(history.state, '', url);
                // History is built on the server when its tab is opened; other tabs switch in the browser.
                this.$wire.$set('tab', t, t === 'history');
            },
            guard(fn) { if (this.dirty) { this.ask(fn); } else { fn(); } },
            ask(fn) { this.pending = fn; this.dialog = true; this.$nextTick(() => this.$refs.stayBtn && this.$refs.stayBtn.focus()); },
            stay() { this.dialog = false; this.pending = null; },
            leave() { const fn = this.pending; this.dialog = false; this.pending = null; this.dirty = false; if (fn) fn(); },
            saved(label, ok) {
                this.dirty = false;
                this.toastBad = !ok;
                this.toast = (label || 'Stage') + (ok ? ': completed, all items Passed.' : ': completed with failed items. Remarks saved.');
                clearTimeout(this.toastTimer);
                this.toastTimer = setTimeout(() => { this.toast = ''; }, 3600);
            },
        };
    };

    /*
     * One review stage. Each item is marked with a tick (passed) or a cross (failed); an unmarked item
     * stays empty. Each mark is saved at once ($wire.setItem). Crossing an item adds its reason to the
     * Correction reasons; ticking it removes that reason. While an item is crossed, any reason of the
     * stage can be added or removed ($wire.setReasons); removing a reason never changes a result or the
     * remark requirement. The server validates the same rules when the stage is completed.
     */
    window.opsStage = function (results, reasonMap, reasonLabels, selected, remark, editable, othersVerified, othersFailed) {
        return {
            results: results,
            reasonMap: reasonMap,
            reasonLabels: reasonLabels,
            selected: selected || [],
            remark: remark || '',
            editable: editable,
            othersVerified: othersVerified,
            othersFailed: othersFailed,
            open: false,
            touched: false,
            total() { return Object.keys(this.results).length; },
            checkedCount() { return Object.values(this.results).filter((s) => s === 'passed' || s === 'failed').length; },
            failedCount() { return Object.values(this.results).filter((s) => s === 'failed').length; },
            autoReasons() { return Object.keys(this.results).filter((k) => this.results[k] === 'failed' && this.reasonMap[k]).map((k) => this.reasonMap[k]); },
            isAuto(key) { return this.autoReasons().includes(key); },
            order(keys) { const set = new Set(keys); return Object.keys(this.reasonLabels).filter((k) => set.has(k)); },
            sync() {
                // Reasons are kept only while an item is crossed.
                this.selected = this.failedCount() ? this.order(this.selected) : [];
            },
            toggle(key) {
                if (!this.editable || !this.failedCount()) return;
                const before = this.selected;
                this.selected = this.order(this.selected.includes(key) ? this.selected.filter((k) => k !== key) : [...this.selected, key]);
                this.$wire.setReasons(this.selected).catch(() => { this.selected = before; });
            },
            remarkMissing() { return this.failedCount() > 0 && this.remark.trim() === ''; },
            canNext() { return this.checkedCount() === this.total() && !this.remarkMissing(); },
            canApprove() { return this.checkedCount() === this.total() && this.failedCount() === 0 && this.othersVerified; },
            canCorrect() { return this.failedCount() > 0 || this.othersFailed; },
            set(item, status) {
                if (!this.editable || this.results[item] === status) return;
                const before = { ...this.results };
                const beforeSel = this.selected;
                const reason = this.reasonMap[item];
                this.results = { ...this.results, [item]: status };
                if (status === 'passed' && reason) this.selected = this.selected.filter((k) => k !== reason);
                if (status === 'failed' && reason && !this.selected.includes(reason)) this.selected = [...this.selected, reason];
                this.sync();
                this.$wire.setItem(item, status).catch(() => { this.results = before; this.selected = beforeSel; });
            },
        };
    };

    /*
     * Voice note of a review stage, like a chat voice message: tap the microphone to record, stop, play /
     * pause with the duration, delete, or record again. The recording is uploaded to the Livewire property
     * stageVoice and stored against the stage at once; Delete removes it on the server. Browsers allow the
     * microphone only on HTTPS or localhost.
     */
    window.opsVoice = function (savedUrl, editable) {
        return {
            src: savedUrl,
            editable: editable,
            recording: false,
            uploading: false,
            playing: false,
            error: '',
            secs: 0,
            pos: 0,
            dur: 0,
            timer: null,
            rec: null,
            audio: null,
            chunks: [],
            supported: !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia && window.MediaRecorder),
            fmt(s) { s = Math.max(0, Math.floor(s || 0)); return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0'); },
            pct() { return this.dur ? Math.min(100, (this.pos / this.dur) * 100) : 0; },
            player() {
                if (this.audio && this.audio.dataset.src === this.src) return this.audio;
                if (this.audio) this.audio.pause();
                const a = new Audio(this.src);
                a.dataset.src = this.src;
                a.preload = 'metadata';
                a.addEventListener('loadedmetadata', () => { if (isFinite(a.duration)) this.dur = a.duration; });
                a.addEventListener('durationchange', () => { if (isFinite(a.duration)) this.dur = a.duration; });
                a.addEventListener('timeupdate', () => { this.pos = a.currentTime; });
                a.addEventListener('ended', () => { this.playing = false; this.pos = 0; });
                this.audio = a;
                return a;
            },
            wireId: null,
            init() { this.wireId = this.$root.closest('[wire\\:id]')?.getAttribute('wire:id') || null; if (this.src) this.player(); },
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
            // Live recording needs a secure page (HTTPS or localhost); on plain HTTP the browser hides the
            // microphone, so the same button attaches a voice note instead (phones open their voice recorder).
            canRecord() { return this.supported && window.isSecureContext; },
            pick() { this.error = ''; if (this.editable && this.$refs.voiceFile) { this.$refs.voiceFile.value = ''; this.$refs.voiceFile.click(); } },
            attach(e) {
                const file = e.target.files && e.target.files[0];
                if (!file) return;
                if (!/^audio\//.test(file.type) && !/\.(webm|weba|ogg|oga|opus|mp3|mpga|m4a|mp4|aac|wav)$/i.test(file.name)) { this.error = 'Choose an audio file (MP3, M4A, WAV, OGG or WEBM).'; return; }
                if (file.size > 10 * 1024 * 1024) { this.error = 'The voice note may not be larger than 10 MB.'; return; }
                if (this.audio) { this.audio.pause(); this.audio = null; this.playing = false; }
                this.src = URL.createObjectURL(file);
                this.pos = this.dur = 0;
                this.player();
                this.uploading = true;
                const wire = this.wireId && window.Livewire ? window.Livewire.find(this.wireId) : null;
                const failed = () => { this.uploading = false; this.src = null; this.error = 'The voice note could not be saved. Try again.'; };
                if (!wire) { failed(); return; }
                try { wire.upload('stageVoice', file, () => { this.uploading = false; }, failed); } catch (err) { failed(); }
            },
            async start() {
                this.error = '';
                if (!this.editable) return;
                if (!this.canRecord()) { this.pick(); return; }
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
                    const blob = new Blob(this.chunks, { type: mime });
                    const recorded = this.secs;
                    this.src = URL.createObjectURL(blob);
                    this.pos = 0;
                    this.dur = recorded;
                    this.player();
                    this.uploading = true;
                    // Upload through the component found in init(): start() runs from the mic button, which the
                    // x-if template removes while recording, so $wire resolved from it no longer reaches the component.
                    const wire = this.wireId && window.Livewire ? window.Livewire.find(this.wireId) : null;
                    const failed = () => { this.uploading = false; this.src = null; this.error = 'The voice note could not be saved. Record again.'; };
                    if (!wire) { failed(); return; }
                    try {
                        wire.upload('stageVoice', new File([blob], 'stage-voice.' + ext, { type: mime }), () => { this.uploading = false; }, failed);
                    } catch (e) { failed(); }
                };
                this.rec.start();
                this.recording = true;
                this.secs = 0;
                this.timer = setInterval(() => { this.secs++; if (this.secs >= 300) this.stop(); }, 1000);
            },
            stop() {
                clearInterval(this.timer);
                this.recording = false;
                if (this.rec && this.rec.state !== 'inactive') this.rec.stop();
            },
            remove() {
                if (this.audio) { this.audio.pause(); this.audio = null; }
                this.playing = false;
                this.src = null;
                this.pos = this.dur = 0;
                (this.wireId && window.Livewire ? window.Livewire.find(this.wireId) : this.$wire).deleteVoice();
            },
        };
    };
</script>
<script src="{{ asset('js/deadline-field.js') }}?v={{ @filemtime(public_path('js/deadline-field.js')) }}"></script>
<div class="ops opsr">
    <livewire:operations.submission-review :task-id="$task->id" />
</div>
@endsection
