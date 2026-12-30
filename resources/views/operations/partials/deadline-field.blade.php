{{-- The chosen deadline and the full-screen calendar it is chosen in. Inside an element with x-data="deadlineField(…)" (js/deadline-field.js). $label: name of the deadline. --}}
<p class="rv-field-title">{{ $label }} <span class="opsr-req-mark" style="color:#C62828">*</span></p>
<button type="button" class="fd-field" x-ref="field" @click="open()" data-testid="deadline-change">
    <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/></svg>
    <span x-text="text()"></span><em>Change</em>
</button>
<template x-teleport="body">
    <div class="fd-full" :class="ready && 'is-ready'" x-show="src" style="display:none" role="dialog" aria-modal="true" aria-label="Select the {{ $label }}">
        <p class="fd-wait" role="status">Opening the calendar…</p>
        <template x-if="src"><iframe :src="src" @load="ready = true; $el.contentWindow.focus()" title="{{ $label }} calendar" data-testid="deadline-frame"></iframe></template>
    </div>
</template>
