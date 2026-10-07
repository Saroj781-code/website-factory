/* Pitch boxes: language / style pickers re-render the message; Copy marks it as sent; counter of characters. */
(function () {
    'use strict';
    document.querySelectorAll('[data-pitch]').forEach(function (form) {
        var text = form.querySelector('[data-pitch-text]');
        var lang = form.querySelector('[data-pitch-lang]');
        var style = form.querySelector('[data-pitch-style]');
        var count = form.querySelector('[data-pitch-count]');
        var edited = false;

        function size() { count.textContent = text.value.length + ' characters'; }
        size();
        text.addEventListener('input', function () { edited = true; size(); });

        function render() {
            if (edited && !window.confirm('Replace your changes with the template text?')) { return; }
            var url = form.dataset.renderUrl + '&lang=' + encodeURIComponent(lang.value) + '&style=' + encodeURIComponent(style.value);
            fetch(url, {credentials: 'same-origin'}).then(function (r) { return r.json(); }).then(function (res) {
                if (!res.ok) { window.alert(res.error || 'Could not make the message.'); return; }
                text.value = res.text;
                edited = false;
                size();
            });
        }
        lang.addEventListener('change', render);
        style.addEventListener('change', render);

        // After "Open in WhatsApp" (a new tab) this card has done its job.
        form.addEventListener('submit', function () {
            setTimeout(function () { form.closest('.card').classList.add('opacity-50'); }, 300);
        });

        var copy = form.querySelector('[data-pitch-copy]');
        copy.addEventListener('click', function () {
            var send = function (over) {
                var body = new FormData(form);
                body.set('action', 'copied');
                if (over) { body.set('over_limit', '1'); }
                return fetch(form.getAttribute('action'), {method: 'POST', body: body, credentials: 'same-origin'}).then(function (r) { return r.json(); });
            };
            var finish = function (res) {
                if (!res.ok) { window.alert(res.error || 'Could not mark it as sent.'); return; }
                text.select();
                (navigator.clipboard ? navigator.clipboard.writeText(text.value) : Promise.reject()).catch(function () { document.execCommand('copy'); });
                copy.innerHTML = '<i class="bi bi-check-lg"></i> Copied';
                var badge = document.querySelector('[data-sent-today]');
                if (badge) { badge.textContent = 'New contacts today: ' + res.today + ' / ' + res.limit; }
            };
            send(false).then(function (res) {
                if (res.limit === true && !res.ok) {
                    if (window.confirm(res.error + '\n\nCopy this message anyway?')) { send(true).then(finish); }
                    return;
                }
                finish(res);
            });
        });
    });
})();
