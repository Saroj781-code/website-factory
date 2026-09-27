// Publish tab: checklist (score, errors, warnings with Fix links) and "Export now"
// (one request; the step list animates while the server works, then the report shows).
(function () {
    'use strict';
    var esc = function (s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; };
    var csrf = function () { return document.querySelector('input[name=_csrf]').value; };
    var post = function (url, action) {
        var body = new FormData();
        body.append('_csrf', csrf());
        body.append('action', action);
        return fetch(url, {method: 'POST', body: body, credentials: 'same-origin'}).then(function (r) { return r.json(); });
    };
    var lastChecklist = null;

    // ---- Checklist
    var card = document.querySelector('[data-checklist]');
    function scoreBadge(score) {
        var cls = score >= 90 ? 'success' : (score >= 70 ? 'warning' : 'danger');
        return '<span class="badge text-bg-' + cls + ' fs-6">' + score + '/100</span>';
    }
    function item(i) {
        var icon = i.level === 'error' ? '<i class="bi bi-x-circle-fill text-danger"></i>' : '<i class="bi bi-exclamation-triangle-fill text-warning"></i>';
        return '<li class="d-flex gap-2 py-1">' + icon + '<span class="flex-grow-1">' + esc(i.message) + '</span>'
            + '<a class="btn btn-sm btn-outline-primary py-0 text-nowrap align-self-start" href="' + esc(i.fix) + '">Fix</a></li>';
    }
    function renderChecklist(c) {
        lastChecklist = c;
        card.querySelector('[data-checklist-score]').innerHTML = scoreBadge(c.score);
        var html = '';
        if (!c.errors.length && !c.warnings.length) {
            html += '<p class="text-success mb-2"><i class="bi bi-check-circle-fill"></i> Ready to publish — nothing to fix.</p>';
        }
        if (c.errors.length) {
            html += '<div class="fw-semibold text-danger mb-1">Errors (' + c.errors.length + ') — an export with errors cannot be marked LIVE</div><ul class="list-unstyled mb-2">' + c.errors.map(item).join('') + '</ul>';
        }
        if (c.warnings.length) {
            html += '<div class="fw-semibold mb-1">Warnings (' + c.warnings.length + ')</div><ul class="list-unstyled mb-2">' + c.warnings.map(item).join('') + '</ul>';
        }
        if (c.passed.length) {
            html += '<details><summary class="text-secondary">' + c.passed.length + ' check(s) passed</summary><div class="text-secondary mt-1">'
                + c.passed.map(function (p) { return '<i class="bi bi-check2 text-success"></i> ' + esc(p); }).join('<br>') + '</div></details>';
        }
        card.querySelector('[data-checklist-body]').innerHTML = html;
    }
    function runChecklist() {
        if (!card) return Promise.resolve(null);
        card.querySelector('[data-checklist-body]').innerHTML = '<span class="spinner-border spinner-border-sm"></span> Checking the site…';
        return post(card.dataset.url, 'checklist').then(function (res) {
            if (res.ok) renderChecklist(res.checklist);
            return res.checklist;
        }).catch(function () {
            card.querySelector('[data-checklist-body]').innerHTML = '<span class="text-danger">The check failed (network or server error).</span>';
        });
    }
    if (card) {
        card.querySelector('[data-checklist-run]').addEventListener('click', runChecklist);
        runChecklist();
    }

    // ---- Export now
    var btn = document.querySelector('[data-export-now]');
    if (!btn) return;
    var steps = document.querySelector('[data-export-steps]');
    var out = document.querySelector('[data-export-result]');
    var confirmBox = document.querySelector('[data-export-confirm]');

    function exportNow() {
        confirmBox.classList.add('d-none');
        btn.disabled = true;
        out.innerHTML = '';
        steps.classList.remove('d-none');
        var items = steps.querySelectorAll('li'), n = 0;
        [].forEach.call(items, function (li) { li.className = ''; });
        var timer = setInterval(function () {
            if (n < items.length - 1) { items[n].className = 'is-done'; n++; items[n].className = 'is-active'; }
        }, 700);
        items[0].className = 'is-active';
        post(btn.dataset.url, 'export').then(function (res) {
            clearInterval(timer);
            [].forEach.call(items, function (li) { li.className = 'is-done'; });
            btn.disabled = false;
            if (!res.ok) { out.innerHTML = '<div class="alert alert-danger">' + esc(res.error) + '</div>'; return; }
            var x = res.export, r = x.report, c = r.checklist || {errors: [], warnings: []};
            var cls = x.status === 'ok' ? 'success' : (x.status === 'warnings' ? 'warning' : 'danger');
            var html = '<div class="alert alert-' + cls + '"><strong>' + (x.status === 'ok' ? 'Export ready — no problems found.' : x.status === 'warnings' ? 'Export ready, with warnings.' : 'Export has errors — it cannot be marked LIVE.') + '</strong>'
                + '<div class="small mt-1">' + x.pages + ' page(s), ' + x.files + ' file(s), ZIP ' + x.zip_mb + ' MB' + (c.score != null ? ' · checklist ' + c.score + '/100' : '') + '</div>';
            (r.errors || []).forEach(function (e) { html += '<div class="small text-danger">✗ ' + esc(e.file + ': ' + e.message) + '</div>'; });
            (c.errors || []).forEach(function (e) { html += '<div class="small text-danger">✗ ' + esc(e.message) + '</div>'; });
            (r.warnings || []).forEach(function (w) { html += '<div class="small">⚠ ' + esc(w.file + ': ' + w.message) + '</div>'; });
            html += '<a class="btn btn-sm btn-primary mt-2" href="' + esc(x.download) + '"><i class="bi bi-download"></i> Download ZIP</a> '
                + '<a class="btn btn-sm btn-link mt-2" href="">Refresh history</a></div>';
            out.innerHTML = html;
            if (c.score != null) renderChecklist(c);
        }).catch(function () { clearInterval(timer); btn.disabled = false; out.innerHTML = '<div class="alert alert-danger">Export failed (network or server error).</div>'; });
    }

    btn.addEventListener('click', function () {
        var go = function (c) {
            if (c && c.errors.length) { // errors: ask first
                confirmBox.querySelector('[data-export-confirm-count]').textContent = c.errors.length;
                confirmBox.classList.remove('d-none');
                return;
            }
            exportNow();
        };
        lastChecklist ? go(lastChecklist) : runChecklist().then(go);
    });
    confirmBox.querySelector('[data-export-anyway]').addEventListener('click', exportNow);
    confirmBox.querySelector('[data-export-cancel]').addEventListener('click', function () { confirmBox.classList.add('d-none'); });
})();
