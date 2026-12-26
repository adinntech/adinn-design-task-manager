/**
 * Direct-to-cloud (DigitalOcean Spaces) multipart ZIP upload for large
 * (up to 6 GB) Progress Update / Rework files. Bytes never touch the
 * Laravel app server — each part is PUT straight to a presigned S3 URL.
 *
 * Resume model: a full page reload (in-app navigation to another task,
 * or closing/reopening the browser) always destroys this script's JS
 * state — that is a browser security boundary, not something any web
 * app can work around. What DOES survive is server-side checkpointing:
 * every part that finished PUTting is already durably on Spaces. So on
 * return, if the same file (same name + size) is re-selected, already
 * uploaded parts are detected via /parts and skipped — only the
 * remaining bytes are sent. A tab switch (same tab, same JS context)
 * needs no special handling at all: the underlying XMLHttpRequest keeps
 * running in the background exactly as it would in the foreground.
 */
(function () {
    'use strict';

    function csrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.content : '';
    }

    function formatBytes(bytes) {
        if (bytes >= 1024 * 1024 * 1024) return (bytes / (1024 * 1024 * 1024)).toFixed(2) + ' GB';
        if (bytes >= 1024 * 1024) return (bytes / (1024 * 1024)).toFixed(1) + ' MB';
        if (bytes >= 1024) return Math.round(bytes / 1024) + ' KB';
        return bytes + ' B';
    }

    function formatEta(seconds) {
        if (!isFinite(seconds) || seconds <= 0) return 'Calculating…';
        if (seconds < 60) return 'Less than a minute remaining';
        var h = Math.floor(seconds / 3600);
        var m = Math.round((seconds % 3600) / 60);
        if (m === 60) { h += 1; m = 0; }
        if (h > 0) return '~' + h + 'h' + (m > 0 ? ' ' + m + 'm' : '') + ' remaining';
        return '~' + m + 'm remaining';
    }

    function findWire(el) {
        var root = el.closest('[wire\\:id]');
        if (!root || !window.Livewire) return null;
        return window.Livewire.find(root.getAttribute('wire:id'));
    }

    function AdinnZipUpload(options) {
        this.input = options.input || null;
        this.purpose = options.purpose;
        this.taskId = options.taskId;
        this.wireProp = options.wireProp;
        this.urls = options.urls;
        this.els = options.els; // { status, percent, detail, eta, circle, submitBtn }
        this.onComplete = options.onComplete || null;
        this.onError = options.onError || null;
        this.onProgress = options.onProgress || null;

        this.uploadedBytesBase = 0;
        this.uploadedBytesSession = 0;
        this.totalBytes = 0;
        this.partSize = 0;
        this.smoothedSpeed = 0;
        this.lastSampleTime = 0;
        this.lastSampleBytes = 0;
        this.currentFile = null;
        this.currentUploadId = null;
        this.xhr = null;
        this.cancelled = false;

        var self = this;
        if (this.input) {
            this.input.addEventListener('change', function () { self.onFileSelected(); });
        }
        this.checkActive();

        // Fired by TaskDetail::submitEod()/submitReworkUpdate() after a
        // successful submission — the Livewire-side upload-id property is
        // already reset by then, but this widget's DOM lives under
        // wire:ignore (so it survives re-renders while uploading), which
        // means Livewire's own re-render can never clear it. Reset it here
        // instead, so the form is ready for the next submission without
        // touching the file that was just persisted.
        window.addEventListener('eod-updated', function () { self.reset(); });
    }

    AdinnZipUpload.prototype.reset = function () {
        this.currentFile = null;
        this.currentUploadId = null;
        this.uploadedBytesBase = 0;
        this.uploadedBytesSession = 0;
        this.totalBytes = 0;
        this.smoothedSpeed = 0;
        this.lastSampleTime = 0;
        this.lastSampleBytes = 0;
        if (this.input) this.input.value = '';

        if (this.els.status) this.els.status.innerHTML = '';
        if (this.els.percent) this.els.percent.textContent = '';
        if (this.els.detail) this.els.detail.textContent = '';
        if (this.els.eta) this.els.eta.textContent = '';
        if (this.els.circle) this.els.circle.setAttribute('stroke-dasharray', '0, 100');

        this.setSubmitEnabled(false);
    };

    AdinnZipUpload.prototype.checkActive = function () {
        var self = this;
        fetch(this.urls.active + '?task_id=' + this.taskId + '&purpose=' + this.purpose, { headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (data) { if (data.upload) self.renderResumeBanner(data.upload); })
            .catch(function () {});
    };

    AdinnZipUpload.prototype.renderResumeBanner = function (upload) {
        if (!this.els.status) return;
        var pct = upload.size_bytes > 0 ? Math.round((upload.uploaded_bytes / upload.size_bytes) * 100) : 0;
        this.els.status.innerHTML = '<div class="upload-status-note upload-status-note--resume">'
            + 'Incomplete upload found: <strong>' + this.escapeHtml(upload.original_filename) + '</strong> '
            + '(' + pct + '% — ' + formatBytes(upload.uploaded_bytes) + ' / ' + formatBytes(upload.size_bytes) + '). '
            + 'Select the same file below to resume, or choose a different file to start over.</div>';
    };

    AdinnZipUpload.prototype.escapeHtml = function (value) {
        var div = document.createElement('div');
        div.textContent = String(value == null ? '' : value);
        return div.innerHTML;
    };

    AdinnZipUpload.prototype.onFileSelected = function () {
        var file = this.input.files && this.input.files[0];

        // No file (input cleared with nothing re-selected) — same as an
        // invalid/failed selection: the previously completed upload no
        // longer has a matching file, so the reference must be dropped and
        // Submit disabled again, not left pointing at a stale upload.
        if (!file) {
            this.currentFile = null;
            this.setWireProp('');
            this.setSubmitEnabled(false);
            if (this.els.status) this.els.status.innerHTML = '';
            return;
        }

        this.startUpload(file);
    };

    // Runs the same validate → initiate → upload-parts → complete pipeline
    // as onFileSelected, but callable directly with a File object — used by
    // the multi-file Printing File mail attachment picker, which drives
    // several independent AdinnZipUpload instances not tied to a single
    // <input>.
    AdinnZipUpload.prototype.startUpload = function (file) {
        var isZip = /\.zip$/i.test(file.name);
        var PROGRESS_ZIP_THRESHOLD = 350 * 1024 * 1024;
        var MAIL_ATTACHMENT_ZIP_THRESHOLD = 1024 * 1024 * 1024;

        if (this.purpose === 'progress_update' || this.purpose === 'rework') {
            if (!isZip && file.size >= PROGRESS_ZIP_THRESHOLD) {
                this.setWireProp('');
                this.setSubmitEnabled(false);
                this.showError('Files below 350 MB can use the supported file types. Files 350 MB or larger must be ZIP format.');
                if (this.input) this.input.value = '';
                return;
            }
        } else if (this.purpose === 'mail_attachment') {
            if (!isZip && file.size >= MAIL_ATTACHMENT_ZIP_THRESHOLD) {
                this.setWireProp('');
                this.setSubmitEnabled(false);
                this.showError('Files smaller than 1 GB can be uploaded in any supported format. Files that are 1 GB or larger must be in ZIP format.');
                if (this.input) this.input.value = '';
                return;
            }
        } else if (this.purpose === 'printing_file') {
            // Type, count and size rules are checked by the Printing File tab before
            // the upload starts, and again by the server (PrintingFileUploadPolicy).
        } else if (this.purpose === 'comment') {
            // Task chat: any file type. The 350 MB total is enforced by
            // multi-file-upload.js (hardLimit) and again by the server.
        } else if (!isZip) {
            this.setWireProp('');
            this.setSubmitEnabled(false);
            this.showError('Only ZIP files are allowed.');
            if (this.input) this.input.value = '';
            return;
        }

        if (file.size > 6 * 1024 * 1024 * 1024) {
            this.setWireProp('');
            this.setSubmitEnabled(false);
            this.showError('Maximum file size is 6 GB.');
            if (this.input) this.input.value = '';
            return;
        }

        this.currentFile = file;
        this.cancelled = false;
        this.totalBytes = file.size;
        this.uploadedBytesSession = 0;
        this.smoothedSpeed = 0;
        this.lastSampleTime = 0;
        this.lastSampleBytes = 0;
        this.setSubmitEnabled(false);
        this.setWireProp('');
        this.showState('preparing');

        var self = this;

        this.postJson(this.urls.initiate, {
            task_id: this.taskId, purpose: this.purpose, filename: file.name, size_bytes: file.size,
        })
            .then(function (upload) {
                self.currentUploadId = upload.id;
                if (self.cancelled) {
                    // Cancelled while the upload was still being prepared.
                    self.abortOnServer();
                    throw new Error('Upload cancelled');
                }
                self.uploadedBytesBase = upload.uploaded_bytes || 0;
                self.partSize = upload.part_size_bytes;
                return self.fetchExistingParts();
            })
            .then(function (existingPartNumbers) { return self.uploadRemainingParts(existingPartNumbers); })
            .then(function () {
                self.showState('finalizing');
                return self.postJson(self.urls.complete(self.currentUploadId), {});
            })
            .then(function (upload) {
                self.setWireProp(String(upload.id));
                self.showState('completed', upload);
                self.setSubmitEnabled(true);
                if (self.onComplete) self.onComplete(upload);
            })
            .catch(function (err) {
                // A cancel is the user's own action, not a failure to report.
                if (self.cancelled) return;
                self.setSubmitEnabled(false);
                self.showState('failed', null, err && err.message);
                if (self.onError) self.onError(err);
            });
    };

    // Stops an in-flight upload (the X on a chat attachment row): aborts the
    // running part request and discards the staged multipart session on the
    // server so no orphaned parts are left in storage.
    AdinnZipUpload.prototype.cancel = function () {
        this.cancelled = true;
        if (this.xhr) {
            try { this.xhr.abort(); } catch (e) {}
        }
        this.abortOnServer();
    };

    AdinnZipUpload.prototype.abortOnServer = function () {
        if (!this.currentUploadId || !this.urls || !this.urls.abort) return;
        fetch(this.urls.abort(this.currentUploadId), {
            method: 'POST',
            headers: { 'X-CSRF-TOKEN': csrfToken(), Accept: 'application/json' },
        }).catch(function () {});
    };

    AdinnZipUpload.prototype.fetchExistingParts = function () {
        var self = this;
        return fetch(this.urls.parts(this.currentUploadId), { headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                self.uploadedBytesBase = data.uploaded_bytes || 0;
                self.render();
                return data.part_numbers || [];
            });
    };

    AdinnZipUpload.prototype.uploadRemainingParts = function (existingPartNumbers) {
        var totalParts = Math.ceil(this.totalBytes / this.partSize) || 1;
        var pending = [];
        for (var n = 1; n <= totalParts; n++) {
            if (existingPartNumbers.indexOf(n) === -1) pending.push(n);
        }
        if (pending.length > 0) this.showState('uploading');
        return this.uploadPartsSequentially(pending, 0);
    };

    AdinnZipUpload.prototype.uploadPartsSequentially = function (pending, index) {
        var self = this;
        if (index >= pending.length) return Promise.resolve();
        return this.uploadOnePart(pending[index]).then(function () {
            return self.uploadPartsSequentially(pending, index + 1);
        });
    };

    AdinnZipUpload.prototype.uploadOnePart = function (partNumber) {
        var self = this;
        if (this.cancelled) return Promise.reject(new Error('Upload cancelled'));
        var start = (partNumber - 1) * this.partSize;
        var end = Math.min(start + this.partSize, this.totalBytes);
        var blob = this.currentFile.slice(start, end);

        return fetch(this.urls.partUrl(this.currentUploadId) + '?part_number=' + partNumber, { headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (data) { return self.putPart(data.url, blob); });
    };

    AdinnZipUpload.prototype.putPart = function (url, blob) {
        var self = this;
        var lastLoaded = 0;

        return new Promise(function (resolve, reject) {
            var xhr = new XMLHttpRequest();
            self.xhr = xhr;
            xhr.open('PUT', url, true);
            xhr.onabort = function () { reject(new Error('Upload cancelled')); };
            xhr.upload.onprogress = function (e) {
                self.recordProgress(e.loaded - lastLoaded);
                lastLoaded = e.loaded;
            };
            xhr.onload = function () {
                if (xhr.status >= 200 && xhr.status < 300) resolve();
                else reject(new Error('Upload failed while sending part of the file. You can try again — progress made so far is kept.'));
            };
            xhr.onerror = function () {
                reject(new Error('Network error while uploading. You can try again — progress made so far is kept.'));
            };
            xhr.send(blob);
        });
    };

    AdinnZipUpload.prototype.recordProgress = function (deltaBytes) {
        this.uploadedBytesSession += deltaBytes;
        var now = Date.now();

        if (!this.lastSampleTime) {
            this.lastSampleTime = now;
            this.lastSampleBytes = this.uploadedBytesSession;
            this.render();
            return;
        }

        var dt = (now - this.lastSampleTime) / 1000;
        if (dt < 0.4) return;

        var instantSpeed = (this.uploadedBytesSession - this.lastSampleBytes) / dt;
        this.smoothedSpeed = this.smoothedSpeed ? (this.smoothedSpeed * 0.7 + instantSpeed * 0.3) : instantSpeed;
        this.lastSampleTime = now;
        this.lastSampleBytes = this.uploadedBytesSession;
        this.render();
    };

    AdinnZipUpload.prototype.render = function () {
        var uploaded = Math.min(this.totalBytes, this.uploadedBytesBase + this.uploadedBytesSession);
        var pct = this.totalBytes > 0 ? Math.min(100, Math.round((uploaded / this.totalBytes) * 100)) : 0;
        var remaining = Math.max(0, this.totalBytes - uploaded);
        var eta = this.smoothedSpeed > 1024 ? remaining / this.smoothedSpeed : NaN;

        if (this.els.percent) this.els.percent.textContent = pct + '%';
        if (this.els.detail) this.els.detail.textContent = formatBytes(uploaded) + ' / ' + formatBytes(this.totalBytes);
        if (this.els.eta) this.els.eta.textContent = pct >= 100 ? '' : formatEta(eta);
        if (this.els.circle) this.els.circle.setAttribute('stroke-dasharray', pct + ', 100');
        if (this.onProgress) this.onProgress(pct, uploaded, this.totalBytes);
    };

    AdinnZipUpload.prototype.showState = function (state, upload, errorMessage) {
        if (!this.els.status) return;

        var labels = {
            preparing: 'Preparing upload…',
            uploading: 'Uploading…',
            finalizing: 'Finalizing on cloud storage…',
            completed: '✓ Uploaded — ready to submit',
            failed: 'Upload failed',
        };

        this.els.status.innerHTML = '<div class="upload-status-note upload-status-note--' + state + '">' + labels[state] + '</div>';

        if (state === 'preparing' || state === 'uploading' || state === 'finalizing') {
            this.render();
        }

        if (state === 'completed') {
            if (this.els.percent) this.els.percent.textContent = '100%';
            if (this.els.eta) this.els.eta.textContent = '';
            if (this.els.circle) this.els.circle.setAttribute('stroke-dasharray', '100, 100');
        }

        if (state === 'failed' && errorMessage) {
            this.els.status.innerHTML += '<div class="upload-status-note upload-status-note--error">' + this.escapeHtml(errorMessage) + '</div>';
        }
    };

    AdinnZipUpload.prototype.showError = function (message) {
        this.showState('failed', null, message);
    };

    AdinnZipUpload.prototype.setSubmitEnabled = function (enabled) {
        if (this.els.submitBtn) this.els.submitBtn.disabled = !enabled;
    };

    AdinnZipUpload.prototype.setWireProp = function (value) {
        if (!this.input || !this.wireProp) return;
        var wire = findWire(this.input);
        if (wire) wire.set(this.wireProp, value);
    };

    AdinnZipUpload.prototype.postJson = function (url, body) {
        return fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken(), Accept: 'application/json' },
            body: JSON.stringify(body),
        }).then(function (r) {
            if (r.ok) return r.json();

            return r.json().catch(function () { return {}; }).then(function (body) {
                var message = body && body.errors ? Object.values(body.errors)[0][0] : 'The upload could not be processed.';
                throw new Error(message);
            });
        });
    };

    window.AdinnZipUpload = AdinnZipUpload;
})();
