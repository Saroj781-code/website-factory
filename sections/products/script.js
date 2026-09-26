/* Products: category filter buttons. */
(function () {
    'use strict';
    [].forEach.call(document.querySelectorAll('[data-filter-bar]'), function (bar) {
        var list = bar.parentNode.querySelector('[data-filter-list]');
        if (!list) return;
        bar.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-filter]');
            if (!btn) return;
            var cat = btn.getAttribute('data-filter');
            [].forEach.call(bar.querySelectorAll('[data-filter]'), function (b) { b.setAttribute('aria-pressed', b === btn ? 'true' : 'false'); });
            [].forEach.call(list.querySelectorAll('[data-cat]'), function (card) { card.hidden = cat !== 'all' && card.getAttribute('data-cat') !== cat; });
        });
    });
})();
