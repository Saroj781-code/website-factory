/* Hero v4 slider: arrows, dots, swipe (native scroll-snap), autoplay that pauses on hover,
   focus, the pause button, hidden tabs and prefers-reduced-motion. */
(function () {
    'use strict';
    var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    [].forEach.call(document.querySelectorAll('[data-hero-slider]'), function (root) {
        var track = root.querySelector('[data-slider-track]');
        var slides = track.children;
        var dots = root.querySelectorAll('[data-slider-dot]');
        var pauseBtn = root.querySelector('[data-slider-pause]');
        if (slides.length < 2) return;
        var index = 0, timer = null, paused = reduced, hover = false;

        function go(i) {
            index = (i + slides.length) % slides.length;
            track.scrollTo({left: slides[index].offsetLeft, behavior: reduced ? 'auto' : 'smooth'});
        }
        function mark() {
            var i = Math.round(track.scrollLeft / track.clientWidth);
            if (i === index && dots[i] && dots[i].getAttribute('aria-current')) return;
            index = i;
            [].forEach.call(dots, function (d, n) { if (n === i) d.setAttribute('aria-current', 'true'); else d.removeAttribute('aria-current'); });
            [].forEach.call(slides, function (s, n) { s.setAttribute('aria-hidden', n === i ? 'false' : 'true'); });
        }
        function schedule() {
            clearInterval(timer);
            if (!paused && !hover && !document.hidden) timer = setInterval(function () { go(index + 1); }, 6000);
        }
        function setPaused(p) {
            paused = p;
            if (pauseBtn) {
                pauseBtn.setAttribute('aria-pressed', p ? 'true' : 'false');
                pauseBtn.setAttribute('aria-label', p ? 'Play slideshow' : 'Pause slideshow');
            }
            schedule();
        }

        var scrollTimer;
        track.addEventListener('scroll', function () { clearTimeout(scrollTimer); scrollTimer = setTimeout(mark, 60); }, {passive: true});
        root.addEventListener('click', function (e) {
            var t = e.target;
            if (t.closest('[data-slider-prev]')) go(index - 1);
            else if (t.closest('[data-slider-next]')) go(index + 1);
            else if (t.closest('[data-slider-dot]')) go(+t.closest('[data-slider-dot]').getAttribute('data-slider-dot'));
            else if (t.closest('[data-slider-pause]')) { setPaused(!paused); return; }
            else return;
            schedule();
        });
        root.addEventListener('mouseenter', function () { hover = true; schedule(); });
        root.addEventListener('mouseleave', function () { hover = false; schedule(); });
        root.addEventListener('focusin', function () { hover = true; schedule(); });
        root.addEventListener('focusout', function () { hover = false; schedule(); });
        document.addEventListener('visibilitychange', schedule);
        mark();
        setPaused(paused);
    });
})();
