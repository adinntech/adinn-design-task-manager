/* A deadline chosen in the full calendar (operations/partials/deadline-field.blade.php). The calendar opens in a frame over the
   page and answers with a message (js/calendar-pick.js). url: the calendar; params(): what it needs to know now; get / set: the value. */
window.deadlineField = ({ url, params, get, set }) => ({
    src: '', ready: false,
    open() {
        const to = new URL(url, location.href), at = get();
        Object.entries(params()).forEach(([k, v]) => { if (v) to.searchParams.set(k, v); });
        if (at) to.searchParams.set('at', at);
        this.ready = false;
        this.src = to.href;
    },
    close() { this.src = ''; },
    escape(e) { if (this.src) { e.stopImmediatePropagation(); this.close(); } },
    done(e) {
        const frame = document.querySelector('[data-testid=deadline-frame]');
        if (! this.src || ! frame || e.origin !== location.origin || e.source !== frame.contentWindow || ! e.data || ! ('flexDeadline' in e.data)) return;
        if (e.data.flexDeadline) set(e.data.flexDeadline);
        this.close();
    },
    text() {
        const at = get();
        return at ? new Date(at).toLocaleString('en-GB', { weekday: 'short', day: '2-digit', month: 'short', year: 'numeric', hour: 'numeric', minute: '2-digit', hour12: true }).replace(/ (am|pm)$/, (s) => s.toUpperCase()) : '';
    },
});
