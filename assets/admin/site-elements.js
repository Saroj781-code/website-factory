/* Header & footer tab: every change is sent as a draft and the preview reloads (keeping scroll). */
(function () {
    'use strict';

    var root = document.querySelector('[data-site-elements]');
    if (!root) return;

    var endpoint = root.dataset.endpoint;
    var csrf = root.dataset.csrf;
    var previewUrl = root.dataset.previewUrl;
    var form = root.querySelector('[data-elements-form]');
    var frame = root.querySelector('[data-preview-frame]');
    var frameWrap = root.querySelector('[data-preview-wrap]');
    var previewStatus = root.querySelector('[data-preview-status]');
    var saveStatus = root.querySelector('[data-save-status]');
    var dirtyBadge = root.querySelector('[data-dirty-badge]');
    var errorBox = root.querySelector('[data-errors]');
    var dirty = false;
    var device = 1280;
    var timer = null;
    var seq = 0;

    function post(action) {
        var fd = new FormData(form);
        fd.append('action', action);
        fd.append('_csrf', csrf);
        return fetch(endpoint, {method: 'POST', body: fd, credentials: 'same-origin'}).then(function (res) {
            return res.text().then(function (text) {
                var json;
                try { json = JSON.parse(text); } catch (e) {
                    throw new Error(res.status === 419 || res.redirected ? 'Session expired — reload the page.' : 'Unexpected server response (' + res.status + ').');
                }
                return json;
            });
        });
    }

    function toast(message, type) {
        var el = document.createElement('div');
        el.className = 'alert alert-' + (type || 'success') + ' shadow-sm wf-toast';
        el.textContent = message;
        document.body.appendChild(el);
        setTimeout(function () { el.remove(); }, type === 'danger' ? 5000 : 2200);
    }

    function showErrors(errors) {
        var list = Object.keys(errors || {}).map(function (k) { return errors[k]; });
        errorBox.classList.toggle('d-none', list.length === 0);
        errorBox.textContent = list.join(' ');
    }

    function setDirty(value) {
        dirty = value;
        dirtyBadge.classList.toggle('d-none', !value);
    }

    function reloadPreview() {
        var keep = 0;
        try { keep = frame.contentWindow.pageYOffset || 0; } catch (e) { /* not ready */ }
        previewStatus.textContent = 'Updating…';
        frame.onload = function () {
            previewStatus.textContent = '';
            try {
                frame.contentDocument.documentElement.style.scrollBehavior = 'auto';
                frame.contentWindow.scrollTo(0, keep);
            } catch (e) { /* ignore */ }
        };
        frame.src = previewUrl + '&t=' + Date.now();
    }

    function schedule() {
        setDirty(true);
        clearTimeout(timer);
        timer = setTimeout(function () {
            var mine = ++seq;
            post('draft').then(function (res) {
                if (mine !== seq) return;
                showErrors(res.errors);
                setDirty(res.dirty);
                reloadPreview();
            }).catch(function (err) { toast(err.message, 'danger'); });
        }, 350);
    }

    form.addEventListener('input', function (ev) {
        if (ev.target.matches('[data-color-text]') && ev.target.value !== '' && !/^#[0-9a-f]{6}$/i.test(ev.target.value)) return;
        if (ev.target.name) schedule();
    });
    form.addEventListener('change', function (ev) {
        var el = ev.target;
        if (el.matches('input[type=radio][name$="[variant]"]')) {
            var part = el.closest('[data-part]');
            var v = el.value || el.dataset.presetVariant;
            part.querySelector('[data-effective-variant]').textContent = v;
            window.wfUpdateVariantHints(part, v);
        }
        schedule();
    });

    root.querySelector('[data-save]').addEventListener('click', function (ev) {
        var btn = ev.currentTarget;
        clearTimeout(timer);
        btn.disabled = true;
        saveStatus.textContent = 'Saving…';
        saveStatus.className = 'small ms-auto text-secondary';
        post('save').then(function (res) {
            if (!res.ok) { showErrors(res.errors); throw new Error(res.error); }
            showErrors({});
            setDirty(false);
            saveStatus.textContent = '✓ Saved';
            saveStatus.className = 'small ms-auto text-success';
            toast(res.message);
            reloadPreview();
        }).catch(function (err) {
            saveStatus.textContent = '';
            toast(err.message, 'danger');
        }).finally(function () { btn.disabled = false; });
    });

    root.querySelector('[data-preview-page]').addEventListener('change', function (ev) {
        previewUrl = previewUrl.replace(/([?&]page=)[^&]*/, '$1' + encodeURIComponent(ev.target.value));
        reloadPreview();
    });

    function fitPreview() {
        var available = frameWrap.clientWidth;
        var scale = Math.min(1, available / device);
        frame.style.width = device + 'px';
        frame.style.height = (frameWrap.clientHeight / scale) + 'px';
        frame.style.transform = 'scale(' + scale + ')';
        frame.style.left = Math.max(0, (available - device * scale) / 2) + 'px';
    }
    root.querySelectorAll('[data-device]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            root.querySelectorAll('[data-device]').forEach(function (b) { b.classList.toggle('active', b === btn); });
            device = parseInt(btn.dataset.device, 10);
            fitPreview();
        });
    });
    window.addEventListener('resize', fitPreview);
    fitPreview();

    window.addEventListener('beforeunload', function (ev) {
        if (dirty) { ev.preventDefault(); ev.returnValue = ''; }
    });
})();
