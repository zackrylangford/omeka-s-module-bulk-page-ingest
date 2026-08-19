/**
 * Browser → S3 uploader for page captures.
 *
 * The files never touch Omeka. Each one is PUT straight to a presigned S3 URL,
 * which is what lets a 250-page, 2.75 GB ledger past limits it would otherwise
 * meet three times over: nginx's 100 MB body cap, PHP's `max_file_uploads = 20`
 * (which discards the surplus *silently*), and the 60 s request ceiling.
 *
 * XMLHttpRequest rather than fetch, for one reason: `upload.onprogress`. fetch
 * still cannot report upload progress, and a librarian watching 2.75 GB move
 * needs to see that it is moving.
 */
(function () {
    'use strict';

    var CFG = window.BPI_CONFIG || {};
    var URLS = CFG.urls || {};

    /**
     * Parallel uploads.
     *
     * S3 is happy with far more; the constraint is the library's uplink and the
     * browser's per-host connection limit. Four keeps the pipe full without
     * making any single file crawl, and keeps the progress list legible.
     */
    var CONCURRENCY = 6;

    /**
     * One collator, reused.
     *
     * `localeCompare` with options constructs a collator on every call, and a
     * sort of 1,000 files makes ~10,000 calls. Building it once turns the sort
     * from noticeable to instant, and keeps the numeric collation that puts
     * page_2 before page_10.
     */
    var COLLATOR = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' });

    /**
     * How many times a single file is retried before it is called failed.
     *
     * At ten files a transient error is bad luck; across a thousand it is a
     * certainty, and a librarian should not have to babysit a two-hour upload
     * to press a button when one of them blips.
     */
    var MAX_ATTEMPTS = 3;

    var dropEl = document.getElementById('bpi-drop');
    var inputEl = document.getElementById('bpi-input');
    var browseEl = document.getElementById('bpi-browse');
    var listEl = document.getElementById('bpi-list');
    var uploadBtn = document.getElementById('bpi-upload');
    var statusEl = document.getElementById('bpi-status');
    var errorEl = document.getElementById('bpi-error');
    var doneEl = document.getElementById('bpi-done');

    /** Chosen files, in the order they will become pages. */
    var queue = [];
    var uploading = false;
    var uploadedCount = 0;

    function say(msg) { statusEl.textContent = msg || ''; }
    function fail(msg) { errorEl.textContent = msg || ''; }

    function humanSize(bytes) {
        if (bytes >= 1073741824) return (bytes / 1073741824).toFixed(2) + ' GB';
        if (bytes >= 1048576) return (bytes / 1048576).toFixed(1) + ' MB';
        return Math.max(1, Math.round(bytes / 1024)) + ' KB';
    }

    function extensionOf(name) {
        var dot = name.lastIndexOf('.');
        return dot === -1 ? '' : name.slice(dot + 1).toLowerCase();
    }

    /**
     * Reading order.
     *
     * `numeric: true` is the whole point: plain string sort puts `page_10`
     * before `page_2`, which would publish the book out of order. This matches
     * the natural sort the ingest job and a manifest consumer both use, so all
     * three agree on what page 12 is.
     */
    function inReadingOrder(files) {
        return files.slice().sort(function (a, b) {
            return COLLATOR.compare(a.name, b.name);
        });
    }

    function addFiles(fileList) {
        fail('');
        doneEl.innerHTML = '';

        var incoming = Array.prototype.slice.call(fileList);
        var accepted = [];

        // A Set, not `queue.some(...)`: the linear scan inside this loop made
        // adding N files O(N²), which is a million comparisons at a thousand
        // files and freezes the tab before a single byte moves.
        var seen = new Set(queue.map(function (q) { return q.file.name; }));

        incoming.forEach(function (file) {
            var reason = null;
            if (CFG.allowedExtensions.indexOf(extensionOf(file.name)) === -1) {
                reason = 'not a supported image';
            } else if (file.size > CFG.maxFileBytes) {
                reason = 'larger than ' + Math.round(CFG.maxFileBytes / 1048576) + ' MB';
            } else if (seen.has(file.name)) {
                reason = 'already in the list';
            } else {
                seen.add(file.name);
            }

            if (reason) {
                accepted.push({ file: file, rejected: reason });
            } else {
                accepted.push({ file: file, rejected: null, state: 'ready', progress: 0 });
            }
        });

        // Rejections stay visible rather than being dropped silently — a page
        // missing from a book is very hard to notice later.
        queue = queue.concat(accepted);
        queue.sort(function (a, b) {
            return COLLATOR.compare(a.file.name, b.file.name);
        });

        render();
    }

    function render() {
        listEl.innerHTML = '';
        var page = 0;

        queue.forEach(function (entry) {
            var row = document.createElement('div');
            row.className = 'bpi-row';

            var n = document.createElement('span');
            n.className = 'bpi-n';
            if (entry.rejected) {
                row.classList.add('is-rejected');
                n.textContent = '\u2014';
            } else {
                page += 1;
                n.textContent = String(page);
            }

            var name = document.createElement('span');
            name.className = 'bpi-name';
            name.textContent = entry.file.name;

            var size = document.createElement('span');
            size.className = 'bpi-size';
            size.textContent = humanSize(entry.file.size);

            var state = document.createElement('span');
            state.className = 'bpi-state';

            row.appendChild(n);
            row.appendChild(name);
            row.appendChild(size);
            row.appendChild(state);
            listEl.appendChild(row);

            // Held so progress can touch one row instead of rebuilding the list.
            // At 250 files the old full re-render ran on every progress event of
            // every concurrent upload — thousands of list rebuilds a minute, and
            // the page visibly stalls.
            entry.els = { row: row, state: state };
            paintRow(entry);
        });

        syncControls();
    }

    /** Repaint one row's state cell. */
    function paintRow(entry) {
        if (!entry.els) return;
        var state = entry.els.state;
        var row = entry.els.row;

        row.classList.toggle('is-done', entry.state === 'done');
        row.classList.toggle('is-failed', entry.state === 'failed');

        if (entry.rejected) {
            state.textContent = entry.rejected;
            return;
        }
        if (entry.state === 'done') { state.textContent = 'uploaded'; return; }
        if (entry.state === 'failed') { state.textContent = entry.error || 'failed'; return; }

        if (entry.state === 'retrying') {
            entry.els.fill = null;
            state.textContent = entry.error || 'retrying…';
            return;
        }

        if (entry.state === 'uploading') {
            // Reuse the existing bar rather than recreating it, so the CSS
            // transition animates instead of restarting from zero each tick.
            if (!entry.els.fill) {
                state.textContent = '';
                var bar = document.createElement('span');
                bar.className = 'bpi-bar';
                var fill = document.createElement('span');
                bar.appendChild(fill);
                state.appendChild(bar);
                entry.els.fill = fill;
            }
            entry.els.fill.style.width = Math.round(entry.progress * 100) + '%';
            return;
        }

        entry.els.fill = null;
        state.textContent = 'ready';
    }

    function syncControls() {
        var pending = queue.filter(function (e) { return !e.rejected && e.state !== 'done'; });
        uploadBtn.disabled = uploading || pending.length === 0;

        if (!uploading) {
            var ready = queue.filter(function (e) { return !e.rejected; }).length;
            uploadBtn.textContent = ready
                ? 'Add ' + ready + ' page' + (ready === 1 ? '' : 's') + ' to this item'
                : 'Add pages to this item';
            say(ready ? ready + ' page(s) selected' : '');
        }
    }

    /** One attempt at one presigned PUT. Resolves with an outcome, never rejects. */
    function attemptPut(entry, url) {
        return new Promise(function (resolve) {
            var xhr = new XMLHttpRequest();
            xhr.open('PUT', url, true);

            xhr.upload.onprogress = function (e) {
                if (e.lengthComputable) {
                    entry.progress = e.loaded / e.total;
                    paintRow(entry);
                }
            };
            xhr.onload = function () {
                if (xhr.status >= 200 && xhr.status < 300) {
                    resolve({ ok: true });
                } else {
                    // A 403 is usually an expired or malformed signature, which
                    // retrying will not fix; anything else is worth another go.
                    resolve({ ok: false, retryable: xhr.status !== 403, error: 'S3 ' + xhr.status });
                }
            };
            xhr.onerror = function () {
                resolve({ ok: false, retryable: true, error: 'network' });
            };
            xhr.ontimeout = function () {
                resolve({ ok: false, retryable: true, error: 'timed out' });
            };
            xhr.send(entry.file);
        });
    }

    /** One file, retried a few times before giving up. */
    async function putFile(entry, url) {
        for (var attempt = 1; attempt <= MAX_ATTEMPTS; attempt++) {
            entry.progress = 0;
            var result = await attemptPut(entry, url);

            if (result.ok) {
                entry.state = 'done';
                entry.error = null;
                uploadedCount += 1;
                return;
            }

            if (!result.retryable || attempt === MAX_ATTEMPTS) {
                entry.state = 'failed';
                entry.error = result.error;
                return;
            }

            // Back off a little between attempts: an immediate retry into a
            // network that just dropped tends to drop again.
            entry.state = 'retrying';
            entry.error = result.error + ' — retrying';
            paintRow(entry);
            await new Promise(function (r) { setTimeout(r, 800 * attempt); });
        }
    }

    /**
     * How many files are signed at a time.
     *
     * Signatures expire. Signing a 500-page book up front and then spending an
     * hour uploading it over a library uplink would see the tail of the batch
     * rejected with a stale signature — and the failure would look like a bug
     * rather than a clock. Signing in chunks keeps every URL only as old as the
     * chunk it belongs to.
     */
    var PRESIGN_CHUNK = 40;

    async function presign(entries) {
        var response = await fetch(URLS.presign, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                csrf: CFG.csrf,
                files: entries.map(function (e) {
                    return { name: e.file.name, size: e.file.size };
                })
            })
        });

        // An expired session redirects to the login page, which fetch follows —
        // so this arrives as 200 HTML, not an error status.
        if ((response.headers.get('content-type') || '').indexOf('json') === -1) {
            throw new Error('session');
        }
        var data = await response.json();
        if (!response.ok || !data || !data.uploads) {
            throw new Error((data && data.error) || 'presign failed');
        }
        return data;
    }

    /**
     * Mark files already sitting in the inbox as done.
     *
     * This is what makes a big upload resumable. A thousand pages is hours of
     * transfer; laptops sleep and tabs get closed. Asking S3 what already
     * arrived turns "start the 15 GB again" into "send the rest".
     *
     * Safe to match on name alone: an S3 PUT is atomic, so a key exists only if
     * the whole object landed.
     */
    async function skipAlreadyStaged() {
        var names;
        try {
            var res = await fetch(URLS.staged, { headers: { Accept: 'application/json' } });
            if ((res.headers.get('content-type') || '').indexOf('json') === -1) return 0;
            var body = await res.json();
            names = new Set(body.staged || []);
        } catch (e) {
            return 0; // Not knowing just means re-uploading; it is not an error.
        }
        if (!names.size) return 0;

        var skipped = 0;
        queue.forEach(function (entry) {
            if (entry.rejected || entry.state === 'done') return;
            var sanitised = entry.file.name.replace(/[^A-Za-z0-9._-]/g, '_');
            if (names.has(entry.file.name) || names.has(sanitised)) {
                entry.state = 'done';
                uploadedCount += 1;
                skipped += 1;
                paintRow(entry);
            }
        });
        return skipped;
    }

    async function runUploads() {
        if (queue.filter(function (e) { return !e.rejected; }).length === 0) return;

        uploading = true;
        fail('');
        syncControls();

        say('Checking what is already uploaded…');
        var resumed = await skipAlreadyStaged();
        if (resumed) {
            say('Resuming — ' + resumed + ' page(s) were already uploaded.');
        }

        var pending = queue.filter(function (e) { return !e.rejected && e.state !== 'done'; });
        if (pending.length === 0) {
            // Everything was already staged: go straight to adding them.
            uploading = false;
            syncControls();
            await startIngest();
            return;
        }

        var total = pending.length;
        var completed = 0;

        for (var offset = 0; offset < pending.length; offset += PRESIGN_CHUNK) {
            var chunk = pending.slice(offset, offset + PRESIGN_CHUNK);
            var data;

            say('Preparing ' + (offset + 1) + '\u2013' + Math.min(offset + chunk.length, total)
                + ' of ' + total + '\u2026');

            try {
                data = await presign(chunk);
            } catch (e) {
                uploading = false; syncControls();
                fail(e.message === 'session'
                    ? 'Your Omeka session has expired. Log in again in another tab, then press the button — your file list is kept.'
                    : 'Could not prepare the upload: ' + e.message);
                return;
            }

            if (data.rejected && data.rejected.length) {
                fail(data.rejected.length + ' file(s) refused by the server: ' +
                    data.rejected.map(function (r) { return r.name + ' (' + r.reason + ')'; }).join(', '));
            }

            var byName = {};
            data.uploads.forEach(function (u) { byName[u.name] = u.url; });

            var cursor = 0;
            async function worker() {
                while (cursor < chunk.length) {
                    var entry = chunk[cursor];
                    cursor += 1;

                    // Match on the server's sanitised name, not ours.
                    var signed = byName[entry.file.name]
                        || byName[entry.file.name.replace(/[^A-Za-z0-9._-]/g, '_')];
                    if (!signed) {
                        entry.state = 'failed';
                        entry.error = 'refused';
                        paintRow(entry);
                        completed += 1;
                        continue;
                    }

                    entry.state = 'uploading';
                    entry.progress = 0;
                    paintRow(entry);
                    await putFile(entry, signed);
                    paintRow(entry);
                    completed += 1;
                    say('Uploaded ' + completed + ' of ' + total + '\u2026');
                }
            }

            await Promise.all(
                Array.from({ length: Math.min(CONCURRENCY, chunk.length) }, worker)
            );
        }

        uploading = false;
        var failed = queue.filter(function (e) { return e.state === 'failed'; }).length;
        syncControls();

        if (failed) {
            // Stop rather than ingesting a partial book. Retrying is one click
            // and only re-sends the failures, which is better than discovering
            // three missing pages during transcription.
            fail(failed + ' file(s) failed to upload \u2014 nothing was added to the item yet. '
                + 'Press the button again to retry just those.');
            say('');
            return;
        }

        // Adding the pages is what the librarian came to do; uploading is how it
        // happens. Making them press a second button asks them to care about the
        // difference between S3 and Omeka.
        await startIngest();
    }

    async function startIngest() {
        uploadBtn.disabled = true;
        fail('');
        say('Adding pages to the item…');

        var response, data;
        try {
            response = await fetch(URLS.start, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ csrf: CFG.csrf })
            });
            if ((response.headers.get('content-type') || '').indexOf('json') === -1) {
                fail('Your Omeka session has expired. Log in again and press the button once more — the pages are already uploaded and waiting, so nothing is lost.');
                uploadBtn.disabled = false;
                return;
            }
            data = await response.json();
        } catch (e) {
            fail('Could not start adding the pages.');
            uploadBtn.disabled = false;
            return;
        }

        if (!response.ok || !data || !data.job_id) {
            fail((data && data.error) || 'Could not start adding the pages.');
            uploadBtn.disabled = false;
            return;
        }

        watchProgress(data, uploadedCount);
    }

    /**
     * Follow the job to completion in place.
     *
     * The work is genuinely in the background, so the page could just say "come
     * back later" — but "later" is unknowable to someone who has not been told
     * a page takes about five seconds, and the natural response to an unknown
     * wait is to reload, or re-upload. Watching costs one small request every
     * two seconds and removes the question.
     */
    function watchProgress(dispatch, expected, baseline) {
        // On a reattach the starting count is whatever is on the item right now,
        // and the total is unknown — so progress is a count, not a fraction.
        var startedWith = (baseline !== undefined && baseline !== null)
            ? baseline
            : Math.max(0, CFG.existingMediaCount || 0);
        var knowTotal = typeof expected === 'number' && expected > 0;

        doneEl.innerHTML =
            '<div class="bpi-done is-working" id="bpi-panel" role="status" aria-live="polite">' +
            '<h3 id="bpi-progress-text">' +
            (knowTotal ? 'Adding ' + expected + ' page(s)…'
                       : 'An upload is already being added to this item…') +
            '</h3>' +
            (knowTotal ? '<div class="bpi-bar" style="margin:.6em 0;"><span id="bpi-progress-bar"></span></div>' : '') +
            '<p id="bpi-progress-note">About five seconds per page. You can close this tab — ' +
            'it keeps going without you.</p>' +
            '<div class="bpi-buttons" id="bpi-buttons"></div>' +
            '</div>';

        var textEl = document.getElementById('bpi-progress-text');
        var barEl = document.getElementById('bpi-progress-bar') || { style: {} };
        var noteEl = document.getElementById('bpi-progress-note');
        var statusUrl = URLS.status + '?job=' + encodeURIComponent(dispatch.job_id);

        var timer = setInterval(async function () {
            var res, body;
            try {
                res = await fetch(statusUrl, { headers: { Accept: 'application/json' } });
                if ((res.headers.get('content-type') || '').indexOf('json') === -1) return;
                body = await res.json();
            } catch (e) {
                return; // A dropped poll is not worth reporting; the next one will do.
            }

            var added = Math.max(0, (body.media_count || 0) - startedWith);
            if (knowTotal) {
                barEl.style.width = Math.round(Math.min(1, added / expected) * 100) + '%';
                textEl.textContent = 'Added ' + added + ' of ' + expected + ' page(s)…';
            } else {
                textEl.textContent = 'Added ' + added + ' page(s) so far…';
            }

            if (!body.finished) return;

            clearInterval(timer);
            finish(body, added);
        }, 2000);

        /**
         * The end state, made unmistakable.
         *
         * Working and finished used to render as the same green box with the
         * same buttons, so the only signal was a sentence changing tense — easy
         * to miss when you have looked away for two minutes, which is exactly
         * what this screen tells you to do. Completion now changes the panel's
         * colour, swaps in a tick, drops the progress bar, clears the file list
         * so nothing looks outstanding, and offers one obvious next step.
         */
        function finish(body, added) {
            var panel = document.getElementById('bpi-panel');
            var buttons = document.getElementById('bpi-buttons');
            var bar = document.querySelector('#bpi-panel .bpi-bar');
            if (bar) bar.remove();

            var ok = body.job_status === 'completed' && (!knowTotal || added >= expected);
            panel.classList.remove('is-working');
            panel.classList.add(ok ? 'is-success' : 'is-problem');

            if (ok) {
                textEl.innerHTML = '<span class="bpi-tick" aria-hidden="true">✓</span>' +
                    (knowTotal ? 'All ' + expected + ' pages added' : added + ' pages added');
                noteEl.textContent = 'They are on the item now, in filename order. Deep zoom becomes '
                    + 'available within a few seconds of each page.';
                // The file list has done its job; leaving a column of "uploaded"
                // rows on screen reads as unfinished work.
                queue = [];
                uploadedCount = 0;
                listEl.innerHTML = '';
                syncControls();
            } else if (body.job_status === 'error') {
                // The job names its failures in its own log; do not paraphrase.
                textEl.textContent = 'Added ' + added + (knowTotal ? ' of ' + expected : '') + ' pages, then stopped';
                noteEl.innerHTML = 'Some pages did not make it. Open <strong>Job details</strong> for the '
                    + 'reason — anything that failed is still waiting, so running this again finishes the job.';
            } else {
                textEl.textContent = 'Stopped after ' + added + (knowTotal ? ' of ' + expected : '') + ' pages';
                noteEl.textContent = 'Run this again to finish — pages already added are skipped.';
            }

            buttons.innerHTML =
                '<a class="button bpi-primary" href="' + dispatch.item_url + '">View the item</a>' +
                '<button type="button" class="button" id="bpi-again">Add more pages</button>' +
                '<a class="button" href="' + dispatch.job_url + '">Job details</a>';

            document.getElementById('bpi-again').addEventListener('click', function () {
                doneEl.innerHTML = '';
                fail('');
                // The item now has more media than when the page loaded, so the
                // next batch must measure from here or it starts at 100%.
                CFG.existingMediaCount = body.media_count || CFG.existingMediaCount;
                dropEl.scrollIntoView({ behavior: 'smooth', block: 'center' });
            });

            panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
        }
    }

    // ---- wiring -----------------------------------------------------------

    browseEl.addEventListener('click', function () { inputEl.click(); });
    inputEl.addEventListener('change', function () {
        addFiles(inputEl.files);
        // Reset so re-choosing the same file fires `change` again.
        inputEl.value = '';
    });

    ['dragenter', 'dragover'].forEach(function (type) {
        dropEl.addEventListener(type, function (e) {
            e.preventDefault();
            dropEl.classList.add('is-over');
        });
    });
    ['dragleave', 'drop'].forEach(function (type) {
        dropEl.addEventListener(type, function (e) {
            e.preventDefault();
            if (type === 'dragleave' && dropEl.contains(e.relatedTarget)) return;
            dropEl.classList.remove('is-over');
        });
    });
    dropEl.addEventListener('drop', function (e) {
        if (e.dataTransfer && e.dataTransfer.files) addFiles(e.dataTransfer.files);
    });

    uploadBtn.addEventListener('click', runUploads);

    // Leaving mid-upload abandons presigned PUTs in flight, which is recoverable
    // but confusing — the inbox ends up with a partial book.
    window.addEventListener('beforeunload', function (e) {
        if (uploading) { e.preventDefault(); e.returnValue = ''; }
    });

    render();

    /**
     * Rejoin an ingest already in flight.
     *
     * The job outlives the tab that started it, so reopening this page mid-run
     * would otherwise show an empty drop target — which looks like nothing
     * happened and invites uploading the book a second time. The job's own
     * duplicate guard would skip them, but nobody should have to rely on that.
     *
     * The total is unknown on a fresh load, so progress is reported as a count.
     * An honest "6 pages so far" beats a bar against an invented denominator.
     */
    (async function reattach() {
        var body;
        try {
            var res = await fetch(URLS.status, { headers: { Accept: 'application/json' } });
            if ((res.headers.get('content-type') || '').indexOf('json') === -1) return;
            body = await res.json();
        } catch (e) {
            return;
        }

        if (!body || !body.job_id || body.finished) return;

        watchProgress(
            {
                job_id: body.job_id,
                item_url: URLS.item || '#',
                job_url: (URLS.jobBase || '').replace(/0$/, '') + body.job_id
            },
            null,
            body.media_count || 0
        );
    })();
})();
