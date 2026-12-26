{{-- Decorative wide-format printer for the Submission Job header (drawn in SVG, no image file). --}}
<div class="sj-hero-art" aria-hidden="true">
    <svg viewBox="0 0 360 150" xmlns="http://www.w3.org/2000/svg" focusable="false">
        <defs>
            <linearGradient id="sjBody" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#555a63"/><stop offset="1" stop-color="#1f2227"/></linearGradient>
            <linearGradient id="sjTop" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#2a2d33"/><stop offset=".5" stop-color="#6a707a"/><stop offset="1" stop-color="#2a2d33"/></linearGradient>
            <linearGradient id="sjSheet" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#e53935"/><stop offset=".25" stop-color="#ffb300"/><stop offset=".5" stop-color="#43a047"/><stop offset=".75" stop-color="#1e88e5"/><stop offset="1" stop-color="#8e24aa"/></linearGradient>
        </defs>
        <path d="M296 0h30l-70 150h-30z" fill="#e53935" opacity=".85"/>
        <path d="M336 0h24v8l-66 142h-24z" fill="#c62828" opacity=".55"/>
        <ellipse cx="150" cy="140" rx="128" ry="7" fill="#000" opacity=".08"/>
        {{-- stand --}}
        <rect x="52" y="78" width="9" height="58" rx="2" fill="#2a2d33"/>
        <rect x="229" y="78" width="9" height="58" rx="2" fill="#2a2d33"/>
        <rect x="40" y="132" width="34" height="6" rx="3" fill="#15171a"/>
        <rect x="216" y="132" width="34" height="6" rx="3" fill="#15171a"/>
        {{-- printed sheet coming out of the front --}}
        <path d="M68 70h154l20 52H48z" fill="url(#sjSheet)"/>
        <path d="M68 70h154l20 52H48z" fill="#fff" opacity=".16"/>
        <path d="M86 88h44M140 96h56M96 108h76" stroke="#fff" stroke-width="3" stroke-linecap="round" opacity=".6"/>
        {{-- body --}}
        <rect x="26" y="30" width="238" height="44" rx="9" fill="url(#sjBody)"/>
        <rect x="26" y="22" width="238" height="14" rx="6" fill="url(#sjTop)"/>
        <rect x="40" y="60" width="210" height="9" rx="4" fill="#111316"/>
        <rect x="46" y="42" width="128" height="5" rx="2.5" fill="#737985"/>
        <rect x="206" y="38" width="42" height="15" rx="3" fill="#9fd3ff"/>
        <circle cx="38" cy="45" r="4" fill="#e53935"/>
    </svg>
</div>
