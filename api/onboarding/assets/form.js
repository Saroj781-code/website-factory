/* Onboarding form: one step at a time, every step saved on the server, files uploaded one by one. */
(function () {
    'use strict';

    var form = document.getElementById('onboarding');
    if (!form) return;

    var TEXT = JSON.parse(form.dataset.texts);
    var MAX_BYTES = 10 * 1024 * 1024;
    var steps = [].slice.call(form.querySelectorAll('[data-step]'));
    var bar = document.querySelector('[data-bar]');
    var stepLabel = document.querySelector('[data-step-label]');
    var statusEl = document.querySelector('[data-status]');
    var current = 0;
    var statusTimer = null;
    var STEP_KEY = 'wf-step-' + form.dataset.key.slice(0, 16); // per link: two links in one browser do not mix

    function status(text, bad) {
        statusEl.textContent = text;
        statusEl.className = 'status show' + (bad ? ' bad' : '');
        clearTimeout(statusTimer);
        statusTimer = setTimeout(function () { statusEl.className = 'status'; }, bad ? 6000 : 1800);
    }

    function body(extra) {
        var data = new FormData(form);
        data.append('t', form.dataset.token);
        data.append('k', form.dataset.key);
        data.append('lang', form.dataset.lang);
        Object.keys(extra).forEach(function (k) { data.append(k, extra[k]); });
        return data;
    }

    function send(data) {
        return fetch('action.php', {method: 'POST', body: data, credentials: 'same-origin', headers: {Accept: 'application/json'}})
            .then(function (res) { return res.json().catch(function () { return {ok: false, error: TEXT.save_failed}; }); })
            .then(function (json) {
                if (json.locked) { window.location.reload(); }
                return json;
            });
    }

    // ---- field errors
    function showErrors(errors) {
        form.querySelectorAll('[data-field]').forEach(function (box) {
            var message = errors[box.dataset.field] || '';
            var p = box.querySelector(':scope > .error');
            box.classList.toggle('has-error', !!message);
            if (p) { p.textContent = message; p.hidden = !message; }
        });
    }

    function stepOf(fieldKey) {
        var box = form.querySelector('[data-field="' + fieldKey + '"]');
        return box ? steps.indexOf(box.closest('[data-step]')) : -1;
    }

    // ---- steps
    function show(index) {
        current = Math.max(0, Math.min(steps.length - 1, index));
        steps.forEach(function (s, n) { s.hidden = n !== current; });
        bar.style.width = Math.round(((current + 1) / steps.length) * 100) + '%';
        stepLabel.textContent = TEXT.step_of.replace('{n}', current + 1).replace('{total}', steps.length);
        if (steps[current].dataset.step === 'review') { fillReview(); }
        try { sessionStorage.setItem(STEP_KEY, String(current)); } catch (e) { /* private mode */ }
        window.scrollTo(0, 0);
        var heading = steps[current].querySelector('h2');
        if (heading) { heading.setAttribute('tabindex', '-1'); heading.focus({preventScroll: true}); }
    }

    /** Required fields of the visible step that are empty. */
    function emptyRequired(step) {
        var errors = {};
        step.querySelectorAll('[required]').forEach(function (el) {
            if (!el.value.trim()) { errors[el.closest('[data-field]').dataset.field] = TEXT['e.required']; }
        });
        return errors;
    }

    function saveStep() {
        status(TEXT.saving);
        return send(body({do: 'save'})).then(function (json) {
            if (!json.ok) { status(json.error || TEXT.save_failed, true); return null; }
            status(TEXT.saved);
            return json.errors || {};
        }).catch(function () { status(TEXT.save_failed, true); return null; });
    }

    form.addEventListener('click', function (ev) {
        var next = ev.target.closest('[data-next]');
        var back = ev.target.closest('[data-back]');
        var copy = ev.target.closest('[data-copy-hours]');
        var submit = ev.target.closest('[data-submit]');
        var remove = ev.target.closest('[data-remove]');

        if (next) {
            next.disabled = true;
            saveStep().then(function (errors) {
                next.disabled = false;
                if (errors === null) return;
                var here = steps[current];
                var mine = emptyRequired(here);
                Object.keys(errors).forEach(function (key) { if (stepOf(key) === current) { mine[key] = errors[key]; } });
                showErrors(mine);
                if (Object.keys(mine).length) {
                    var first = here.querySelector('.has-error');
                    if (first) first.scrollIntoView({behavior: 'smooth', block: 'center'});
                    return;
                }
                show(current + 1);
            });
        } else if (back) {
            show(current - 1);
        } else if (copy) {
            var monday = form.querySelector('[data-day="mon"]');
            form.querySelectorAll('[data-day]').forEach(function (day) {
                if (day === monday) return;
                ['open', 'close'].forEach(function (k) {
                    day.querySelector('[name$="[' + k + ']"]').value = monday.querySelector('[name$="[' + k + ']"]').value;
                });
                day.querySelector('[type=checkbox]').checked = monday.querySelector('[type=checkbox]').checked;
            });
            markClosed();
        } else if (remove) {
            remove.disabled = true;
            send(body({do: 'remove', id: remove.dataset.remove})).then(function (json) {
                if (!json.ok) { remove.disabled = false; status(json.error, true); return; }
                var uploader = remove.closest('[data-uploader]');
                remove.closest('li').remove();
                refreshCount(uploader);
            });
        } else if (submit) {
            if (!window.confirm(TEXT.confirm_submit)) return;
            submit.disabled = true;
            send(body({do: 'submit'})).then(function (json) {
                if (json.ok) {
                    document.querySelector('main').innerHTML = '<section class="card message"><h1></h1><p></p></section>';
                    document.querySelector('.message h1').textContent = json.title;
                    document.querySelector('.message p').textContent = json.text;
                    try { sessionStorage.removeItem(STEP_KEY); } catch (e) { /* ignore */ }
                    window.scrollTo(0, 0);
                    return;
                }
                submit.disabled = false;
                if (json.errors && Object.keys(json.errors).length) {
                    showErrors(json.errors);
                    fillReview(json.errors);
                } else {
                    var box = form.querySelector('[data-submit-error]');
                    box.textContent = json.error || TEXT.save_failed;
                    box.hidden = false;
                }
            }).catch(function () { submit.disabled = false; status(TEXT.save_failed, true); });
        }
    });

    // ---- hours
    function markClosed() {
        form.querySelectorAll('[data-day]').forEach(function (day) {
            day.classList.toggle('is-closed', day.querySelector('[type=checkbox]').checked);
        });
    }
    form.addEventListener('change', function (ev) {
        if (ev.target.closest('[data-day]')) markClosed();
    });
    markClosed();

    // ---- review
    function fillReview(serverErrors) {
        var missing = [];
        var errors = serverErrors || {};
        form.querySelectorAll('[required]').forEach(function (el) {
            if (!el.value.trim()) { errors[el.closest('[data-field]').dataset.field] = TEXT['e.required']; }
        });
        Object.keys(errors).forEach(function (key) {
            var box = form.querySelector('[data-field="' + key + '"]');
            var label = box && box.querySelector('label');
            missing.push(label ? label.textContent.replace('*', '').trim() : key);
        });
        var wrap = form.querySelector('[data-missing]');
        wrap.hidden = !missing.length;
        form.querySelector('[data-missing-list]').textContent = missing.join(', ');
        form.querySelector('[data-submit]').disabled = missing.length > 0;

        var summary = form.querySelector('[data-file-summary]');
        var n = function (kind) {
            var u = form.querySelector('[data-uploader="' + kind + '"]');
            return u ? u.querySelectorAll('[data-file]').length : 0;
        };
        summary.textContent = summary.dataset.template.replace('{logo}', n('logo')).replace('{photos}', n('photo')).replace('{menu}', n('menu'));
    }

    // ---- uploads: one request per file, with progress
    function refreshCount(uploader) {
        var count = uploader.querySelector('[data-count]');
        if (count) count.textContent = TEXT.photos_count.replace('{n}', uploader.querySelectorAll('[data-file]').length);
    }

    /** '' clears; several refused files are listed one under the other. */
    function uploadError(uploader, message) {
        var p = uploader.querySelector(':scope > .error');
        if (!message) { p.textContent = ''; p.hidden = true; return; }
        if (p.textContent) p.appendChild(document.createElement('br'));
        p.appendChild(document.createTextNode(message));
        p.hidden = false;
    }

    function uploadOne(uploader, file) {
        return new Promise(function (resolve) {
            var kind = uploader.dataset.uploader;
            var list = uploader.querySelector('[data-files]');
            var li = document.createElement('li');
            li.className = 'is-uploading';
            var name = document.createElement('span');
            name.className = 'file-name';
            name.textContent = file.name;
            var progress = document.createElement('progress');
            progress.max = 100;
            progress.value = 0;
            if (/^image\//.test(file.type)) {
                var img = document.createElement('img');
                img.className = 'thumb';
                img.alt = '';
                img.src = URL.createObjectURL(file);
                img.onload = function () { URL.revokeObjectURL(img.src); };
                li.appendChild(img);
            }
            li.appendChild(name);
            li.appendChild(progress);
            list.appendChild(li);

            var data = new FormData();
            data.append('t', form.dataset.token);
            data.append('k', form.dataset.key);
            data.append('lang', form.dataset.lang);
            data.append('do', 'upload');
            data.append('kind', kind);
            data.append('file', file);

            var xhr = new XMLHttpRequest();
            xhr.open('POST', 'action.php');
            xhr.setRequestHeader('Accept', 'application/json');
            xhr.upload.onprogress = function (ev) { if (ev.lengthComputable) progress.value = Math.round(ev.loaded / ev.total * 100); };
            xhr.onerror = function () { li.remove(); uploadError(uploader, TEXT.save_failed); resolve(false); };
            xhr.onload = function () {
                var json;
                try { json = JSON.parse(xhr.responseText); } catch (e) { json = {ok: false, error: TEXT.save_failed}; }
                if (json.locked) { window.location.reload(); return; }
                if (!json.ok) {
                    li.remove();
                    uploadError(uploader, file.name + ': ' + json.error);
                    resolve(false);
                    return;
                }
                (json.replaced || []).forEach(function (id) {
                    var old = list.querySelector('[data-file="' + id + '"]');
                    if (old) old.remove();
                });
                li.className = '';
                li.dataset.file = json.file.id;
                progress.remove();
                name.textContent = json.file.name;
                var size = document.createElement('span');
                size.className = 'file-size';
                size.textContent = json.file.kb + ' KB';
                var remove = document.createElement('button');
                remove.type = 'button';
                remove.className = 'link';
                remove.dataset.remove = json.file.id;
                remove.textContent = TEXT.remove;
                li.appendChild(size);
                li.appendChild(remove);
                refreshCount(uploader);
                resolve(true);
            };
            xhr.send(data);
        });
    }

    form.querySelectorAll('[data-uploader] input[type=file]').forEach(function (input) {
        input.addEventListener('change', function () {
            var uploader = input.closest('[data-uploader]');
            var max = parseInt(uploader.dataset.max, 10);
            var have = max === 1 ? 0 : uploader.querySelectorAll('[data-file]').length; // a single file is replaced
            var files = [].slice.call(input.files);
            input.value = '';
            uploadError(uploader, '');
            var chain = Promise.resolve();
            files.forEach(function (file) {
                chain = chain.then(function () {
                    if (file.size > MAX_BYTES) { uploadError(uploader, file.name + ': ' + TEXT['e.file_big']); return; }
                    if (have >= max) { uploadError(uploader, TEXT['e.file_many']); return; }
                    have++;
                    return uploadOne(uploader, file).then(function (ok) { if (!ok) have--; });
                });
            });
        });
    });

    // ---- start where the client left off (same browser tab)
    var start = 0;
    try { start = parseInt(sessionStorage.getItem(STEP_KEY) || '0', 10) || 0; } catch (e) { /* ignore */ }
    show(start);
})();
