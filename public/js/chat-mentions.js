/**
 * @mention picker for the task chat composer (BD, Designer and the Job Chat panel). Typing "@" lists the job's
 * participants and role groups (given by the server); picking one writes "@Label " into the message. tokens()
 * returns the server tokens ("u:<id>" person, "r:<role>" role group) whose "@Label" is still in the text. The
 * server checks every token against the job's participants again.
 *
 * It also adds a "To:" bar above the composer: the sender picks people or whole role groups as recipients (chips,
 * removable before sending). tokens() returns both, To: recipients and @tags. A page may hold the bar's place with
 * <div data-chat-to wire:ignore></div> right before .cb-compose (Livewire keeps it then).
 *
 *   const m = AdinnChatMentions.attach(textarea, options);  // options: [{ token, label, sub, role, group, empty }]
 *   m.setOptions(options); m.tokens(); m.clear(); m.reset();
 */
(function () {
    'use strict';
    if (window.AdinnChatMentions) return;

    function attach(input, options) {
        if (!input) return null;
        if (input.__mentions) { input.__mentions.setOptions(options || []); return input.__mentions; }
        var opts = (options || []).slice();
        var menu = document.createElement('div');
        menu.className = 'cb-mention-menu';
        menu.setAttribute('role', 'listbox');
        menu.setAttribute('data-testid', 'chat-mention-menu');
        menu.hidden = true;
        var host = input.closest('.cb-compose') || input.parentElement;
        host.style.position = host.style.position || 'relative';
        host.appendChild(menu);
        var shown = [], active = 0, start = -1;

        // ---- To: recipients ----
        var picked = [];
        var prev = host.previousElementSibling;
        var bar = prev && prev.hasAttribute('data-chat-to') ? prev : document.createElement('div');
        if (!bar.parentNode && host.parentNode) host.parentNode.insertBefore(bar, host);
        bar.className = 'cb-to';
        bar.setAttribute('data-chat-to', '');
        bar.setAttribute('data-testid', 'chat-to');
        bar.innerHTML = '<span class="cb-to-label">Tag People</span><span class="cb-to-chips"></span>'
            + '<button type="button" class="cb-to-add" aria-haspopup="listbox" aria-expanded="false" data-testid="chat-to-add">Select people</button>'
            + '<div class="cb-to-menu" hidden role="listbox" aria-multiselectable="true" data-testid="chat-to-menu"><input type="search" class="cb-to-search" placeholder="Search people" aria-label="Search people" autocomplete="off"><div class="cb-to-list"></div></div>';
        var chips = bar.querySelector('.cb-to-chips'), addBtn = bar.querySelector('.cb-to-add'), toMenu = bar.querySelector('.cb-to-menu'), search = bar.querySelector('.cb-to-search'), list = bar.querySelector('.cb-to-list');
        function option(token) { for (var i = 0; i < opts.length; i++) { if (opts[i].token === token) return opts[i]; } return null; }
        function initials(label) { return String(label || '').split(/\s+/).filter(Boolean).slice(0, 2).map(function (w) { return w.charAt(0).toUpperCase(); }).join('') || '?'; }
        function avatar(o) {
            var a = document.createElement('span');
            a.className = 'cb-to-ava role-' + (o.role || 'default') + (o.group ? ' is-group' : '');
            if (o.group) a.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>';
            else a.textContent = initials(o.label);
            return a;
        }
        function changed() { renderChips(); renderList(); input.dispatchEvent(new Event('input', { bubbles: true })); }
        function toggle(token) {
            var i = picked.indexOf(token);
            if (i === -1) picked.push(token); else picked.splice(i, 1);
            changed();
        }
        function renderChips() {
            chips.innerHTML = '';
            picked.forEach(function (t) {
                var o = option(t);
                if (!o) return;
                var c = document.createElement('span');
                c.className = 'cb-to-chip role-' + (o.role || 'default');
                c.setAttribute('data-testid', 'chat-to-chip');
                c.setAttribute('data-token', t);
                var n = document.createElement('b'); n.textContent = o.label;
                var x = document.createElement('button'); x.type = 'button'; x.setAttribute('aria-label', 'Remove ' + o.label); x.textContent = '\u00d7';
                x.addEventListener('click', function () { toggle(t); });
                c.appendChild(n); c.appendChild(x);
                chips.appendChild(c);
            });
            bar.classList.toggle('has-chips', picked.length > 0);
            addBtn.textContent = picked.length ? 'Add' : 'Select people';
        }
        function renderList() {
            var q = (search.value || '').trim().toLowerCase();
            list.innerHTML = '';
            [['Groups', true], ['People', false]].forEach(function (sec) {
                var rows = opts.filter(function (o) { return !!o.group === sec[1] && (!q || o.label.toLowerCase().indexOf(q) !== -1 || (o.sub || '').toLowerCase().indexOf(q) !== -1); });
                if (!rows.length) return;
                var h = document.createElement('p'); h.className = 'cb-to-sec'; h.textContent = sec[0]; list.appendChild(h);
                rows.forEach(function (o) {
                    var on = picked.indexOf(o.token) !== -1;
                    var b = document.createElement('button');
                    b.type = 'button';
                    b.className = 'cb-to-opt' + (on ? ' is-on' : '');
                    b.setAttribute('role', 'option');
                    b.setAttribute('aria-selected', on ? 'true' : 'false');
                    b.setAttribute('data-token', o.token);
                    b.setAttribute('data-testid', 'chat-to-option');
                    if (o.empty) { b.disabled = true; b.title = 'Nobody in this group takes part in this job yet'; }
                    var txt = document.createElement('span'); txt.className = 'cb-to-txt';
                    var n = document.createElement('b'); n.textContent = o.label;
                    var s = document.createElement('small'); s.textContent = o.sub || '';
                    txt.appendChild(n); txt.appendChild(s);
                    var tick = document.createElement('i'); tick.className = 'cb-to-tick'; tick.setAttribute('aria-hidden', 'true');
                    b.appendChild(avatar(o)); b.appendChild(txt); b.appendChild(tick);
                    b.addEventListener('mousedown', function (e) { e.preventDefault(); if (!o.empty) toggle(o.token); });
                    list.appendChild(b);
                });
            });
            if (!list.children.length) list.innerHTML = '<p class="cb-to-none">No one matches.</p>';
        }
        function openTo(v) {
            toMenu.hidden = !v;
            addBtn.setAttribute('aria-expanded', v ? 'true' : 'false');
            if (v) { search.value = ''; renderList(); search.focus(); }
        }
        addBtn.addEventListener('click', function () { openTo(toMenu.hidden); });
        search.addEventListener('input', renderList);
        search.addEventListener('keydown', function (e) { if (e.key === 'Escape') { e.preventDefault(); openTo(false); addBtn.focus(); } });
        document.addEventListener('mousedown', function (e) { if (!toMenu.hidden && !bar.contains(e.target)) openTo(false); });
        renderChips();

        function query() {
            var at = input.selectionStart, text = input.value.slice(0, at);
            var m = /(^|\s)@([^@\n]{0,30})$/.exec(text);
            if (!m) return null;
            return { from: at - m[2].length - 1, q: m[2].toLowerCase() };
        }
        function close() { menu.hidden = true; shown = []; start = -1; }
        function render() {
            menu.innerHTML = '';
            shown.forEach(function (o, i) {
                var b = document.createElement('button');
                b.type = 'button';
                b.className = 'cb-mention-opt' + (i === active ? ' is-active' : '') + (o.token.indexOf('r:') === 0 ? ' is-group' : '');
                b.setAttribute('role', 'option');
                b.setAttribute('data-token', o.token);
                b.setAttribute('data-testid', 'chat-mention-option');
                var name = document.createElement('b'); name.textContent = o.label;
                var sub = document.createElement('small'); sub.textContent = o.sub || '';
                var dot = document.createElement('i'); dot.className = 'role-dot role-' + (o.role || 'default');
                b.appendChild(dot); b.appendChild(name); b.appendChild(sub);
                b.addEventListener('mousedown', function (e) { e.preventDefault(); pick(o); });
                menu.appendChild(b);
            });
            menu.hidden = shown.length === 0;
        }
        function update() {
            if (!menu.isConnected) { host = input.closest('.cb-compose') || input.parentElement; host.appendChild(menu); } // a Livewire re-render took it out
            var q = query();
            if (!q || !opts.length) { close(); return; }
            start = q.from;
            shown = opts.filter(function (o) { return !o.empty; }).filter(function (o) { return o.label.toLowerCase().indexOf(q.q) !== -1 || (o.sub || '').toLowerCase().indexOf(q.q) !== -1; }).slice(0, 8);
            active = 0;
            render();
        }
        function pick(o) {
            var end = input.selectionStart;
            var before = input.value.slice(0, start), after = input.value.slice(end);
            var insert = '@' + o.label + ' ';
            input.value = before + insert + after;
            var pos = before.length + insert.length;
            input.setSelectionRange(pos, pos);
            input.dispatchEvent(new Event('input', { bubbles: true }));
            close();
            input.focus();
        }
        input.addEventListener('input', update);
        input.addEventListener('click', update);
        input.addEventListener('blur', function () { setTimeout(close, 120); });
        // Capture phase: runs before the composer's own Enter-to-send handler on the same textarea.
        input.addEventListener('keydown', function (e) {
            if (menu.hidden || !shown.length) return;
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                active = (active + (e.key === 'ArrowDown' ? 1 : shown.length - 1)) % shown.length; render();
            } else if (e.key === 'Enter' || e.key === 'Tab') {
                pick(shown[active]);
            } else if (e.key === 'Escape') {
                close();
            } else { return; }
            e.preventDefault(); e.stopImmediatePropagation();
        }, true);

        var api = {
            setOptions: function (o) { opts = (o || []).slice(); picked = picked.filter(function (t) { var x = option(t); return x && !x.empty; }); close(); renderChips(); if (!toMenu.hidden) renderList(); },
            // After a message is sent: no recipients selected for the next one.
            clear: function () { var had = picked.length > 0; picked = []; openTo(false); renderChips(); if (had) input.dispatchEvent(new Event('input', { bubbles: true })); },
            tokens: function () {
                // Longest labels first, each match blanked out, so "@Ravi Kumar" never also tags "@Ravi".
                var text = input.value, seen = {}, out = picked.slice();
                out.forEach(function (t) { seen[t] = true; });
                opts.filter(function (o) { return !o.empty; }).sort(function (a, b) { return b.label.length - a.label.length; }).forEach(function (o) {
                    var re = new RegExp('(^|\\s)@' + o.label.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '(?=$|[\\s.,!?:;)])', 'g');
                    if (seen[o.token] || !re.test(text)) return;
                    seen[o.token] = true; out.push(o.token);
                    text = text.replace(re, '$1#');
                });
                return out;
            },
            reset: close,
        };
        input.__mentions = api;
        return api;
    }

    window.AdinnChatMentions = { attach: attach };
})();
