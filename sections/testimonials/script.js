/* Testimonials v2: previous / next buttons for the swipeable quote track. */
(function () {
    'use strict';
    [].forEach.call(document.querySelectorAll('[data-quote-slider]'), function (root) {
        var track = root.querySelector('[data-quote-track]');
        var counter = root.querySelector('[data-quote-count]');
        var n = track.children.length;
        if (n < 2) return;
        function current() { return Math.round(track.scrollLeft / track.clientWidth); }
        function go(i) { track.scrollTo({left: ((i + n) % n) * track.clientWidth}); }
        root.addEventListener('click', function (e) {
            if (e.target.closest('[data-quote-prev]')) go(current() - 1);
            if (e.target.closest('[data-quote-next]')) go(current() + 1);
        });
        var t;
        track.addEventListener('scroll', function () {
            clearTimeout(t);
            t = setTimeout(function () { if (counter) counter.textContent = (current() + 1) + ' / ' + n; }, 80);
        }, {passive: true});
    });
})();
