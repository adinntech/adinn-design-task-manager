@extends('layouts.guest')

@section('title', 'Sign in - Adinn Design Task Manager')

@section('content')
<link rel="stylesheet" href="{{ asset('css/auth-login.css') }}?v={{ @filemtime(public_path('css/auth-login.css')) }}">
@php
    $slides = [
        ['login-1-bd.webp', 'BD raises the brief', 'Client requirements captured once, clearly.'],
        ['login-2-designer.webp', 'Designers create', 'Artwork built, reviewed and approved in one place.'],
        ['login-3-operations.webp', 'Operations verifies', 'Print files checked before they reach the machine.'],
        ['login-4-printing.webp', 'Printing delivers', 'Jobs printed, tracked and collected on schedule.'],
    ];
@endphp
<div class="auth-shell auth-split" x-data="{ i: 0, n: {{ count($slides) }}, t: null, go(k) { this.i = k; this.reset(); }, reset() { clearInterval(this.t); this.t = setInterval(() => this.i = (this.i + 1) % this.n, 6500); } }" x-init="reset()">
    <aside class="auth-hero" aria-hidden="true">
        @foreach($slides as $k => $s)
            <div class="auth-slide" :class="i === {{ $k }} && 'is-on'" style="background-image:url('{{ asset('images/'.$s[0]) }}')"></div>
        @endforeach
        <span class="auth-ring r1"></span><span class="auth-ring r2"></span><span class="auth-ring r3"></span>
        <span class="auth-hero-top"><i></i>Design Task Manager</span>
        <div>
            <h2>From brief to print, all in one place.</h2>
            <p>Request, design, review, approve and print without chasing messages. Every job, every status, one shared workspace.</p>
            <ul class="auth-flow"><li :class="i === 0 && 'is-on'"><b>1</b>BD</li><li :class="i === 1 && 'is-on'"><b>2</b>Designer</li><li :class="i === 2 && 'is-on'"><b>3</b>Operations</li><li :class="i === 3 && 'is-on'"><b>4</b>Printing</li></ul>
        </div>
        <div class="auth-cap">
            <div class="auth-cap-txt">
                @foreach($slides as $k => $s)
                    <div :class="i === {{ $k }} && 'is-on'"><strong>{{ $s[1] }}</strong><span>{{ $s[2] }}</span></div>
                @endforeach
            </div>
            <div class="auth-dots">
                @foreach($slides as $k => $s)
                    <button type="button" :class="i === {{ $k }} && 'is-on'" @click="go({{ $k }})" tabindex="-1"></button>
                @endforeach
            </div>
        </div>
    </aside>

    <div class="auth-pane">
        <div class="auth-card">
            <div class="auth-brand">
                <img src="{{ asset('images/adinn-logo.png') }}" alt="Adinn Advertising Services Ltd." class="auth-logo">
            </div>

            <h1>Welcome back</h1>
            <p>Sign in to Adinn Design Task Manager. Your workspace will open automatically based on your account role.</p>

            @if(session('status'))
                <div class="flash flash-success">{{ session('status') }}</div>
            @endif
            @if($errors->any())
                <div class="flash flash-error" role="alert">{{ $errors->first() }}</div>
            @endif

            <form method="POST" action="{{ route('login.store') }}" x-data="{ busy: false, caps: false, show: false }" @submit="busy = true">
                @csrf
                <div class="auth-group">
                    <label class="label" for="login">Username / Email / Employee Code</label>
                    <div class="auth-field">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="12" cy="8" r="4"/><path d="M4 21c0-4.4 3.6-7 8-7s8 2.6 8 7"/></svg>
                        <input class="premium-input" id="login" name="login" type="text" value="{{ old('login') }}" autocomplete="username" required autofocus placeholder="Username, email or employee code">
                    </div>
                </div>

                <div class="auth-group">
                    <label class="label" for="password">Password</label>
                    <div class="auth-field">
                        <svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="10" width="16" height="11" rx="2.5"/><path d="M8 10V7a4 4 0 0 1 8 0v3"/></svg>
                        <input class="premium-input" id="password" name="password" :type="show ? 'text' : 'password'" autocomplete="current-password" required placeholder="Enter your password" @keyup="caps = $event.getModifierState && $event.getModifierState('CapsLock')" @blur="caps = false">
                        <button type="button" class="auth-eye" @click="show = !show" :aria-label="show ? 'Hide password' : 'Show password'">
                            <svg x-show="!show" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.6-7 10-7 10 7 10 7-3.6 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/></svg>
                            <svg x-show="show" x-cloak viewBox="0 0 24 24" aria-hidden="true"><path d="M3 3l18 18M10.6 6.2A10 10 0 0 1 12 6c6.4 0 10 6 10 6a17 17 0 0 1-3.2 3.9M6.5 7.6C3.9 9.3 2 12 2 12s3.6 6 10 6a9.7 9.7 0 0 0 4.2-.9"/></svg>
                        </button>
                    </div>
                    <p class="auth-caps" x-show="caps" x-cloak>Caps Lock is on</p>
                </div>

                <div class="auth-options">
                    <label class="auth-check"><input type="checkbox" name="remember" value="1"><span>Keep me signed in</span></label>
                    <a href="{{ route('password.request') }}" class="auth-forgot">Forgot password?</a>
                </div>

                <button class="btn btn-primary auth-submit" type="submit" :disabled="busy" :class="busy && 'is-busy'">
                    <span x-show="!busy" class="auth-go">Sign in to workspace<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 12h14M13 6l6 6-6 6"/></svg></span>
                    <span x-show="busy" x-cloak class="auth-wait"><i></i>Signing in...</span>
                </button>
            </form>

            <div class="auth-foot"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3l7 3v5c0 4.5-3 8.2-7 10-4-1.8-7-5.5-7-10V6z"/><path d="m9 12 2 2 4-4"/></svg>Authorized Adinn employees only. Your account role determines the workspace and permissions available after sign in.</div>
        </div>
    </div>
</div>
<svg width="0" height="0" style="position:absolute" aria-hidden="true"><filter id="lg" x="0" y="0" width="100%" height="100%" color-interpolation-filters="sRGB"><feTurbulence type="fractalNoise" baseFrequency="0.012 0.02" numOctaves="2" seed="3" result="n"/><feGaussianBlur in="n" stdDeviation="2" result="nb"/><feDisplacementMap in="SourceGraphic" in2="nb" scale="16" xChannelSelector="R" yChannelSelector="G"/></filter></svg>
<script>
(() => {
    if (window.chrome) document.documentElement.classList.add("lg-fx"); // Chromium: refraction via SVG backdrop filter
    const glass = () => document.querySelectorAll(".auth-flow li, .auth-hero-top, .auth-cap");
    let raf = 0, ev = null;
    const paint = () => {
        raf = 0;
        glass().forEach((el) => {
            const r = el.getBoundingClientRect(), cx = r.left + r.width / 2, cy = r.top + r.height / 2;
            el.style.setProperty("--lx", (ev.clientX - r.left) + "px");
            el.style.setProperty("--ly", (ev.clientY - r.top) + "px");
            el.style.setProperty("--ang", (Math.atan2(ev.clientY - cy, ev.clientX - cx) * 180 / Math.PI + 90) + "deg");
        });
    };
    addEventListener("pointermove", (e) => { ev = e; if (!raf) raf = requestAnimationFrame(paint); }, { passive: true });
})();
</script>
@endsection
