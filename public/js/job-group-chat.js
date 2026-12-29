/**
 * Job Chat panel (resources/views/partials/job-group-chat.blade.php): the task chat of a job with Operations, for
 * the Operational Team, Operational Head, Printing Manager and Printers. The server (JobChatController) renders the
 * conversation and decides who may read, write and be selected as a recipient; this only shows it and posts.
 * Open it for a job with: window.dispatchEvent(new CustomEvent('job-chat-open', { detail: { job: 'DT-...' } })).
 */
(function () {
    'use strict';
    if (window.jobGroupChat) return;

    var seq = 0;

    window.jobGroupChat = function (cfg) {
        return {
            cfg: cfg,
            open: false,
            job: null,
            title: '',
            count: 0,
            files: 0,
            mentions: null,
            launcherUnread: 0,
            last: 0,
            loaded: false,
            loadError: '',
            chatTab: 'chat',
            sending: false,
            uploadBusy: false,
            uploadIds: '',
            error: '',
            polling: false,
            inputEl: null,
            uploaderFor: null,
            resetEvent: '',
            timer: null,
            dock: null, // the job popup the panel sits in ([data-jgc-dock=...]), or null: floating
            home: null,

            init() {
                // Open: refresh the conversation. Closed (job page): keep the unread count on the button up to date.
                this.timer = setInterval(() => {
                    if (document.hidden) return;
                    if (this.open) this.load(); else this.peek();
                }, 15000);
                this.peek();
                // Unread count of any job, for the Job Chat buttons of the job popups.
                const unreadUrl = this.cfg.unread;
                window.jobChatUnread = (job) => !job ? Promise.resolve(0) : fetch(unreadUrl.replace('__ID__', encodeURIComponent(job)), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin', cache: 'no-store' })
                    .then((r) => r.ok ? r.json() : { unread: 0 }).then((d) => d.unread || 0).catch(() => 0);
                const want = new URLSearchParams(window.location.search).get('chat'); // links from the mention notification
                if (want) this.$nextTick(() => this.openFor({ job: want === '1' ? this.cfg.job : want }));
                this.$watch('open', (v) => { if (!v) { this.undock(); window.dispatchEvent(new CustomEvent('job-chat-read', { detail: { job: this.job } })); } });
            },
            // A notification for this job (a mention, or the task chat's): refresh at once.
            onIncoming(d) {
                if (!d || (d.category !== 'job_chat' && d.category !== 'comment')) return;
                if (this.open && this.job && d.task_ref === this.job) this.load();
                else this.peek();
            },
            async peek() {
                const job = this.cfg.job;
                if (!job || this.open) return;
                try {
                    const res = await fetch(this.cfg.unread.replace('__ID__', encodeURIComponent(job)), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin', cache: 'no-store' });
                    if (res.ok) this.launcherUnread = (await res.json()).unread || 0;
                } catch (e) { /* offline */ }
            },
            destroy() { clearInterval(this.timer); },


            url(kind) { return this.cfg[kind].replace('__ID__', encodeURIComponent(this.job)); },

            openFor(detail) {
                const job = detail && detail.job ? String(detail.job) : this.cfg.job;
                if (!job) return;
                if (job !== this.job) {
                    this.job = job;
                    this.title = detail.title || '';
                    this.count = 0; this.files = 0; this.last = 0;
                    this.loaded = false; this.loadError = ''; this.error = ''; this.chatTab = 'chat';
                    this.$refs.body.innerHTML = '<div class="cb-empty"><strong>Loading&hellip;</strong></div>';
                    this.$refs.files.innerHTML = '';
                    if (this.$refs.text) this.$refs.text.value = '';
                }
                this.toDock(detail && detail.dock ? String(detail.dock) : null);
                this.open = true;
                this.load(true);
            },

            // In a job popup (the calendars): the same panel moves into that popup's right side; closing it moves it back.
            toDock(name) {
                const slot = name ? document.querySelector('[data-jgc-dock="' + name.replace(/"/g, '') + '"]') : null;
                if (this.dock && this.dock !== name) this.undock();
                if (!slot) return;
                if (!this.home) this.home = this.$root.parentNode;
                if (this.$root.parentNode !== slot) slot.appendChild(this.$root);
                this.$root.classList.add('is-docked');
                this.dock = name;
                window.jobChatDocked = this.job;
                window.dispatchEvent(new CustomEvent('job-chat-docked', { detail: { dock: name, job: this.job, open: true } }));
            },
            undock() {
                if (!this.dock) return;
                const name = this.dock;
                this.dock = null;
                window.jobChatDocked = null;
                this.$root.classList.remove('is-docked');
                (this.home || document.body).appendChild(this.$root);
                window.dispatchEvent(new CustomEvent('job-chat-docked', { detail: { dock: name, job: this.job, open: false } }));
            },

            async load(scrollDown) {
                if (this.polling || this.sending || !this.job) return;
                this.polling = true;
                const job = this.job;
                try {
                    const res = await fetch(this.url('show') + (this.open ? '?read=1' : ''), { headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', cache: 'no-store' });
                    if (job !== this.job) return;
                    if (!res.ok) { this.loadError = res.status === 404 || res.status === 403 ? 'You cannot open the chat of this job.' : 'The chat could not be loaded. Try again.'; return; }
                    const data = await res.json();
                    if (job !== this.job) return;
                    this.loadError = '';
                    this.title = data.title || this.title;
                    const grew = data.last !== this.last;
                    this.count = data.count;
                    this.last = data.last;
                    this.files = data.files;
                    if (job === this.cfg.job) this.launcherUnread = 0;
                    this.mentions = window.AdinnChatMentions ? AdinnChatMentions.attach(this.$refs.text, data.mentionables || []) : null;
                    if (this.mentions && this.mentionsJob !== this.job) { this.mentions.clear(); this.mentionsJob = this.job; }
                    window.dispatchEvent(new CustomEvent('job-chat-read', { detail: { job: job } }));
                    const body = this.$refs.body;
                    if (body.innerHTML.trim() !== String(data.body).trim()) body.innerHTML = data.body;
                    if (this.$refs.files.innerHTML.trim() !== String(data.files_html).trim()) this.$refs.files.innerHTML = data.files_html;
                    this.loaded = true;
                    this.uploader(data.task);
                    if (scrollDown || grew) this.scroll(scrollDown);
                } catch (e) {
                    if (job === this.job && !this.loaded) this.loadError = 'The chat could not be loaded. Try again.';
                } finally {
                    this.polling = false;
                }
            },

            // On opening, like WhatsApp: to the "unread messages" divider when there is one, else to the latest message.
            scroll(first) {
                setTimeout(() => {
                    const el = this.$refs.body; if (!el) return;
                    const divider = first && el.querySelector('.cb-unread-divider');
                    el.scrollTop = divider ? divider.offsetTop - 12 : el.scrollHeight;
                }, 160);
            },

            pickFiles() { if (this.inputEl) this.inputEl.click(); },

            // The task chat's uploader (multi-file-upload.js), set up again for each job: it is bound to one task.
            uploader(taskId) {
                if (this.uploaderFor === this.job || typeof AdinnMultiFileUpload === 'undefined') return;
                this.uploaderFor = this.job;
                const self = this;
                const input = document.createElement('input');
                input.type = 'file'; input.multiple = true; input.className = 'cb-file-input';
                input.setAttribute('data-testid', 'job-chat-file-input');
                this.$refs.pick.replaceChildren(input);
                this.inputEl = input;
                this.$refs.uploadList.innerHTML = ''; this.$refs.uploadNotice.textContent = '';
                this.uploadIds = ''; this.uploadBusy = false;
                this.resetEvent = 'job-chat-sent-' + (++seq);
                const base = this.cfg.uploads.base;
                AdinnMultiFileUpload.init({
                    input: input,
                    list: this.$refs.uploadList,
                    notice: this.$refs.uploadNotice,
                    purpose: 'comment',
                    taskId: taskId,
                    hardLimit: true,
                    maxFiles: 10,
                    resetEvent: this.resetEvent,
                    onChange: function (ids, busy) {
                        if (input !== self.inputEl) return; // an earlier job's uploader
                        self.uploadIds = ids; self.uploadBusy = busy;
                    },
                    urls: {
                        initiate: this.cfg.uploads.initiate,
                        active: this.cfg.uploads.active,
                        partUrl: function (id) { return base + '/' + id + '/part-url'; },
                        parts: function (id) { return base + '/' + id + '/parts'; },
                        complete: function (id) { return base + '/' + id + '/complete'; },
                        abort: function (id) { return base + '/' + id + '/abort'; },
                    },
                });
            },

            async send() {
                if (this.sending || this.uploadBusy) return;
                const text = (this.$refs.text.value || '').trim();
                this.error = '';
                if (!text) { this.error = 'Type a message.'; return; }
                const token = document.querySelector('meta[name=csrf-token]');
                const form = new FormData();
                form.append('comment', text);
                (this.mentions ? this.mentions.tokens() : []).forEach((t) => form.append('mentions[]', t));
                form.append('upload_ids', this.uploadIds || '');
                this.sending = true;
                try {
                    const res = await fetch(this.url('store'), {
                        method: 'POST', body: form, credentials: 'same-origin',
                        headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': token ? token.content : '' },
                    });
                    if (res.status === 422) {
                        const data = await res.json();
                        this.error = Object.values(data.errors || {}).flat()[0] || 'Could not send your message.';
                        return;
                    }
                    if (!res.ok) { this.error = res.status === 404 || res.status === 403 ? 'You cannot post in the chat of this job.' : 'Could not send your message. Please try again.'; return; }
                    this.$refs.text.value = ''; this.$refs.text.style.height = '';
                    if (this.mentions) this.mentions.clear();
                    this.uploadIds = '';
                    window.dispatchEvent(new Event(this.resetEvent));
                } catch (e) {
                    this.error = 'Network error. Please try again.';
                    return;
                } finally {
                    this.sending = false;
                }
                const body = this.$refs.body.querySelector('.cb-unread-divider'); if (body) body.remove();
                await this.load(false);
                this.scroll(false);
            },
        };
    };
})();
