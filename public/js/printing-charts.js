/* Printing Performance charts: horizontal bars, a trend line and bars over time, drawn as SVG from data-rows. */
(() => {
    const NS = 'http://www.w3.org/2000/svg', INK = '#171717', MUTED = '#5f6368', GRID = '#E5E5E5';
    const el = (tag, attrs, parent, text) => {
        const n = document.createElementNS(NS, tag);
        for (const k in attrs) n.setAttribute(k, attrs[k]);
        if (text !== undefined) n.textContent = text;
        parent.appendChild(n);
        return n;
    };
    const fmt = (v) => v.toLocaleString('en-IN', { maximumFractionDigits: 2 });
    // Round axis values, whole numbers only for counts.
    const ticks = (max, whole) => {
        if (max <= 0) return [0, 1];
        const raw = max / 4, p = 10 ** Math.floor(Math.log10(raw));
        let step = [1, 2, 2.5, 5, 10].map((m) => m * p).find((s) => s >= raw);
        if (whole) step = Math.max(1, Math.ceil(step));
        const out = [];
        for (let v = 0; v < max + step; v += step) out.push(+v.toFixed(6));
        return out;
    };
    const tip = document.createElement('div');
    tip.className = 'pp-tip';
    tip.hidden = true;
    document.body.appendChild(tip);
    const showTip = (x, y, title, rows) => {
        tip.replaceChildren();
        const h = document.createElement('b');
        h.textContent = title;
        tip.appendChild(h);
        rows.forEach(([name, value, colour]) => {
            const r = document.createElement('span'), i = document.createElement('i'), v = document.createElement('em');
            i.style.background = colour;
            v.textContent = value;
            r.append(i, name, v);
            tip.appendChild(r);
        });
        tip.hidden = false;
        tip.style.left = Math.max(8, Math.min(x + 14, innerWidth - tip.offsetWidth - 8)) + 'px';
        tip.style.top = Math.max(8, Math.min(y + 14, innerHeight - tip.offsetHeight - 8)) + 'px';
    };
    const hideTip = () => { tip.hidden = true; };

    function bars(box, rows, axis, W) {
        const whole = axis === 'Jobs completed', left = Math.min(170, W * 0.36), right = 56, top = 6, band = 46, H = top + rows.length * band + 44;
        const t = ticks(Math.max(...rows.map((r) => r.value), 0), whole), max = t[t.length - 1], x = (v) => left + (v / max) * (W - left - right);
        const svg = el('svg', { width: W, height: H, viewBox: `0 0 ${W} ${H}`, 'aria-hidden': 'true' }, box), bottom = top + rows.length * band;
        t.forEach((v) => {
            el('line', { x1: x(v), x2: x(v), y1: top, y2: bottom, stroke: v ? GRID : '#9AA0A6' }, svg);
            el('text', { x: x(v), y: bottom + 17, 'text-anchor': 'middle', 'font-size': 12, fill: MUTED }, svg, fmt(v));
        });
        el('text', { x: (left + W - right) / 2, y: H - 5, 'text-anchor': 'middle', 'font-size': 12, fill: MUTED }, svg, axis);
        rows.forEach((r, i) => {
            const y = top + i * band + (band - 22) / 2, w = x(r.value) - left, k = Math.min(4, w);
            const label = el('text', { x: left - 10, y: y + 15, 'text-anchor': 'end', 'font-size': 13, 'font-weight': 600, fill: INK }, svg, r.name);
            while (label.getComputedTextLength() > left - 14 && label.textContent.length > 4) label.textContent = label.textContent.slice(0, -2) + '…';
            if (w > 0) el('path', { d: `M${left},${y}h${w - k}q${k},0 ${k},${k}v${22 - 2 * k}q0,${k} ${-k},${k}h${-(w - k)}z`, fill: r.colour }, svg);
            el('text', { x: left + w + 8, y: y + 16, 'font-size': 13, 'font-weight': 700, fill: INK }, svg, fmt(r.value));
            const hit = el('rect', { x: 0, y: top + i * band, width: W, height: band, fill: 'transparent', 'data-hit': r.name }, svg);
            hit.addEventListener('pointermove', (e) => showTip(e.clientX, e.clientY, r.name, [[axis, fmt(r.value), r.colour]]));
            hit.addEventListener('pointerleave', hideTip);
        });
    }

    function lines(box, rows, axis, W, buckets) {
        const legend = document.createElement('div');
        legend.className = 'pp-legend';
        rows.forEach((r) => {
            const s = document.createElement('span'), i = document.createElement('i');
            i.style.background = r.colour;
            s.append(i, r.name);
            legend.appendChild(s);
        });
        if (rows.length > 1) box.appendChild(legend);
        const left = 56, right = 20, top = 10, H = 280, bottom = H - 34, n = buckets.length;
        const t = ticks(Math.max(...rows.flatMap((r) => r.values.map((v) => v || 0)), 0), axis === 'Jobs completed'), max = t[t.length - 1];
        const x = (i) => (n === 1 ? (left + W - right) / 2 : left + 8 + (i / (n - 1)) * (W - left - right - 16)), y = (v) => bottom - (v / max) * (bottom - top);
        const svg = el('svg', { width: W, height: H, viewBox: `0 0 ${W} ${H}`, 'aria-hidden': 'true' }, box);
        t.forEach((v) => {
            el('line', { x1: left, x2: W - right, y1: y(v), y2: y(v), stroke: v ? GRID : '#9AA0A6' }, svg);
            el('text', { x: left - 8, y: y(v) + 4, 'text-anchor': 'end', 'font-size': 12, fill: MUTED }, svg, fmt(v));
        });
        el('text', { x: 12, y: (top + bottom) / 2, 'text-anchor': 'middle', 'font-size': 12, fill: MUTED, transform: `rotate(-90 12 ${(top + bottom) / 2})` }, svg, axis);
        const every = Math.max(1, Math.ceil((n * 58) / (W - left - right)));
        buckets.forEach((b, i) => { if (i % every === 0) el('text', { x: x(i), y: bottom + 20, 'text-anchor': 'middle', 'font-size': 12, fill: MUTED }, svg, b); });
        const cross = el('line', { y1: top, y2: bottom, stroke: '#9AA0A6', visibility: 'hidden' }, svg);
        rows.forEach((r) => {
            const pts = r.values.map((v, i) => (v === null ? null : [x(i), y(v)])).filter(Boolean);
            if (! pts.length) return;
            el('polyline', { points: pts.map((p) => p.join()).join(' '), fill: 'none', stroke: r.colour, 'stroke-width': 2, 'stroke-linejoin': 'round', 'stroke-linecap': 'round' }, svg);
            const end = pts[pts.length - 1];
            el('circle', { cx: end[0], cy: end[1], r: 5, fill: r.colour, stroke: '#fff', 'stroke-width': 2 }, svg);
        });
        const hit = el('rect', { x: left, y: top, width: W - left - right, height: bottom - top, fill: 'transparent', 'data-hit': 'trend' }, svg);
        hit.addEventListener('pointermove', (e) => {
            const px = e.clientX - svg.getBoundingClientRect().left;
            let i = 0;
            for (let k = 1; k < n; k++) if (Math.abs(x(k) - px) < Math.abs(x(i) - px)) i = k;
            cross.setAttribute('x1', x(i));
            cross.setAttribute('x2', x(i));
            cross.setAttribute('visibility', 'visible');
            showTip(e.clientX, e.clientY, buckets[i], rows.map((r) => [r.name, r.values[i] === null ? '–' : fmt(r.values[i]), r.colour]));
        });
        hit.addEventListener('pointerleave', () => { hideTip(); cross.setAttribute('visibility', 'hidden'); });
    }

    // One bar per hour, day or month (a single operator's own figures).
    function columns(box, rows, axis, W, buckets) {
        const r = rows[0], left = 56, right = 20, top = 22, H = 280, bottom = H - 34, n = buckets.length, slot = (W - left - right) / n, bw = Math.min(44, Math.max(3, slot * 0.66));
        const t = ticks(Math.max(...r.values.map((v) => v || 0)), axis === 'Jobs completed'), max = t[t.length - 1];
        const x = (i) => left + slot * (i + 0.5), y = (v) => bottom - (v / max) * (bottom - top);
        const svg = el('svg', { width: W, height: H, viewBox: `0 0 ${W} ${H}`, 'aria-hidden': 'true' }, box);
        t.forEach((v) => {
            el('line', { x1: left, x2: W - right, y1: y(v), y2: y(v), stroke: v ? GRID : '#9AA0A6' }, svg);
            el('text', { x: left - 8, y: y(v) + 4, 'text-anchor': 'end', 'font-size': 12, fill: MUTED }, svg, fmt(v));
        });
        el('text', { x: 12, y: (top + bottom) / 2, 'text-anchor': 'middle', 'font-size': 12, fill: MUTED, transform: `rotate(-90 12 ${(top + bottom) / 2})` }, svg, axis);
        const every = Math.max(1, Math.ceil(58 / slot));
        buckets.forEach((b, i) => {
            const v = r.values[i], h = bottom - y(v || 0), k = Math.min(4, h, bw / 2);
            if (h > 0) el('path', { d: `M${x(i) - bw / 2},${bottom}v${-(h - k)}q0,${-k} ${k},${-k}h${bw - 2 * k}q${k},0 ${k},${k}v${h - k}z`, fill: r.colour }, svg);
            if (h > 0) {
                const label = el('text', { x: x(i), y: y(v) - 6, 'text-anchor': 'middle', 'font-size': 12, 'font-weight': 700, fill: INK }, svg, fmt(v));
                if (label.getComputedTextLength() > slot * 1.8) label.remove(); // the tooltip still has it
            }
            if (i % every === 0) el('text', { x: x(i), y: bottom + 20, 'text-anchor': 'middle', 'font-size': 12, fill: MUTED }, svg, b);
            const hit = el('rect', { x: left + slot * i, y: top, width: slot, height: bottom - top, fill: 'transparent', 'data-hit': b }, svg);
            hit.addEventListener('pointermove', (e) => showTip(e.clientX, e.clientY, b, [[axis, v === null ? '–' : fmt(v), r.colour]]));
            hit.addEventListener('pointerleave', hideTip);
        });
    }

    const draw = (box) => {
        const W = Math.floor(box.clientWidth), rows = JSON.parse(box.dataset.rows);
        if (W < 50 || box.drawn === W) return;
        box.drawn = W;
        box.replaceChildren();
        if (! rows.some((r) => (r.values || [r.value]).some((v) => v > 0))) {
            const p = document.createElement('p');
            p.className = 'pp-none';
            p.textContent = 'No completed jobs in this period.';
            box.appendChild(p);
            return;
        }
        ({ bar: bars, line: lines, columns })[box.dataset.chart](box, rows, box.dataset.axis, W, JSON.parse(box.dataset.buckets));
    };
    const watch = new ResizeObserver((list) => list.forEach((e) => draw(e.target)));
    document.querySelectorAll('.pp-chart').forEach((box) => { draw(box); watch.observe(box); });
})();
