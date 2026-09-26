/* Offers: live countdown to the end of the offer's last day, India time (23:59:59 IST). */
(function () {
    'use strict';
    var texts = document.querySelectorAll('[data-countdown]');
    var boxes = document.querySelectorAll('[data-countdown-boxes]');
    if (!texts.length && !boxes.length) return;
    function left(ends) { return Date.parse(ends + 'T23:59:59+05:30') - Date.now(); }
    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function tick() {
        [].forEach.call(texts, function (el) {
            var ms = left(el.getAttribute('data-countdown'));
            var out = el.querySelector('[data-countdown-text]');
            if (!out) return;
            if (ms <= 0) { out.textContent = 'Offer ended'; return; }
            var d = Math.floor(ms / 864e5), h = Math.floor(ms / 36e5) % 24, m = Math.floor(ms / 6e4) % 60;
            out.textContent = 'Ends in ' + (d ? d + 'd ' : '') + h + 'h ' + pad(m) + 'm';
        });
        [].forEach.call(boxes, function (el) {
            var ms = Math.max(0, left(el.getAttribute('data-countdown-boxes')));
            var v = {d: Math.floor(ms / 864e5), h: Math.floor(ms / 36e5) % 24, m: Math.floor(ms / 6e4) % 60, s: Math.floor(ms / 1e3) % 60};
            [].forEach.call(el.querySelectorAll('[data-cd]'), function (n) { n.textContent = pad(v[n.getAttribute('data-cd')]); });
        });
    }
    tick();
    setInterval(tick, 1000);
})();
