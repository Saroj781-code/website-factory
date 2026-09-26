/* Stats: count up to the value when the number scrolls into view (once).
   Skipped for reduced motion; without JS the final numbers are already there. */
(function () {
    'use strict';
    var els = document.querySelectorAll('[data-count]');
    if (!els.length || !('IntersectionObserver' in window)) return;
    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    function run(el) {
        var target = parseFloat(el.getAttribute('data-count'));
        if (isNaN(target)) return;
        var decimals = (el.getAttribute('data-count').split('.')[1] || '').length;
        var fmt = function (v) { return decimals ? v.toFixed(decimals) : Math.round(v).toLocaleString('en-IN'); };
        var start = null, dur = 1400, done = false;
        // Whatever happens to animation frames (hidden tab, slow device), end on the real value.
        setTimeout(function () { done = true; el.textContent = fmt(target); }, dur + 300);
        function step(t) {
            if (done) return;
            if (start === null) start = t;
            var p = Math.min(1, (t - start) / dur);
            el.textContent = fmt(target * (1 - Math.pow(1 - p, 3)));
            if (p < 1) requestAnimationFrame(step);
        }
        requestAnimationFrame(step);
    }
    var io = new IntersectionObserver(function (entries) {
        entries.forEach(function (en) {
            if (en.isIntersecting) { io.unobserve(en.target); run(en.target); }
        });
    }, {threshold: .6});
    [].forEach.call(els, function (el) { io.observe(el); });
})();
