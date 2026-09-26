/* Media library client: shared upload queue (with duplicate check + progress), the picker
   modal, and the "Choose" buttons of SchemaForm image / gallery fields. Exposes window.WFMedia. */
(function () {
    'use strict';

    var modalEl = document.getElementById('mediaPicker');
    if (!modalEl) return;

    var endpoint = modalEl.dataset.mediaEndpoint;
    var csrf = modalEl.dataset.csrf;
    var MAX_BYTES = 10 * 1024 * 1024;
    var ACCEPT = /\.(jpe?g|png|webp|gif|svg)$/i;

    function esc(s) {
        return String(s).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; });
    }

    function parse(res) {
        return res.text().then(function (text) {
            try { return JSON.parse(text); } catch (e) {
                throw new Error(res.status === 419 || res.redirected ? 'Session expired — reload the page.' : 'Unexpected server response (' + res.status + ').');
            }
        });
    }

    function api(action, data) {
        var fd = new FormData();
        fd.append('_csrf', csrf);
        fd.append('action', action);
        Object.keys(data || {}).forEach(function (k) { fd.append(k, data[k]); });
        return fetch(endpoint, {method: 'POST', body: fd, credentials: 'same-origin'}).then(parse);
    }

    function list(params) {
        var qs = new URLSearchParams(Object.assign({action: 'list'}, params || {})).toString();
        return fetch(endpoint + '&' + qs, {credentials: 'same-origin'}).then(parse);
    }

    /** SHA-1 of a file (hex), or null where Web Crypto isn't available. */
    function sha1(file) {
        if (!window.crypto || !crypto.subtle) return Promise.resolve(null);
        return file.arrayBuffer().then(function (buf) { return crypto.subtle.digest('SHA-1', buf); }).then(function (hash) {
            return [].map.call(new Uint8Array(hash), function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
        }).catch(function () { return null; });
    }

    /** POST with upload progress (fetch can't report it). */
    function xhrUpload(data, onProgress) {
        return new Promise(function (resolve, reject) {
            var fd = new FormData();
            fd.append('_csrf', csrf);
            Object.keys(data).forEach(function (k) { fd.append(k, data[k]); });
            var xhr = new XMLHttpRequest();
            xhr.open('POST', endpoint);
            xhr.upload.onprogress = function (e) { if (e.lengthComputable) onProgress(e.loaded / e.total); };
            xhr.onload = function () {
                try { resolve(JSON.parse(xhr.responseText)); } catch (e) { reject(new Error('Unexpected server response (' + xhr.status + ').')); }
            };
            xhr.onerror = function () { reject(new Error('Network error.')); };
            xhr.send(fd);
        });
    }

    /**
     * Upload files one by one into `queueEl` rows. For each stored (or reused) item calls onItem(item).
     * A file that is already in the library asks: use the existing one, or upload again?
     */
    function uploadFiles(files, opts) {
        opts = opts || {};
        var queue = opts.queueEl;
        var chain = Promise.resolve();
        [].forEach.call(files, function (file) {
            var row = document.createElement('div');
            row.className = 'wf-upload-row';
            row.innerHTML = '<span class="wf-upload-name">' + esc(file.name) + '</span>'
                + '<div class="progress flex-grow-1" role="progressbar"><div class="progress-bar" style="width: 0%"></div></div>'
                + '<span class="wf-upload-status small text-secondary">Waiting…</span>';
            if (queue) queue.appendChild(row);
            var bar = row.querySelector('.progress-bar');
            var status = row.querySelector('.wf-upload-status');
            var done = function (text, cls) { status.textContent = text; status.className = 'wf-upload-status small ' + cls; };

            chain = chain.then(function () {
                if (!ACCEPT.test(file.name)) { done('Not an image type', 'text-danger'); return; }
                if (file.size > MAX_BYTES) { done('Larger than 10 MB', 'text-danger'); return; }
                status.textContent = 'Checking…';
                return sha1(file).then(function (hash) {
                    return hash ? api('check_hash', {hash: hash}) : {ok: true, duplicate: null};
                }).then(function (res) {
                    if (res.duplicate) {
                        if (window.confirm('"' + file.name + '": Ye image pehle se library mein hai (' + res.duplicate.name + '). Wahi use karein?\n\nOK = existing image use karo · Cancel = dobara upload karo')) {
                            bar.style.width = '100%';
                            done('Using existing image', 'text-success');
                            if (opts.onItem) opts.onItem(res.duplicate, true);
                            return;
                        }
                    }
                    status.textContent = 'Uploading…';
                    return xhrUpload({action: 'upload', file: file, folder: opts.folder || '', force: res.duplicate ? '1' : '0'}, function (p) {
                        bar.style.width = Math.round(p * 90) + '%';
                        if (p >= 1) status.textContent = 'Processing…';
                    }).then(function (up) {
                        if (!up.ok) throw new Error(up.error);
                        bar.style.width = '100%';
                        if (up.duplicate) { done('Already in library', 'text-success'); if (opts.onItem) opts.onItem(up.duplicate, true); return; }
                        bar.classList.add('bg-success');
                        done('✓ Uploaded' + (up.item.variants.length ? ' · ' + up.item.variants.length + ' WebP sizes' : ''), 'text-success');
                        if (opts.onItem) opts.onItem(up.item, false);
                    });
                }).catch(function (err) {
                    bar.classList.add('bg-danger');
                    bar.style.width = '100%';
                    done(err.message, 'text-danger');
                });
            });
        });
        return chain;
    }

    function tile(item) {
        return '<button type="button" class="wf-media-tile" data-media-id="' + item.id + '" title="' + esc(item.name) + '">'
            + '<img src="' + esc(item.thumb) + '" alt="' + esc(item.alt) + '" loading="lazy">'
            + (item.used === 0 ? '<span class="wf-media-badge">unused</span>' : '')
            + '<span class="wf-media-name">' + esc(item.name) + '</span></button>';
    }

    // ------------------------------------------------------------------
    // Picker modal
    // ------------------------------------------------------------------
    var modal = null;
    var grid = modalEl.querySelector('[data-picker-grid]');
    var folderSel = modalEl.querySelector('[data-picker-folder]');
    var search = modalEl.querySelector('[data-picker-search]');
    var chooseBtn = modalEl.querySelector('[data-picker-choose]');
    var selectionLabel = modalEl.querySelector('[data-picker-selection]');
    var items = {};
    var selected = [];
    var current = null; // {multiple, onSelect}

    function renderSelection() {
        grid.querySelectorAll('[data-media-id]').forEach(function (t) {
            t.classList.toggle('is-selected', selected.indexOf(+t.dataset.mediaId) !== -1);
        });
        chooseBtn.disabled = selected.length === 0;
        selectionLabel.textContent = selected.length ? selected.length + ' selected' : '';
    }

    function load() {
        return list({folder: folderSel.value, q: search.value}).then(function (res) {
            items = {};
            res.items.forEach(function (i) { items[i.id] = i; });
            grid.innerHTML = res.items.map(tile).join('');
            modalEl.querySelector('[data-picker-empty]').classList.toggle('d-none', res.items.length > 0);
            var cur = folderSel.value;
            folderSel.innerHTML = '<option value="">All folders</option>' + res.folders.map(function (f) {
                return '<option' + (f === cur ? ' selected' : '') + '>' + esc(f) + '</option>';
            }).join('');
            renderSelection();
        });
    }

    function toggle(id) {
        var i = selected.indexOf(id);
        if (current.multiple) {
            if (i === -1) selected.push(id); else selected.splice(i, 1);
        } else {
            selected = i === -1 ? [id] : [];
        }
        renderSelection();
    }

    function finish() {
        var chosen = selected.map(function (id) { return items[id]; }).filter(Boolean);
        if (!chosen.length) return;
        current.onSelect(chosen);
        modal.hide();
    }

    grid.addEventListener('click', function (ev) {
        var t = ev.target.closest('[data-media-id]');
        if (t) toggle(+t.dataset.mediaId);
    });
    grid.addEventListener('dblclick', function (ev) {
        var t = ev.target.closest('[data-media-id]');
        if (!t) return;
        if (selected.indexOf(+t.dataset.mediaId) === -1) toggle(+t.dataset.mediaId);
        finish();
    });
    chooseBtn.addEventListener('click', finish);
    folderSel.addEventListener('change', load);
    var searchTimer = null;
    search.addEventListener('input', function () { clearTimeout(searchTimer); searchTimer = setTimeout(load, 250); });
    modalEl.querySelector('[data-picker-upload]').addEventListener('change', function (ev) {
        var files = ev.target.files;
        var got = [];
        uploadFiles(files, {queueEl: modalEl.querySelector('[data-picker-queue]'), folder: folderSel.value, onItem: function (item) { got.push(item.id); }})
            .then(load)
            .then(function () {
                got.forEach(function (id) { if (selected.indexOf(id) === -1 && (current.multiple || !selected.length)) selected.push(id); });
                if (!current.multiple) selected = selected.slice(-1);
                renderSelection();
            });
        ev.target.value = '';
    });

    function open(opts) {
        current = opts;
        selected = [];
        modalEl.querySelector('[data-picker-queue]').innerHTML = '';
        chooseBtn.textContent = opts.multiple ? 'Add selected' : 'Use selected';
        modal = modal || bootstrap.Modal.getOrCreateInstance(modalEl);
        modal.show();
        load();
    }

    // ------------------------------------------------------------------
    // SchemaForm fields
    // ------------------------------------------------------------------
    function fire(el) {
        el.dispatchEvent(new Event('input', {bubbles: true}));
        el.dispatchEvent(new Event('change', {bubbles: true}));
    }

    function galleryItem(name, item) {
        var div = document.createElement('div');
        div.className = 'wf-gallery-item';
        div.setAttribute('data-gallery-item', '');
        div.innerHTML = '<img src="' + esc(item.thumb) + '" alt="">'
            + '<input type="hidden" name="' + esc(name) + '" value="' + esc(item.ref) + '">'
            + '<button type="button" class="wf-gallery-remove" data-gallery-remove title="Remove"><i class="bi bi-x-lg"></i></button>';
        return div;
    }

    function initGalleries(scope) {
        if (!window.Sortable) return;
        (scope || document).querySelectorAll('[data-gallery-items]').forEach(function (el) {
            if (el.dataset.sortable) return;
            el.dataset.sortable = '1';
            Sortable.create(el, {animation: 150, onEnd: function () { fire(el.closest('[data-gallery]')); }});
        });
    }

    document.addEventListener('click', function (ev) {
        var pick = ev.target.closest('[data-media-pick]');
        var remove = ev.target.closest('[data-gallery-remove]');
        if (pick) {
            var gallery = pick.closest('[data-gallery]');
            if (gallery) {
                open({multiple: true, onSelect: function (chosen) {
                    var list = gallery.querySelector('[data-gallery-items]');
                    chosen.forEach(function (item) { list.appendChild(galleryItem(gallery.dataset.name, item)); });
                    initGalleries(gallery);
                    fire(gallery);
                }});
            } else {
                var field = pick.closest('[data-image-field]');
                open({multiple: false, onSelect: function (chosen) {
                    var input = field.querySelector('[data-image-input]');
                    var img = field.querySelector('[data-image-preview]');
                    input.value = chosen[0].ref;
                    img.src = chosen[0].thumb;
                    img.classList.remove('d-none');
                    fire(input);
                }});
            }
        } else if (remove) {
            var g = remove.closest('[data-gallery]');
            remove.closest('[data-gallery-item]').remove();
            fire(g);
        }
    });

    document.addEventListener('DOMContentLoaded', function () { initGalleries(document); });

    window.WFMedia = {api: api, list: list, uploadFiles: uploadFiles, tile: tile, open: open, initGalleries: initGalleries, esc: esc};
})();
