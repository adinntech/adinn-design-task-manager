/* The calendar opened to choose a Flex Ready Deadline (operations/partials/deadline-pick.blade.php). It runs in a frame over
   the approval popup and answers with a message: { flexDeadline: 'YYYY-MM-DDTHH:MM' }, or null when it is closed. */
(() => {
    const answer = (value) => { if (window.parent !== window) window.parent.postMessage({ flexDeadline: value }, location.origin); };
    const stop = (e) => { e.preventDefault(); e.stopImmediatePropagation(); };

    window.addEventListener('click', (e) => {
        if (! e.target.closest) return;
        if (e.target.closest('.ops-cal-close')) { stop(e); answer(null); return; }
        if (e.target.closest('.gcal-body, .gcal-week') && e.target.closest('.is-shut')) stop(e); // a greyed date cannot be chosen
    }, true);
    window.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') { stop(e); answer(null); }
        else if (e.key === 'Enter' && e.target.closest && e.target.closest('.is-shut')) stop(e);
    }, true);

    window.deadlinePick = ({ days, before, at, now }) => ({
        slot: null, times: [], time: '', why: '',
        turn(day) { // another day is chosen: its times
            const [today, clock] = now.split('T'), p = days ? days[day] : (day < today || (before && day >= before) ? null : { open: true, from: day === today ? this.after(clock) : '07:00', until: '23:30' });
            this.slot = p && p.open && p.from <= p.until ? p : null;
            this.why = (p && p.reason ? p.reason + ' on this day.' : 'This day is not available.') + ' Choose another date.';
            const min = (t) => t.split(':').reduce((h, m) => h * 60 + Number(m), 0), out = [];
            if (this.slot) for (let t = min(p.from); t <= min(p.until); t += 30) out.push(String(Math.floor(t / 60)).padStart(2, '0') + ':' + String(t % 60).padStart(2, '0'));
            const [d, saved] = (at || '').split('T');
            if (d === day && this.slot && saved >= p.from && saved <= p.until && ! out.includes(saved)) out.push(saved);
            this.times = out.sort();
            this.time = d === day && out.includes(saved) ? saved : (out[0] || '');
        },
        after(t) { const m = (Math.floor(t.split(':').reduce((h, x) => h * 60 + Number(x), 0) / 30) + 1) * 30; return m >= 1440 ? '24:00' : String(Math.floor(m / 60)).padStart(2, '0') + ':' + String(m % 60).padStart(2, '0'); },
        hours() { // every hour of the day in three groups; those the day does not offer are dimmed
            if (! this.slot) return [];
            const pad = (n) => String(n).padStart(2, '0'), has = new Set(this.times.map((t) => t.slice(0, 2)));
            const from = Math.min(7, Number(this.slot.from.slice(0, 2))), until = Number(this.slot.until.slice(0, 2));
            const all = Array.from({ length: until - from + 1 }, (_, i) => from + i).map((n) => ({ n, h: pad(n), text: String(n % 12 || 12), open: has.has(pad(n)) }));
            return [['Morning', 'AM', 0, 12], ['Afternoon', 'PM', 12, 17], ['Evening', 'PM', 17, 24]].map(([name, half, a, b]) => ({ name, half, list: all.filter((x) => x.n >= a && x.n < b) })).filter((g) => g.list.length);
        },
        minutes() { return this.times.filter((t) => t.slice(0, 2) === this.time.slice(0, 2)).map((t) => t.slice(3)); },
        hour(h) { const list = this.times.filter((t) => t.slice(0, 2) === h); this.time = list.find((t) => t.slice(3) === this.time.slice(3)) || list[0]; },
        clock(t) { const [h, m] = t.split(':').map(Number); return (h % 12 || 12) + ':' + String(m).padStart(2, '0') + ' ' + (h < 12 ? 'AM' : 'PM'); },
        send(value) { answer(value); },
    });
})();
