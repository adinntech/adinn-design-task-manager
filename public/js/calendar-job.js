/* What the job popup (operations/partials/job-popup.blade.php) says about a job: its texts, details and the way it goes.
   Spread into the Alpine data of the calendar and of Admin > Printing Module; this.ev is the job in the popup. */
window.calendarJob = function (todayKey, atelier) {
    const daysFrom = (d) => Math.round((new Date(d + 'T00:00') - new Date(todayKey + 'T00:00')) / 864e5); // from today: -2 = two days ago
    return {
        stageOf(j) { return { collected: 4, printed: 3 }[j.key] ?? (j.timeline.some((s) => s.label === 'Printing Started') ? 2 : j.machine ? 1 : 0); }, // steps done: machine, printing, printed, collected
        plain(name) { return atelier ? String(name || '').replace(/^\[[^\]]{1,20}\]\s*(?=\S)/, '') : name; }, // atelier: without a leading tag such as [DEMO]
        monthOf(d) { return new Date(d + 'T00:00').toLocaleDateString('en-GB', d.slice(0, 4) === todayKey.slice(0, 4) ? { month: 'long' } : { month: 'short', year: 'numeric' }); }, // the year only when it is another one
        sizeOf(j) { return j.sq_ft ? Math.round(j.sq_ft).toLocaleString('en-IN') + ' sq ft' : ''; },
        dueText(j) {
            if (! j.late) return j.waiting === 'done' ? j.status : j.time;
            const n = -daysFrom(j.date);
            return n < 1 ? 'Due ' + j.time : n === 1 ? '1 day late' : n + ' days late';
        },
        // Atelier popup: the steps that happened, then the stages the job still has to pass. The first of those is where it stands now.
        journey() {
            const e = this.ev, seen = {}, out = [], year = String(new Date().getFullYear());
            const keys = { 'Awaiting Printing': 'machine', 'Machine Allocated': 'machine', 'Printing Started': 'start', 'Printing Completed': 'end', 'Collection Confirmed': 'collect', 'Put On Hold': 'hold', Aborted: 'stop' };
            const usual = ['Print file submitted by the Designer', 'All review stages passed'];
            e.timeline.forEach((s) => {
                if (s.label === 'Awaiting Printing' && ! e.machine) return; // still a stage to come
                const key = keys[s.label] || s.label, verified = s.label === 'Operations Verified' && ! s.by;
                const step = { key, label: s.label === 'Awaiting Printing' ? 'Machine Allocated' : s.label, at: (s.at || '').replace(' ' + year, '').replace(', 0', ', '), when: s.at, by: verified ? s.note : s.by, note: verified || usual.includes(s.note) ? '' : s.note, state: key === 'hold' || key === 'stop' ? key : 'done' };
                if (seen[key]) { step.label += ' (' + ++seen[key].n + ')'; Object.assign(seen[key].step, step); return; } // several partial collections are one step
                seen[key] = { n: 1, step }; out.push(step);
            });
            if (e.aborted || e.key === 'collected') return out;
            const last = out[out.length - 1], now = { machine: 'Waiting for a machine', start: 'Ready to print', end: e.progress === 'Paused' ? 'Paused' : 'Printing now', collect: seen['Partially Collected'] ? 'Rest to be collected' : 'Ready to collect' };
            [['machine', 'Machine Allocation', 'Printing Manager'], ['start', 'Printing Start', 'Printing Operator'], ['end', 'Printing Completion', 'Printing Operator'], ['collect', 'Collection', 'Collection person']]
                .filter(([key]) => ! seen[key]).forEach(([key, label, by], i) => out.push(i === 0 && ! seen.hold ? { key, label, state: 'next', now: now[key], note: this.since(last?.when), by } : { key, label, state: 'todo', by }));
            return out;
        },
        journeyText() { const all = this.journey().filter((s) => s.state !== 'hold' && s.state !== 'stop'), n = all.filter((s) => s.state === 'done').length; return n === all.length ? (this.ev.aborted ? '' : 'All ' + n + ' steps done') : n + ' of ' + all.length + ' steps done'; },
        since(at) { // "for 3 days": how long the job has been standing at this stage
            const m = (Date.now() - Date.parse((at || '').replace(',', ''))) / 60000, say = (n, w) => 'for ' + n + ' ' + w + (n === 1 ? '' : 's');
            return ! (m >= 1) ? '' : m < 60 ? say(Math.floor(m), 'minute') : m < 1440 ? say(Math.floor(m / 60), 'hour') : say(Math.floor(m / 1440), 'day');
        },
        details() {
            const e = this.ev, done = (label) => e.timeline.find((s) => s.label === label)?.at;
            if (atelier) return [['Client Name', e.client], ['Zoho Project Number', e.project_number], ['Flex Ready Deadline', e.when], ['Media Type', e.media], ['Material', e.material], ['Planned Sq. Ft.', e.sq_ft],
                ['Assigned Machine', e.machine], ['Printing Operator', e.operator], ['Production Progress', e.progress]]; // the times are in the timeline
            return [['Zoho Project Number', e.project_number], ['Client Name', e.client], ['Media Type', e.media], ['Material', e.material], ['Planned Sq. Ft.', e.sq_ft],
                ['Flex Ready Deadline', e.when], ['Assigned Machine', e.machine], ['Production Progress', e.progress],
                ...[['Printing Started', done('Printing Started')], ['Printing Completed', done('Printing Completed')], ['Collected', done('Collection Confirmed')]].filter((r) => r[1])];
        },
    };
};
