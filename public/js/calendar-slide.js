// Moving to another month or week: the present page slides out while the next one follows it in, up and down for months, left and right for weeks.
(function () {
    const TIME = 560, EASE = 'cubic-bezier(.32,.72,.16,1)';
    const calm = window.matchMedia('(prefers-reduced-motion: reduce)');

    // Called while the old page still stands there; go() is called when the new one is in its place.
    window.calendarSlide = function (sheet, tile) {
        if (calm.matches || ! sheet || ! sheet.animate) return null;
        const box = sheet.getBoundingClientRect(), page = sheet.cloneNode(true), layer = document.createElement('div');
        // a lifeless copy: no Alpine, no ids, nothing to click
        [page, ...page.querySelectorAll('*')].forEach((el) => [...el.attributes].forEach((a) => { if (/^(x-|:|@|id$|data-testid$)/.test(a.name)) el.removeAttribute(a.name); }));
        Object.assign(page.style, { width: box.width + 'px', height: box.height + 'px', margin: 0, background: '#fff' });
        const mark = page.querySelector('.at-mark'), cloth = page.querySelector('canvas.at-cloth'), print = cloth && tile && tile.snap && tile.snap();
        if (mark) mark.classList.add('is-set');
        if (cloth) { if (print) cloth.replaceWith(print); else cloth.remove(); } // a copied canvas is empty: the dots are drawn into it
        layer.className = 'at-old'; layer.setAttribute('aria-hidden', 'true'); layer.setAttribute('x-ignore', '');
        layer.append(page);
        sheet.closest('.gcal').append(layer);
        const at = layer.getBoundingClientRect(), from = sheet.querySelector('.gcal-main'), to = page.querySelector('.gcal-main');
        Object.assign(layer.style, { left: box.left - at.left + 'px', top: box.top - at.top + 'px', width: box.width + 'px', height: box.height + 'px' });
        if (from && to) to.scrollTop = from.scrollTop; // a scrolled period
        let runs = [], gone = false, frame = null;
        const drop = () => { if (gone) return; gone = true; runs.forEach((r) => r.cancel()); layer.remove(); if (frame) frame.style.overflow = ''; };
        return {
            drop,
            go(next, way, upright) {
                if (gone) return;
                // Only transforms move, inside a place that cuts them off: the graphics card does it alone, also while the page is busy.
                const size = upright ? box.height : box.width, at = (n) => ({ transform: upright ? 'translate3d(0,' + n + 'px,0)' : 'translate3d(' + n + 'px,0,0)' }), how = { duration: TIME, easing: EASE, fill: 'both' };
                frame = next; next.style.overflow = 'hidden';
                runs = [page.animate([at(0), at(-way * size)], how), ...[...next.children].map((el) => el.animate([at(way * size), at(0)], how))];
                Promise.all(runs.map((r) => r.finished)).then(drop, () => {});
            },
        };
    };
})();
