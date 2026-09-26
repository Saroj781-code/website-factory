/* Design tab: every change is sent as a draft; the preview's theme CSS is swapped in place. */
(function () {
    'use strict';

    var root = document.querySelector('[data-design]');
    if (!root) return;

    var endpoint = root.dataset.endpoint;
    var csrf = root.dataset.csrf;
    var previewUrl = root.dataset.previewUrl;
    var form = root.querySelector('[data-design-form]');
    var frame = root.querySelector('[data-preview-frame]');
    var frameWrap = root.querySelector('[data-preview-wrap]');
    var previewStatus = root.querySelector('[data-preview-status]');
    var saveStatus = root.querySelector('[data-save-status]');
    var dirtyBadge = root.querySelector('[data-dirty-badge]');
    var state = JSON.parse(root.dataset.state);
    var presetBasic = JSON.parse(root.dataset.presetBasic);
    var dirty = state.dirty;
    var device = 1280;
    var timer = null;
    var seq = 0;

    // ------------------------------------------------------------------
    // Server
    // ------------------------------------------------------------------
    function post(body) {
        if (!body.has('_csrf')) body.append('_csrf', csrf);
        return fetch(endpoint, {method: 'POST', body: body, credentials: 'same-origin'}).then(function (res) {
            return res.text().then(function (text) {
                var json;
                try { json = JSON.parse(text); } catch (e) {
                    throw new Error(res.status === 419 || res.redirected ? 'Session expired — reload the page.' : 'Unexpected server response (' + res.status + ').');
                }
                if (!json.ok && !json.errors) throw new Error(json.error || 'Something went wrong.');
                return json;
            });
        });
    }

    function formData(action) {
        var fd = new FormData(form);
        fd.append('action', action);
        return fd;
    }

    function toast(message, type) {
        var el = document.createElement('div');
        el.className = 'alert alert-' + (type || 'success') + ' shadow-sm wf-toast';
        el.setAttribute('role', 'status');
        el.textContent = message;
        document.body.appendChild(el);
        setTimeout(function () { el.remove(); }, type === 'danger' ? 5000 : 2200);
    }

    // ------------------------------------------------------------------
    // Draft → preview
    // ------------------------------------------------------------------
    function schedule() {
        setDirty(true);
        clearTimeout(timer);
        timer = setTimeout(sendDraft, 250);
    }

    function sendDraft() {
        var mine = ++seq;
        previewStatus.textContent = 'Updating…';
        post(formData('draft')).then(function (res) {
            if (mine !== seq) return; // a newer change is on its way
            applyState(res);
            previewStatus.textContent = '';
        }).catch(function (err) { previewStatus.textContent = ''; toast(err.message, 'danger'); });
    }

    function applyState(res) {
        state = res;
        injectAssets(res.assets);
        renderContrast(res.contrast);
        renderIndicators(res.changed);
        renderBaseline(res.baseline);
        renderErrors(res.errors || {});
        setDirty(res.dirty);
    }

    function injectAssets(assets) {
        var doc;
        try { doc = frame.contentDocument; } catch (e) { return; }
        if (!doc || !doc.body) return;
        [['wf-fonts', 'fonts_css'], ['wf-theme', 'theme_css'], ['wf-preset', 'preset_css'], ['wf-custom', 'custom_css']].forEach(function (pair) {
            var el = doc.getElementById(pair[0]);
            if (el) el.textContent = assets[pair[1]];
        });
        // Keep page-* classes, replace theme classes.
        var keep = [].filter.call(doc.body.classList, function (c) { return c.indexOf('page-') === 0; });
        doc.body.className = keep.concat(assets.classes.split(' ')).join(' ');
    }

    frame.addEventListener('load', function () { injectAssets(state.assets); });

    function setDirty(value) {
        dirty = value;
        dirtyBadge.classList.toggle('d-none', !value);
    }

    // ------------------------------------------------------------------
    // Contrast, indicators, placeholders, errors
    // ------------------------------------------------------------------
    function renderContrast(rows) {
        var box = root.querySelector('[data-contrast]');
        box.innerHTML = '';
        rows.forEach(function (r) {
            var row = document.createElement('div');
            row.className = 'wf-contrast-row' + (r.pass ? '' : ' is-fail');
            var sample = document.createElement('span');
            sample.className = 'wf-contrast-sample';
            sample.style.color = r.fg;
            sample.style.background = r.bg;
            sample.textContent = 'Aa';
            var label = document.createElement('span');
            label.className = 'flex-grow-1 small';
            label.textContent = r.label;
            var badge = document.createElement('span');
            badge.className = 'badge ' + (r.pass ? 'text-bg-success' : 'text-bg-danger');
            badge.textContent = r.ratio.toFixed(2) + ':1 ' + (r.pass ? 'AA ✓' : 'needs ' + r.target);
            row.append(sample, label, badge);
            if (r.fix) {
                var btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'btn btn-sm btn-outline-danger py-0';
                btn.textContent = 'Auto-fix';
                btn.title = r.fix.label;
                btn.addEventListener('click', function () { setField(r.fix.field, r.fix.value); });
                row.append(btn);
            }
            box.append(row);
        });
        var fails = rows.filter(function (r) { return !r.pass; }).length;
        if (fails) {
            var warn = document.createElement('div');
            warn.className = 'alert alert-warning py-1 px-2 small mt-2 mb-0';
            warn.textContent = fails + ' combination(s) are hard to read. Use Auto-fix or pick other colours.';
            box.append(warn);
        }
    }

    function renderIndicators(changed) {
        root.querySelectorAll('[data-indicator]').forEach(function (dot) {
            dot.classList.toggle('is-on', changed.indexOf(dot.dataset.indicator) !== -1);
        });
        root.querySelectorAll('[data-group]').forEach(function (group) {
            var count = group.querySelectorAll('.wf-dot.is-on').length;
            var badge = group.querySelector('[data-group-count]');
            if (!badge) return;
            badge.textContent = count + ' changed';
            badge.classList.toggle('d-none', count === 0);
        });
    }

    function renderBaseline(baseline) {
        root.querySelectorAll('[data-token]').forEach(function (wrap) {
            var token = wrap.dataset.token;
            var input = wrap.querySelector('[data-baseline]');
            var value = baseline[token];
            if (!input || value === undefined) return;
            if (input.tagName === 'SELECT') {
                var opts = JSON.parse(input.dataset.options);
                input.options[0].textContent = 'Preset (' + (opts[value] || value) + ')';
            } else {
                input.placeholder = value;
                var picker = wrap.querySelector('[data-color-picker]');
                if (picker && input.value === '' && /^#[0-9a-f]{6}$/i.test(value)) picker.value = value;
            }
        });
    }

    function renderErrors(errors) {
        root.querySelectorAll('[data-error-for]').forEach(function (el) {
            el.textContent = errors[el.dataset.errorFor] || '';
        });
    }

    // Set a form field by name (used by auto-fix, palettes, logo swatches, resets).
    function setField(name, value, silent) {
        var fields = form.querySelectorAll('[name="theme[' + name.replace(/^theme\[|\]$/g, '').replace(/\]\[/g, '][') + ']"], [name="' + (name.indexOf('theme[') === 0 ? name : 'theme[' + name.replace('[', '][')) + '"]');
        fields.forEach(function (el) {
            if (el.type === 'radio') {
                el.checked = el.value === value;
            } else {
                el.value = value;
                var picker = el.parentElement && el.parentElement.querySelector('[data-color-picker]');
                if (picker && /^#[0-9a-f]{6}$/i.test(value)) picker.value = value;
            }
        });
        if (!silent) schedule();
    }

    // ------------------------------------------------------------------
    // Controls
    // ------------------------------------------------------------------
    form.addEventListener('input', function (ev) {
        var el = ev.target;
        if (el.matches('[data-color-picker]')) {
            var text = el.parentElement.querySelector('[data-color-text]');
            text.value = el.value;
        } else if (el.matches('[data-color-text]')) {
            var picker = el.parentElement.querySelector('[data-color-picker]');
            if (/^#[0-9a-f]{6}$/i.test(el.value)) picker.value = el.value;
            if (el.value !== '' && !/^#[0-9a-f]{6}$/i.test(el.value)) return; // wait for a full hex
        }
        if (el.name || el.matches('[data-color-picker]')) schedule();
    });
    form.addEventListener('change', function (ev) {
        if (ev.target.matches('select, input[type=radio]')) schedule();
    });

    root.querySelectorAll('[data-palette]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var p = JSON.parse(btn.dataset.palette);
            ['primary', 'secondary', 'accent'].forEach(function (k) { setField('theme[colors][' + k + ']', p[k], true); });
            schedule();
        });
    });

    root.querySelector('[data-reset-basic]').addEventListener('click', function () {
        Object.keys(presetBasic.choices).forEach(function (k) { setField('theme[choices][' + k + ']', presetBasic.choices[k], true); });
        Object.keys(presetBasic.colors).forEach(function (k) { setField('theme[colors][' + k + ']', presetBasic.colors[k], true); });
        schedule();
    });

    root.querySelectorAll('[data-reset-group]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            btn.closest('[data-group]').querySelectorAll('[name^="theme[overrides]"]').forEach(function (el) { el.value = ''; });
            schedule();
        });
    });

    // Preset switch (asks about Advanced overrides first).
    var presetModalEl = document.getElementById('presetModal');
    var pendingPreset = null;
    function switchPreset(preset, keep) {
        var fd = new FormData();
        fd.append('action', 'switch_preset');
        fd.append('preset', preset);
        fd.append('keep', keep);
        dirty = false; // the draft carries the change; this page reloads into it
        post(fd).then(function (res) { location.href = res.reload; }).catch(function (err) { toast(err.message, 'danger'); });
    }
    root.querySelectorAll('[data-preset]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (btn.classList.contains('is-active')) return;
            var overrides = form.querySelectorAll('[name^="theme[overrides]"]');
            var count = [].filter.call(overrides, function (el) { return el.value !== ''; }).length;
            if (!count) { switchPreset(btn.dataset.preset, '0'); return; }
            pendingPreset = btn.dataset.preset;
            presetModalEl.querySelector('[data-preset-name]').textContent = btn.querySelector('.wf-preset-name').textContent;
            presetModalEl.querySelector('[data-override-count]').textContent = count;
            bootstrap.Modal.getOrCreateInstance(presetModalEl).show();
        });
    });
    presetModalEl.querySelectorAll('[data-preset-keep]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            bootstrap.Modal.getOrCreateInstance(presetModalEl).hide();
            if (pendingPreset) switchPreset(pendingPreset, btn.dataset.presetKeep);
        });
    });

    // Save as preset / delete a saved preset.
    var savePresetEl = document.getElementById('savePresetModal');
    var saveBtn = root.querySelector('[data-save-preset]');
    if (saveBtn && savePresetEl) {
        saveBtn.addEventListener('click', function () {
            savePresetEl.querySelector('[data-save-preset-error]').textContent = '';
            bootstrap.Modal.getOrCreateInstance(savePresetEl).show();
            setTimeout(function () { savePresetEl.querySelector('#preset-name').focus(); }, 300);
        });
        savePresetEl.querySelector('[data-save-preset-form]').addEventListener('submit', function () {
            var fd = formData('save_preset');
            fd.append('preset_name', savePresetEl.querySelector('#preset-name').value);
            post(fd).then(function (res) {
                if (!res.ok) throw new Error(res.error);
                // Keep the current (unsaved) design: the draft stays in the session and the page reloads into it.
                dirty = false;
                location.href = res.reload;
            }).catch(function (err) {
                savePresetEl.querySelector('[data-save-preset-error]').textContent = err.message;
            });
        });
    }
    root.querySelectorAll('[data-delete-preset]').forEach(function (el) {
        el.addEventListener('click', function (ev) {
            ev.stopPropagation();
            var name = el.parentElement.querySelector('.wf-preset-name').textContent;
            if (!window.confirm('Delete the saved preset "' + name + '"? Sites using it must be switched first.')) return;
            var fd = new FormData();
            fd.append('action', 'delete_preset');
            fd.append('preset_id', el.dataset.deletePreset);
            post(fd).then(function (res) {
                if (!res.ok) throw new Error(res.error);
                dirty = false;
                location.href = res.reload;
            }).catch(function (err) { toast(err.message, 'danger'); });
        });
    });

    // Logo colours.
    var swatches = root.querySelector('[data-logo-swatches]');
    var logoStatus = root.querySelector('[data-logo-status]');
    function logoColors(fd) {
        fd.append('action', 'logo_colors');
        logoStatus.textContent = 'Reading colours…';
        swatches.innerHTML = '';
        post(fd).then(function (res) {
            if (!res.ok) throw new Error(res.error);
            logoStatus.textContent = 'Click a colour to use it:';
            res.colors.forEach(function (c) {
                var item = document.createElement('div');
                item.className = 'wf-swatch';
                item.innerHTML = '<span class="wf-swatch-color"></span><code></code><span class="btn-group btn-group-sm"></span>';
                item.querySelector('.wf-swatch-color').style.background = c.hex;
                item.querySelector('code').textContent = c.hex;
                [['P', 'primary'], ['S', 'secondary'], ['A', 'accent']].forEach(function (pair) {
                    var b = document.createElement('button');
                    b.type = 'button';
                    b.className = 'btn btn-outline-secondary py-0 px-1';
                    b.textContent = pair[0];
                    b.title = 'Use as ' + pair[1];
                    b.addEventListener('click', function () { setField('theme[colors][' + pair[1] + ']', c.hex); });
                    item.querySelector('.btn-group').append(b);
                });
                swatches.append(item);
            });
        }).catch(function (err) { logoStatus.textContent = err.message; });
    }
    root.querySelector('[data-logo-source]').addEventListener('click', function () {
        var fd = new FormData();
        fd.append('source', 'info');
        logoColors(fd);
    });
    root.querySelector('[data-logo-file]').addEventListener('change', function (ev) {
        if (!ev.target.files[0]) return;
        var fd = new FormData();
        fd.append('logo', ev.target.files[0]);
        logoColors(fd);
        ev.target.value = '';
    });

    // Custom font upload.
    var fontBtn = root.querySelector('[data-font-upload]');
    if (fontBtn) {
        fontBtn.addEventListener('click', function () {
            var file = root.querySelector('[data-font-file]').files[0];
            var status = root.querySelector('[data-font-status]');
            if (!file) { status.textContent = 'Choose a .woff2 file first.'; return; }
            var fd = new FormData();
            fd.append('action', 'font_upload');
            fd.append('font', file);
            fd.append('font_name', root.querySelector('[data-font-name]').value);
            status.textContent = 'Uploading…';
            post(fd).then(function (res) {
                if (!res.ok) throw new Error(res.error);
                var i = form.querySelectorAll('[name$="[id]"][name^="theme[custom_fonts]"]').length;
                ['id', 'name', 'file'].forEach(function (k) {
                    var h = document.createElement('input');
                    h.type = 'hidden';
                    h.name = 'theme[custom_fonts][' + i + '][' + k + ']';
                    h.value = res.font[k];
                    form.append(h);
                });
                form.querySelectorAll('select[name="theme[overrides][font-heading]"], select[name="theme[overrides][font-body]"]').forEach(function (sel) {
                    var opt = new Option(res.font.name + ' (custom)', res.font.id);
                    sel.add(opt);
                    var opts = JSON.parse(sel.dataset.options);
                    opts[res.font.id] = res.font.name + ' (custom)';
                    sel.dataset.options = JSON.stringify(opts);
                });
                status.textContent = '✓ "' + res.font.name + '" added — pick it as Heading or Body font above.';
                schedule();
            }).catch(function (err) { status.textContent = err.message; });
        });
    }

    // Save.
    root.querySelector('[data-save]').addEventListener('click', function (ev) {
        var btn = ev.currentTarget;
        clearTimeout(timer);
        btn.disabled = true;
        saveStatus.textContent = 'Saving…';
        saveStatus.className = 'small ms-auto text-secondary';
        post(formData('save')).then(function (res) {
            if (!res.ok) {
                renderErrors(res.errors || {});
                throw new Error(res.error);
            }
            setDirty(false);
            saveStatus.textContent = '✓ Saved';
            saveStatus.className = 'small ms-auto text-success';
            toast(res.message);
        }).catch(function (err) {
            saveStatus.textContent = '';
            toast(err.message, 'danger');
        }).finally(function () { btn.disabled = false; });
    });

    // ------------------------------------------------------------------
    // Preview frame: page picker + device sizes (scaled to fit)
    // ------------------------------------------------------------------
    root.querySelector('[data-preview-page]').addEventListener('change', function (ev) {
        previewUrl = previewUrl.replace(/([?&]page=)[^&]*/, '$1' + encodeURIComponent(ev.target.value));
        frame.src = previewUrl;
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

    // Unsaved changes warning (also covers "Discard" and tab links).
    window.addEventListener('beforeunload', function (ev) {
        if (dirty) { ev.preventDefault(); ev.returnValue = ''; }
    });

    renderContrast(state.contrast);
    renderIndicators(state.changed);
})();
