{{-- Sign-in pages: the site logo drawn, designed, reviewed and printed (components/auth-art) beside a plain form. Styles: css/auth-studio.css --}}
@props(['title', 'text' => null])
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Mona+Sans:wdth,wght@75..125,200..900&display=swap">
<link rel="stylesheet" href="{{ asset('css/auth-studio.css') }}?v={{ @filemtime(public_path('css/auth-studio.css')) }}">
<div class="au">
    <x-auth-art />
    <main class="au-side">
        <header class="au-top">
            <div class="au-brand">
                <svg viewBox="243 283 767 661" aria-hidden="true"><use href="#auA"/><use href="#auPen"/></svg>
                <span>Design Task Manager</span>
            </div>
            <img src="{{ asset('images/adinn-logo.png') }}" alt="Adinn Advertising Services Ltd." width="2048" height="828" class="au-company">
        </header>
        <div class="au-form" id="auForm">
            <h1>{{ $title }}</h1>
            @if($text)<p class="au-text">{{ $text }}</p>@endif
            @if(session('status'))<div class="au-note is-good" role="status">{{ session('status') }}</div>@endif
            @if($errors->any())<div class="au-note" role="alert">{{ $errors->first() }}</div>@endif
            {{ $slot }}
            <i class="au-pick" id="auPick" aria-hidden="true"></i>
        </div>
        <small class="au-foot">For Adinn employees. Need access? Ask your admin.</small>
    </main>
</div>
<script>
    /* The field in use is selected like an object in a design program: one frame with four handles that moves from field to field. */
    (() => {
        const form = document.getElementById('auForm'), pick = document.getElementById('auPick');
        let now = null;
        const place = () => {
            if (!now) return;
            const f = form.getBoundingClientRect(), r = now.getBoundingClientRect();
            pick.style.cssText = `width:${now.offsetWidth}px;height:${now.offsetHeight}px;transform:translate(${r.left - f.left}px,${r.top - f.top}px)`;
        };
        const choose = el => {
            now = el;
            if (el) { if (!pick.classList.contains('is-on')) pick.classList.add('is-still'); place(); void pick.offsetWidth; pick.classList.remove('is-still'); }
            pick.classList.toggle('is-on', !!el);
        };
        const target = el => el && form.contains(el) ? el.closest('.au-field') || (el.matches('.au-go:focus-visible') ? el : null) : null;
        form.classList.add('has-pick');
        form.addEventListener('focusin', e => choose(target(e.target)));
        form.addEventListener('focusout', e => { if (!form.contains(e.relatedTarget)) choose(null); });
        new ResizeObserver(place).observe(form);
        /* the first field is focused by the browser, sometimes before the window itself has the focus */
        const start = () => { if (!now) choose(target(document.activeElement)); };
        start(); addEventListener('load', start);
        /* the button fills with print dots from where the pointer enters */
        form.querySelectorAll('.au-go').forEach(b => ['pointerenter', 'pointerleave'].forEach(t => b.addEventListener(t, e => {
            const r = b.getBoundingClientRect();
            b.style.setProperty('--x', e.clientX - r.left + 'px'); b.style.setProperty('--y', e.clientY - r.top + 'px');
        })));
    })();
</script>
