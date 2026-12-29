{{--
    Optional voice note inside the job popup (handover entry, pause): a microphone icon button records; then stop,
    play / pause, delete or record again. The recording goes into the form's own file field "voice_note".
    $field: the remark textarea (HTML) the icon sits in; without it the icon stands under $label.
    On HTTP (no microphone) the same icon attaches an audio file. $voiceUrl: the saved note when editing.
    The script (pjwVoice) is in the popup shell, because scripts in a loaded step do not run.
--}}
@php $mic = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 2a3 3 0 0 0-3 3v7a3 3 0 0 0 6 0V5a3 3 0 0 0-3-3Z"/><path d="M19 10v2a7 7 0 0 1-14 0v-2"/><line x1="12" x2="12" y1="19" y2="22"/></svg>'; @endphp
<div class="pjv {{ isset($field) ? 'has-field' : '' }}" x-data="pjwVoice(@js($voiceUrl ?? null))" data-testid="pjw-voice">
    <span class="pjv-label">{{ $label ?? 'Voice Note (optional)' }}</span>
    <div class="pjv-field">
        {!! $field ?? '' !!}
        <button type="button" class="pjv-ico" x-show="!recording && !src" @click="start()" :title="canRecord() ? 'Record voice note (optional)' : 'Add voice note (optional)'" aria-label="Record voice note" data-testid="pjw-voice-mic">{!! $mic !!}</button>
    </div>
    <div class="pjv-box" :class="{ 'is-rec': recording }" x-show="recording || src" style="display:none">
        <template x-if="recording">
            <div class="pjv-line">
                <span class="pjv-dot" aria-hidden="true"></span>
                <span class="pjv-time" x-text="fmt(secs)" aria-live="polite"></span>
                <span class="pjv-hint">Recording&hellip; up to 5 minutes</span>
                <button type="button" class="pjv-btn is-stop" @click="stop()" aria-label="Stop recording" title="Stop" data-testid="pjw-voice-stop"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="6" y="6" width="12" height="12" rx="2"/></svg></button>
            </div>
        </template>
        <template x-if="!recording && src">
            <div class="pjv-line">
                <button type="button" class="pjv-btn is-play" @click="toggle()" :aria-label="playing ? 'Pause' : 'Play'" data-testid="pjw-voice-play">
                    <svg x-show="!playing" viewBox="0 0 24 24" aria-hidden="true"><polygon points="6 3 20 12 6 21 6 3"/></svg>
                    <svg x-show="playing" viewBox="0 0 24 24" aria-hidden="true"><rect x="14" y="4" width="4" height="16" rx="1"/><rect x="6" y="4" width="4" height="16" rx="1"/></svg>
                </button>
                <span class="pjv-track" @click="seek($event)"><i :style="'width:' + pct() + '%'"></i></span>
                <span class="pjv-time" x-text="fmt(pos) + (dur ? ' / ' + fmt(dur) : '')"></span>
                <button type="button" class="pjv-btn is-del" @click="remove()" aria-label="Delete voice note" title="Delete" data-testid="pjw-voice-delete"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 6h18M19 6v14a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V6M8 6V4a2 2 0 0 1 2-2h4a2 2 0 0 1 2 2v2M10 11v6M14 11v6"/></svg></button>
                <button type="button" class="pjv-btn" @click="start()" aria-label="Record again" title="Record again" data-testid="pjw-voice-rerecord"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M3 12a9 9 0 1 0 9-9 9.75 9.75 0 0 0-6.74 2.74L3 8"/><path d="M3 3v5h5"/></svg></button>
            </div>
        </template>
    </div>
    <input type="file" name="voice_note" accept="audio/*,.webm,.weba,.ogg,.oga,.opus,.mp3,.m4a,.aac,.wav" x-ref="voiceFile" @change="attach($event)" hidden data-testid="pjw-voice-file">
    <input type="hidden" name="voice_remove" :value="removed ? 1 : 0">
    <p class="pjv-err" x-show="error" x-text="error" style="display:none" role="alert"></p>
</div>
