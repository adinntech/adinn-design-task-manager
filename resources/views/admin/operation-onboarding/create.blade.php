@extends('layouts.app')
@section('title','Operation Onboarding')
@section('workspace-title','Operation Onboarding')
@section('workspace-subtitle','Onboard several Operation employees in one go')
@section('content')
<style>
    .oo-row{display:grid;grid-template-columns:34px minmax(0,1.8fr) minmax(0,1fr) auto;gap:10px;align-items:start;padding:12px;border:1px solid var(--line);border-radius:12px;background:#fff;animation:oo-in .2s ease-out}
    .oo-row + .oo-row{margin-top:10px}
    .oo-num{width:28px;height:28px;border-radius:50%;background:#171717;color:#fff;display:grid;place-items:center;font-size:11px;font-weight:900;margin-top:24px}
    .oo-tags{position:relative;display:flex;flex-wrap:wrap;align-items:center;gap:6px;min-height:44px;padding:6px 8px;border:1px solid #dfe2e8;border-radius:10px;background:#fff;cursor:text;transition:.18s}
    .oo-tags:focus-within{border-color:var(--brand);box-shadow:0 0 0 3px rgba(227,6,19,.08)}
    /* The global form styles give every text input a border + focus ring; inside the chip box that drew a box within a box. */
    .oo-tags input[type=text]{flex:1 1 180px;min-width:140px;border:0!important;outline:none!important;box-shadow:none!important;border-radius:0;font:inherit;font-size:12px;padding:6px 4px;background:transparent!important}
    .oo-chip{display:inline-flex;align-items:center;gap:7px;max-width:100%;padding:5px 9px;border-radius:999px;background:#f5f5f5;border:1px solid #e4e7ec;font-size:12px;font-weight:750;color:#333;animation:oo-in .15s ease-out}
    .oo-chip small{font-weight:600;color:#667085}
    .oo-chip.is-bad{background:#fff2f2;border-color:#ffd2d5;color:#b4232f}
    .oo-chip span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .oo-chip button{border:0;background:transparent;padding:0;cursor:pointer;font-size:15px;line-height:1;color:#667085}
    .oo-chip button:hover{color:#E53935}
    .oo-suggest{position:absolute;left:0;right:0;top:calc(100% + 4px);z-index:30;background:#fff;border:1px solid var(--line);border-radius:10px;box-shadow:0 12px 28px rgba(16,24,40,.12);max-height:240px;overflow:auto}
    .oo-suggest button{display:flex;width:100%;justify-content:space-between;gap:10px;padding:9px 12px;border:0;background:#fff;text-align:left;cursor:pointer;font-size:12px}
    .oo-suggest button:hover,.oo-suggest button.is-active{background:#f5f5f5}
    .oo-suggest button[disabled]{cursor:not-allowed;opacity:.55}
    .oo-err{color:#b4232f;font-size:11px;margin-top:5px;font-weight:700}
    .oo-hint{color:#667085;font-size:11px;margin-top:5px}
    .oo-vdd{position:relative}
    .oo-vbtn{width:100%;min-height:42px;display:flex;align-items:center;gap:8px;border:1px solid #dfe2e8;background:#fff;color:#333;border-radius:10px;padding:8px 12px;font:inherit;font-size:12px;text-align:left;cursor:pointer;transition:border-color .15s,box-shadow .15s}
    .oo-vbtn:hover{border-color:#171717}
    .oo-vbtn.is-open,.oo-vbtn:focus-visible{border-color:var(--brand);box-shadow:0 0 0 3px rgba(227,6,19,.08);outline:none}
    .oo-vbtn.has-error{border-color:#f04438}
    .oo-vbtn-text{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
    .oo-vbtn-text.is-empty{color:#98a2b3}
    .oo-vcount{flex:none;min-width:20px;height:20px;padding:0 6px;border-radius:999px;background:#171717;color:#fff;font-size:10px;font-weight:800;display:inline-grid;place-items:center}
    .oo-vcaret{flex:none;width:14px;height:14px;color:#667085;transition:transform .15s}
    .oo-vbtn.is-open .oo-vcaret{transform:rotate(180deg)}
    .oo-vpop{position:absolute;left:0;right:0;top:calc(100% + 6px);z-index:30;background:#fff;border:1px solid #e4e7ec;border-radius:12px;box-shadow:0 14px 34px rgba(16,24,40,.14);padding:6px;max-height:300px;overflow-y:auto}
    .oo-vopt{display:flex;align-items:center;gap:10px;padding:8px 10px;border-radius:8px;font-size:12px;cursor:pointer;user-select:none}
    .oo-vopt:hover,.oo-vopt.is-active{background:#f5f5f5}
    .oo-vopt input{width:16px;height:16px;accent-color:#171717;cursor:pointer;margin:0}
    .oo-vopt.is-on{font-weight:700;color:#171717}
    .oo-vactions{display:flex;justify-content:space-between;gap:8px;padding:6px 6px 2px;margin-top:4px;border-top:1px solid #f0f1f4}
    .oo-vactions button{border:0;background:none;font:inherit;font-size:11px;font-weight:800;color:var(--brand);cursor:pointer;padding:4px}
    .oo-pw{position:relative}
    .oo-pw button{position:absolute;right:14px;top:50%;transform:translateY(-50%);border:0;background:transparent;padding:0;font-size:11px;font-weight:800;color:#667085;cursor:pointer}
    .oo-remove{border:1px solid var(--line);background:#fff;border-radius:10px;padding:9px 11px;cursor:pointer;font-size:11px;font-weight:800;color:#667085}
    .oo-remove:hover{color:#E53935;border-color:#ffd6d9}
    .oo-steps{display:flex;gap:8px;margin-bottom:14px}
    .oo-step{padding:6px 11px;border-radius:999px;font-size:11px;font-weight:850;background:#eef0f4;color:#667085}
    .oo-step.is-on{background:#171717;color:#fff}
    @keyframes oo-in{from{opacity:0;transform:translateY(-4px)}to{opacity:1;transform:none}}
    @media (max-width:760px){.oo-row{grid-template-columns:1fr}.oo-num{display:none}}
</style>

<div class="page-head">
    <div>
        <h1>Operation Onboarding</h1>
        <p>Add Operation employees with their verticals and one common password.</p>
    </div>
    <a href="{{ route('admin.users.index', ['role' => 'operations']) }}" class="btn btn-secondary">View Operation Users</a>
</div>

@if($onboarded)
    <div class="flash flash-success" style="max-width:980px" role="status">{{ $successMessage }}</div>
    <div class="panel" style="max-width:980px;margin-bottom:14px"><div class="panel-body">
        <div class="section-title">Accounts created ({{ count($onboarded) }})</div>
        <div class="table-wrap"><table class="premium-table" style="min-width:560px">
            <thead><tr><th>Name</th><th>Email ID</th><th>Verticals</th><th>Role</th><th>Status</th></tr></thead>
            <tbody>
                @foreach($onboarded as $u)
                    <tr><td><strong>{{ $u['name'] }}</strong></td><td>{{ $u['email'] }}</td><td>{{ $u['verticals'] }}</td><td><span class="badge badge-dark">Operation</span></td><td><span class="badge badge-success">Active</span></td></tr>
                @endforeach
            </tbody>
        </table></div>
    </div></div>
@endif

@if($errors->any())
    <div class="flash flash-error" style="max-width:980px">
        @foreach($errors->all() as $message)<div>{{ $message }}</div>@endforeach
    </div>
@endif

<div class="panel" style="max-width:980px"><div class="panel-body"
    x-data="operationOnboarding({
        verticals: @js($verticals),
        initialGroups: @js($initialGroups),
        maxUsers: {{ (int) $maxUsers }},
        suggestUrl: @js(route('admin.operation-onboarding.suggestions')),
        statusUrl: @js(route('admin.operation-onboarding.email-status')),
        previewUrl: @js(route('admin.operation-onboarding.preview')),
        csrf: @js(csrf_token()),
    })">

    <div class="oo-steps">
        <span class="oo-step" :class="step === 'form' && 'is-on'">1. Enter details</span>
        <span class="oo-step" :class="step === 'preview' && 'is-on'">2. Preview &amp; confirm</span>
    </div>

    <template x-if="formErrors.length">
        <div class="flash flash-error"><template x-for="m in formErrors" :key="m"><div x-text="m"></div></template></div>
    </template>

    {{-- Enter in any field must never skip the preview: only a submit from step 2 goes through. --}}
    <form method="POST" action="{{ route('admin.operation-onboarding.store') }}" @submit="onSubmit($event)">
        @csrf
        {{-- What is actually submitted: one entry per email, carrying its group's verticals. --}}
        <template x-for="(entry, i) in entries()" :key="entry.id">
            <div>
                <input type="hidden" :name="`users[${i}][email]`" :value="entry.item.email">
                <template x-for="v in entry.row.verticals" :key="v"><input type="hidden" :name="`users[${i}][verticals][]`" :value="v"></template>
            </div>
        </template>

        {{-- Step 1: form --}}
        <div x-show="step === 'form'" x-transition.opacity>
            <div class="section-title">Operation users</div>
            <p class="oo-hint" style="margin:-6px 0 12px">Add one or more emails in each box (press Enter or comma after each, or paste a list), then pick one or more verticals for that group. Use another group for different verticals.</p>

            <template x-for="(row, i) in rows" :key="row.key">
                <div class="oo-row" :id="`oo-row-${row.key}`">
                    <div class="oo-num" x-text="i + 1"></div>

                    <div>
                        <label class="label">Email ID <span style="color:#667085;font-weight:600" x-show="row.emails.length" x-text="`(${row.emails.length})`"></span></label>
                        <div class="oo-tags" @click="document.getElementById(`oo-email-${row.key}`)?.focus()">
                            <template x-for="(item, ei) in row.emails" :key="item.email">
                                <span class="oo-chip" :class="item.error && 'is-bad'" :title="item.error || item.name">
                                    <span x-text="item.email"></span>
                                    <small x-show="item.name && !item.error" x-text="item.name"></small>
                                    <button type="button" title="Remove email" @click.stop="removeEmail(row, ei)">&times;</button>
                                </span>
                            </template>
                            <input type="text" autocomplete="off" :placeholder="row.emails.length ? 'Add another email\u2026' : 'Type a name or email\u2026'"
                                x-model="row.input"
                                :id="`oo-email-${row.key}`"
                                @input.debounce.250ms="suggest(row)"
                                @keydown="onKey(row, $event)"
                                @paste="setTimeout(() => commit(row), 0)"
                                @blur="setTimeout(() => { row.open = false; if (row.input.trim()) commit(row); }, 150)">
                            <div class="oo-suggest" x-show="row.open && row.suggestions.length" x-cloak>
                                <template x-for="(s, si) in row.suggestions" :key="s.email">
                                    <button type="button" :class="si === row.active && 'is-active'" :disabled="s.exists || isTaken(s.email)" @mousedown.prevent="pick(row, s)">
                                        <span><strong x-text="s.name"></strong><br><span style="color:#667085" x-text="s.email"></span></span>
                                        <span class="badge badge-danger" x-show="s.exists">Has account</span>
                                        <span class="badge badge-warning" x-show="!s.exists && isTaken(s.email)">Added</span>
                                    </button>
                                </template>
                            </div>
                        </div>
                        <div class="oo-hint" x-show="row.checking">Checking&hellip;</div>
                        <template x-for="m in row.errors" :key="m"><div class="oo-err" x-text="m"></div></template>
                    </div>

                    <div>
                        <label class="label">Verticals <span style="color:#667085;font-weight:600">(one or more)</span></label>
                        {{-- Multi-select dropdown: a checkbox list, kept open while picking. --}}
                        <div class="oo-vdd" @click.outside="row.vOpen = false" @keydown.escape.stop="row.vOpen = false">
                            <button type="button" class="oo-vbtn" :class="{ 'is-open': row.vOpen, 'has-error': row.verticalError }" @click="row.vOpen = !row.vOpen" :aria-expanded="row.vOpen" aria-haspopup="listbox" aria-label="Verticals">
                                <span class="oo-vbtn-text" :class="!row.verticals.length && 'is-empty'" x-text="verticalLabels(row) || 'Select Verticals'"></span>
                                <span class="oo-vcount" x-show="row.verticals.length > 1" x-text="row.verticals.length"></span>
                                <svg class="oo-vcaret" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
                            </button>
                            <div class="oo-vpop" x-show="row.vOpen" x-transition.opacity x-cloak role="listbox" aria-multiselectable="true" aria-label="Verticals">
                                <template x-for="(label, key) in verticals" :key="key">
                                    <label class="oo-vopt" :class="row.verticals.includes(key) && 'is-on'" role="option" :aria-selected="row.verticals.includes(key)">
                                        <input type="checkbox" :checked="row.verticals.includes(key)" @change="toggleVertical(row, key)">
                                        <span x-text="label"></span>
                                    </label>
                                </template>
                                <div class="oo-vactions">
                                    <button type="button" @click="row.verticals = Object.keys(verticals); row.verticalError = ''">Select all</button>
                                    <button type="button" @click="row.verticals = []">Clear</button>
                                    <button type="button" @click="row.vOpen = false">Done</button>
                                </div>
                            </div>
                        </div>
                        <div class="oo-hint" x-show="row.verticals.length && row.emails.length > 1" x-text="`Applies to all ${row.emails.length} emails in this group`"></div>
                        <div class="oo-err" x-show="row.verticalError" x-text="row.verticalError"></div>
                    </div>

                    <div style="padding-top:22px">
                        <button type="button" class="oo-remove" x-show="rows.length > 1" @click="removeRow(row)">Remove</button>
                    </div>
                </div>
            </template>

            <div style="margin-top:12px;display:flex;align-items:center;gap:12px;flex-wrap:wrap">
                <button type="button" class="btn btn-secondary" @click="addRow()" :disabled="totalEmails() >= maxUsers">+ Add Another Operation User</button>
                <span class="oo-hint" style="margin:0" x-text="`${totalEmails()} user(s) added \u00b7 max ${maxUsers}`"></span>
            </div>

            <div class="section-title" style="margin-top:22px">Common password</div>
            <p class="oo-hint" style="margin:-6px 0 12px">Every user added above signs in with this password. Minimum 8 characters.</p>
            <div class="form-grid">
                <div>
                    <label class="label" for="oo-password">Password</label>
                    <div class="oo-pw">
                        <input class="premium-input" id="oo-password" name="password" autocomplete="new-password" :type="showPassword ? 'text' : 'password'" x-model="password" style="padding-right:65px">
                        <button type="button" @click="showPassword = !showPassword" x-text="showPassword ? 'Hide' : 'Show'"></button>
                    </div>
                    <div class="oo-err" x-show="passwordError" x-text="passwordError"></div>
                </div>
                <div>
                    <label class="label" for="oo-password-confirmation">Confirm Password</label>
                    <div class="oo-pw">
                        <input class="premium-input" id="oo-password-confirmation" name="password_confirmation" autocomplete="new-password" :type="showConfirm ? 'text' : 'password'" x-model="passwordConfirmation" style="padding-right:65px">
                        <button type="button" @click="showConfirm = !showConfirm" x-text="showConfirm ? 'Hide' : 'Show'"></button>
                    </div>
                    <div class="oo-err" x-show="confirmError" x-text="confirmError"></div>
                </div>
            </div>

            <div class="form-actions">
                <a class="btn btn-secondary" href="{{ route('admin.users.index') }}">Cancel</a>
                <button type="button" class="btn btn-primary" @click="goPreview()" :disabled="previewing">
                    <span class="btn-spinner" x-show="previewing" x-cloak></span>
                    <span x-text="previewing ? 'Checking\u2026' : 'Preview & Confirm'"></span>
                </button>
            </div>
        </div>

        {{-- Step 2: preview - nothing is created until Confirm & Add --}}
        <div x-show="step === 'preview'" x-cloak x-transition.opacity>
            <div class="section-title">Preview &mdash; <span x-text="totalEmails()"></span> account(s) will be created with the Operation role</div>
            <div class="table-wrap">
                <table class="premium-table" style="min-width:640px">
                    <thead><tr><th>#</th><th>Email ID</th><th>Name</th><th>Verticals</th><th>Role</th><th>Account Status</th><th>Action</th></tr></thead>
                    <tbody>
                        <template x-for="(entry, i) in entries()" :key="entry.id">
                            <tr>
                                <td x-text="i + 1"></td>
                                <td><strong x-text="entry.item.email"></strong></td>
                                <td x-text="entry.item.name || '\u2014'"></td>
                                <td x-text="verticalLabels(entry.row) || '\u2014'"></td>
                                <td><span class="badge badge-dark">Operation</span></td>
                                <td><span class="badge badge-success" x-text="entry.item.status || 'Ready'"></span></td>
                                <td>
                                    <div style="display:flex;gap:6px">
                                        <button type="button" class="btn btn-secondary" @click="editRow(entry.row)">Edit</button>
                                        <button type="button" class="btn btn-danger" @click="removeFromPreview(entry)">Remove</button>
                                    </div>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
            <p class="oo-hint">Role: Operation &middot; Account status: Active &middot; Password: the common password you entered (not shown).</p>

            <div class="form-actions">
                <button type="button" class="btn btn-secondary" @click="step = 'form'" :disabled="submitting">&larr; Back / Edit</button>
                <button type="submit" class="btn btn-primary" :disabled="submitting || !totalEmails()">
                    <span class="btn-spinner" x-show="submitting" x-cloak></span>
                    <span x-text="submitting ? 'Creating accounts\u2026' : 'Confirm & Add'"></span>
                </button>
            </div>
        </div>
    </form>
</div></div>

<script>
function operationOnboarding(config) {
    const EMAIL_RE = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
    const SEPARATORS = /[\s,;]+/;
    let nextKey = 1;
    const makeRow = (emails = [], verticals = []) => ({
        key: nextKey++, emails: [], input: emails.join(', '), verticals: [...verticals],
        suggestions: [], open: false, active: -1, checking: false,
        errors: [], verticalError: '', vOpen: false,
    });

    return {
        ...config,
        step: 'form',
        rows: [],
        password: '',
        passwordConfirmation: '',
        showPassword: false,
        showConfirm: false,
        passwordError: '',
        confirmError: '',
        formErrors: [],
        previewing: false,
        submitting: false,

        init() {
            const groups = this.initialGroups.length ? this.initialGroups : [{ emails: [], verticals: [] }];
            this.rows = groups.map(g => makeRow(g.emails, g.verticals || []));
            // Restored entries: turn them back into chips (re-checked against existing accounts).
            this.rows.forEach(row => { if (row.input) this.commit(row); });
        },

        toggleVertical(row, key) {
            // Kept in the standard order, so the same set always reads the same way.
            const on = row.verticals.includes(key) ? row.verticals.filter(v => v !== key) : [...row.verticals, key];
            row.verticals = Object.keys(this.verticals).filter(v => on.includes(v));
            row.verticalError = '';
        },

        verticalLabels(row) {
            return row.verticals.map(v => this.verticals[v]).join(', ');
        },

        /** Every email in every group, in order - one account each. */
        entries() {
            return this.rows.flatMap(row => row.emails.map(item => ({ id: `${row.key}|${item.email}`, row, item })));
        },

        totalEmails() {
            return this.rows.reduce((n, r) => n + r.emails.length, 0);
        },

        isTaken(email) {
            return this.rows.some(r => r.emails.some(e => e.email === email));
        },

        addRow() {
            const row = makeRow();
            this.rows.push(row);
            this.$nextTick(() => document.getElementById(`oo-email-${row.key}`)?.focus());
        },

        removeRow(row) {
            this.rows = this.rows.filter(r => r !== row);
            if (!this.rows.length) this.rows.push(makeRow());
        },

        removeEmail(row, index) {
            row.emails.splice(index, 1);
            row.errors = [];
        },

        removeFromPreview(entry) {
            entry.row.emails = entry.row.emails.filter(e => e !== entry.item);
            if (!entry.row.emails.length && this.rows.length > 1) this.rows = this.rows.filter(r => r !== entry.row);
            if (!this.totalEmails()) this.step = 'form';
        },

        editRow(row) {
            this.step = 'form';
            this.$nextTick(() => document.getElementById(`oo-row-${row.key}`)?.scrollIntoView({ behavior: 'smooth', block: 'center' }));
        },

        onKey(row, e) {
            if (e.key === 'ArrowDown') { e.preventDefault(); this.move(row, 1); return; }
            if (e.key === 'ArrowUp') { e.preventDefault(); this.move(row, -1); return; }
            if (e.key === 'Escape') { row.open = false; return; }
            if (e.key === 'Backspace' && !row.input && row.emails.length) { row.emails.pop(); return; }
            if (e.key === 'Enter' || e.key === ',' || e.key === ';' || (e.key === ' ' && row.input.trim())) {
                e.preventDefault();
                if (e.key === 'Enter' && row.open && row.active >= 0) this.pick(row, row.suggestions[row.active]);
                else this.commit(row);
            }
        },

        async suggest(row) {
            const q = row.input.trim();
            if (q.length < 2 || SEPARATORS.test(q)) { row.suggestions = []; row.open = false; return; }
            try {
                const res = await fetch(`${this.suggestUrl}?q=${encodeURIComponent(q)}`, { headers: { Accept: 'application/json' } });
                const json = await res.json();
                if (row.input.trim() !== q) return; // a newer keystroke won
                row.suggestions = json.data || [];
                row.active = -1;
                row.open = row.suggestions.length > 0;
            } catch (e) { row.suggestions = []; row.open = false; }
        },

        move(row, step) {
            if (!row.open || !row.suggestions.length) return;
            // Skip suggestions that cannot be added (existing account / already in the list).
            const n = row.suggestions.length;
            for (let tries = 0, i = row.active; tries < n; tries++) {
                i = (i + step + n) % n;
                const s = row.suggestions[i];
                if (!s.exists && !this.isTaken(s.email)) { row.active = i; return; }
            }
        },

        pick(row, s) {
            if (!s) return;
            if (s.exists) { row.errors = [`${s.email} already has an account.`]; return; }
            if (this.isTaken(s.email)) { row.errors = [`${s.email} is already in this list.`]; return; }
            row.input = s.email;
            row.open = false;
            this.commit(row, { [s.email]: s.name });
        },

        /** Turn whatever is typed/pasted in the box into chips; anything invalid stays in the box with a message. */
        async commit(row, names = {}) {
            const tokens = [...new Set(row.input.split(SEPARATORS).map(t => t.trim().toLowerCase()).filter(Boolean))];
            row.open = false;
            row.suggestions = [];
            if (!tokens.length) { row.input = ''; return; }

            const errors = [];
            const leftover = [];
            const candidates = [];
            for (const email of tokens) {
                if (!EMAIL_RE.test(email)) { errors.push(`"${email}" is not a valid email address.`); leftover.push(email); }
                else if (this.isTaken(email)) { errors.push(`${email} is already in this list.`); }
                else if (this.totalEmails() + candidates.length >= this.maxUsers) { errors.push(`You can onboard at most ${this.maxUsers} users at a time.`); leftover.push(email); }
                else candidates.push(email);
            }
            row.input = leftover.join(', ');

            row.checking = candidates.length > 0;
            const checked = await Promise.all(candidates.map(async email => {
                try {
                    const res = await fetch(`${this.statusUrl}?email=${encodeURIComponent(email)}`, { headers: { Accept: 'application/json' } });
                    return { email, exists: (await res.json()).exists };
                } catch (e) { return { email, exists: false }; } // the server checks again at preview and on confirm
            }));
            row.checking = false;

            for (const { email, exists } of checked) {
                if (exists) errors.push(`${email} already has an account.`);
                else if (this.isTaken(email)) errors.push(`${email} is already in this list.`);
                else row.emails.push({ email, name: names[email] || '', status: '', error: '' });
            }
            row.errors = errors;
        },

        validateLocally() {
            let ok = true;
            this.formErrors = [];
            this.rows.forEach(row => {
                row.verticalError = '';
                if (row.input.trim()) { row.errors = [`Press Enter to add "${row.input.trim()}", or clear it.`]; ok = false; }
                else if (!row.emails.length) { row.errors = ['Add at least one email address.']; ok = false; }
                if (!row.verticals.length) { row.verticalError = 'Select at least one vertical.'; ok = false; }
                if (row.emails.some(e => e.error)) ok = false;
            });
            this.passwordError = this.password.length < 8 ? 'Password must be at least 8 characters.' : '';
            this.confirmError = this.password !== this.passwordConfirmation ? 'Password and Confirm Password do not match.' : '';
            return ok && !this.passwordError && !this.confirmError;
        },

        onSubmit(e) {
            if (this.step !== 'preview' || this.submitting || !this.totalEmails()) {
                e.preventDefault();
                if (this.step === 'form') this.goPreview();
                return;
            }
            this.submitting = true; // blocks a second Confirm & Add
        },

        async goPreview() {
            if (this.previewing) return;
            if (this.rows.some(r => r.checking)) return;
            this.rows.forEach(r => { r.errors = []; r.emails.forEach(e => e.error = ''); });
            if (!this.validateLocally()) return;
            this.previewing = true;
            try {
                const list = this.entries();
                const res = await fetch(this.previewUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-CSRF-TOKEN': this.csrf },
                    body: JSON.stringify({
                        users: list.map(e => ({ email: e.item.email, verticals: e.row.verticals })),
                        password: this.password,
                        password_confirmation: this.passwordConfirmation,
                    }),
                });
                const json = await res.json();
                if (res.status === 419) { this.formErrors = ['Your session has expired. Reload the page and try again.']; return; }
                if (res.status === 422) { this.applyServerErrors(json.errors || {}, list); return; }
                if (!res.ok) { this.formErrors = ['Could not check the list. Please try again.']; return; }
                json.users.forEach((u, i) => { if (list[i]) { list[i].item.name = u.name; list[i].item.status = u.status; } });
                this.step = 'preview';
                window.scrollTo({ top: 0, behavior: 'smooth' });
            } catch (e) {
                this.formErrors = ['Could not reach the server. Please try again.'];
            } finally {
                this.previewing = false;
            }
        },

        applyServerErrors(errors, list) {
            const general = [];
            Object.entries(errors).forEach(([field, messages]) => {
                const m = field.match(/^users\.(\d+)\.(email|verticals|unknown_verticals)/);
                const entry = m && list[+m[1]];
                if (entry && m[2] === 'email') {
                    entry.item.error = messages[0];
                    entry.row.errors.push(messages[0].replace(/^Row \d+: /, ''));
                } else if (entry) {
                    entry.row.verticalError = messages[0].replace(/^Row \d+: /, '');
                } else if (field === 'password') {
                    if (messages[0].includes('match')) this.confirmError = messages[0]; else this.passwordError = messages[0];
                } else {
                    general.push(messages[0]);
                }
            });
            this.formErrors = general.length ? general : ['Please fix the highlighted fields.'];
        },
    };
}
</script>
@endsection
