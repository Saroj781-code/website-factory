// Content tab (items.php): selection + bulk actions, drag reorder, categories modal, unsaved warning.
(function () {
    'use strict';

    var csrf = (document.querySelector('input[name=_csrf]') || {}).value || '';

    function post(url, data) {
        var body = new FormData();
        body.append('_csrf', csrf);
        Object.keys(data).forEach(function (k) {
            [].concat(data[k]).forEach(function (v) { body.append(Array.isArray(data[k]) ? k + '[]' : k, v); });
        });
        return fetch(url, {method: 'POST', body: body, credentials: 'same-origin'}).then(function (res) {
            if (!res.ok) throw new Error();
            return res.json();
        });
    }

    // --- Selection + bulk bar -------------------------------------------------
    var bulkForm = document.getElementById('bulkForm');
    if (bulkForm) {
        var bar = bulkForm.querySelector('[data-bulk-bar]');
        var all = bulkForm.querySelector('[data-check-all]');
        var op = bulkForm.querySelector('[data-bulk-op]');
        var checks = function () { return [].slice.call(bulkForm.querySelectorAll('[data-check]')); };
        var refresh = function () {
            var n = checks().filter(function (c) { return c.checked; }).length;
            bar.classList.toggle('d-none', n === 0);
            bulkForm.querySelector('[data-bulk-count]').textContent = n;
            all.checked = n > 0 && n === checks().length;
            all.indeterminate = n > 0 && n < checks().length;
        };
        all.addEventListener('change', function () {
            checks().forEach(function (c) { c.checked = all.checked; });
            refresh();
        });
        bulkForm.addEventListener('change', function (ev) {
            if (ev.target.matches('[data-check]')) refresh();
        });
        op.addEventListener('change', function () {
            bulkForm.querySelectorAll('[data-bulk-for]').forEach(function (el) {
                el.classList.toggle('d-none', el.dataset.bulkFor !== op.value);
            });
            // Delete asks first (shared confirm modal reads data-confirm at submit time).
            if (op.value === 'delete') {
                bulkForm.dataset.confirm = 'Delete the selected items? This cannot be undone.';
                bulkForm.dataset.confirmButton = 'Delete';
            } else {
                delete bulkForm.dataset.confirm;
            }
        });
        bulkForm.addEventListener('submit', function (ev) {
            if (!op.value) {
                ev.preventDefault();
                ev.stopImmediatePropagation();
                op.focus();
            }
        }, true);
        refresh();
    }

    // Delete one item: fill the hidden form, then submit it through the confirm modal.
    document.addEventListener('click', function (ev) {
        var btn = ev.target.closest('[data-delete-item]');
        if (!btn) return;
        var form = document.getElementById('deleteForm');
        form.querySelector('[name=id]').value = btn.dataset.deleteItem;
        form.dataset.confirm = 'Delete “' + btn.dataset.name + '”? This cannot be undone.';
        form.requestSubmit();
    });

    // --- Drag reorder ----------------------------------------------------------
    function sortable(list, action, itemSelector) {
        if (!list || !window.Sortable) return;
        Sortable.create(list, {
            handle: '.wf-drag',
            animation: 150,
            onEnd: function (ev) {
                if (ev.oldIndex === ev.newIndex) return;
                var ids = [].map.call(list.querySelectorAll(itemSelector), function (el) { return el.dataset.id; });
                post(list.dataset.sortUrl, {action: action, ids: ids}).catch(function () {
                    alert('Could not save the new order. Reload the page and try again.');
                });
            }
        });
    }
    sortable(document.querySelector('[data-items-sortable]'), 'reorder', 'tr[data-id]');
    sortable(document.querySelector('[data-cats-sortable]'), 'cat_reorder', 'li[data-id]');

    // Re-open the categories modal after adding / renaming / deleting one.
    var catModal = document.getElementById('catModal');
    if (catModal && catModal.hasAttribute('data-open')) {
        // Bootstrap's script comes after this one (page footer): wait until the page is parsed.
        document.addEventListener('DOMContentLoaded', function () {
            if (!window.bootstrap) return;
            bootstrap.Modal.getOrCreateInstance(catModal).show();
            catModal.addEventListener('hidden.bs.modal', function () {
                if (catModal.dataset.picking) return; // closed to choose a category photo: stay on this page
                location.replace(location.href.replace(/([?&])cats=1&?/, '$1').replace(/[?&]$/, ''));
            }, {once: true});
        });
    } else if (catModal) {
        // Counts / order may have changed: refresh the list when the modal closes after a drag.
        var dragged = false;
        catModal.addEventListener('pointerup', function (ev) { if (ev.target.closest('.wf-drag')) dragged = true; });
        catModal.addEventListener('hidden.bs.modal', function () { if (dragged) location.reload(); });
    }

    // Category photo: the photo button closes this modal and opens the Media library; the chosen
    // image is saved at once (the page comes back with the categories open).
    if (catModal) {
        catModal.addEventListener('click', function (ev) {
            if (ev.target.closest('[data-cat-image] [data-media-pick]')) catModal.dataset.picking = '1';
        }, true);
        catModal.addEventListener('change', function (ev) {
            var form = ev.target.closest('[data-cat-image]');
            if (form && ev.target.matches('[data-image-input]')) form.submit();
        });
    }

    // --- Edit form: warn about unsaved changes ---------------------------------
    var editForm = document.querySelector('form[data-unsaved]');
    if (editForm) {
        var dirty = false;
        editForm.addEventListener('input', function () { dirty = true; });
        editForm.addEventListener('change', function () { dirty = true; });
        editForm.addEventListener('submit', function () { dirty = false; });
        window.addEventListener('beforeunload', function (ev) {
            if (!dirty) return;
            ev.preventDefault();
            ev.returnValue = '';
        });
    }
})();
