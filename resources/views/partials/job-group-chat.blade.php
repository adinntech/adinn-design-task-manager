{{--
    Job Chat panel for the Operational Team, Operational Head, Printing Manager and Printers: the job's one task chat,
    shared with BD and the Designer (App\Services\Operations\JobGroupChatService). Same panel, uploader and @mentions
    as the task chat (partials.task-chat-styles, js/chat-mentions.js). Include it once per page.
      $job  optional Print Job ID: shows the floating chat button for that job (the job page).
    Anywhere else, open it for a job with: window.dispatchEvent(new CustomEvent('job-chat-open', { detail: { job: 'DT-...' } }))
    A link with ?chat=<Print Job ID> (or ?chat=1 on the job page) opens it on load: the mention notification uses that.
--}}
@php
    $jgcConfig = [
        'job' => $job ?? null,
        'show' => route('job-chat.show', '__ID__'),
        'unread' => route('job-chat.unread', '__ID__'),
        'store' => route('job-chat.store', '__ID__'),
        'uploads' => [
            'initiate' => route('job-chat.uploads.initiate'),
            'active' => route('job-chat.uploads.active'),
            'base' => url('/job-chat/uploads'),
        ],
    ];
@endphp
<link rel="stylesheet" href="{{ asset('css/job-group-chat.css') }}?v={{ @filemtime(public_path('css/job-group-chat.css')) }}">
<script src="{{ asset('js/chat-mentions.js') }}?v={{ @filemtime(public_path('js/chat-mentions.js')) }}"></script>
<script src="{{ asset('js/job-group-chat.js') }}?v={{ @filemtime(public_path('js/job-group-chat.js')) }}"></script>
<div class="cb-root jgc-root {{ ($job ?? null) ? 'has-launcher' : '' }}" x-data="jobGroupChat(@js($jgcConfig))"
    x-on:job-chat-open.window="openFor($event.detail || {})" x-on:job-chat-close.window="open = false" x-on:cb-upload-state.window="uploadBusy = $event.detail.busy"
    x-on:adinn-notification.window="onIncoming($event.detail)" data-testid="job-chat">
    @include('partials.task-chat-styles')

    @if($job ?? null)
        <button type="button" class="cb-launch" x-show="!open" @click="openFor({ job: cfg.job })" aria-label="Open Job Chat" title="Job Chat" data-testid="job-chat-launch">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
            <span class="cb-badge" x-show="launcherUnread > 0" x-text="launcherUnread > 99 ? '99+' : launcherUnread" x-cloak data-testid="job-chat-unread"></span>
        </button>
    @endif

    <section class="cb-panel" x-show="open" x-cloak
        x-transition:enter="transition ease-out duration-200" x-transition:enter-start="opacity-0 translate-y-3 scale-95" x-transition:enter-end="opacity-100 translate-y-0 scale-100"
        x-transition:leave="transition ease-in duration-150" x-transition:leave-start="opacity-100 translate-y-0 scale-100" x-transition:leave-end="opacity-0 translate-y-3 scale-95"
        @keydown.escape.window="if (open) { open = false; $event.stopPropagation(); }" aria-label="Job Chat" data-testid="job-chat-panel">
        <header class="cb-head">
            <span class="cb-head-ico"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg></span>
            <div style="min-width:0">
                <div class="cb-title">Job Chat</div>
                <div class="cb-sub" data-testid="job-chat-sub"><span x-text="title"></span><span x-show="loaded"> · <span x-text="count"></span> <span x-text="count === 1 ? 'message' : 'messages'"></span></span></div>
            </div>
            <button type="button" class="cb-min" @click="open = false" aria-label="Minimise chat" title="Minimise">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
            </button>
        </header>

        <div class="cb-tabs" role="tablist" aria-label="Chat sections">
            <button type="button" role="tab" :class="{ 'is-active': chatTab === 'chat' }" @click="chatTab = 'chat'; scroll()">Chat</button>
            <button type="button" role="tab" :class="{ 'is-active': chatTab === 'files' }" @click="chatTab = 'files'">Shared files <span class="cb-tab-count" x-text="files"></span></button>
        </div>

        <div class="cb-filesbody" x-ref="files" x-show="chatTab === 'files'" x-cloak></div>

        <div class="cb-body" x-ref="body" x-show="chatTab === 'chat'" data-testid="job-chat-body">
            <div class="cb-empty" x-show="!loaded && !loadError"><strong>Loading&hellip;</strong></div>
        </div>
        <div class="cb-err jgc-loaderr" x-show="loadError" x-cloak x-text="loadError" role="alert"></div>

        <form class="cb-foot" x-show="chatTab === 'chat' && loaded" x-cloak @submit.prevent="send()" data-testid="job-chat-form">
            <div class="cb-pick">
                <span x-ref="pick"></span>{{-- the file input is created per job by jobGroupChat() --}}
                <div x-ref="uploadList" class="jgc-uploads"></div>
                <div class="mf-notice" x-ref="uploadNotice"></div>
            </div>
            <div class="cb-compose">
                <label class="cb-attach" title="Attach files or images (up to 10 · 350 MB in total)" @click.prevent="pickFiles()" data-testid="job-chat-attach">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m21.44 11.05-9.19 9.19a6 6 0 0 1-8.49-8.49l8.57-8.57A4 4 0 1 1 18 8.84l-8.59 8.57a2 2 0 0 1-2.83-2.83l8.49-8.48"/></svg>
                </label>
                <textarea class="cb-input" x-ref="text" rows="1" maxlength="10000" placeholder="Type a message. Use @ to tag someone" data-testid="job-chat-input"
                    x-on:input="$el.style.height = 'auto'; $el.style.height = Math.min($el.scrollHeight, 110) + 'px'"
                    x-on:keydown.enter="if (!$event.shiftKey) { $event.preventDefault(); $el.form.requestSubmit(); }"></textarea>
                <button type="submit" class="cb-send" :disabled="sending || uploadBusy" :title="uploadBusy ? 'Wait for the upload to finish' : 'Send'" aria-label="Send" data-testid="job-chat-send">
                    <svg x-show="!sending" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m22 2-7 20-4-9-9-4Z"/><path d="M22 2 11 13"/></svg>
                    <span x-show="sending" class="btn-spinner"></span>
                </button>
            </div>
            <div class="cb-err" x-show="error" x-text="error" role="alert" data-testid="job-chat-error"></div>
            <div class="cb-note">Everyone in this job reads every message · tag people to notify them · files up to 350 MB in total</div>
        </form>
    </section>
</div>
@unless($job ?? null)
{{-- Above the calendar's job popup: the panel goes straight under <body>, out of the page's own layers. --}}
<script>(function (s) { var r = s.previousElementSibling; if (r && r.classList.contains('jgc-root')) { r.classList.add('is-floating'); document.body.appendChild(r); } })(document.currentScript);</script>
@endunless
