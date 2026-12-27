/* Production calendar ("atelier" look): the moving background of the day panel.
   A printed flex hangs in the red studio light. The date is printed on it, so it moves with the folds. It turns
   like the drums of a counter: every figure rolls through the numbers between, and when it lands a ripple runs through the cloth. One small WebGL canvas behind the panel's texts, no library.
   Elements with data-glass lie on the cloth as liquid glass: it bends the folds at its rim, gathers their light, and its highlight
   follows the pointer. data-glass="drop" also stretches while it slides. Their place and size are read from the page.
   Without WebGL nothing happens: the panel keeps its CSS light and its plain date. With "reduce motion" the cloth hangs still.
   Use: const cloth = calendarCloth(panel, canvas, number); cloth.show(text, forward, light 0..1, alarm 0..1);
        cloth.rest(true) holds it still once the date has landed. calendarPopCloth(panel, number) is the one of the popup;
        calendarSwatch(place, day, goal) prints the chosen day of the calendar: halftone dots that spread from the click and then breathe. */
(function () {
    const VERTEX = 'attribute vec2 a;void main(){gl_Position=vec4(a,0.,1.);}';
    const FRAGMENT = `
precision highp float;
uniform vec2 uSize;            // the panel, in CSS pixels
uniform vec3 uPiece;            // the chosen day: its place on the page, and 1; the panel: zeros
uniform float uRatio, uTime, uLight, uAlarm, uGust, uWave;
uniform vec3 uHand;            // pointer x, y and how much it presses
uniform vec4 uBox;             // the area of the date: left, top, width, height
uniform vec2 uCore;            // the middle of the date: from there the ripple starts
uniform sampler2D uInk;
uniform vec4 uGlass[3];         // panes of glass: left, top, width, height
uniform vec3 uGloss[3];         // of each: corner, how visible, how much pointed at
float hash(vec2 p){p=fract(p*vec2(123.34,456.21));p+=dot(p,p+45.32);return fract(p.x*p.y);}
float noise(vec2 p){vec2 i=floor(p),f=fract(p);f=f*f*f*(f*(f*6.-15.)+10.);
    return mix(mix(hash(i),hash(i+vec2(1,0)),f.x),mix(hash(i+vec2(0,1)),hash(i+vec2(1,1)),f.x),f.y);}
// height of the cloth: broad folds that fall from the light, finer ones between them
float cloth(vec2 p){
    float t=uTime*.15;
    vec2 q=p/300.;
    float side=uLight*2.-1.;
    q.x+=side*q.y*.3+(noise(q*vec2(.9,1.1)+t*.3)-.5)*.5;    // the folds lean away from the light and wander
    float n=noise(q*vec2(1.7,.7)+vec2(t*.5,-t*.35)), m=noise(q*vec2(3.1,.9)+vec2(-t*.4,t*.3)+7.);
    float a=sin(q.x*7.4+n*3.6+t*.9), b=sin(q.x*15.5+m*4.6-q.y*1.1-t*1.1);
    float broad=1.-pow(abs(a),1.35)*1.5, fine=1.-abs(b)*1.3;   // rounded backs, narrow valleys
    float h=broad*.46+fine*.13*(.35+n)+(n-.5)*.5;
    float r=length((p-uCore)*vec2(1.,.8))-uWave*430.;        // the ring of the ripple, uWave seconds old
    h+=uGust*.55*cos(r/15.)*exp(-r*r/2600.);
    vec2 d=(p-uHand.xy)/86.;
    return h-uHand.z*.9*exp(-dot(d,d));                  // the pointer presses it in
}
// The chosen day: a printed screen of dots that stays where it is on the page while the tile moves over it
vec3 dots(vec2 p){
    float tall=smoothstep(1.2,2.4,uSize.y/uSize.x), pitch=mix(5.4,6.6,tall);       // the month's tile, the week's column
    mat2 turn=mat2(.7071,.7071,-.7071,.7071);
    vec2 g=(p+uPiece.xy)*turn/pitch, one=floor(g)+.5, mid=turn*one*pitch-uPiece.xy, at=mid/uSize;
    float amount=smoothstep(mix(.97,.92,tall),mix(1.40,1.64,tall),at.y+at.x*.36);  // dense in the lower corner, next to none behind the texts
    amount*=.62+.76*noise((mid+uPiece.xy)/64.+vec2(uTime*.34,-uTime*.22));         // it breathes
    float d=length(mid-uCore), front=uWave*max(300.,uSize.y*1.15), ring=(d-front)/38.;
    amount=amount*smoothstep(0.,70.,front-d)+.42*exp(-ring*ring)*exp(-uWave*1.5);  // the ink spreads from the click
    vec2 h=(mid-uHand.xy)/44.;
    amount+=uHand.z*.13*exp(-dot(h,h));
    float r=sqrt(clamp(amount,0.,1.))*.56, soft=.75/(pitch*uRatio);
    float ink=smoothstep(r+soft,r-soft,length(g-one))*smoothstep(.05,.11,r);
    return mix(vec3(1.,.969,.961),mix(vec3(.965,.70,.675),vec3(.80,.17,.17),smoothstep(.12,.80,amount)),ink);
}
void main(){
    vec2 p=vec2(gl_FragCoord.x,uSize.y*uRatio-gl_FragCoord.y)/uRatio;
    if(uPiece.z>.5){gl_FragColor=vec4(dots(p),1.);return;}
    // the glass bends the way to the cloth, most at its rim
    vec2 raw=p, face=vec2(0.), inner=vec2(0.);
    float cover=0., rim=0., near=0., shade=0.;
    for(int i=0;i<3;i++){
        vec4 b=uGlass[i]; vec3 k=uGloss[i];
        if(k.y<.01) continue;
        vec2 mid=b.zw*.5, q=raw-b.xy-mid;
        float r=min(k.x,min(mid.x,mid.y));
        vec2 w=abs(q)-mid+r;
        float d=length(max(w,0.))+min(max(w.x,w.y),0.)-r;
        if(d>0.) shade=max(shade,exp(-d/8.)*.34*k.y);
        float part=smoothstep(.6,-.6,d*uRatio);
        if(part>0.){
            vec2 m=max(w,0.);
            m=(m.x+m.y>0.?normalize(m):(w.x>w.y?vec2(1.,0.):vec2(0.,1.)))*sign(q);
            float t=clamp(1.+d/min(16.,mid.y*.85),0.,1.);
            p=raw-(m*(1.-sqrt(1.-t*t*.98))*40.+q*.10)*k.y;
            cover=part*k.y; rim=t; face=m; near=k.z; inner=q/mid;
        }
    }
    float e=1.5, h=cloth(p);
    vec2 g=vec2(cloth(p+vec2(e,0.))-h,cloth(p+vec2(0.,e))-h)/e*30.;
    vec3 n=normalize(vec3(-g,1.));
    vec2 lamp=vec2(mix(-.05,1.05,uLight)*uSize.x,-40.);
    vec2 to=lamp-p;
    float far=length(to*vec2(.95,.62))/max(uSize.y*.62,300.);
    float pool=exp(-far*far*2.3);                         // the pool of light below the lamp
    vec3 l=normalize(vec3(to/240.,.62));
    float lit=max(dot(n,l),0.);
    float sheen=pow(max(dot(n,normalize(l+vec3(0.,0.,1.))),0.),18.);
    float low=smoothstep(.30,.50,p.y/uSize.y);             // calmer behind the jobs, so that they read well
    float body=mix(.26+.72*lit,.5+.28*lit,low);           // never black in the light
    vec3 deep=vec3(.080,.032,.046), wine=vec3(.36,.050,.070), red=vec3(.77,.125,.13), warm=vec3(1.,.46,.40);
    vec3 c=mix(deep,wine,smoothstep(.03,.40,pool*body*1.25+(1.-pool)*lit*.10));
    c=mix(c,red,smoothstep(.30,.98,pool*body*1.32));
    c*=.55+.55*body;
    c+=warm*sheen*pool*mix(.24,.06,low);
    c+=vec3(.13,.020,.028)*smoothstep(.5,1.,lit)*(1.-pool)*mix(.9,.5,low);
    float foot=smoothstep(.78,1.08,p.y/uSize.y);
    c+=vec3(.12,.014,.020)*foot*(.4+.6*abs(uLight-p.x/uSize.x));
    vec2 up=vec2(mix(.95,.05,uLight)*uSize.x,uSize.y+50.)-p;   // a second, low lamp: the folds stay visible behind the glass
    float low2=length(up*vec2(.55,1.))/clamp(uSize.y*.25,90.,200.);
    float lit2=max(dot(n,normalize(vec3(up/170.,.5))),0.);
    c+=red*exp(-low2*low2)*(.07+1.05*lit2*lit2);
    c=mix(c,c*vec3(1.1,1.02,1.)+vec3(.03,.0,.0)*pool,uAlarm);
    c*=mix(1.,.80,low);
    // the date, bent by the folds
    vec2 at=(p-uBox.xy+g*vec2(2.6,2.))/uBox.zw;
    if(at.x>0.&&at.x<1.&&at.y>0.&&at.y<1.){
        float ink=texture2D(uInk,at).a;
        vec3 white=vec3(1.,.985,.975)*(.86+.2*lit)+warm*sheen*.06;
        c=mix(c,min(white,vec3(1.)),ink);
    }
    c*=1.-shade*(1.-cover);
    if(cover>0.){
        vec2 aim=normalize(mix(vec2(-.5,-.87),(uHand.xy-raw)/(length(uHand.xy-raw)+40.),uHand.z*.65));
        float turned=dot(face,aim);
        vec3 s=c*1.5+vec3(.075,.045,.05)+vec3(.05,.03,.03)*near;
        s+=vec3(.075,.06,.06)*smoothstep(.15,-1.,inner.y);                          // the sky in its upper half
        s+=vec3(1.,.50,.44)*pow(rim,4.)*(.08+.34*max(-turned,0.));                   // light gathers at the far side
        s+=vec3(1.,.95,.93)*smoothstep(.87,.98,rim)*(.13+.80*pow(abs(turned),2.6)*(turned>0.?1.:.6)); // the bright rim
        s+=vec3(1.,.66,.60)*near*.17*exp(-dot(raw-uHand.xy,raw-uHand.xy)/3600.);
        c=mix(c,min(s,vec3(1.)),cover);
    }
    c+=(hash(gl_FragCoord.xy)-.5)*.018;                   // a little grain, against banding
    gl_FragColor=vec4(c,1.);
}`;

    window.calendarCloth = function (panel, canvas, number) {
        const calm = window.matchMedia('(prefers-reduced-motion: reduce)');
        const gl = canvas.getContext('webgl', { alpha: false, antialias: false, depth: false, powerPreference: 'low-power' });
        if (! gl) return null;
        const part = (type, code) => { const s = gl.createShader(type); gl.shaderSource(s, code); gl.compileShader(s); return s; };
        const program = gl.createProgram();
        gl.attachShader(program, part(gl.VERTEX_SHADER, VERTEX));
        gl.attachShader(program, part(gl.FRAGMENT_SHADER, FRAGMENT));
        gl.linkProgram(program);
        if (! gl.getProgramParameter(program, gl.LINK_STATUS)) return null;
        gl.useProgram(program);
        gl.bindBuffer(gl.ARRAY_BUFFER, gl.createBuffer());
        gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1, -1, 3, -1, -1, 3]), gl.STATIC_DRAW);
        gl.enableVertexAttribArray(0); gl.vertexAttribPointer(gl.getAttribLocation(program, 'a'), 2, gl.FLOAT, false, 0, 0);
        const u = {};
        ['Size', 'Ratio', 'Time', 'Light', 'Alarm', 'Gust', 'Wave', 'Core', 'Hand', 'Box', 'Ink', 'Glass', 'Gloss', 'Piece'].forEach((n) => { u[n] = gl.getUniformLocation(program, 'u' + n); });
        const texture = () => {
            const t = gl.createTexture();
            gl.bindTexture(gl.TEXTURE_2D, t);
            gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, 1, 1, 0, gl.RGBA, gl.UNSIGNED_BYTE, new Uint8Array(4));
            [[gl.TEXTURE_WRAP_S, gl.CLAMP_TO_EDGE], [gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE], [gl.TEXTURE_MIN_FILTER, gl.LINEAR], [gl.TEXTURE_MAG_FILTER, gl.LINEAR]].forEach(([k, v]) => gl.texParameteri(gl.TEXTURE_2D, k, v));
            return t;
        };
        const inked = texture();
        gl.drawArrays(gl.TRIANGLES, 0, 3); // unseen: prepares the graphics card, so that the first real picture is quick
        let box = [0, 0, 1, 1], ratio = 1, W = 0, H = 0;
        let text = null, reels = [], face = null, gust = 0, wave = 9, light = null, lightTo = 0, alarm = 0, alarmTo = 0, hand = [0, 0, 0], handTo = 0;
        let clock = 40, spin = 0, landing = 0, last = 0, frame = 0, seen = true, lost = false, resting = false, stirred = 0, piece = [0, 0], origin = [0, 0];
        const heard = new WeakSet();
        const panes = new Map(), glass = new Float32Array(12), gloss = new Float32Array(9);
        const pen = document.createElement('canvas'), ink = pen.getContext('2d');

        // Where an element lies on the canvas, also while the whole panel is being scaled
        const spot = (el) => { const r = el.getBoundingClientRect(), home = canvas.getBoundingClientRect(), k = home.width / W || 1; return { x: (r.left - home.left) / k, y: (r.top - home.top) / k, w: r.width / k, h: r.height / k }; };
        // The chosen day is a window on one large print: its place on the page decides which dots it shows. True while it moves
        const slide = () => {
            if (number) return false;
            const r = canvas.getBoundingClientRect(), page = (canvas.closest('.gcal') || canvas).getBoundingClientRect(), x = r.left - page.left, y = r.top - page.top;
            if (Math.abs(x - piece[0]) + Math.abs(y - piece[1]) < .1) return false;
            piece = [x, y];
            return true;
        };
        // The panes of glass as they lie now; true while one of them moves or changes
        const lay = (step) => {
            let i = 0, moves = false;
            gloss.fill(0);
            panel.querySelectorAll('[data-glass]').forEach((el) => {
                const r = spot(el);
                if (! r.w || i > 2) { panes.delete(el); return; }
                const p = panes.get(el) || { x: r.x, y: r.y, w: r.w, pull: 0, near: 0, shown: el.closest('.is-away') ? 0 : 1, corner: parseFloat(getComputedStyle(el).borderRadius) || 12 };
                const to = (from, goal, pace) => { const next = step ? from + (goal - from) * (1 - Math.exp(-step * pace)) : goal; if (Math.abs(goal - next) > .01) moves = true; return next; };
                if (Math.abs(r.x - p.x) + Math.abs(r.y - p.y) + Math.abs(r.w - p.w) > .05) moves = true;
                p.pull = el.dataset.glass === 'drop' ? to(p.pull, step ? Math.min(.55, Math.abs(r.x - p.x) / step / 900) : 0, 16) : 0;
                p.near = to(p.near, el.tagName === 'BUTTON' && el.matches(':hover, :focus-visible') ? 1 : 0, 9);
                p.shown = to(p.shown, el.closest('.is-away') ? 0 : 1, 10);
                Object.assign(p, { x: r.x, y: r.y, w: r.w }); panes.set(el, p);
                const wide = r.w * (1 + p.pull), high = r.h * (1 - p.pull * .16);
                glass.set([r.x + (r.w - wide) / 2, r.y + (r.h - high) / 2, wide, high], i * 4); gloss.set([p.corner, p.shown, p.near], i * 3); i++;
            });
            return moves;
        };
        // The figures as they stand in the page: size, place, and the width of each
        const cast = () => {
            if (! number) return;
            pen.width = Math.max(1, Math.round(box[2] * ratio)); pen.height = Math.max(1, Math.round(box[3] * ratio));
            const css = getComputedStyle(number), size = parseFloat(css.fontSize), place = spot(number);
            ink.setTransform(1, 0, 0, 1, 0, 0); ink.font = '700 ' + size + 'px ' + css.fontFamily; ink.textBaseline = 'alphabetic'; ink.fillStyle = '#fff';
            const m = ink.measureText('0');
            face = { font: ink.font, size, left: place.x - box[0], middle: place.y - box[1] + place.h / 2, drop: (m.actualBoundingBoxAscent - m.actualBoundingBoxDescent) / 2, wide: {} };
            [...'0123456789'].forEach((c) => { face.wide[c] = ink.measureText(c).width - .035 * size; });
        };
        const wide = (c) => face.wide[c] || 0;
        // One drum per figure, counted from the right. A drum holds the figures it passes; at = where it stands on that row.
        const turn = (from, to, up) => {
            const n = Math.max(from.length, to.length), next = [];
            for (let k = 0; k < n; k++) {
                const old = reels[k], a = old ? old.row[Math.max(0, Math.min(old.row.length - 1, Math.round(old.at)))] : from[from.length - 1 - k] || '', b = to[to.length - 1 - k] || '';
                const row = [a];
                if (a !== b) {
                    if (a === '' || b === '') row.push(b);
                    else for (let c = Number(a); String(c) !== b;) { c = (c + (up ? 1 : 9)) % 10; row.push(String(c)); }
                }
                const steps = row.length - 1, rest = old ? (old.at - Math.round(old.at)) * old.way * (up ? 1 : -1) : 0; // a drum that still turns goes on from where it is
                next.push({ row, way: up ? 1 : -1, start: rest, at: rest, speed: 0, wait: k * .07, time: steps ? .64 + .055 * steps : .4, bounce: 1.25 / Math.sqrt(Math.max(1, steps)) });
            }
            reels = next; spin = 0;
            landing = Math.max(...reels.map((r) => r.row.length > 1 ? r.wait + r.time * .66 : 0));
        };
        const rolling = () => reels.some((r) => spin < r.wait + r.time);
        const roll = (step) => {
            const before = spin; spin += step;
            reels.forEach((r) => {
                const x = Math.max(0, Math.min(1, (spin - r.wait) / r.time)) - 1, was = r.at;
                r.at = r.start + (r.row.length - 1 - r.start) * (1 + (r.bounce + 1) * x * x * x + r.bounce * x * x); // fast off, a little too far, back into place
                r.speed = r.at - was;
            });
            if (landing && before < landing && spin >= landing) { gust = 1; wave = 0; }
        };
        const draw = () => {
            if (! number) return;
            ink.setTransform(1, 0, 0, 1, 0, 0); ink.clearRect(0, 0, pen.width, pen.height);
            ink.font = face.font; ink.textBaseline = 'alphabetic'; ink.fillStyle = '#fff';
            let left = face.left;
            [...reels].reverse().forEach((r) => {
                const end = r.row.length - 1, share = end ? Math.max(0, Math.min(1, r.at / end)) : 1, room = wide(r.row[0]) * (1 - share) + wide(r.row[end]) * share;
                const blur = Math.min(Math.abs(r.speed) * .7, .5), shots = blur > .02 ? Math.min(16, 3 + Math.ceil(blur * face.size / 5)) : 1; // a quick drum is seen in several places at once
                ink.globalCompositeOperation = shots > 1 ? 'lighter' : 'source-over';
                for (let s = 0; s < shots; s++) {
                    const at = r.at + (shots > 1 ? (s / (shots - 1) - .5) * blur : 0);
                    for (let i = Math.max(0, Math.floor(at) - 1); i <= Math.min(end, Math.ceil(at) + 1); i++) {
                        const angle = (i - at) * .95 * r.way, flat = Math.cos(angle);
                        if (flat <= .05 || r.row[i] === '') continue;
                        ink.globalAlpha = Math.min(1, flat * 1.15) / shots;
                        ink.setTransform(ratio, 0, 0, ratio * flat, (left + (room - wide(r.row[i])) / 2) * ratio, (face.middle + Math.sin(angle) * face.size) * ratio);
                        ink.fillText(r.row[i], 0, face.drop);
                    }
                }
                left += room;
            });
            ink.globalAlpha = 1; ink.globalCompositeOperation = 'destination-in'; ink.setTransform(1, 0, 0, 1, 0, 0);
            const soft = ink.createLinearGradient(0, 0, 0, pen.height), rim = (14 + face.size * .06) * ratio / pen.height; // the drums sink into the cloth above and below
            soft.addColorStop(0, 'transparent'); soft.addColorStop(rim, '#000'); soft.addColorStop(1 - rim, '#000'); soft.addColorStop(1, 'transparent');
            ink.fillStyle = soft; ink.fillRect(0, 0, pen.width, pen.height); ink.globalCompositeOperation = 'source-over';
            gl.activeTexture(gl.TEXTURE0); gl.bindTexture(gl.TEXTURE_2D, inked);
            gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, gl.RGBA, gl.UNSIGNED_BYTE, pen);
        };
        const measure = () => {
            W = canvas.clientWidth; H = canvas.clientHeight;
            if (! W || ! H) return false;
            ratio = Math.min(window.devicePixelRatio || 1, 2, Math.sqrt(1.4e6 / (W * H))); // never more than 1.4 million pixels
            canvas.width = Math.round(W * ratio); canvas.height = Math.round(H * ratio);
            gl.viewport(0, 0, canvas.width, canvas.height);
            if (number) { const place = spot(number); box = [0, place.y - 14, W, place.h + 28]; } else box = [0, -9, 1, 1];
            return true;
        };
        const paint = () => {
            gl.uniform2f(u.Size, W, H); gl.uniform1f(u.Ratio, ratio); gl.uniform1f(u.Time, clock);
            gl.uniform1f(u.Light, light); gl.uniform1f(u.Alarm, alarm); gl.uniform1f(u.Gust, gust);
            gl.uniform1f(u.Wave, wave); if (number) gl.uniform2f(u.Core, face.left + face.size * .55, box[1] + face.middle); else gl.uniform2f(u.Core, origin[0] - piece[0], origin[1] - piece[1]);
            gl.uniform3f(u.Piece, piece[0], piece[1], number ? 0 : 1);
            gl.uniform3f(u.Hand, hand[0], hand[1], hand[2]); gl.uniform4f(u.Box, ...box); gl.uniform4fv(u.Glass, glass); gl.uniform3fv(u.Gloss, gloss);
            gl.activeTexture(gl.TEXTURE0); gl.bindTexture(gl.TEXTURE_2D, inked); gl.uniform1i(u.Ink, 0);
            gl.drawArrays(gl.TRIANGLES, 0, 3);
            panel.classList.add('is-cloth');
        };
        const tick = (now) => {
            frame = 0;
            if (lost || (resting && ! rolling()) || ! seen || ! W || document.hidden || text === null) return;
            const step = Math.max(0, Math.min((now - last) / 1000, .1)), turns = rolling(), slides = slide() || lay(step), busy = turns || slides || now < stirred || gust > .02 || Math.abs(hand[2] - handTo) > .01 || Math.abs(light - lightTo) > .002;
            if (busy || step >= .046) { // about 20 pictures a second at rest, every frame while something happens
                last = now; clock += step;
                wave += step; gust *= Math.exp(-step * 2.1);
                if (turns) { roll(step); draw(); }
                const near = 1 - Math.exp(-step * 4);
                light += (lightTo - light) * near; alarm += (alarmTo - alarm) * near; hand[2] += (handTo - hand[2]) * near;
                paint();
            }
            frame = requestAnimationFrame(tick);
        };
        const still = () => { landing = 0; roll(9); reels.forEach((r) => { r.speed = 0; }); gust = 0; wave = 9; if (face) draw(); light = lightTo; alarm = alarmTo; hand[2] = 0; slide(); lay(0); if (W && ! lost) paint(); };
        const wake = () => { if (text === null) return; if (calm.matches) { still(); setTimeout(still, 80); return; } if (! frame) { last = performance.now(); frame = requestAnimationFrame(tick); } };
        const renew = () => { if (lost || text === null || ! measure()) return; cast(); draw(); if (! calm.matches) { slide(); lay(.001); paint(); } wake(); };

        const size = new ResizeObserver(renew), view = new IntersectionObserver((list) => { seen = list[list.length - 1].isIntersecting; if (seen) wake(); });
        size.observe(canvas); view.observe(canvas);
        document.addEventListener('visibilitychange', wake);
        calm.addEventListener('change', wake);
        document.fonts.ready.then(renew);
        const listen = () => {
            const field = number ? panel : panel.closest('.gcal') || panel; // the chosen day lies under its texts: it listens to the whole calendar
            if (heard.has(field)) return;
            heard.add(field);
            field.addEventListener('pointermove', (e) => { if (e.pointerType !== 'mouse') return; const r = canvas.getBoundingClientRect(); hand[0] = e.clientX - r.left; hand[1] = e.clientY - r.top; handTo = 1; stirred = performance.now() + 250; });
            field.addEventListener('pointerleave', () => { handTo = 0; });
        };
        listen();
        canvas.addEventListener('webglcontextlost', () => { lost = true; panel.classList.remove('is-cloth'); }); // back to the plain date

        return {
            show(words, forward, at, red) {
                const first = text === null, same = words === text;
                // the first time it arrives from three numbers before
                const from = first ? [...words].map((c) => String((Number(c) + 7) % 10)).join('') : text;
                text = words; lightTo = at; alarmTo = red;
                if (first) { light = at; alarm = red; }
                if (! same) turn(from, words, forward);
                renew();
            },
            snap() { // a still picture of it, for the copy of a page that slides out
                if (lost || ! W || ! canvas.width) return null;
                paint();
                const still = document.createElement('canvas'); still.className = canvas.className; still.width = canvas.width; still.height = canvas.height;
                still.getContext('2d').drawImage(canvas, 0, 0);
                return still;
            },
            rest(still) { resting = still; if (! still) wake(); },
            stir(x, y) { // from this point of the page
                const page = (canvas.closest('.gcal') || canvas).getBoundingClientRect();
                origin = [x - page.left, y - page.top]; gust = .8; wave = 0; wake();
            },
            move(to, figure) { // the same cloth in another panel, as if new
                panel.classList.remove('is-cloth');
                panel = to; number = figure; panel.prepend(canvas);
                text = null; reels = []; panes.clear(); hand = [0, 0, 0]; handTo = 0; gust = 0; wave = 9;
                listen();
                [size, view].forEach((o) => { o.unobserve(canvas); o.observe(canvas); }); // reports again, even at the same size
            },
        };
    };

    // The popup is built anew for every job; its cloth is made once, while the page is idle, and then moves along.
    let pop = null, swatch = null, lies = null, shown = null;
    const cut = (figure) => {
        const canvas = document.createElement('canvas'), home = document.createElement('div');
        canvas.className = 'at-cloth'; home.append(canvas);
        return window.calendarCloth(home, canvas, figure ? home : null) || false;
    };
    window.calendarPopCloth = function (panel, number) {
        if (pop === null) pop = cut(true);
        if (pop) pop.move(panel, number);
        return pop || null;
    };
    window.addEventListener('load', () => (window.requestIdleCallback || setTimeout)(() => { if (pop === null) pop = cut(true); }));
    // The chosen day. The page may have been refreshed in place: then the print is laid on the new day again.
    let tap = null;
    window.addEventListener('pointerdown', (e) => { tap = { x: e.clientX, y: e.clientY }; }, true);
    window.calendarSwatch = function (place, day, goal) {
        if (swatch === null) swatch = cut(false);
        if (! swatch) return null;
        if (lies !== place) { swatch.move(place, null); swatch.show('', true, 0, 0); lies = place; }
        if (shown !== day) {
            const r = goal.getBoundingClientRect(), inside = tap && tap.x >= r.left && tap.x <= r.right && tap.y >= r.top && tap.y <= r.bottom;
            swatch.stir(inside ? tap.x : r.left + r.width / 2, inside ? tap.y : r.top + r.height / 2);
        }
        shown = day;
        return swatch;
    };
})();
