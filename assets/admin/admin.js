(function () {
    'use strict';

    function slugify(text) {
        return text
            .normalize('NFKD').replace(/[̀-ͯ]/g, '')
            .toLowerCase()
            .replace(/[^a-z0-9]+/g, '-')
            .replace(/^-+|-+$/g, '')
            .slice(0, 80)
            .replace(/-+$/, '');
    }

    // Any <form data-confirm="message"> asks in the shared modal before submitting.
    function initConfirm() {
        var modalEl = document.getElementById('wfConfirm');
        if (!modalEl || !window.bootstrap) return;
        var modal = new bootstrap.Modal(modalEl);
        var okBtn = document.getElementById('wfConfirmOk');
        var message = document.getElementById('wfConfirmMessage');
        var pendingForm = null;

        document.addEventListener('submit', function (ev) {
            var form = ev.target;
            if (!form.matches('form[data-confirm]')) return;
            ev.preventDefault();
            pendingForm = form;
            message.textContent = form.dataset.confirm;
            okBtn.textContent = form.dataset.confirmButton || 'Yes, continue';
            okBtn.className = 'btn ' + (form.dataset.confirmClass || 'btn-danger');
            modal.show();
        });

        okBtn.addEventListener('click', function () {
            if (!pendingForm) return;
            okBtn.disabled = true;
            pendingForm.submit(); // native submit() doesn't re-fire the submit event
        });

        modalEl.addEventListener('hidden.bs.modal', function () {
            okBtn.disabled = false;
            pendingForm = null;
        });
    }

    // Letters outside Latin (Devanagari, Odia ...) can't be transliterated here.
    function hasNonLatin(text) {
        return /[^\u0000-ɏḀ-ỿ\s]/.test(text);
    }

    // Slug auto-fills from the name until the user edits the slug by hand.
    // Non-Latin names are left for the server, which transliterates them on save.
    function initSlug() {
        var source = document.querySelector('[data-slug-source]');
        var target = document.querySelector('[data-slug-target]');
        var hint = document.querySelector('[data-slug-hint]');
        if (!source || !target) return;
        var manual = target.value !== '';

        function updateHint() {
            if (hint) hint.classList.toggle('d-none', !(target.value === '' && hasNonLatin(source.value)));
        }

        source.addEventListener('input', function () {
            if (!manual) target.value = hasNonLatin(source.value) ? '' : slugify(source.value);
            updateHint();
        });
        target.addEventListener('input', function () {
            manual = target.value !== '';
            updateHint();
        });
        updateHint();
        target.addEventListener('blur', function () {
            target.value = slugify(target.value);
        });
    }

    // <select data-autosubmit> submits its form on change (filters).
    function initAutosubmit() {
        document.querySelectorAll('[data-autosubmit]').forEach(function (el) {
            el.addEventListener('change', function () { el.form.submit(); });
        });
    }

    // Image path/URL inputs show a thumbnail next to them.
    function initImagePreview() {
        document.addEventListener('input', function (ev) {
            var input = ev.target.closest('[data-image-input]');
            if (!input) return;
            var img = input.parentElement.querySelector('[data-image-preview]');
            if (!img) return;
            var v = input.value.trim();
            if (/^media:\d+$/.test(v)) return; // library image: the picker already set the thumbnail
            var src = /^https?:\/\//i.test(v) ? v
                : /^(uploads|stock|assets)\/[^\s]+\.(jpe?g|png|webp|gif|svg|avif)$/i.test(v) ? img.dataset.assetBase + '/' + v
                : '';
            img.classList.toggle('d-none', src === '');
            if (src) img.src = src;
        });
    }

    // Business info: add/remove phone rows.
    function initPhoneList() {
        var list = document.querySelector('[data-phone-list]');
        var add = document.querySelector('[data-phone-add]');
        if (!list || !add) return;
        var max = parseInt(list.dataset.max, 10) || 5;
        add.addEventListener('click', function () {
            if (list.children.length >= max) return;
            var row = list.querySelector('[data-phone-row]').cloneNode(true);
            row.querySelector('input').value = '';
            list.appendChild(row);
            row.querySelector('input').focus();
        });
        list.addEventListener('click', function (ev) {
            var btn = ev.target.closest('[data-phone-remove]');
            if (!btn) return;
            var row = btn.closest('[data-phone-row]');
            if (list.children.length > 1) row.remove(); else row.querySelector('input').value = '';
        });
    }

    // Pages: drag to reorder (tbody[data-sortable]) and the settings modal.
    function initPages() {
        var tbody = document.querySelector('tbody[data-sortable]');
        if (tbody && window.Sortable) {
            Sortable.create(tbody, {
                handle: '.wf-drag',
                animation: 150,
                onEnd: function (ev) {
                    if (ev.oldIndex === ev.newIndex) return;
                    var body = new FormData();
                    body.append('_csrf', document.querySelector('input[name=_csrf]').value);
                    body.append('action', 'reorder');
                    tbody.querySelectorAll('tr[data-id]').forEach(function (tr) { body.append('ids[]', tr.dataset.id); });
                    fetch(tbody.dataset.sortUrl, {method: 'POST', body: body, credentials: 'same-origin'})
                        .then(function (res) { if (!res.ok) throw new Error(); })
                        .catch(function () { alert('Could not save the new order. Reload the page and try again.'); });
                }
            });
        }

        var modal = document.getElementById('pageModal');
        if (!modal) return;
        modal.addEventListener('show.bs.modal', function (ev) {
            var d = ev.relatedTarget.dataset;
            var home = d.pageHome === '1';
            modal.querySelector('[name=id]').value = d.pageId;
            modal.querySelector('[name=title]').value = d.pageTitle;
            var slug = modal.querySelector('[name=slug]');
            slug.value = d.pageSlug;
            slug.readOnly = home;
            modal.querySelector('[data-home-note]').classList.toggle('d-none', !home);
            modal.querySelector('[name=in_menu]').checked = d.pageMenu === '1';
        });
    }

    // SchemaForm repeaters (any page): add / remove / move items.
    // Fires "change" on the repeater so forms notice, and "wf:repeater-add" for new items.
    function initRepeaters() {
        var counter = 0;
        document.addEventListener('click', function (ev) {
            var btn = ev.target.closest('[data-repeater-add], [data-repeater-remove], [data-repeater-up], [data-repeater-down]');
            if (!btn) return;
            var repeater = btn.closest('[data-repeater]');
            var items = repeater.querySelector('[data-repeater-items]');
            var item = btn.closest('[data-repeater-item]');

            if (btn.hasAttribute('data-repeater-add')) {
                var max = parseInt(repeater.dataset.max, 10) || 50;
                if (items.children.length >= max) { alert('Maximum ' + max + ' items.'); return; }
                var tpl = repeater.querySelector('template[data-repeater-template]');
                var wrapper = document.createElement('div');
                wrapper.innerHTML = tpl.innerHTML.replace(/__INDEX__/g, 'n' + Date.now() + (counter++));
                var node = wrapper.firstElementChild;
                items.appendChild(node);
                repeater.dispatchEvent(new CustomEvent('wf:repeater-add', {bubbles: true, detail: {item: node}}));
                var first = node.querySelector('input:not([type=hidden]), textarea, select');
                if (first) first.focus();
            } else if (btn.hasAttribute('data-repeater-remove')) {
                item.remove();
            } else if (btn.hasAttribute('data-repeater-up') && item.previousElementSibling) {
                items.insertBefore(item, item.previousElementSibling);
            } else if (btn.hasAttribute('data-repeater-down') && item.nextElementSibling) {
                items.insertBefore(item.nextElementSibling, item);
            }
            repeater.dispatchEvent(new Event('change', {bubbles: true}));
        });
    }

    // SchemaForm colour fields: picker ⇄ hex text, and a clear button (= theme default).
    function initColorFields() {
        document.addEventListener('input', function (ev) {
            var el = ev.target;
            var group = el.closest('.input-group');
            if (!group) return;
            if (el.matches('[data-color-picker]')) {
                var text = group.querySelector('[data-color-text]');
                if (text && text.value !== el.value) {
                    text.value = el.value;
                    text.dispatchEvent(new Event('input', {bubbles: true}));
                }
            } else if (el.matches('[data-color-text]') && /^#[0-9a-f]{6}$/i.test(el.value)) {
                var picker = group.querySelector('[data-color-picker]');
                if (picker) picker.value = el.value;
            }
        });
        document.addEventListener('click', function (ev) {
            var btn = ev.target.closest('[data-color-clear]');
            if (!btn) return;
            var text = btn.closest('.input-group').querySelector('[data-color-text]');
            text.value = '';
            text.dispatchEvent(new Event('input', {bubbles: true}));
        });
    }

    // "only v2" hints: highlight fields that the chosen variant doesn't show.
    window.wfUpdateVariantHints = function (scope, variant) {
        scope.querySelectorAll('[data-variant-hint]').forEach(function (b) {
            var on = !variant || b.dataset.variantHint.split(' ').indexOf(variant) !== -1;
            b.classList.toggle('text-bg-light', on);
            b.classList.toggle('text-bg-warning', !on);
        });
    };

    // SchemaForm "show_if": {"bg_type": ["color", "pattern"]} shows a field only for those values
    // of a sibling field in the same form. Hidden fields keep their values.
    window.wfApplyShowIf = function (scope) {
        (scope || document).querySelectorAll('[data-show-if]').forEach(function (wrap) {
            var rules = JSON.parse(wrap.dataset.showIf);
            var form = wrap.closest('form') || document;
            // "style[bg_color]" → "style"; "header[settings][x]" → "header[settings]"
            var prefix = wrap.dataset.showPrefix !== undefined ? wrap.dataset.showPrefix
                : (wrap.querySelector('[name]') || {name: ''}).name.replace(/\[[^\[\]]*\]$/, '');
            var visible = Object.keys(rules).every(function (field) {
                var input = form.querySelector('[name="' + prefix + '[' + field + ']"]');
                return input && rules[field].indexOf(input.value) !== -1;
            });
            wrap.classList.toggle('d-none', !visible);
        });
    };
    document.addEventListener('change', function (ev) {
        if (ev.target.closest('form')) window.wfApplyShowIf(ev.target.closest('form'));
        // "items" field: the category select only for source = One category
        if (ev.target.matches('[data-items-source]')) {
            var cat = ev.target.closest('[data-items-field]').querySelector('[data-items-category]');
            if (cat) cat.classList.toggle('d-none', ev.target.value !== 'category');
        }
    });

    document.addEventListener('DOMContentLoaded', function () {
        window.wfApplyShowIf(document);
        initConfirm();
        initSlug();
        initAutosubmit();
        initImagePreview();
        initPhoneList();
        initPages();
        initRepeaters();
        initColorFields();
    });
})();
