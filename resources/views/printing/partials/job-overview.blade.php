{{--
    Printing Manager: the Job Overview inside the job popup on the Printing calendar.
    Order: Overview -> Print Details -> Attachments -> Job Timeline -> Allocate Machine. No tabs.
    Every value is the job's own record; "—" when nothing was recorded. Allocate Machine opens the
    allocation steps inside the same popup (data-pop); Preview shows the file inside the popup.
--}}
@php
    $dash = html_entity_decode('&mdash;', ENT_QUOTES, 'UTF-8');
    $size = function (?int $bytes) {
        if (! $bytes) { return null; }
        foreach (['B', 'KB', 'MB', 'GB'] as $i => $u) { if ($bytes < 1024 ** ($i + 1) || $u === 'GB') { return round($bytes / 1024 ** $i, $i ? 1 : 0).' '.$u; } }
    };
    $priority = strtolower((string) $task->priority);
    // Same values as the Overview of the Printing job page; Print File Deadline is the job's Flex Ready Deadline record (not the Campaign Date).
    $fields = [
        'Client Name' => $row['client'] ?? $task->party_name,
        'Task Name' => $row['task_name'] ?? $task->task_name,
        'Media Type' => $row['media_type_label'] ?? null,
        'Material' => $row['material'] ?? null,
        'Height' => $all['Height'] ?? null,
        'Width' => $all['Width'] ?? null,
        'Total Sq. Ft.' => $row['sq_ft'] ?? null,
        'Print Type' => $all['Print Type'] ?? null,
        'Quantity' => $all['Quantity'] ?? null,
        'Vertical' => $all['Vertical'] ?? null,
        'Designer Name' => $all['Designer Name'] ?? $task->designer?->name,
        'Contact Person' => $all['Contact Person'] ?? null,
        'Contact Number' => $all['Contact Number'] ?? null,
        'Print File Deadline' => $task->flex_ready_deadline_at?->format('d M Y, h:i A'),
        'Allocated Machine' => $inHouse ? ($allocation ? $allocation->machineName() : 'Not Allocated') : null,
    ];
    $canAllocate = $allocateUrl && $blockers === [];
    $verified = $journey[0] ?? null;
    $stateLabel = ['done' => 'Completed', 'current' => 'Current stage', 'partial' => 'Partially collected', 'hold' => 'On Hold', 'rejected' => 'Rejected', 'pending' => 'Awaiting'];
    $attachCount = count($fileRows) + count($links);
