/* Runtime for every rendered site (inlined into the page): mobile menu, header scroll
   state, back-to-top, visitor light/dark toggle, announcement dates, scroll reveal.
   Plain ES5, no dependencies. */
(function () {
    'use strict';
    var d = document, b = d.body, root = d.documentElement;
    var header = d.querySelector('[data-site-header]');
    var toggle = d.querySelector('[data-nav-toggle]');

    function setNav(open) {
        b.classList.toggle('nav-open', open);
        if (toggle) toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
    }

    function store(kind, key, value) {
        try { window[kind].setItem(key, value); } catch (e) { /* private mode */ }
    }
    function read(kind, key) {
        try { return window[kind].getItem(key); } catch (e) { return null; }
    }

    d.addEventListener('click', function (e) {
        var t = e.target;
        if (t.closest('[data-nav-toggle]')) { setNav(!b.classList.contains('nav-open')); return; }
        if (t.closest('[data-nav-close]') || (b.classList.contains('nav-open') && t.closest('.site-nav a'))) setNav(false);
        if (t.closest('[data-scheme-toggle]')) {
            var alt = root.getAttribute('data-scheme') === 'alt';
            if (alt) root.removeAttribute('data-scheme'); else root.setAttribute('data-scheme', 'alt');
            store('localStorage', root.getAttribute('data-scheme-key'), alt ? 'base' : 'alt');
        }
        if (t.closest('[data-announce-close]')) {
            var bar = t.closest('[data-announce]');
            bar.hidden = true;
            store('sessionStorage', bar.getAttribute('data-announce-key'), '1');
        }
    });
    d.addEventListener('keydown', function (e) { if (e.key === 'Escape') setNav(false); });

    // Header shadow / shrink / solid background, and the back-to-top button.
    var backTop = d.querySelector('[data-back-to-top]');
    function onScroll() {
        var y = window.pageYOffset;
        if (header) header.classList.toggle('is-scrolled', y > 40);
        if (backTop) backTop.classList.toggle('is-visible', y > 600);
    }
    window.addEventListener('scroll', onScroll, {passive: true});
    onScroll();

    // Dates are judged in India time (Asia/Kolkata), not the visitor's timezone.
    function indiaToday() {
        try {
            return new Intl.DateTimeFormat('en-CA', {timeZone: 'Asia/Kolkata', year: 'numeric', month: '2-digit', day: '2-digit'}).format(new Date());
        } catch (e) {
            var t = new Date(Date.now() + (330 + new Date().getTimezoneOffset()) * 60000);
            return t.getFullYear() + '-' + ('0' + (t.getMonth() + 1)).slice(-2) + '-' + ('0' + t.getDate()).slice(-2);
        }
    }
    var today = indiaToday();

    // Holiday banner: hide once its end date has passed (the site is static).
    var hol = d.querySelector('[data-holiday]');
    if (hol && hol.getAttribute('data-until') && today > hol.getAttribute('data-until')) hol.hidden = true;

    // Announcement: honour the start/end dates.
    var ann = d.querySelector('[data-announce]');
    if (ann) {
        var start = ann.getAttribute('data-start'), end = ann.getAttribute('data-end');
        if ((start && today < start) || (end && today > end) || read('sessionStorage', ann.getAttribute('data-announce-key'))) ann.hidden = true;
    }

    // Scroll reveal (skipped when animations are off or the visitor prefers reduced motion).
    var reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    if (!b.classList.contains('anim-off') && !reduced && 'IntersectionObserver' in window) {
        var rich = b.classList.contains('anim-rich');
        var targets = d.querySelectorAll('main .section-head, main .hero-text, main .hero-center, main .hero-media, main .about-media, main .about-text, main .card, main .service-row, main .contact-info, .footer-banner-row');
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) {
                if (en.isIntersecting) { en.target.classList.add('is-visible'); io.unobserve(en.target); }
            });
        }, {rootMargin: '0px 0px -6% 0px'});
        [].forEach.call(targets, function (el) {
            if (rich) {
                var i = [].indexOf.call(el.parentNode.children, el);
                el.style.transitionDelay = Math.min(i, 6) * 90 + 'ms';
            }
            el.classList.add('reveal');
            io.observe(el);
        });
    }
})();
