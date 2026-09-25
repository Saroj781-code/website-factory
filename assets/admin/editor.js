/* Section editor: list actions, schema form (repeater + richtext), live preview. */
(function () {
    'use strict';

    var root = document.querySelector('[data-editor]');
    if (!root) return;

    var endpoint = root.dataset.endpoint;
    var csrf = root.dataset.csrf;
    var previewUrl = root.dataset.previewUrl;
    var listWrap = root.querySelector('[data-section-list-wrap]');
    var panel = root.querySelector('[data-form-panel]');
    var frame = root.querySelector('[data-preview-frame]');
    var frameWrap = root.querySelector('[data-preview-wrap]');
    var previewStatus = root.querySelector('[data-preview-status]');
    var activeId = 0;
    var dirty = false;
    var device = 1280;
    var sortable = null;

    // ------------------------------------------------------------------
    // Server calls
    // ------------------------------------------------------------------
    function post(data) {
        var body = data instanceof FormData ? data : new FormData();
        if (!(data instanceof FormData)) {
            Object.keys(data).forEach(function (k) {
                [].concat(data[k]).forEach(function (v) { body.append(k, v); });
            });
        }
        if (!body.has('_csrf')) body.append('_csrf', csrf);
        return fetch(endpoint, {method: 'POST', body: body, credentials: 'same-origin'}).then(parse);
    }

    function get(params) {
        var url = endpoint + '&' + new URLSearchParams(params).toString();
        return fetch(url, {credentials: 'same-origin'}).then(parse);
    }

    function parse(res) {
        return res.text().then(function (text) {
            var json;
            try { json = JSON.parse(text); } catch (e) {
                throw new Error(res.status === 419 || res.redirected
                    ? 'Your session expired. Reload the page and log in again.'
                    : 'Unexpected server response (' + res.status + ').');
            }
            if (!json.ok && !json.form_html) throw new Error(json.error || 'Something went wrong.');
            return json;
        });
    }

    function toast(message, type) {
        var el = document.createElement('div');
        el.className = 'alert alert-' + (type || 'success') + ' shadow-sm wf-toast';
        el.setAttribute('role', 'status');
        el.textContent = message;
        document.body.appendChild(el);
        setTimeout(function () { el.remove(); }, type === 'danger' ? 5000 : 2200);
    }

    function fail(err) { toast(err.message, 'danger'); }

    function confirmDialog(message, label) {
        var modalEl = document.getElementById('wfConfirm');
        var ok = document.getElementById('wfConfirmOk');
        document.getElementById('wfConfirmMessage').textContent = message;
        ok.textContent = label || 'Delete';
        ok.className = 'btn btn-danger';
        var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
        return new Promise(function (resolve) {
            var chosen = false;
            function onOk() { chosen = true; modal.hide(); }
            function onHidden() {
                ok.removeEventListener('click', onOk);
                modalEl.removeEventListener('hidden.bs.modal', onHidden);
                resolve(chosen);
            }
            ok.addEventListener('click', onOk);
            modalEl.addEventListener('hidden.bs.modal', onHidden);
            modal.show();
        });
    }

    // ------------------------------------------------------------------
    // Preview
    // ------------------------------------------------------------------
    function reloadPreview(sectionId) {
        var keepScroll = 0;
        try { keepScroll = frame.contentWindow.scrollY || 0; } catch (e) { /* not loaded yet */ }
        previewStatus.textContent = 'Updating…';
        frame.onload = function () {
            previewStatus.textContent = '';
            if (!sectionId && keepScroll) {
                try {
                    frame.contentDocument.documentElement.style.scrollBehavior = 'auto';
                    frame.contentWindow.scrollTo(0, keepScroll);
                } catch (e) { /* ignore */ }
            }
        };
        frame.src = previewUrl + '&t=' + Date.now() + (sectionId ? '#wf-section-' + sectionId : '');
    }

    // Render the page at a real device width, scaled down to fit the panel.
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
    root.querySelector('[data-preview-reload]').addEventListener('click', function () { reloadPreview(0); });
    window.addEventListener('resize', fitPreview);
    fitPreview();

    // ------------------------------------------------------------------
    // Section list
    // ------------------------------------------------------------------
    function setList(html) {
        listWrap.innerHTML = html;
        initSortable();
        markActive();
    }

    function markActive() {
        listWrap.querySelectorAll('[data-id]').forEach(function (li) {
            li.classList.toggle('is-active', parseInt(li.dataset.id, 10) === activeId);
        });
    }

    function initSortable() {
        if (sortable) { sortable.destroy(); sortable = null; }
        var list = listWrap.querySelector('[data-section-list]');
        if (!list || !window.Sortable) return;
        sortable = Sortable.create(list, {
            handle: '.wf-drag',
            animation: 150,
            onEnd: function (ev) {
                if (ev.oldIndex === ev.newIndex) return;
                var ids = [].map.call(list.querySelectorAll('[data-id]'), function (li) { return li.dataset.id; });
                post({action: 'reorder', 'ids[]': ids}).then(function () {
                    toast('Order saved.');
                    reloadPreview(0);
                }).catch(fail);
            }
        });
    }

    function itemId(el) {
        var li = el.closest('[data-id]');
        return li ? parseInt(li.dataset.id, 10) : 0;
    }

    function update(id, field, value) {
        return post({action: 'update', id: id, field: field, value: value}).then(function (res) {
            setList(res.list_html);
            if (res.form_html && id === activeId) showForm(res.form_html);
            reloadPreview(field === 'is_enabled' && value === '0' ? 0 : id);
        }).catch(function (err) { fail(err); });
    }

    listWrap.addEventListener('click', function (ev) {
        var open = ev.target.closest('[data-open]');
        var vis = ev.target.closest('[data-visibility]');
        var dup = ev.target.closest('[data-duplicate]');
        var del = ev.target.closest('[data-delete]');

        if (open) {
            openSection(parseInt(open.dataset.open, 10));
        } else if (vis) {
            update(itemId(vis), 'visibility', vis.dataset.visibility);
        } else if (dup) {
            post({action: 'duplicate', id: itemId(dup)}).then(function (res) {
                setList(res.list_html);
                toast(res.message);
                reloadPreview(res.id);
            }).catch(fail);
        } else if (del) {
            var id = itemId(del);
            confirmDialog('Delete the "' + del.dataset.name + '" section? This cannot be undone.').then(function (yes) {
                if (!yes) return;
                post({action: 'delete', id: id}).then(function (res) {
                    if (id === activeId) { activeId = 0; dirty = false; clearForm(); }
                    setList(res.list_html);
                    toast(res.message);
                    reloadPreview(0);
                }).catch(fail);
            });
        }
    });

    listWrap.addEventListener('change', function (ev) {
        var el = ev.target.closest('[data-update]');
        if (!el) return;
        var value = el.type === 'checkbox' ? (el.checked ? '1' : '0') : el.value;
        update(itemId(el), el.dataset.update, value);
    });

    // ------------------------------------------------------------------
    // Add section
    // ------------------------------------------------------------------
    document.querySelectorAll('[data-add-type]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            if (dirty && !window.confirm('You have unsaved changes in the open section. Discard them?')) return;
            btn.disabled = true;
            post({action: 'add', type: btn.dataset.addType, variant: btn.dataset.addVariant}).then(function (res) {
                bootstrap.Modal.getOrCreateInstance(document.getElementById('addSectionModal')).hide();
                activeId = res.id;
                setList(res.list_html);
                showForm(res.form_html);
                toast(res.message);
                reloadPreview(res.id);
            }).catch(fail).finally(function () { btn.disabled = false; });
        });
    });

    // ------------------------------------------------------------------
    // Section form
    // ------------------------------------------------------------------
    function clearForm() {
        panel.innerHTML = '<p class="text-secondary mb-0"><i class="bi bi-hand-index"></i> Select a section to edit its content.</p>';
    }

    function showForm(html) {
        panel.innerHTML = html;
        dirty = false;
        panel.querySelectorAll('[data-rte]').forEach(initRichtext);
    }

    function openSection(id) {
        if (id === activeId && panel.querySelector('[data-section-form]')) return;
        if (dirty && !window.confirm('You have unsaved changes in the open section. Discard them?')) return;
        get({action: 'form', section: id}).then(function (res) {
            activeId = id;
            markActive();
            showForm(res.html);
            panel.closest('.wf-form-card').scrollIntoView({behavior: 'smooth', block: 'start'});
            reloadPreview(id);
        }).catch(fail);
    }

    panel.addEventListener('input', function () { dirty = true; });
    panel.addEventListener('change', function () { dirty = true; });

    panel.addEventListener('submit', function (ev) {
        var form = ev.target.closest('[data-section-form]');
        if (!form) return;
        ev.preventDefault();
        syncRichtext(form);
        var status = form.querySelector('[data-save-status]');
        var button = form.querySelector('[type=submit]');
        button.disabled = true;
        status.textContent = 'Saving…';
        status.className = 'small ms-2 text-secondary';
        var id = parseInt(form.dataset.id, 10);

        post(new FormData(form)).then(function (res) {
            if (!res.ok) {
                showForm(res.form_html);
                dirty = true;
                var firstError = panel.querySelector('.is-invalid, .invalid-feedback');
                if (firstError) firstError.scrollIntoView({behavior: 'smooth', block: 'center'});
                toast(res.error, 'danger');
                return;
            }
            dirty = false;
            setList(res.list_html);
            // Clear error states left over from an earlier failed save.
            form.querySelectorAll('.is-invalid').forEach(function (el) { el.classList.remove('is-invalid'); });
            form.querySelectorAll('.invalid-feedback, .alert-danger').forEach(function (el) { el.remove(); });
            status.textContent = '✓ Saved';
            status.className = 'small ms-2 text-success';
            reloadPreview(id);
        }).catch(fail).finally(function () {
            if (document.body.contains(button)) button.disabled = false;
        });
    });

    // Repeater: add / remove / move items.
    var itemCounter = 0;
    panel.addEventListener('click', function (ev) {
        var btn = ev.target.closest('[data-repeater-add], [data-repeater-remove], [data-repeater-up], [data-repeater-down]');
        if (!btn) return;
        var repeater = btn.closest('[data-repeater]');
        var items = repeater.querySelector('[data-repeater-items]');
        var item = btn.closest('[data-repeater-item]');

        if (btn.hasAttribute('data-repeater-add')) {
            var max = parseInt(repeater.dataset.max, 10) || 50;
            if (items.children.length >= max) { toast('Maximum ' + max + ' items.', 'warning'); return; }
            var tpl = repeater.querySelector('template[data-repeater-template]');
            var index = 'n' + Date.now() + (itemCounter++);
            var wrapper = document.createElement('div');
            wrapper.innerHTML = tpl.innerHTML.replace(/__INDEX__/g, index);
            var node = wrapper.firstElementChild;
            items.appendChild(node);
            node.querySelectorAll('[data-rte]').forEach(initRichtext);
            var first = node.querySelector('input:not([type=hidden]), textarea, select');
            if (first) first.focus();
        } else if (btn.hasAttribute('data-repeater-remove')) {
            item.remove();
        } else if (btn.hasAttribute('data-repeater-up') && item.previousElementSibling) {
            items.insertBefore(item, item.previousElementSibling);
        } else if (btn.hasAttribute('data-repeater-down') && item.nextElementSibling) {
            items.insertBefore(item.nextElementSibling, item);
        }
        dirty = true;
    });

    // ------------------------------------------------------------------
    // Richtext: contenteditable + tiny toolbar; HTML is sanitized on the server.
    // ------------------------------------------------------------------
    function initRichtext(box) {
        if (box.dataset.ready) return;
        box.dataset.ready = '1';
        var area = box.querySelector('.wf-rte-area');
        var input = box.querySelector('[data-rte-input]');
        area.addEventListener('focus', function () {
            try { document.execCommand('defaultParagraphSeparator', false, 'p'); } catch (e) { /* old browsers */ }
        });
        area.addEventListener('input', function () { input.value = area.innerHTML; });
        area.addEventListener('paste', function (ev) {
            // Paste as plain text so Word/web formatting doesn't leak in.
            ev.preventDefault();
            var text = (ev.clipboardData || window.clipboardData).getData('text/plain');
            document.execCommand('insertText', false, text);
        });
        box.querySelectorAll('[data-rte-cmd]').forEach(function (btn) {
            btn.addEventListener('mousedown', function (ev) { ev.preventDefault(); }); // keep the selection
            btn.addEventListener('click', function () {
                var parts = btn.dataset.rteCmd.split(':');
                var arg = parts[1] || null;
                if (parts[0] === 'createLink') {
                    arg = window.prompt('Link URL (https://…, /page, #section, mailto:, tel:)', 'https://');
                    if (!arg) return;
                }
                area.focus();
                document.execCommand(parts[0], false, parts[0] === 'formatBlock' ? '<' + arg + '>' : arg);
                input.value = area.innerHTML;
                dirty = true;
            });
        });
    }

    function syncRichtext(form) {
        form.querySelectorAll('[data-rte]').forEach(function (box) {
            box.querySelector('[data-rte-input]').value = box.querySelector('.wf-rte-area').innerHTML;
        });
    }

    window.addEventListener('beforeunload', function (ev) {
        if (dirty) { ev.preventDefault(); ev.returnValue = ''; }
    });

    initSortable();
})();
