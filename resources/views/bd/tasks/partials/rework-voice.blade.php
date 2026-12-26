{{--
    BD rework voice note (optional): tap the microphone to record, stop, play / pause, delete or record again.
    The recording is placed in the form's own file field "voice_note" and sent with Confirm Rework.
    Browsers allow the microphone only on HTTPS or localhost; elsewhere the same button attaches an audio file.
--}}
<style>
    .bdv{margin-top:10px}
    .bdv-box{display:flex;align-items:center;gap:10px;min-height:46px;padding:6px 8px 6px 6px;border:1px solid #E5E5E5;border-radius:24px;background:#fff}
    .bdv-box.is-rec{border-color:#F3B4B2;background:#FFF7F7}
    .bdv-mic{display:inline-flex;align-items:center;gap:8px;height:34px;padding:0 14px 0 10px;border:0;border-radius:17px;background:#171717;color:#fff;font-size:13px;font-weight:700;cursor:pointer}
    .bdv-mic:hover{background:#333}
    .bdv-mic:disabled{opacity:.55;cursor:not-allowed}
    .bdv-btn{flex:0 0 auto;display:inline-flex;align-items:center;justify-content:center;width:34px;height:34px;border:0;border-radius:50%;background:#F1F1F1;color:#171717;cursor:pointer}
    .bdv-btn:hover{background:#E5E5E5}
    .bdv-btn.is-play{background:#171717;color:#fff}
    .bdv-btn.is-stop{background:#E53935;color:#fff}
    .bdv-btn.is-del:hover{color:#E53935}
    .bdv svg{width:17px;height:17px;fill:none;stroke:currentColor;stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
    .bdv-mic svg{width:16px;height:16px}
    .bdv-btn:focus-visible,.bdv-mic:focus-visible{outline:2px solid #171717;outline-offset:2px}
    .bdv-dot{width:10px;height:10px;margin-left:6px;border-radius:50%;background:#E53935;animation:bdvPulse 1s ease-in-out infinite}
    @keyframes bdvPulse{50%{opacity:.35}}
    .bdv-track{position:relative;flex:1 1 auto;min-width:40px;height:6px;border-radius:3px;background:#E5E5E5;cursor:pointer}
    .bdv-track i{position:absolute;left:0;top:0;bottom:0;border-radius:3px;background:#E53935}
    .bdv-time{flex:0 0 auto;font-size:12.5px;font-weight:600;font-variant-numeric:tabular-nums;color:#333}
    .bdv-hint{flex:1 1 auto;font-size:12.5px;color:#737373}
    .bdv-err{margin-top:6px;font-size:12px;font-weight:600;color:#E53935}
    @media (prefers-reduced-motion:reduce){.bdv-dot{animation:none}}
</style>

<div class="bdv" x-data="bdReworkVoice()" data-testid="bd-rework-voice">
    <label class="label" style="display:block">Voice Note (optional)</label>
    <div class="bdv-box" :class="{ 'is-rec': recording }">
        <template x-if="recording">
            <div style="display:flex;align-items:center;gap:10px;width:100%">
                <span class="bdv-dot" aria-hidden="true"></span>
                <span class="bdv-time" x-text="fmt(secs)" aria-live="polite"></span>
                <span class="bdv-hint">Recording&hellip;</span>
                <button type="button" class="bdv-btn is-stop" @click="stop()" aria-label="Stop recording" data-testid="bd-voice-stop">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="6" y="6" width="12" height="12" rx="2"/></svg>
                </button>
            </div>
        </template>
        <template x-if="!recording && src">
            <div style="display:flex;align-items:center;gap:10px;width:100%">
                <button type="button" class="bdv-btn is-play" @click="toggle()" :aria-label="playing ? 'Pause' : 'Play'" data-testid="bd-voice-play">
                    <svg x-show="!playing" viewBox="0 0 24 24" aria-hidden="true"><polygon points="6 3 20 12 6 21 6 3"/></svg>
                    <svg x-show="playing" viewBox="0 0 24 24" aria-hidden="true"><rect x="14" y="4" width="4" height="16" rx="1"/><rect x="6" y="4" width="4" height="16" rx="1"/></svg>
                </button>
                <span class="bdv-track" @click="seek($event)"><i :style="'width:' + pct() + '%'"></i></span>
                <span class="bdv-time" x-text="fmt(pos) + ' / ' + fmt(dur)"></span>
                <button type="button" class="bdv-btn is-del" @click="remove()" aria-label="Delete voice note" data-testid="bd-voice-delete">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M10 11v6M14 11v6"/></svg>
                </button>
                <button type="button" class="bdv-btn" @click="start()" aria-label="Record again" data-testid="bd-voice-rerecord">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/></svg>
                </button>
            </div>
        </template>
        <template x-if="!recording && !src">
            <div style="display:flex;align-items:center;gap:10px;width:100%">
                <button type="button" class="bdv-mic" @click="start()" data-testid="bd-voice-mic">
                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3Z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/><line x1="12" x2="12" y1="19" y2="22"/></svg>
                    <span x-text="canRecord() ? 'Record voice note' : 'Add voice note'">Record voice note</span>
                </button>
                <span class="bdv-hint">Explain the corrections by voice. Up to 5 minutes.</span>
            </div>
        </template>
    </div>
    <input type="file" name="voice_note" accept="audio/*,.webm,.weba,.ogg,.oga,.opus,.mp3,.m4a,.aac,.wav" x-ref="voiceFile" @change="attach($event)" hidden data-testid="bd-voice-file">
    <div class="bdv-err" x-show="error" x-text="error" style="display:none" role="alert"></div>
    @error('voice_note')<div class="bdv-err" role="alert">{{ $message }}</div>@enderror
</div>

@once
<script>
    window.bdReworkVoice = function () {
        return {
            src: null, recording: false, playing: false, error: '',
            secs: 0, pos: 0, dur: 0, timer: null, rec: null, audio: null, chunks: [],
            field: () => null,
            // Keep the form's file field from init(): start() and stop() run from buttons inside x-if
            // templates that are removed while recording, where $refs no longer reaches it.
            init() { const input = this.$refs.voiceFile; this.field = () => input; },
            supported: !!(navigator.mediaDevices && navigator.mediaDevices.getUserMedia && window.MediaRecorder),
            fmt(s) { s = Math.max(0, Math.floor(s || 0)); return Math.floor(s / 60) + ':' + String(s % 60).padStart(2, '0'); },
            pct() { return this.dur ? Math.min(100, (this.pos / this.dur) * 100) : 0; },
            canRecord() { return this.supported && window.isSecureContext; },
            player() {
                if (this.audio && this.audio.dataset.src === this.src) return this.audio;
                if (this.audio) this.audio.pause();
                const a = new Audio(this.src);
                a.dataset.src = this.src;
                a.preload = 'metadata';
                const setDur = () => { if (isFinite(a.duration) && a.duration > 0) this.dur = a.duration; };
                a.addEventListener('loadedmetadata', setDur);
                a.addEventListener('durationchange', setDur);
                a.addEventListener('timeupdate', () => { this.pos = a.currentTime; });
                a.addEventListener('ended', () => { this.playing = false; this.pos = 0; });
                this.audio = a;
                return a;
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
                if (this.src) URL.revokeObjectURL(this.src);
                this.src = URL.createObjectURL(file);
                this.pos = 0;
                this.dur = seconds || 0;
                this.player();
                // A voice note satisfies "comments or voice note": clear that message.
                const comment = this.field() && this.field().form ? this.field().form.querySelector("[name=comment]") : null;
                if (comment && comment.nextElementSibling) comment.nextElementSibling.style.display = "none";
            },
            attach(e) {
                this.error = '';
                const file = e.target.files && e.target.files[0];
                if (!file) return;
                if (!/^audio\//.test(file.type) && !/\.(webm|weba|ogg|oga|opus|mp3|mpga|m4a|mp4|aac|wav)$/i.test(file.name)) {
                    e.target.value = ''; this.error = 'Choose an audio file (MP3, M4A, WAV, OGG or WEBM).'; return;
                }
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
                    const file = new File([new Blob(this.chunks, { type: mime })], 'rework-voice.' + ext, { type: mime });
                    if (file.size > 10 * 1024 * 1024) { this.error = 'The voice note is larger than 10 MB. Record a shorter one.'; return; }
                    // Put the recording into the form's own file field, so Confirm Rework sends it.
                    const dt = new DataTransfer();
                    dt.items.add(file);
                    this.field().files = dt.files;
                    this.use(file, this.secs);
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
                if (this.src) URL.revokeObjectURL(this.src);
                this.playing = false;
                this.src = null;
                this.pos = this.dur = 0;
                this.field().value = '';
            },
        };
    };
</script>
@endonce
