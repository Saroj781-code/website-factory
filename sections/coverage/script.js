/* Coverage: filter the area chips while typing and say whether the area is served. */
(function () {
    'use strict';
    [].forEach.call(document.querySelectorAll('[data-area-search]'), function (input) {
        var box = input.closest('section');
        var list = box.querySelector('[data-area-list]');
        var result = box.querySelector('[data-area-result]');
        var norm = function (s) { return s.toLowerCase().replace(/[^a-z0-9ऀ-୿]+/g, ''); };
        input.addEventListener('input', function () {
            var q = norm(input.value), hits = 0, exact = '';
            [].forEach.call(list.children, function (li) {
                var name = norm(li.textContent);
                var show = !q || name.indexOf(q) !== -1;
                li.hidden = !show;
                li.classList.toggle('is-match', !!q && show);
                if (show) { hits++; if (name === q) exact = li.textContent.trim(); }
            });
            if (!result) return;
            result.hidden = !q;
            result.className = 'area-result ' + (hits ? 'is-yes' : 'is-no');
            result.textContent = !q ? '' : exact ? 'Yes! We serve ' + exact + '.' : hits ? 'Yes — we serve ' + (hits === 1 ? 'this area.' : 'these areas.') : 'Not in our list yet — message us and ask.';
        });
    });
})();
