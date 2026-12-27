/* Operational Team only (loaded from the layout for the operations role).
   Calendar month cells show only the jobs that fit whole (see ops-ui.css); the jobs pushed out of view
   are added to the day's "+N more" count, so no job is ever half-shown or silently hidden.
   The "+N more" button opens the day list through the cell's own click handler. */
(function () {
    'use strict';

    function fit(cell) {
        var rows = cell.querySelector('.gcal-rows');
        if (!rows) return;
        var items = Array.prototype.slice.call(rows.children);
        if (!items.length) return;
        var left = items[0].offsetLeft;
        var hidden = 0;
        items.forEach(function (el) {
            var out = el.offsetLeft - left > 2;
            if (out) hidden++;
            el.tabIndex = out ? -1 : 0;
            if (out) el.setAttribute('aria-hidden', 'true'); else el.removeAttribute('aria-hidden');
        });

        var more = cell.querySelector('.gcal-more');
        if (more && more.dataset.base === undefined) {
            var m = /(\d+)/.exec(more.getAttribute('aria-label') || more.textContent || '');
            more.dataset.base = m ? m[1] : '0';
        }
        var base = more ? parseInt(more.dataset.base, 10) || 0 : 0;
        var total = base + hidden;

        if (total === 0) { if (more && more.dataset.added) more.remove(); return; }
        if (!more) {
            more = document.createElement('button');
            more.type = 'button';
            more.className = 'gcal-more';
            more.dataset.base = '0';
            more.dataset.added = '1';
            rows.insertAdjacentElement('afterend', more);
        }
        more.textContent = '+' + total + ' more';
        more.setAttribute('aria-label', total + ' more jobs');
    }

    function fitAll() {
        document.querySelectorAll('.ops-team .gcal-head:not(.gcal-studio, .gcal-focus, .gcal-atelier) .gcal-month .gcal-cell').forEach(fit);
    }

    var timer = null;
    function later() { clearTimeout(timer); timer = setTimeout(fitAll, 80); }

    function start() {
        if (!document.querySelector('.ops-team .gcal-head:not(.gcal-studio, .gcal-focus, .gcal-atelier) .gcal-month')) return;
        fitAll();
        window.addEventListener('resize', later);
        if (document.fonts && document.fonts.ready) document.fonts.ready.then(fitAll);
        var month = document.querySelector('.ops-team .gcal-head:not(.gcal-studio, .gcal-focus, .gcal-atelier) .gcal-month');
        new MutationObserver(function (list) {
            var mine = list.every(function (r) { return r.target.classList && r.target.classList.contains('gcal-more'); });
            if (!mine) later();
        }).observe(month, { childList: true, subtree: true });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start); else start();
})();

/* Count cards: the numbers count up once when the page opens (skipped for reduced motion). */
(function () {
    'use strict';
    function run() {
        if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
        document.querySelectorAll('.ops-team [data-count]').forEach(function (el) {
            var end = parseInt(el.getAttribute('data-count'), 10);
            if (!(end > 0)) return;
            var t0 = null, dur = 650;
            function step(t) {
                if (t0 === null) t0 = t;
                var p = Math.min(1, (t - t0) / dur);
                // A Livewire update may have replaced the number meanwhile: stop and keep the server's value.
                if (String(el.getAttribute('data-count')) !== String(end)) return;
                el.textContent = String(Math.round(end * (1 - Math.pow(1 - p, 3))));
                if (p < 1) requestAnimationFrame(step); else el.textContent = String(end);
            }
            el.textContent = '0';
            requestAnimationFrame(step);
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', run); else run();
})();