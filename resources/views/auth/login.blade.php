@extends('layouts.guest')

@section('title', 'Sign in - Adinn Design Task Manager')

@section('content')
<x-auth-studio title="Sign in" text="One login for BD, Design, Operations and Printing.">
    <form method="POST" action="{{ route('login.store') }}" class="is-live" x-data="signIn(@js($errors->has('login')))" @submit.prevent="send" @pageshow.window="$event.persisted && location.reload()">
        @csrf
        <div class="au-note" role="alert" x-show="error" x-text="error" x-cloak></div>
        <div class="au-group">
            <label for="login">Username, email or employee code</label>
            <div class="au-field"><input class="au-in" id="login" name="login" type="text" value="{{ old('login') }}" autocomplete="username" autocapitalize="none" spellcheck="false" required autofocus @error('login') aria-invalid="true" @enderror :aria-invalid="bad ? 'true' : null" x-ref="login" @input="bad = false; known()" @change="known()"></div>
        </div>
        <div class="au-group">
            <label for="password">Password</label>
            <div class="au-field is-pass">
                <input class="au-in" id="password" name="password" type="password" :type="show ? 'text' : 'password'" autocomplete="current-password" required x-ref="password" @keyup="caps = $event.getModifierState && $event.getModifierState('CapsLock')" @blur="caps = false">
                <button type="button" @click="show = !show" :aria-pressed="show.toString()" aria-label="Show password" x-text="show ? 'Hide' : 'Show'">Show</button>
            </div>
            <p class="au-caps" x-show="caps" x-cloak>Caps Lock is on</p>
        </div>
        <div class="au-row">
            <label class="au-check"><input type="checkbox" name="remember" value="1"><svg viewBox="0 0 20 20" aria-hidden="true"><path pathLength="1" d="M4.5 10.8c1.4 1 2.6 2.3 3.5 4C9.6 10.6 12 7 16 4.2"/></svg><span>Keep me signed in</span></label>
            <a href="{{ route('password.request') }}">Forgot password?</a>
        </div>
        <button class="au-go" type="submit" :disabled="busy" x-text="busy ? 'Signing in…' : 'Sign in'">Sign in</button>
    </form>
</x-auth-studio>
<script>
    /*
     * The artwork follows the person who signs in: it opens at the stage of their role.
     * While the name is typed the server is asked for the role (unless LOGIN_ROLE_PREVIEW is off). Accounts that
     * signed in here before open at once: this browser keeps their role under a hash of what was typed.
     */
    window.signIn = bad => {
        const roles = @js([
            'bd' => ['brief', 'Every task starts with your brief.'],
            'designer' => ['design', 'You turn the brief into the design.'],
            'designer_head' => ['review', 'You guide the designers and approve requests.'],
            'operations' => ['print', 'You check the print file and send it to print.'],
            'operations_head' => ['plan', 'You plan and follow every print job.'],
            'printing_manager' => ['press', 'You plan the print jobs and the shifts.'],
            'printer' => ['press', 'You print the jobs of your shift.'],
            'store_manager' => ['print', ''],
            'admin' => ['all', 'You see every stage.'],
        ]), labels = @js(App\Models\User::ROLE_LABELS);
        const art = document.querySelector('.au-art'), hi = art.querySelector('.au-hi');
        const open = (role, title, line) => {
            const was = art.dataset.stage;
            art.dataset.stage = roles[role][0];
            hi.firstElementChild.textContent = title; hi.lastElementChild.textContent = line;
            return was !== art.dataset.stage;
        };
        const key = text => { let h = 2166136261; for (const c of text.trim().toLowerCase()) h = Math.imul(h ^ c.codePointAt(0), 16777619) >>> 0; return h.toString(36); };
        const read = () => { try { return JSON.parse(localStorage.getItem('sign-in-roles')) || {}; } catch { return {}; } };
        const keep = (text, role) => { try { const all = read(), k = key(text); delete all[k]; all[k] = role; localStorage.setItem('sign-in-roles', JSON.stringify(Object.fromEntries(Object.entries(all).slice(-20)))); } catch {} };
        const token = () => decodeURIComponent((document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/) || [])[1] || '');
        const asked = new Map(), url = @js(config('auth.sign_in_role_preview') ? route('login.role') : null);
        const ask = async text => {
            if (!asked.has(text)) {
                const answer = await fetch(url, {
                    method: 'POST', credentials: 'same-origin', body: JSON.stringify({ login: text }),
                    headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': token() },
                });
                if (!answer.ok) return null;
                asked.set(text, (await answer.json()).role);
            }
            return asked.get(text);
        };
        const wait = ms => new Promise(done => setTimeout(done, ms));

        return {
            bad, pause: 0, busy: false, caps: false, show: false, error: '',
            init() { this.known(); addEventListener('load', () => this.known()); },
            known() {
                const typed = () => this.$refs.login.value.trim(), text = typed(), kept = text && read()[key(text)];
                const show = role => roles[role] ? open(role, labels[role], roles[role][1]) : delete art.dataset.stage;
                clearTimeout(this.pause);
                show(kept || asked.get(text));
                if (kept || !url || text.length < 3) return;
                // half an email address is not worth a question
                if (/@/.test(text) && !/@[^@\s]+\.[a-z]{2,}$/i.test(text)) return;
                this.pause = setTimeout(() => ask(text).then(role => { if (!this.busy && typed() === text) show(role); }).catch(() => {}), asked.has(text) ? 0 : 350);
            },
            async send(event) {
                if (this.busy) return;
                const form = event.target, data = new FormData(form);
                const headers = { Accept: 'application/json' };
                if (token()) { data.delete('_token'); headers['X-XSRF-TOKEN'] = token(); }
                this.busy = true; this.error = ''; this.bad = false;
                document.querySelectorAll('.au-form > .au-note').forEach(note => note.remove());
                try {
                    const answer = await fetch(form.action, { method: 'POST', body: data, headers, credentials: 'same-origin' });
                    if (answer.status === 422) {
                        this.error = Object.values((await answer.json()).errors)[0][0];
                        this.busy = false; this.bad = true; this.$refs.password.value = '';
                        this.$nextTick(() => this.$refs.password.focus());
                        return;
                    }
                    if (answer.status === 419) return location.reload();
                    if (answer.ok) {
                        const who = await answer.json();
                        if (roles[who.role]) {
                            keep(data.get('login'), who.role);
                            const moved = open(who.role, 'Hi, ' + who.name, labels[who.role]);
                            await wait(matchMedia('(prefers-reduced-motion: reduce)').matches ? 300 : moved ? 1150 : 550);
                        }
                        return location.assign(who.to);
                    }
                } catch {}
                form.submit();
            },
        };
    };
</script>
@endsection