@endphp
<div class="pjm pjo" x-data="{ pv: null, zoom: 1, copied: null,
        view(f) { this.pv = f; this.zoom = 1; this.$nextTick(() => { const b = this.$refs.pvBack; if (b) b.focus({ preventScroll: true }); }); },
        copy(url, i) { const done = () => { this.copied = i; setTimeout(() => { if (this.copied === i) this.copied = null; }, 1600); }; if (navigator.clipboard && window.isSecureContext) { navigator.clipboard.writeText(url).then(done); } else { const t = document.createElement('textarea'); t.value = url; document.body.appendChild(t); t.select(); try { document.execCommand('copy'); done(); } catch (e) {} t.remove(); } } }" data-testid="pjm">
    <header class="pjm-head">
        <div class="pjm-title">
            <p class="pjm-id" data-testid="pjm-print-id">{{ $row['print_id'] }} &middot; {{ $task->task_id }}</p>
            <h2 id="pjmTitle">{{ $task->task_name }}</h2>
            <div class="pjm-badges">
                <span class="pjm-badge pjm-{{ $status['tone'] }}" data-testid="pjm-status"><i aria-hidden="true"></i>{{ $status['label'] }}</span>
                <span class="pjm-badge {{ $inHouse ? 'pjm-route-in' : 'pjm-route-out' }}" data-testid="pjm-route">{{ $inHouse ? 'In-house' : 'Outsource' }}</span>
                @if($priority !== '')<span class="pjm-badge {{ in_array($priority, ['high', 'urgent'], true) ? 'pjm-prio-high' : 'pjm-prio' }}" data-testid="pjm-priority">{{ ucfirst($priority) }} Priority</span>@endif
            </div>
        </div>
        <div class="pjm-head-act">
            {{-- Job Chat of this job only (partials.job-group-chat), opened on the right of this popup. A Printing Operator gets it once a machine is allocated. --}}
            @unless(($operator ?? false) && ! $allocation)
            <button type="button" class="jgc-open-btn pjo-chat-btn" x-data="{ n: 0, on: window.jobChatDocked === @js($task->task_id) }" :class="{ 'is-on': on }" :aria-pressed="on ? 'true' : 'false'"
                    x-init="window.jobChatUnread && window.jobChatUnread(@js($task->task_id)).then((v) => n = v)" @job-chat-read.window="if ($event.detail.job === @js($task->task_id)) n = 0"
                    @job-chat-docked.window="if ($event.detail.dock === 'pjm') on = $event.detail.open && $event.detail.job === @js($task->task_id)"
                    @click="on ? $dispatch('job-chat-close') : $dispatch('job-chat-open', { job: @js($task->task_id), title: @js((string) $task->task_name), dock: 'pjm' })"
                    aria-label="Job Chat of {{ $task->task_id }}" title="Job Chat" data-testid="pjo-chat">
                <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg><span x-text="on ? 'Close Chat' : 'Chat'">Chat</span>
                <span class="jgc-count" x-show="n > 0" x-text="n > 99 ? '99+' : n" x-cloak data-testid="pjo-chat-unread"></span>
            </button>
            @endunless
            <button type="button" class="pjm-x" @click="$dispatch('pjm-close')" aria-label="Close" data-testid="pjm-close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg></button>
        </div>
    </header>
    <nav class="pjf-bar" aria-label="Back"><button type="button" class="pjf-back" @click="$dispatch('pjm-back')" data-testid="pjo-back"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg><span x-text="typeof backLabel === 'function' ? backLabel() : 'Back to Calendar'">Back to Calendar</span></button></nav>

    <div class="pjm-body pjo-body">
        {{-- 1. Job Overview --}}
        <section class="pjo-sec" data-testid="pjo-overview">
            <h3 class="pjo-h">Job Overview</h3>
            <dl class="pjo-grid">
                @foreach($fields as $label => $value)<div class="pjo-kv {{ $label === 'Allocated Machine' ? ($allocation ? 'is-machine' : 'is-none') : '' }}" data-testid="pjo-field"><dt>{{ $label }}</dt><dd>{{ filled($value) ? $value : $dash }}</dd></div>@endforeach
            </dl>
        </section>

        {{-- 2. Print Details (extracted from the final printing file in the Designer module) --}}
        <section class="pjo-sec" data-testid="pjo-print-details">
            @if($plan['rows'] !== [])
                @include('printing.partials.print-rows', ['rows' => $plan['rows']])
            @else
                <h3 class="pjo-h">Print Details <span class="bda-count">0</span></h3>
                <p class="pjm-empty">No print details were extracted from the printing file.</p>
            @endif
        </section>

        {{-- 3. Attachments: Print File, then WeTransfer link --}}
        <section class="pjo-sec" data-testid="pjo-attachments">
            <h3 class="pjo-h">Attachments <span class="bda-count">{{ $attachCount }}</span></h3>
            <div class="pjo-cards">
                @forelse($fileRows as $f)
                    <article class="pjo-card" data-testid="pjo-file">
                        <span class="pjm-file-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8z"/><path d="M14 3v5h5"/></svg><em>{{ $f['type'] }}</em></span>
                        <div class="pjo-card-main">
                            <small class="pjo-card-kind">Print File</small>
                            <b title="{{ $f['name'] }}">{{ $f['name'] }}</b>
                            <small>Version {{ $f['version'] }} &middot; {{ $size($f['size']) ?? 'Size not recorded' }} &middot; Last updated {{ $f['updated'] ?? $dash }}</small>
                            <small class="pjo-verified {{ $verified && $verified['state'] === 'done' ? 'is-ok' : '' }}" data-testid="pjo-file-verified">
                                @if($verified && $verified['state'] === 'done')
                                    <svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>Verified by {{ $verified['by'] ?? $dash }} (Operational Team) &middot; {{ $verified['at'] }}
                                @else
                                    Verification not recorded
                                @endif
                            </small>
                        </div>
                        <div class="pjo-card-act">
                            <button type="button" class="pjm-btn" @click="view(@js(['name' => $f['name'], 'kind' => $f['preview_kind'], 'url' => $f['preview'], 'download' => $f['download']]))" data-testid="pjo-preview">Preview</button>
                            <a class="pjm-btn pjm-btn-dark" href="{{ $f['download'] }}" download data-testid="pjo-download">Download</a>
                        </div>
                    </article>
                @empty
                    <article class="pjo-card is-empty" data-testid="pjo-file"><div class="pjo-card-main"><small class="pjo-card-kind">Print File</small><b>No printing file confirmed by the Operational Team.</b></div></article>
                @endforelse
                @forelse($links as $i => $url)
                    <article class="pjo-card" data-testid="pjo-link">
                        <span class="pjm-file-ico pjo-link-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/></svg></span>
                        <div class="pjo-card-main">
                            <small class="pjo-card-kind">WeTransfer Link</small>
                            <b class="pjo-url" title="{{ $url }}">{{ $url }}</b>
                        </div>
                        <div class="pjo-card-act">
                            <a class="pjm-btn" href="{{ $url }}" target="_blank" rel="noopener noreferrer">Open Link</a>
                            <button type="button" class="pjm-btn pjm-btn-dark" @click="copy(@js($url), {{ $i }})" x-text="copied === {{ $i }} ? 'Copied' : 'Copy Link'" data-testid="pjm-copy">Copy Link</button>
                        </div>
                    </article>
                @empty
                    <article class="pjo-card is-empty" data-testid="pjo-link"><div class="pjo-card-main"><small class="pjo-card-kind">WeTransfer Link</small><b>WeTransfer link not available</b></div></article>
                @endforelse
            </div>
        </section>

        {{-- 4. Job Timeline --}}
        @if($journey !== [])
            <section class="pjo-sec" data-testid="pjo-timeline">
                <h3 class="pjo-h">Job Timeline</h3>
                <ol class="pjo-steps">
                    @foreach($journey as $s)
                        <li class="pjo-step is-{{ $s['state'] }}" data-testid="pjo-step" data-state="{{ $s['state'] }}">
                            <span class="pjo-dot" aria-hidden="true">@if($s['state'] === 'done')<svg viewBox="0 0 24 24"><path d="M20 6 9 17l-5-5"/></svg>@endif</span>
                            <div>
                                <b>{{ $s['label'] }}</b>
                                <em>{{ $s['role'] }}</em>
                                @if($s['by'] || $s['at'])
                                    <small>{{ implode(' · ', array_filter([$s['by'], $s['at']])) }}</small>
                                @else
                                    <small class="is-wait">Awaiting</small>
                                @endif
                                @if($s['detail'])<small class="pjo-step-detail">{{ $s['detail'] }}</small>@endif
                                <span class="pjo-step-tag">{{ $stateLabel[$s['state']] }}</span>
                            </div>
                        </li>
                    @endforeach
                </ol>
            </section>
        @endif

        {{-- 5. Printing Operator: Printing (Start / Pause / Resume / Complete / Collection open inside this popup). Printing Manager: Allocate Machine. --}}
        @if(($operator ?? false) && ! $allocation)
        {{-- Printing Operator, no machine yet: the job is shown read only; printing opens once it is allocated. --}}
        <section class="pjo-sec pjo-work" data-testid="pjo-work">
            <p class="pjm-empty" data-testid="pjo-wait">Waiting for the Printing Manager to allocate a machine. You can view the job; printing opens here once a machine is allocated.</p>
        </section>
        @elseif($operator ?? false)
            @include('printing.operator.popup.work')
        @else
        <section class="pjo-sec pjo-allocate" data-testid="pjo-allocate">
            @if(! $inHouse)
                <p class="pjm-empty">Outsource job: printed by the vendor, no in-house machine.</p>
            @elseif($allocation)
                <span class="pjo-alloc-btn is-off" aria-disabled="true" data-testid="pjm-allocated">Machine Allocated</span>
                <p class="pjo-note">{{ $allocation->machineName() }}{{ $allocation->passesLabel() ? ' · '.$allocation->passesLabel() : '' }}{{ $allocatedBy ? ' · by '.$allocatedBy : '' }}</p>
            @else
                {{-- No machine yet: allocate it, or move the job to Outsource (PrintingWorkflowService::routeToOutsource). --}}
                <div class="pjo-alloc-row">
                    @if($canAllocate)
                        <a class="pjo-alloc-btn" href="{{ $allocateUrl }}" data-pop data-testid="pjm-allocate">Allocate Machine</a>
                    @else
                        <span class="pjo-alloc-btn is-off" aria-disabled="true" data-testid="pjm-allocate-off">Allocate Machine</span>
                    @endif
                    @if($allocateUrl)<a class="pjm-btn pjo-out-btn" href="{{ route('printing.allocation.outsource', $task->task_id) }}" data-pop data-testid="pjm-outsource">Move to Outsource</a>@endif
                </div>
                @unless($canAllocate)<ul class="pjo-blockers" data-testid="pjm-alloc-blocked">@foreach($blockers as $b)<li>{{ $b }}</li>@endforeach</ul>@endunless
            @endif
        </section>
        @endif

        {{-- No Pipeline History here: the Printing Manager and Printers see the overview, print details and their own steps only. --}}
    </div>
    {{-- Job Chat: the Chat button is in the header (top right); the chat opens on the right of this popup. --}}


    {{-- Print file preview inside the popup (never a download) --}}
    <div class="pjo-pv" x-show="pv" x-cloak x-transition.opacity.duration.150ms role="region" aria-label="Print file preview" data-testid="pjo-pv">
        <template x-if="pv">
            <div class="pjo-pv-in">
                <div class="pjo-pv-bar">
                    <button type="button" class="pjf-back" x-ref="pvBack" @click="pv = null" data-testid="pjo-pv-back"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="m15 6-6 6 6 6"/></svg>Back to Job Overview</button>
                    <b class="pjo-pv-name" x-text="pv.name"></b>
                    <div class="pjo-pv-act">
                        <template x-if="pv.kind === 'image'">
                            <span class="pjo-pv-zoom">
                                <button type="button" class="pjm-btn" @click="zoom = Math.max(0.25, +(zoom - 0.25).toFixed(2))" :disabled="zoom <= 0.25" aria-label="Zoom out" data-testid="pjo-zoom-out">&minus;</button>
                                <span x-text="Math.round(zoom * 100) + '%'" data-testid="pjo-zoom"></span>
                                <button type="button" class="pjm-btn" @click="zoom = Math.min(4, +(zoom + 0.25).toFixed(2))" :disabled="zoom >= 4" aria-label="Zoom in" data-testid="pjo-zoom-in">+</button>
                                <button type="button" class="pjm-btn" @click="zoom = 1">Fit</button>
                            </span>
                        </template>
                        <a class="pjm-btn pjm-btn-dark" :href="pv.download" download data-testid="pjo-pv-download">Download</a>
                    </div>
                </div>
                <div class="pjo-pv-body">
                    {{-- PDF: the browser's own PDF viewer (page navigation and zoom in its toolbar) --}}
                    <template x-if="pv.kind === 'pdf'"><iframe class="pjo-pv-pdf" :src="pv.url + '#toolbar=1&navpanes=0&view=FitH'" :title="'Preview of ' + pv.name" data-testid="pjo-pv-pdf"></iframe></template>
                    <template x-if="pv.kind === 'image'"><div class="pjo-pv-img" :class="zoom > 1 && 'is-zoomed'"><img :src="pv.url" :alt="pv.name" :style="'width:' + (zoom * 100) + '%'" data-testid="pjo-pv-img"></div></template>
                    <template x-if="! pv.kind"><div class="pjo-pv-none" data-testid="pjo-pv-none"><b>Preview unavailable</b><p>This file type cannot be shown in the browser. Download it to open it.</p><a class="pjm-btn pjm-btn-dark" :href="pv.download" download>Download</a></div></template>
                </div>
            </div>
        </template>
    </div>
</div>
