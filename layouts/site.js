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
        // Click-to-load embeds (map, video): the iframe is created only when asked for.
        var facade = t.closest('[data-embed-src]');
        if (facade) {
            var f = d.createElement('iframe');
            f.src = facade.getAttribute('data-embed-src');
            f.title = facade.getAttribute('data-embed-title') || '';
            f.className = 'embed-frame';
            f.setAttribute('allowfullscreen', '');
            f.setAttribute('referrerpolicy', 'no-referrer-when-downgrade');
            if (facade.hasAttribute('data-embed-allow')) f.setAttribute('allow', facade.getAttribute('data-embed-allow'));
            var box = d.createElement('div');
            box.className = facade.className + ' is-loaded';
            box.appendChild(f);
            facade.parentNode.replaceChild(box, facade);
            f.focus();
            return;
        }
        // Copy a coupon code.
        var copy = t.closest('[data-copy]');
        if (copy && navigator.clipboard) {
            navigator.clipboard.writeText(copy.getAttribute('data-copy')).then(function () {
                var old = copy.innerHTML;
                copy.textContent = 'Copied!';
                setTimeout(function () { copy.innerHTML = old; }, 1600);
            });
        }
        if (t.closest('[data-announce-close]')) {
            var bar = t.closest('[data-announce]');
            bar.hidden = true;
            store('sessionStorage', bar.getAttribute('data-announce-key'), '1');
        }
    });
    d.addEventListener('keydown', function (e) { if (e.key === 'Escape') setNav(false); });

    // Desktop menu on one line: the items that do not fit move, in order, into the "More" dropdown.
    var moreBtn = d.querySelector('[data-nav-more]');
    if (moreBtn) {
        var moreLi = moreBtn.parentNode, moreHome = moreLi.parentNode, moreList = moreLi.querySelector('.nav-more-list');
        var lists = [].slice.call(d.querySelectorAll('.site-nav .nav-list'));
        var items = [];
        lists.forEach(function (list) {
            [].slice.call(list.children).forEach(function (li) { if (li !== moreLi) items.push({li: li, home: list}); });
        });
        var desktop = window.matchMedia('(min-width: 900px)');
        // width the items need (a list aligned right overflows to the left, which scrollWidth misses)
        var over = function (list) {
            var cs = window.getComputedStyle(list), need = 0, n = 0;
            [].slice.call(list.children).forEach(function (li) { if (!li.hidden) { need += li.getBoundingClientRect().width; n++; } });
            need += (parseFloat(cs.columnGap) || 0) * Math.max(n - 1, 0);
            return need > list.clientWidth - (parseFloat(cs.paddingLeft) || 0) - (parseFloat(cs.paddingRight) || 0) + 1;
        };
        var setMore = function (open, focus) {
            moreLi.classList.toggle('is-open', open);
            moreBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
            if (focus) moreBtn.focus();
        };
        var fit = function () {
            var wasOpen = moreLi.classList.contains('is-open');
            setMore(false);
            moreHome.appendChild(moreLi);
            items.forEach(function (it) { it.li.hidden = false; it.home.insertBefore(it.li, it.home === moreLi.parentNode ? moreLi : null); });
            moreLi.hidden = true;
            moreLi.classList.remove('is-active');
            if (!desktop.matches) return;
            if (header && header.classList.contains('site-header--v6')) {
                var actions = header.querySelector('.header-actions');
                if (actions) header.style.setProperty('--v6-actions', actions.offsetWidth + 'px');
            }
            if (!lists.some(over)) return;
            moreLi.hidden = false;
            var moved = [];
            lists.forEach(function (list) {
                var mine = items.filter(function (it) { return it.home === list; });
                while (over(list) && mine.length > 1) { var it = mine.pop(); it.li.hidden = true; moved.push(it); }
            });
            // the dropdown itself may still not fit: take one more from its own list
            var own = items.filter(function (it) { return it.home === moreLi.parentNode && moved.indexOf(it) < 0; });
            while (over(moreLi.parentNode) && own.length > 0) { var last = own.pop(); last.li.hidden = true; moved.push(last); }
            // split menu with no room left on the right: the dropdown goes to the end of the left half
            if (over(moreLi.parentNode) && lists[0] !== moreHome) {
                lists[0].appendChild(moreLi);
                var left = items.filter(function (it) { return it.home === lists[0] && moved.indexOf(it) < 0; });
                while (over(lists[0]) && left.length > 0) { var l = left.pop(); l.li.hidden = true; moved.push(l); }
            }
            moved.sort(function (a, b) { return items.indexOf(a) - items.indexOf(b); });
            moved.forEach(function (it) {
                it.li.hidden = false;
                moreList.appendChild(it.li);
                if (it.li.querySelector('[aria-current]')) moreLi.classList.add('is-active');
            });
            if (!moved.length) moreLi.hidden = true;
            if (wasOpen && !moreLi.hidden) setMore(true); // a late refit (fonts, load) keeps an open dropdown open
        };
        // again when the width changes (not on the height-only resizes of a phone's address bar, which would close an open dropdown)
        var queued = false, lastWidth = window.innerWidth;
        var refit = function () {
            if (queued) return;
            queued = true;
            window.requestAnimationFrame(function () { queued = false; lastWidth = window.innerWidth; fit(); });
        };
        fit();
        window.addEventListener('resize', function () { if (window.innerWidth !== lastWidth) refit(); });
        window.addEventListener('load', refit);
        if (d.fonts && d.fonts.ready) d.fonts.ready.then(refit);

        moreBtn.addEventListener('click', function () { setMore(!moreLi.classList.contains('is-open')); });
        moreBtn.addEventListener('keydown', function (e) {
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                setMore(true);
                var first = moreList.querySelector('a');
                if (first) first.focus();
            }
        });
        moreList.addEventListener('keydown', function (e) {
            var links = [].slice.call(moreList.querySelectorAll('a'));
            var i = links.indexOf(d.activeElement);
            if (e.key === 'ArrowDown' || e.key === 'ArrowUp') {
                e.preventDefault();
                var next = links[(i + (e.key === 'ArrowDown' ? 1 : links.length - 1)) % links.length];
                if (next) next.focus();
            } else if (e.key === 'Escape') {
                e.stopPropagation();
                setMore(false, true);
            }
        });
        moreLi.addEventListener('focusout', function () {
            window.setTimeout(function () { if (!moreLi.contains(d.activeElement)) setMore(false); }, 0);
        });
        d.addEventListener('click', function (e) {
            if (!moreLi.classList.contains('is-open')) return;
            if (!moreLi.contains(e.target) || e.target.closest('.nav-more-list a')) setMore(false);
        });
        d.addEventListener('keydown', function (e) {
            if (e.key === 'Escape' && moreLi.classList.contains('is-open')) setMore(false, true);
        });
    }

    // Forms: until a form endpoint exists (Phase 6), send the filled-in form as a WhatsApp message.
    d.addEventListener('submit', function (e) {
        var form = e.target.closest('[data-wa-form]');
        if (!form || form.getAttribute('data-form-endpoint')) return;
        e.preventDefault();
        var wa = form.getAttribute('data-wa');
        var lines = [];
        [].forEach.call(form.querySelectorAll('input, textarea, select'), function (el) {
            if (!el.name || !el.value.trim()) return;
            var label = form.querySelector('label[for="' + el.id + '"]');
            lines.push((label ? label.textContent.trim() : el.name) + ': ' + el.value.trim());
        });
        if (wa && lines.length) window.open(wa + '?text=' + encodeURIComponent(lines.join('\n')), '_blank', 'noopener');
    });

    // Header shadow / shrink / solid background, and the back-to-top button.
    var backTop = d.querySelector('[data-back-to-top]');
    function onScroll() {
        var y = window.pageYOffset;
        if (header) header.classList.toggle('is-scrolled', y > 40);
        if (backTop) backTop.classList.toggle('is-visible', y > 600);
    }
    window.addEventListener('scroll', onScroll, {passive: true});
    requestAnimationFrame(onScroll); // not synchronously: reading the scroll position here would force an early layout

    // Demo sites only (<html data-track>): tell the agency that the demo was opened and which button was
    // pressed — and only for a visitor who came through the personal link (?r=code-tag). No cookie, nothing
    // about the visitor is sent: the code, "view" / "click", the page. Opening any page with ?notrack=1
    // once switches it off in this browser (for our own visits).
    var TRACK = root.getAttribute('data-track');
    if (TRACK && navigator.sendBeacon) {
        var code = '';
        var given = /[?&]r=([a-z0-9]{10}-[a-f0-9]{6})(?:&|$)/.exec(location.search);
        try {
            if (/[?&]notrack=1(?:&|$)/.test(location.search)) localStorage.setItem('wf-notrack', '1');
            if (given) sessionStorage.setItem('wf-r', given[1]); // kept for the other pages of this visit (this tab only)
            code = localStorage.getItem('wf-notrack') ? '' : (sessionStorage.getItem('wf-r') || '');
        } catch (e) { code = given ? given[1] : ''; }
        if (code) {
            // A demo lives in its own folder: /{slug}/, /{slug}/privacy-policy/ → "home", "privacy-policy".
            var trackPage = location.pathname.replace(/index\.html$/, '').split('/').filter(Boolean).slice(1).join('/') || 'home';
            var report = function (event, target) {
                var f = new FormData();
                f.append('r', code); f.append('e', event); f.append('p', trackPage);
                if (target) f.append('k', target);
                try { navigator.sendBeacon(TRACK, f); } catch (e) { /* never in the visitor's way */ }
            };
            setTimeout(function () { // after the page has settled, and only when it is really being looked at
                if (d.body && /(^|\s)page-404(\s|$)/.test(d.body.className)) return; // a wrong address is not a view
                if (d.visibilityState !== 'hidden') { report('view'); return; }
                var onShow = function () {
                    if (d.visibilityState === 'visible') { d.removeEventListener('visibilitychange', onShow); report('view'); }
                };
                d.addEventListener('visibilitychange', onShow);
            }, 2500);
            d.addEventListener('click', function (ev) {
                var el = ev.target.closest ? ev.target.closest('a[href], [data-menu-tabs] [role="tab"]') : null;
                if (!el) return;
                var href = el.getAttribute('href') || '';
                var target = el.getAttribute('role') === 'tab' ? 'menu'
                    : /^https:\/\/wa\.me\//.test(href) ? 'whatsapp'
                    : /^tel:/.test(href) ? 'call'
                    : /google\.[a-z.]+\/maps|maps\.app\.goo\.gl|goo\.gl\/maps|maps\.google\./.test(href) ? 'directions' : '';
                if (target) report('click', target);
            }, true);
        }
    }

    // Dates and opening hours are judged in the business's time zone (<html data-tz>), not the visitor's.
    var TZ = document.documentElement.getAttribute('data-tz') || 'Asia/Kolkata';
    var TZ_OFFSET = parseInt(document.documentElement.getAttribute('data-tz-offset') || '330', 10);
    function indiaToday() {
        try {
            return new Intl.DateTimeFormat('en-CA', {timeZone: TZ, year: 'numeric', month: '2-digit', day: '2-digit'}).format(new Date());
        } catch (e) {
            var t = new Date(Date.now() + (TZ_OFFSET + new Date().getTimezoneOffset()) * 60000);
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

    // Offers: hide those whose end date has passed; hide the section when none are left.
    [].forEach.call(d.querySelectorAll('[data-ends]'), function (el) {
        if (el.getAttribute('data-ends') && today > el.getAttribute('data-ends')) {
            var list = el.parentNode;
            list.removeChild(el);
            if (!list.querySelector('[data-ends]')) {
                var sec = list.closest('section');
                if (sec) sec.hidden = true;
            }
        }
    });

    // "Open now" badges and today's row in timetables, re-checked in the site's country time so an exported
    // (static) page never shows a stale status. Same rules as Engine\BusinessHours::status().
    var statusEls = d.querySelectorAll('[data-open-status]');
    var dayRows = d.querySelectorAll('[data-hours-day]');
    if (statusEls.length || dayRows.length) {
        var KEYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
        var NAMES = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
        var now = (function () {
            try {
                var p = {};
                new Intl.DateTimeFormat('en-GB', {timeZone: TZ, weekday: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23'})
                    .formatToParts(new Date()).forEach(function (x) { p[x.type] = x.value; });
                return {day: KEYS.indexOf(p.weekday.toLowerCase().slice(0, 3)), time: p.hour + ':' + p.minute};
            } catch (e) {
                var t = new Date(Date.now() + (TZ_OFFSET + new Date().getTimezoneOffset()) * 60000);
                return {day: (t.getDay() + 6) % 7, time: ('0' + t.getHours()).slice(-2) + ':' + ('0' + t.getMinutes()).slice(-2)};
            }
        })();
        var t12 = function (hm) {
            var h = +hm.slice(0, 2);
            return (h % 12 || 12) + ':' + hm.slice(3) + (h < 12 ? ' AM' : ' PM'); // no-break space, as on the server
        };
        [].forEach.call(dayRows, function (row) {
            var isToday = row.getAttribute('data-hours-day') === KEYS[now.day];
            row.classList.toggle('is-today', isToday);
            var big = isToday && row.closest('section') && row.closest('section').querySelector('[data-today-hours]');
            var time = row.querySelector('.week-time');
            if (big && time) {
                var parts = [].map.call(time.querySelectorAll('span'), function (s) { return s.textContent.trim(); });
                big.textContent = parts.length ? parts.join('\n') : time.textContent.trim();
            }
        });
        [].forEach.call(statusEls, function (el) {
            var hours, state = 'closed', label = 'Closed now', i, j, slots;
            try { hours = JSON.parse(el.getAttribute('data-hours')); } catch (e) { return; }
            var until = el.getAttribute('data-holiday-until');
            if (el.getAttribute('data-holiday') === '1' && (!until || today <= until)) {
                state = 'holiday'; label = 'Closed today';
            } else {
                // A slot that closes "before" it opens runs past midnight: still open from yesterday evening?
                slots = hours[KEYS[(now.day + 6) % 7]] || [];
                for (i = 0; i < slots.length; i++) {
                    if (slots[i][1] < slots[i][0] && now.time < slots[i][1]) { state = 'open'; label = 'Open now · closes at ' + t12(slots[i][1]); }
                }
                slots = hours[KEYS[now.day]] || [];
                for (i = 0; state !== 'open' && i < slots.length; i++) {
                    if (now.time >= slots[i][0] && (slots[i][1] < slots[i][0] || now.time < slots[i][1])) { state = 'open'; label = 'Open now · closes at ' + t12(slots[i][1]); }
                }
                for (i = 0; state !== 'open' && i < 7; i++) {
                    slots = hours[KEYS[(now.day + i) % 7]] || [];
                    for (j = 0; j < slots.length; j++) {
                        if (i > 0 || slots[j][0] > now.time) {
                            label = 'Closed now · opens ' + (i === 0 ? '' : i === 1 ? 'tomorrow ' : NAMES[(now.day + i) % 7] + ' ') + 'at ' + t12(slots[j][0]);
                            i = 7; break;
                        }
                    }
                }
            }
            el.setAttribute('data-state', state);
            var text = el.querySelector('[data-open-label]');
            if (text) text.textContent = label;
        });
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
            if (el.closest('main > .s:first-child')) return; // above the fold: show at once (faster first paint)
            if (rich) {
                var i = [].indexOf.call(el.parentNode.children, el);
                el.style.transitionDelay = Math.min(i, 6) * 90 + 'ms';
            }
            el.classList.add('reveal');
            io.observe(el);
        });
    }
})();
