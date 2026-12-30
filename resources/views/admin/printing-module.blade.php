@extends('layouts.app')
@section('title', 'Printing Module')
@section('workspace-title', 'Printing Module')
@section('workspace-subtitle', 'Machines, their media types and printing speed')
@push('styles')
    {{-- The Printing Calendar's look: its font and its job popup. --}}
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Mona+Sans:wdth,wght@75..125,200..900&display=swap">
    @foreach(['operations-calendar', 'ops-head-calendar', 'calendar-atelier'] as $css)<link rel="stylesheet" href="{{ asset("css/{$css}.css") }}?v={{ @filemtime(public_path("css/{$css}.css")) }}">@endforeach

    <link rel="stylesheet" href="{{ asset('css/admin-printing-module.css') }}?v={{ @filemtime(public_path('css/admin-printing-module.css')) }}">
@endpush

@section('content')
<div class="pm" x-data="printingModule()" data-testid="printing-module">
    <div class="pm-stage" :class="{ 'is-focus': focus }">
    <div class="pm-bg" aria-hidden="true"></div>
    <button type="button" class="pm-back" x-show="focus" x-cloak x-transition.opacity.duration.250ms @click="unfocus()" data-testid="pm-back"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M19 12H5M11 6l-6 6 6 6"/></svg>All machines</button>
    <div class="pm-canvas" x-ref="canvas" @keydown.escape.window="if (ev) close(); else if (focus && !$root.querySelector('dialog[open]')) unfocus()">
        <div class="pm-tree" x-ref="tree">
            <div class="pm-scene" x-show="!focus" x-ref="overview">
            <section class="pm-root">
                <b x-text="machines.length" aria-hidden="true"></b>
                <div><h1 x-text="machines.length === 1 ? 'Machine' : 'Machines'">Machines</h1><p x-text="summary"></p></div>
                <button type="button" class="pm-plus" @click="open()" aria-label="Add machine" title="Add machine" data-testid="pm-add"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></button>
            </section>
            <i class="pm-stem" :class="{ 'is-dotted': !machines.length }" aria-hidden="true"></i>

            <button type="button" class="pm-ghost" x-show="!machines.length" x-cloak @click="open()">
                <strong>Add your first machine</strong><span>Name, model, serial number and media types</span>
            </button>

            <ol class="pm-row" x-show="machines.length" x-cloak>
                <template x-for="(m, i) in machines" :key="m.id">
                    <li class="pm-col" :data-machine="m.id" :class="{ 'is-leaving': leaving === m.id }" :style="`--d:${ready ? 0 : Math.min(i, 8) * 90}ms`">
                        <div class="pm-card">
                            <button type="button" class="pm-open" @click="show(m)" :aria-label="'Show the jobs of ' + m.name" data-testid="pm-machine"><strong x-text="m.name"></strong></button>
                            <button type="button" class="pm-edit" @click="open(m)" :aria-label="'Edit ' + m.name" title="Edit machine" data-testid="pm-edit"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16v4zM13 7l4 4"/></svg></button>
                            <span class="pm-model" x-text="m.model_name || 'Model not added'"></span>
                            <span class="pm-serial"><small>Serial no.</small><b x-text="m.serial_number || 'Not added'"></b></span>
                            <span class="pm-serial is-next"><small>Print width</small><b x-text="m.max_width_ft ? `Up to ${num(m.max_width_ft)} ft` : 'Not added'"></b></span>
                            <span class="pm-media"><template x-for="t in m.media_types" :key="t"><em x-text="t"></em></template></span>
                        </div>
                        <i class="pm-link" :class="{ 'is-dotted': !m.sq_ft_per_hour }" aria-hidden="true"></i>

                        <template x-if="!m.sq_ft_per_hour">
                            <button type="button" class="pm-plus is-soft" @click="editRate(m)" :aria-label="'Set sq.ft per hour of ' + m.name" title="Set sq.ft per hour" data-testid="pm-rate-add"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></button>
                        </template>
                        <template x-if="m.sq_ft_per_hour">
                            <button type="button" class="pm-rate" @click="editRate(m)" :aria-label="`${num(m.sq_ft_per_hour)} sq.ft per hour. Change`" data-testid="pm-rate"><b x-init="count($el, m.sq_ft_per_hour)" x-text="num(m.sq_ft_per_hour)"></b><span>sq.ft / hour</span></button>
                        </template>
                    </li>
                </template>
            </ol>
            </div>

            {{-- One machine, its jobs branching out by status. --}}
            <template x-if="focus">
                <div class="pm-scene" data-testid="pm-focus">
                    <section class="pm-card is-top" x-ref="top">
                        <strong x-text="focus.name"></strong><span class="pm-model" x-text="focus.model_name || 'Model not added'"></span>
                        <span class="pm-top-line" x-text="topLine" role="status"></span>
                    </section>
                    <svg class="pm-lines" x-show="branches && branches.length" :width="branches ? branches.length * 256 : 0" height="58" x-html="lines" aria-hidden="true"></svg>
                    <p class="pm-none" x-show="branches && !branches.length">No print jobs on this machine yet. Jobs show here once the Printing Manager allocates them.</p>
                    <div class="pm-branches" x-show="branches && branches.length">
                        <template x-for="(b, i) in branches || []" :key="b.key">
                            <section :class="'pm-branch pm-t-' + b.tone" :style="`--d:${i * 90}ms`">
                                <h2><span x-text="b.label"></span><b x-text="b.jobs.length"></b></h2>
                                <ul>
                                    <template x-for="(j, n) in b.jobs.slice(0, wide[b.key] ? undefined : 4)" :key="j.id">
                                        <li :style="`--n:${Math.min(n % 4, 4) * 70}ms`">
                                            <button type="button" class="pm-job" :class="j.progress === 'Printing' && 'is-run'" :style="{ '--done': stageOf(j) / 4 }" @click="ev = j" :title="j.task_name" data-testid="pm-job">
                                                <time :datetime="j.date"><b x-text="day(j.date, { day: 'numeric' })"></b><span x-text="day(j.date, { month: 'short' })"></span></time>
                                                <span class="pm-job-text"><strong x-text="plain(j.task_name)"></strong><small x-text="[j.print_id || j.task_id, sizeOf(j)].filter(Boolean).join(' · ')"></small><small :class="{ 'is-late': j.late }" x-text="j.late ? dueText(j) : 'Due ' + day(j.date, { weekday: 'short' }) + ' ' + j.time"></small></span>
                                            </button>
                                        </li>
                                    </template>
                                </ul>
                                <button type="button" class="pm-more" x-show="b.jobs.length > 4" @click="wide[b.key] = !wide[b.key]" x-text="wide[b.key] ? 'Show less' : `${b.jobs.length - 4} more`"></button>
                            </section>
                        </template>
                    </div>
                </div>
            </template>
        </div>
    </div>
    </div>

    {{-- Machine editor: the sheet on the left shows the machine as it is typed. --}}
    <dialog class="pm-dialog" x-ref="dialog" aria-labelledby="pmTitle" @cancel.prevent="shut()" @mousedown.self="shut()">
        <form @submit.prevent="save()" novalidate>
            <aside class="pm-side" aria-hidden="true">
                <p x-text="form.id ? 'Machine' : 'New machine'"></p>
                <strong x-text="form.name.trim() || 'Machine name'" :class="{ 'is-empty': !form.name.trim() }"></strong>
                <span x-text="form.model_name.trim() || 'Model'" :class="{ 'is-empty': !form.model_name.trim() }"></span>
                <div><b x-text="form.media_types.length"></b><small x-text="form.media_types.length === 1 ? 'media type' : 'media types'"></small></div>
            </aside>
            <div class="pm-main">
                <header><h2 id="pmTitle" x-text="form.id ? 'Edit machine' : 'Add machine'"></h2><button type="button" class="pm-x" @click="shut()" aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>
                <div class="pm-fields">
                    @foreach([['name', 'pmName', 'Machine name', 'pm-name', ''], ['model_name', 'pmModel', 'Model name', 'pm-model', ''], ['serial_number', 'pmSerial', 'Serial number', 'pm-serial', ''], ['max_width_ft', 'pmWidth', 'Maximum print width', 'pm-width', 'has-unit']] as [$field, $id, $label, $test, $class])
                    <div class="pm-field {{ $class }}" :class="{ 'has-error': errors.{{ $field }} }">
                        <label for="{{ $id }}">{{ $label }}</label>
                        <input id="{{ $id }}" type="text" maxlength="80" autocomplete="off" x-model="form.{{ $field }}" data-testid="{{ $test }}" @if($class) inputmode="decimal" @input="form.{{ $field }} = $el.value.replace(/[^0-9.]/g, '')" @endif>@if($class)<span class="pm-unit" aria-hidden="true">feet</span>@endif<i class="pm-line" aria-hidden="true"></i>
                        <p class="pm-error" x-show="errors.{{ $field }}" x-text="errors.{{ $field }}"></p>
                    </div>
                    @endforeach
                    <div class="pm-field is-wide" :class="{ 'has-error': errors.media_types }">
                        <label for="pmMedia">Media types it prints</label>
                        <div class="pm-tags" @click.self="$refs.tag.focus()">
                            <template x-for="(t, i) in form.media_types" :key="t">
                                <span class="pm-tag"><span x-text="t"></span><button type="button" @click="form.media_types.splice(i, 1); $refs.tag.focus()" :aria-label="'Remove ' + t"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 7l10 10M17 7 7 17"/></svg></button></span>
                            </template>
                            <input id="pmMedia" type="text" maxlength="60" autocomplete="off" x-ref="tag" x-model="tag" placeholder="Type and press Enter" data-testid="pm-media"
                                @keydown.enter.prevent="addTag()" @keydown.backspace="if (!tag) form.media_types.pop()">
                        </div><i class="pm-line" aria-hidden="true"></i>
                        <p class="pm-error" x-show="errors.media_types" x-text="errors.media_types"></p>
                        <div class="pm-suggest" x-show="suggestions.length"><template x-for="s in suggestions" :key="s"><button type="button" @click="addTag(s)"><i aria-hidden="true">+</i><span x-text="s"></span></button></template></div>
                    </div>
                </div>
                <p class="pm-error" role="alert" x-show="errors.general" x-text="errors.general"></p>
                <footer>
                    <button type="button" class="pm-btn is-remove" x-show="form.id" @click="sure ? remove() : sure = true" :disabled="busy" x-text="sure ? 'Confirm remove' : 'Remove machine'" data-testid="pm-remove"></button>
                    <button type="button" class="pm-btn" @click="shut()">Cancel</button>
                    <button class="pm-btn is-main" :disabled="busy" x-text="busy ? 'Saving…' : (form.id ? 'Save changes' : 'Add machine')" data-testid="pm-save"></button>
                </footer>
            </div>
        </form>
    </dialog>

    {{-- Speed editor: type the figure or pull the ruler. --}}
    <dialog class="pm-dialog is-rate" x-ref="rateDialog" aria-labelledby="pmRateTitle" @cancel.prevent="shut($refs.rateDialog)" @mousedown.self="shut($refs.rateDialog)">
        <form @submit.prevent="saveRate()" novalidate>
            <aside class="pm-side" aria-hidden="true">
                <p>Printing speed</p>
                <strong x-text="rate.name"></strong>
                <span x-text="rate.model"></span>
                <div><b x-text="num(Math.round((Number(rate.value) || 0) * 8))"></b><small>sq.ft in 8 hours</small></div>
            </aside>
            <div class="pm-main">
                <header><h2 id="pmRateTitle">Sq.ft per hour</h2><button type="button" class="pm-x" @click="shut($refs.rateDialog)" aria-label="Close"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M6 6l12 12M18 6 6 18"/></svg></button></header>
                <div class="pm-figure">
                    <button type="button" @click="step(-5)" aria-label="5 less"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14"/></svg></button>
                    <input type="text" inputmode="decimal" maxlength="8" autocomplete="off" x-ref="figure" x-model="rate.value" placeholder="0" aria-labelledby="pmRateTitle" data-testid="pm-rate-input"
                        @input="rate.value = rate.value.replace(/[^0-9.]/g, ''); rate.error = ''; pull()" @keydown.up.prevent="step(5)" @keydown.down.prevent="step(-5)">
                    <button type="button" @click="step(5)" aria-label="5 more"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg></button>
                </div>
                <div class="pm-ruler" aria-hidden="true">
                    <div x-ref="ruler" @scroll="read()" @wheel.prevent="$refs.ruler.scrollLeft += $event.deltaY || $event.deltaX"
                        @pointerdown="if ($event.pointerType === 'mouse') $el.setPointerCapture($event.pointerId)" @pointermove="if ($event.pointerType === 'mouse' && $event.buttons) $el.scrollLeft -= $event.movementX">
                        <div :style="{ width: rate.max * 1.6 + 'px' }"><template x-for="n in rate.max / 100 + 1" :key="n"><span :style="{ left: (n - 1) * 160 + 'px' }" x-text="num((n - 1) * 100)"></span></template></div>
                    </div>
                </div>
                <p class="pm-error" role="alert" x-show="rate.error" x-text="rate.error"></p>
                <footer>
                    <button type="button" class="pm-btn" @click="shut($refs.rateDialog)">Cancel</button>
                    <button class="pm-btn is-main" :disabled="busy || !(Number(rate.value) >= 1)" x-text="busy ? 'Saving…' : 'Save speed'" data-testid="pm-rate-save"></button>
                </footer>
            </div>
        </form>
    </dialog>

    {{-- The calendar's own job popup, on paper sheets instead of the cloth (css: .pm-pop; without calendar-cloth.js it has none). --}}
    <div class="gcal gcal-head gcal-atelier pm-pop">@include('operations.partials.job-popup', ['headView' => true, 'isAtelier' => true, 'adminView' => true, 'printingTeam' => false, 'routeName' => 'admin.printing-module'])</div>

    <a class="pm-cal" data-cal-go href="{{ route('admin.printing-calendar') }}" aria-label="Open Calendar" title="Calendar" data-testid="cal-fab"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="5" width="18" height="16" rx="2"/><path d="M16 3v4M8 3v4M3 10h18M8 14h.01M12 14h.01M16 14h.01M8 17.5h.01M12 17.5h.01"/></svg></a>
</div>

@foreach(['calendar-job'] as $js)<script src="{{ asset("js/{$js}.js") }}?v={{ @filemtime(public_path("js/{$js}.js")) }}"></script>@endforeach
<script>
    function printingModule() {
        const url = @js(route('admin.printing-module.machines.store')), known = @js($knownMedia);
        const blank = () => ({ id: null, name: '', model_name: '', serial_number: '', max_width_ft: '', media_types: [] });
        const calm = matchMedia('(prefers-reduced-motion:reduce)').matches;
        const wait = (ms) => new Promise((r) => setTimeout(r, calm ? 0 : ms));

        return {
            ...calendarJob(@js(today()->format('Y-m-d')), true),
            ev: null, list: null, out: false, back() {}, close() { this.ev = null; }, // the job popup
            machines: @js($machines), ready: false, leaving: null, busy: false, sure: false,
            form: blank(), tag: '', errors: {}, rate: { id: null, name: '', model: '', value: '', max: 2000, error: '' },
            focus: null, branches: null, failed: false, wide: {},

            init() {
                const seen = new ResizeObserver(() => this.fit());
                seen.observe(this.$refs.canvas); seen.observe(this.$refs.tree);
                this.$nextTick(() => {
                    this.fit();
                    const c = this.$refs.canvas;
                    c.scrollLeft = (c.scrollWidth - c.clientWidth) / 2;
                    requestAnimationFrame(() => requestAnimationFrame(() => c.classList.add('is-fitted'))); // later changes zoom smoothly
                });
                const back = this.machines.find((m) => '#machine-' + m.id === location.hash); // returning from a job
                if (back) this.$nextTick(() => this.show(back));
                setTimeout(() => { this.ready = true; }, 1600); // machines added later appear without the opening delay
            },
            fit() { // zooms the chart out until every node is in view (below 50% it scrolls instead, to stay readable)
                const c = this.$refs.canvas, t = this.$refs.tree, w = t.offsetWidth, h = t.offsetHeight, W = c.clientWidth - 40;
                let z = Math.min(1, W / w, (c.clientHeight - 48) / h);
                if (w * z > W - 150) z = Math.min(z, (c.clientHeight - 110) / h); // wide chart: stay clear of the calendar button
                z = Math.max(this.focus ? .7 : .5, z);
                t.style.transform = `translate(${Math.max(20, (c.clientWidth - w * z) / 2)}px, 28px) scale(${z})`;
            },
            get summary() {
                const n = this.machines.length, total = this.machines.reduce((s, m) => s + (m.sq_ft_per_hour || 0), 0);
                return total ? `${this.num(total)} sq.ft / hour in all` : n ? 'Speed not set yet' : 'No machine added yet';
            },
            get suggestions() {
                const q = this.tag.trim().toLowerCase(), used = this.form.media_types.map((t) => t.toLowerCase());
                return known.filter((k) => !used.includes(k.toLowerCase()) && k.toLowerCase().includes(q)).slice(0, 6);
            },
            get topLine() {
                if (this.failed) return 'Jobs could not be loaded. Go back and try again.';
                if (!this.branches) return 'Loading jobs…';
                const n = this.branches.reduce((s, b) => s + b.jobs.length, 0);
                return `${n} job${n === 1 ? '' : 's'}` + (this.focus.sq_ft_per_hour ? ` · ${this.num(this.focus.sq_ft_per_hour)} sq.ft / hour` : '');
            },
            get lines() { // from the machine to each status, 256 = width of a branch, its label starts at 11
                const list = this.branches || [], from = list.length * 128;
                return list.map((b, i) => { const x = i * 256 + 62; return `<path class="pm-t-${b.tone}" style="--d:${i * 90}ms" pathLength="1" d="M${from} 0C${from} 38 ${x} 18 ${x} 58"/>`; }).join('');
            },
            day(d, options) { return new Date(d + 'T00:00').toLocaleDateString('en-GB', options); },
            async show(m) {
                if (this.focus) return;
                const card = this.$root.querySelector(`[data-machine="${m.id}"] .pm-card`);
                const load = fetch(`${url}/${m.id}/jobs`, { headers: { Accept: 'application/json' } }).then((r) => { if (!r.ok) throw r; return r.json(); });
                load.catch(() => {});
                this.branches = null; this.failed = false; this.wide = {};
                history.replaceState(history.state, '', '#machine-' + m.id);
                await this.swap(card, () => { this.focus = m; }, () => this.$refs.top);
                try { const list = await load; if (this.focus === m) this.branches = list; } catch { if (this.focus === m) this.failed = true; }
            },
            unfocus() {
                const id = this.focus.id;
                history.replaceState(history.state, '', location.pathname);
                return this.swap(this.$refs.top, () => { this.focus = null; this.ready = true; }, () => this.$root.querySelector(`[data-machine="${id}"] .pm-card`));
            },
            async swap(from, change, target) { // the same card glides from its place in one view to its place in the other
                const a = from.getBoundingClientRect(), c = this.$refs.canvas;
                c.classList.remove('is-fitted');
                change();
                await this.$nextTick(); this.fit(); c.scrollTop = 0;
                const to = target(), b = to.getBoundingClientRect(), z = b.width / to.offsetWidth;
                requestAnimationFrame(() => requestAnimationFrame(() => c.classList.add('is-fitted')));
                if (calm) return;
                to.style.zIndex = 3;
                await to.animate([{ transform: `translate(${(a.left - b.left) / z}px, ${(a.top - b.top) / z}px) scale(${a.width / b.width})`, transformOrigin: '0 0' }, { transform: 'none', transformOrigin: '0 0' }], { duration: 480, easing: 'cubic-bezier(.3,.9,.25,1)' }).finished.catch(() => {});
                to.style.zIndex = '';
            },
            num(v) { return Number(v).toLocaleString('en-IN', { maximumFractionDigits: 2 }); },
            count(el, to) { // the figure runs up to its value
                if (calm) return;
                const t0 = performance.now(), run = (t) => {
                    const p = Math.min(1, (t - t0) / 600);
                    el.textContent = this.num(p < 1 ? Math.round(to * (1 - (1 - p) ** 3)) : to);
                    if (p < 1) requestAnimationFrame(run);
                };
                requestAnimationFrame(run);
            },
            async send(method, path, body) {
                this.busy = true;
                try {
                    const r = await fetch(url + path, { method, headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name=csrf-token]').content }, body: body && JSON.stringify(body) });
                    if (r.status === 422) {
                        const errors = {};
                        Object.entries((await r.json()).errors).forEach(([k, v]) => { errors[k.split('.')[0]] ??= v[0]; });
                        return { errors };
                    }
                    if (!r.ok) throw r;
                    return { data: r.status === 204 ? null : await r.json() };
                } catch (e) {
                    return { errors: { general: e.status === 419 || e.status === 401 ? 'Your session has ended. Refresh the page and sign in again.' : 'Not saved. Check the connection and try again.' } };
                } finally { this.busy = false; }
            },

            open(m = null) {
                this.form = m ? { ...m, media_types: [...m.media_types] } : blank();
                this.errors = {}; this.tag = ''; this.sure = false;
                this.$refs.dialog.showModal();
                this.$nextTick(() => document.getElementById('pmName').focus());
            },
            async shut(d = this.$refs.dialog) {
                if (d.classList.contains('is-closing')) return;
                d.classList.add('is-closing'); await wait(180); d.classList.remove('is-closing'); d.close();
            },
            addTag(value = this.tag) {
                value = value.trim().replace(/\s+/g, ' ');
                if (value && !this.form.media_types.some((t) => t.toLowerCase() === value.toLowerCase())) this.form.media_types.push(value);
                this.tag = ''; delete this.errors.media_types; this.$refs.tag.focus();
            },
            async save() {
                if (this.busy) return;
                if (this.tag.trim()) this.addTag(); // typed but Enter not pressed
                const { id, ...details } = this.form;
                const { data, errors } = await this.send(id ? 'PUT' : 'POST', id ? `/${id}` : '', details);
                this.errors = errors || {};
                if (errors) return;
                await this.shut();
                if (id) { this.machines = this.machines.map((m) => (m.id === id ? data : m)); return; }
                this.ready = true;
                this.machines.push(data);
                this.$nextTick(() => this.$root.querySelector(`[data-machine="${data.id}"]`)?.scrollIntoView({ behavior: calm ? 'auto' : 'smooth', inline: 'center', block: 'nearest' }));
            },
            async remove() {
                const id = this.form.id, { errors } = await this.send('DELETE', `/${id}`);
                if (errors) { this.errors = errors; return; }
                await this.shut();
                this.leaving = id; await wait(260);
                this.machines = this.machines.filter((m) => m.id !== id); this.leaving = null;
            },

            editRate(m) {
                const value = m.sq_ft_per_hour || '';
                this.rate = { id: m.id, name: m.name, model: m.model_name, value: String(value), max: Math.max(2000, Math.ceil(value * 1.5 / 500) * 500), error: '' };
                this.$refs.rateDialog.showModal();
                this.$nextTick(() => { this.pull(); this.$refs.figure.select(); });
            },
            pull() { this.$refs.ruler.scrollLeft = (Number(this.rate.value) || 0) * 1.6; }, // the ruler goes to the figure: 1.6 px per sq.ft
            read() { // the figure follows the ruler, in steps of 5; a figure typed between two lines, or beyond the ruler, stays
                const now = Number(this.rate.value) || 0, at = Math.round(this.$refs.ruler.scrollLeft / 8) * 5;
                if (Math.abs(at - now) >= 5 && !(now > this.rate.max && at >= this.rate.max)) { this.rate.value = String(at); this.rate.error = ''; }
            },
            step(by) { this.rate.value = String(Math.min(99999, Math.max(0, (Number(this.rate.value) || 0) + by))); this.pull(); },
            async saveRate() {
                if (this.busy) return;
                const { data, errors } = await this.send('PATCH', `/${this.rate.id}/speed`, { sq_ft_per_hour: this.rate.value });
                if (errors) { this.rate.error = errors.sq_ft_per_hour || errors.general; return; }
                await this.shut(this.$refs.rateDialog);
                this.machines.find((m) => m.id === data.id).sq_ft_per_hour = data.sq_ft_per_hour;
            },
        };
    }
</script>
@endsection
