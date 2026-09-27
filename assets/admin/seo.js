// SEO fields: character counters under title / description and a live Google-style preview.
(function () {
    'use strict';
    var LIMITS = {title: 60, description: 160};

    function counter(input, limit) {
        var out = document.createElement('div');
        out.className = 'wf-seo-count small';
        input.insertAdjacentElement('afterend', out);
        return function (usedDefault) {
            var n = (input.value || (usedDefault ? input.placeholder : '') || '').length;
            out.textContent = n + ' / ' + limit + (input.value ? '' : ' (default)');
            out.classList.toggle('is-over', n > limit);
            out.classList.toggle('is-short', limit === 160 && n > 0 && n < 70);
        };
    }

    function cut(text, max) {
        return text.length > max ? text.slice(0, max - 1).replace(/\s+\S*$/, '') + ' …' : text;
    }

    document.querySelectorAll('[data-seo-block]').forEach(function (block) {
        var title = block.querySelector('input[name$="[title]"]');
        var desc = block.querySelector('textarea[name$="[description]"]');
        var noindex = block.querySelector('input[type=checkbox][name$="[noindex]"]');
        var snip = block.querySelector('[data-seo-snippet]');
        if (!title || !desc || !snip) return;
        var countTitle = counter(title, LIMITS.title);
        var countDesc = counter(desc, LIMITS.description);
        function update() {
            countTitle(true);
            countDesc(true);
            snip.querySelector('[data-snippet-title]').textContent = cut(title.value || snip.dataset.titleDefault, 62);
            var d = desc.value || snip.dataset.descDefault;
            var dEl = snip.querySelector('[data-snippet-desc]');
            dEl.textContent = d ? cut(d, 162) : 'No description — Google picks text from the page.';
            dEl.classList.toggle('text-secondary', !d);
            snip.querySelector('[data-snippet-noindex]').classList.toggle('d-none', !(noindex && noindex.checked));
            snip.classList.toggle('is-noindex', !!(noindex && noindex.checked));
        }
        [title, desc].forEach(function (el) { el.addEventListener('input', update); });
        if (noindex) noindex.addEventListener('change', update);
        update();
    });

    // Site form: title pattern preview ("{page} | {site}" → "About us | Spice Garden").
    document.querySelectorAll('[data-pattern-preview]').forEach(function (out) {
        var input = document.getElementById(out.dataset.patternPreview);
        var vars = JSON.parse(out.dataset.vars || '{}');
        function update() {
            var t = input.value || input.placeholder;
            Object.keys(vars).forEach(function (k) { t = t.split('{' + k + '}').join(vars[k]); });
            t = t.replace(/\s*[|—–·:,-](\s*[|—–·:,-])+\s*/g, ' | ').replace(/^[\s|—–·:,-]+|[\s|—–·:,-]+$/g, '');
            out.textContent = t;
            out.classList.toggle('text-danger', t.length > LIMITS.title);
        }
        input.addEventListener('input', update);
        update();
    });
})();
