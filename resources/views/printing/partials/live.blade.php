{{-- Keeps the [data-live] part of the page up to date: at once when the bell receives an alert, and every
     30 seconds. Skipped while a popup is open or something is being typed or chosen. --}}
@push('scripts')
<script>
    (() => {
        let busy = false;
        const idle = () => {
            const el = document.activeElement;
            return !document.hidden && !document.querySelector('[data-open="true"]') && !(el && el.closest('[data-live]') && el.matches('input,select,textarea'))
                && !document.querySelector('[data-live] [data-dirty]');
        };
        async function refresh() {
            if (busy || !idle()) return;
            busy = true;
            try {
                const res = await fetch(location.href, { headers: { 'X-Requested-With': 'live' } });
                if (!res.ok || res.redirected) return;
                const next = new DOMParser().parseFromString(await res.text(), 'text/html').querySelector('[data-live]');
                const now = document.querySelector('[data-live]');
                if (next && now && idle() && next.getAttribute('data-live') !== now.getAttribute('data-live')) now.replaceWith(document.importNode(next, true));
            } catch (e) { /* offline: the next round tries again */ } finally { busy = false; }
        }
        window.addEventListener('notification-toast', refresh);
        setInterval(refresh, 30000);
    })();
</script>
@endpush
