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

    document.addEventListener('DOMContentLoaded', function () {
        initConfirm();
        initSlug();
        initAutosubmit();
    });
})();
