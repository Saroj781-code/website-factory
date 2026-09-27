/* Media library page: grid, drag & drop upload, details (alt/folder), crop, replace, delete. */
(function () {
    'use strict';

    var root = document.querySelector('[data-media-library]');
    if (!root || !window.WFMedia) return;
    var M = window.WFMedia;
    var esc = M.esc;

    var grid = root.querySelector('[data-grid]');
    var folderSel = root.querySelector('[data-folder-filter]');
    var search = root.querySelector('[data-search]');
    var unused = root.querySelector('[data-unused]');
    var queue = root.querySelector('[data-queue]');
    var details = root.querySelector('[data-details]');
    var items = {};
    var activeId = 0;

    function toast(message, type) {
        var el = document.createElement('div');
        el.className = 'alert alert-' + (type || 'success') + ' shadow-sm wf-toast';
        el.textContent = message;
        document.body.appendChild(el);
        setTimeout(function () { el.remove(); }, type === 'danger' ? 6000 : 2200);
    }

    function kb(bytes) {
        return bytes >= 1048576 ? (bytes / 1048576).toFixed(1) + ' MB' : Math.round(bytes / 1024) + ' KB';
    }

    function load() {
        return M.list({folder: folderSel.value, q: search.value, unused: unused.checked ? '1' : ''}).then(function (res) {
            items = {};
            res.items.forEach(function (i) { items[i.id] = i; });
            grid.innerHTML = res.items.map(M.tile).join('');
            root.querySelector('[data-empty]').classList.toggle('d-none', res.items.length > 0);
            root.querySelector('[data-count]').textContent = res.items.length + ' image(s)';
            var cur = folderSel.value;
            folderSel.innerHTML = '<option value="">All folders</option>' + res.folders.map(function (f) {
                return '<option' + (f === cur ? ' selected' : '') + '>' + esc(f) + '</option>';
            }).join('');
            root.querySelector('[data-folder-list]').innerHTML = res.folders.map(function (f) { return '<option value="' + esc(f) + '">'; }).join('');
            if (activeId && items[activeId]) show(activeId); else if (activeId) hide();
        }).catch(function (err) { toast(err.message, 'danger'); });
    }

    function hide() {
        activeId = 0;
        details.querySelector('[data-details-empty]').classList.remove('d-none');
        details.querySelector('[data-details-body]').classList.add('d-none');
    }

    function show(id) {
        activeId = id;
        var it = items[id];
        grid.querySelectorAll('[data-media-id]').forEach(function (t) { t.classList.toggle('is-selected', +t.dataset.mediaId === id); });
        details.querySelector('[data-details-empty]').classList.add('d-none');
        details.querySelector('[data-details-body]').classList.remove('d-none');
        details.querySelector('[data-d-preview]').src = it.url;
        details.querySelector('[data-d-meta]').innerHTML = '<strong>' + esc(it.name) + '</strong><br>'
            + (it.width ? it.width + ' × ' + it.height + ' px · ' : '') + kb(it.size) + ' · ' + esc(it.kind.toUpperCase())
            + (it.variants.length ? '<br>WebP: ' + it.variants.map(function (v) { return v.w + 'px (' + kb(v.size) + ')'; }).join(', ') : '')
            + '<br><code>' + esc(it.ref) + '</code> · added ' + esc(it.created);
        details.querySelector('[data-d-alt]').value = it.alt;
        details.querySelector('[data-d-folder]').value = it.folder;
        details.querySelector('[data-d-crop]').disabled = it.kind !== 'image';
        var usage = details.querySelector('[data-d-usage]');
        usage.innerHTML = '<li class="text-secondary">Checking…</li>';
        fetch(root.ownerDocument.getElementById('mediaPicker').dataset.mediaEndpoint + '&action=usage&id=' + id, {credentials: 'same-origin'})
            .then(function (r) { return r.json(); })
            .then(function (res) {
                if (id !== activeId) return;
                usage.innerHTML = res.places.length
                    ? res.places.map(function (p) { return '<li><a href="' + esc(p.url) + '">' + esc(p.label) + '</a></li>'; }).join('')
                    : '<li class="text-secondary">Not used anywhere yet.</li>';
            });
    }

    grid.addEventListener('click', function (ev) {
        var t = ev.target.closest('[data-media-id]');
        if (t) show(+t.dataset.mediaId);
    });

    [folderSel, unused].forEach(function (el) { el.addEventListener('change', load); });
    var timer = null;
    search.addEventListener('input', function () { clearTimeout(timer); timer = setTimeout(load, 250); });

    // Upload: button and drag & drop.
    function upload(files) {
        queue.innerHTML = '';
        M.uploadFiles(files, {queueEl: queue, folder: folderSel.value, onItem: function (item) { activeId = item.id; }}).then(load);
    }
    // "Make large sizes": add the 2400px variant to older images, a few per request.
    var regen = root.querySelector('[data-regenerate]');
    if (regen) {
        regen.addEventListener('click', function () {
            var label = regen.innerHTML, total = 0;
            regen.disabled = true;
            (function step() {
                M.api('regenerate', {}).then(function (res) {
                    total += res.done;
                    if (res.left > 0) {
                        regen.textContent = 'Working… ' + res.left + ' left';
                        step();
                    } else {
                        regen.innerHTML = label;
                        regen.disabled = false;
                        toast(total ? total + ' image(s) now have a large size.' : 'All images already have their sizes.');
                    }
                }).catch(function (e) { regen.innerHTML = label; regen.disabled = false; toast(e.message || 'Failed', 'danger'); });
            })();
        });
    }

    root.querySelector('[data-upload-input]').addEventListener('change', function (ev) { upload(ev.target.files); ev.target.value = ''; });
    var zone = root.querySelector('[data-dropzone]');
    ['dragenter', 'dragover'].forEach(function (t) {
        zone.addEventListener(t, function (ev) { ev.preventDefault(); zone.classList.add('is-dragging'); });
    });
    ['dragleave', 'drop'].forEach(function (t) {
        zone.addEventListener(t, function (ev) { ev.preventDefault(); if (t === 'drop' || !zone.contains(ev.relatedTarget)) zone.classList.remove('is-dragging'); });
    });
    zone.addEventListener('drop', function (ev) { if (ev.dataTransfer.files.length) upload(ev.dataTransfer.files); });

    // Details.
    details.querySelector('[data-d-save]').addEventListener('click', function () {
        M.api('update', {id: activeId, alt: details.querySelector('[data-d-alt]').value, folder: details.querySelector('[data-d-folder]').value})
            .then(function (res) { if (!res.ok) throw new Error(res.error); toast('Saved.'); return load(); })
            .catch(function (err) { toast(err.message, 'danger'); });
    });

    details.querySelector('[data-d-replace]').addEventListener('change', function (ev) {
        var file = ev.target.files[0];
        ev.target.value = '';
        if (!file) return;
        M.api('replace', {id: activeId, file: file}).then(function (res) {
            if (!res.ok) throw new Error(res.error);
            toast('Image replaced — every place that uses it now shows the new one.');
            return load();
        }).catch(function (err) { toast(err.message, 'danger'); });
    });

    details.querySelector('[data-d-delete]').addEventListener('click', function () {
        var it = items[activeId];
        if (!window.confirm('Delete "' + it.name + '" permanently?')) return;
        M.api('delete', {id: activeId}).then(function (res) {
            if (!res.ok) {
                if (res.places) {
                    var usage = details.querySelector('[data-d-usage]');
                    usage.innerHTML = res.places.map(function (p) { return '<li><a href="' + esc(p.url) + '">' + esc(p.label) + '</a></li>'; }).join('');
                    var replace = details.querySelector('[data-d-replace]').parentElement;
                    replace.classList.add('btn-warning');
                    setTimeout(function () { replace.classList.remove('btn-warning'); }, 2500);
                }
                throw new Error(res.error);
            }
            toast('Deleted.');
            hide();
            return load();
        }).catch(function (err) { toast(err.message, 'danger'); });
    });

    // Crop (Cropper.js picks the area, the server cuts it with GD).
    var cropModalEl = document.getElementById('cropModal');
    var cropImg = cropModalEl.querySelector('[data-crop-img]');
    var cropper = null;
    details.querySelector('[data-d-crop]').addEventListener('click', function () {
        cropImg.src = items[activeId].url;
        bootstrap.Modal.getOrCreateInstance(cropModalEl).show();
    });
    cropModalEl.addEventListener('shown.bs.modal', function () {
        cropper = new Cropper(cropImg, {viewMode: 1, autoCropArea: 0.9, responsive: true});
        cropModalEl.querySelectorAll('[data-ratio]').forEach(function (b) { b.classList.toggle('active', b.dataset.ratio === 'NaN'); });
    });
    cropModalEl.addEventListener('hidden.bs.modal', function () {
        if (cropper) { cropper.destroy(); cropper = null; }
    });
    cropModalEl.querySelectorAll('[data-ratio]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            cropModalEl.querySelectorAll('[data-ratio]').forEach(function (b) { b.classList.toggle('active', b === btn); });
            cropper.setAspectRatio(parseFloat(btn.dataset.ratio));
        });
    });
    cropModalEl.querySelector('[data-crop-apply]').addEventListener('click', function (ev) {
        var d = cropper.getData(true);
        var ratio = parseFloat((cropModalEl.querySelector('[data-ratio].active') || {}).dataset.ratio);
        if (ratio) {
            d.height = Math.round(d.width / ratio); // exact ratio despite pixel rounding
        }
        ev.currentTarget.disabled = true;
        M.api('crop', {id: activeId, x: d.x, y: d.y, w: d.width, h: d.height}).then(function (res) {
            if (!res.ok) throw new Error(res.error);
            bootstrap.Modal.getInstance(cropModalEl).hide();
            toast('Cropped — ' + res.item.width + ' × ' + res.item.height + ' px.');
            return load();
        }).catch(function (err) { toast(err.message, 'danger'); })
          .finally(function () { cropModalEl.querySelector('[data-crop-apply]').disabled = false; });
    });

    load();
})();
