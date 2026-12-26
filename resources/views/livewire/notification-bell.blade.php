@php $opsLook = (auth()->user()->role ?? null) === 'operations'; @endphp
<div class="notif-bell-wrap{{ $opsLook ? ' is-ops' : '' }}" x-data="{ open: false }" @click.outside="open = false" @keydown.escape.window="open = false" wire:poll.20s="$refresh">
    <button type="button" class="notif-bell-btn{{ $unreadCount > 0 ? ' is-shaking' : '' }}{{ $opsLook && $unreadCount > 0 ? ' has-unread' : '' }}" @click="open = !open" :class="{ 'is-open': open }" :aria-expanded="open" aria-haspopup="true" aria-label="Notifications" @if($opsLook) data-testid="ops-bell" @endif>
        @if($opsLook)<svg class="notif-bell-ico" viewBox="0 0 24 24" aria-hidden="true"><path d="M10.268 21a2 2 0 0 0 3.464 0"/><path d="M3.262 15.326A1 1 0 0 0 4 17h16a1 1 0 0 0 .74-1.673C19.41 13.956 18 12.499 18 8A6 6 0 0 0 6 8c0 4.499-1.411 5.956-2.738 7.326"/></svg>@else🔔@endif
        @if($unreadCount > 0)
            <span class="notif-badge">{{ $unreadCount > 99 ? '99+' : $unreadCount }}</span>
        @endif
    </button>

    <div class="notif-dropdown" x-show="open" x-cloak x-transition.opacity.duration.120ms>
        <div class="notif-dropdown-head">
            <span class="notif-dropdown-title">Notifications @if($opsLook && $unreadCount > 0)<span class="notif-head-count">{{ $unreadCount > 99 ? '99+' : $unreadCount }} new</span>@endif</span>
            <button type="button" class="notif-mark-all" wire:click="markAllAsRead" @disabled($unreadCount === 0)>Mark all as read</button>
        </div>

        <div class="notif-list">
            @forelse($notifications as $n)
                <div class="notif-item {{ $n['read'] ? '' : 'is-unread' }}" wire:key="notif-{{ $n['id'] }}">
                    <button type="button" class="notif-item-open" wire:click="openNotification('{{ $n['id'] }}')">
                        <div class="notif-item-top">
                            @if($opsLook)<span class="notif-item-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M10.268 21a2 2 0 0 0 3.464 0"/><path d="M3.262 15.326A1 1 0 0 0 4 17h16a1 1 0 0 0 .74-1.673C19.41 13.956 18 12.499 18 8A6 6 0 0 0 6 8c0 4.499-1.411 5.956-2.738 7.326"/></svg></span>@endif
                            @if(! $n['read'])<span class="notif-dot"></span>@endif
                            <span class="notif-item-title">{{ $n['title'] }}</span>
                        </div>
                        @if($n['message'])
                            <div class="notif-item-message">{{ $n['message'] }}</div>
                        @endif
                        <div class="notif-item-meta">
                            @if($n['task_ref'])<span>{{ $n['task_ref'] }}</span>@endif
                            <span>{{ $n['created_at'] }}</span>
                        </div>
                    </button>
                    @if(! $n['read'])
                        <button type="button" class="notif-item-read-btn" wire:click="markAsRead('{{ $n['id'] }}')" title="Mark as read" aria-label="Mark as read">@if($opsLook)<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 6 9 17l-5-5"/></svg>@else✓@endif</button>
                    @endif
                </div>
            @empty
                <div class="notif-empty">@if($opsLook)<span class="notif-empty-ico" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M10.268 21a2 2 0 0 0 3.464 0"/><path d="M3.262 15.326A1 1 0 0 0 4 17h16a1 1 0 0 0 .74-1.673C19.41 13.956 18 12.499 18 8A6 6 0 0 0 6 8c0 4.499-1.411 5.956-2.738 7.326"/></svg></span><strong>You're all caught up</strong>@endif No new notifications</div>
            @endforelse
        </div>
    </div>
</div>

@once
    @push('scripts')
    <script>
    document.addEventListener('livewire:init', () => {
        let audioCtx = null;
        const getAudioCtx = () => {
            if (!audioCtx) {
                try { audioCtx = new (window.AudioContext || window.webkitAudioContext)(); } catch (e) { return null; }
            }
            return audioCtx;
        };
        document.addEventListener('click', () => {
            const ctx = getAudioCtx();
            if (ctx && ctx.state === 'suspended') { ctx.resume().catch(() => {}); }
        }, { passive: true });

        const playBeep = () => {
            try {
                const ctx = getAudioCtx();
                if (!ctx || ctx.state === 'suspended') return;
                const osc = ctx.createOscillator();
                const gain = ctx.createGain();
                osc.type = 'sine';
                osc.frequency.value = 880;
                gain.gain.setValueAtTime(0.0001, ctx.currentTime);
                gain.gain.exponentialRampToValueAtTime(0.15, ctx.currentTime + 0.01);
                gain.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + 0.28);
                osc.connect(gain).connect(ctx.destination);
                osc.start();
                osc.stop(ctx.currentTime + 0.3);
            } catch (e) { /* autoplay blocked or unsupported: fail silently */ }
        };

        // In-app sound must fire only for a genuinely NEW notification — never
        // on refresh, render, dropdown-open, or a WebSocket reconnect. A
        // localStorage "seen" set is the source of truth for what this browser
        // has already heard, independent of Livewire's re-render cadence.
        const seenKey = 'adinn_notif_seen_ids';
        const getSeen = () => {
            try { return new Set(JSON.parse(localStorage.getItem(seenKey) || '[]')); } catch (e) { return new Set(); }
        };
        const saveSeen = (set) => {
            try { localStorage.setItem(seenKey, JSON.stringify(Array.from(set).slice(-200))); } catch (e) { /* storage unavailable */ }
        };

        let seen = getSeen();
        let initialized = false;

        Livewire.on('notifications-updated', (data) => {
            const list = (data && data.items) || [];
            const newOnes = list.filter(n => !seen.has(n.id));

            if (!initialized) {
                // First tick after a page load only records the current unread
                // set as "known" — it must never replay existing history as if
                // it just arrived.
                list.forEach(n => seen.add(n.id));
                saveSeen(seen);
                initialized = true;
                // On-screen popup (pages that opt in, e.g. the Operational Team): alerts this browser has
                // not shown yet, such as a submission that arrived while the user was signed out.
                if (newOnes.length) window.dispatchEvent(new CustomEvent('notification-toast', { detail: { items: newOnes } }));
                return;
            }

            if (newOnes.length === 0) return;

            newOnes.forEach(n => seen.add(n.id));
            saveSeen(seen);

            playBeep();
            window.dispatchEvent(new CustomEvent('notification-toast', { detail: { items: newOnes } }));
        });

        Livewire.on('notification-open-url', (data) => {
            if (!data || !data.url) return;

            // Opening a notification for the page already on screen must still
            // show fresh data: a same-URL (or hash-only) assignment does not
            // reload, so force it.
            var target = new URL(data.url, window.location.href);
            var here = new URL(window.location.href);
            if (target.origin === here.origin && target.pathname === here.pathname && target.search === here.search) {
                if (target.hash) { window.location.hash = target.hash; }
                window.location.reload();
                return;
            }

            window.location.href = data.url;
        });
    });
    </script>
    @endpush
@endonce
