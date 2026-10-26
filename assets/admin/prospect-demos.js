/* Create / export demos one prospect per request, with progress. */
(function () {
    'use strict';
    var box = document.querySelector('[data-run]');
    if (!box) return;

    var mode = box.dataset.run;
    var rows = [].slice.call(box.querySelectorAll('[data-run-list] [data-id]'));
    var bar = box.querySelector('[data-run-bar]');
    var status = box.querySelector('[data-run-status]');
    var done = box.querySelector('[data-run-done]');
    var start = box.querySelector('[data-run-start]');
    var ok = 0, failed = 0, running = false;

    function post(fields) {
        var body = new FormData();
        body.append('_csrf', box.dataset.csrf);
        Object.keys(fields).forEach(function (k) { body.append(k, fields[k]); });
        return fetch(box.dataset.url, {method: 'POST', body: body, credentials: 'same-origin'}).then(function (r) {
            return r.json().catch(function () { return {ok: false, error: 'Unexpected answer (' + r.status + '). Is your session still open?'}; });
        }).catch(function () { return {ok: false, error: 'No connection.'}; });
    }

    function mark(row, text, cls) {
        var s = row.querySelector('[data-row-status]');
        s.textContent = text;
        s.className = cls || 'text-secondary';
    }

    function step(index) {
        bar.style.width = Math.round(index / rows.length * 100) + '%';
        status.textContent = index + ' of ' + rows.length + (failed ? ' · ' + failed + ' failed' : '');
        if (index >= rows.length) { return finish(); }
        var row = rows[index];
        mark(row, 'working…', 'text-primary');
        row.scrollIntoView({block: 'nearest'});
        var fields = {action: mode, id: row.dataset.id};
        if (mode === 'export') { fields.stamp = box.dataset.stamp; }
        var shuffle = box.querySelector('[data-run-shuffle]');
        if (mode === 'create' && shuffle) { fields.shuffle = shuffle.checked ? '1' : '0'; shuffle.disabled = true; }
        post(fields).then(function (res) {
            if (res.ok) {
                ok++;
                mark(row, mode === 'create' ? '/' + res.slug + '/ · ' + (res.style ? res.style + (res.hero ? ' (hero ' + res.hero + ')' : '') + ' · ' : '') + res.seconds + ' s' : res.pages + ' page(s), ' + res.files + ' files' + (res.errors ? ' · ' + res.errors + ' check error(s)' : ''), res.errors ? 'text-warning-emphasis' : 'text-success');
            } else {
                failed++;
                mark(row, res.error || 'failed', 'text-danger');
            }
            step(index + 1);
        });
    }

    function finish() {
        running = false;
        bar.classList.add(failed ? 'bg-warning' : 'bg-success');
        if (mode === 'create') {
            done.textContent = ok + ' demo(s) made' + (failed ? ', ' + failed + ' failed (see the list)' : '') + '. Next: the send queue, or export them into one ZIP.';
            done.hidden = false;
            return;
        }
        if (!ok) { done.textContent = 'Nothing could be exported.'; done.className = 'alert alert-danger mt-3 mb-0'; done.hidden = false; return; }
        status.textContent = 'Making the ZIP…';
        post({action: 'zip', stamp: box.dataset.stamp}).then(function (res) {
            done.hidden = false;
            if (!res.ok) { done.className = 'alert alert-danger mt-3 mb-0'; done.textContent = res.error || 'The ZIP could not be made.'; return; }
            status.textContent = 'Done';
            done.innerHTML = '';
            done.appendChild(document.createTextNode(res.demos + ' demo(s) in one ZIP, ' + res.mb + ' MB (' + res.file + '). '));
            var a = document.createElement('a');
            a.className = 'btn btn-sm btn-success';
            a.href = res.download;
            a.textContent = 'Download ZIP';
            done.appendChild(a);
        });
    }

    start.addEventListener('click', function () {
        if (running) return;
        running = true;
        start.disabled = true;
        step(0);
    });
    window.addEventListener('beforeunload', function (ev) { if (running) { ev.preventDefault(); ev.returnValue = ''; } });
})();
