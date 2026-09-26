/* Gallery lightbox: one shared dialog, arrows / swipe / keyboard, focus kept inside,
   focus returned to the photo that opened it. Links still work without JS. */
(function () {
    'use strict';
    var d = document, box, img, cap, count, items = [], index = 0, opener = null, startX = null;

    function build() {
        var tpl = d.querySelector('template[data-lb-icons]');
        var svg = tpl ? [].map.call(tpl.content.children, function (n) { return n.outerHTML; }) : ['×', '‹', '›'];
        box = d.createElement('div');
        box.className = 'lb';
        box.hidden = true;
        box.setAttribute('role', 'dialog');
        box.setAttribute('aria-modal', 'true');
        box.setAttribute('aria-label', 'Photo viewer');
        box.innerHTML = '<div class="lb-bar"><span class="lb-count" aria-live="polite"></span>'
            + '<button type="button" class="lb-btn lb-close" aria-label="Close">' + svg[0] + '</button></div>'
            + '<div class="lb-stage"><img class="lb-img" alt="">'
            + '<button type="button" class="lb-btn lb-prev" aria-label="Previous photo">' + svg[1] + '</button>'
            + '<button type="button" class="lb-btn lb-next" aria-label="Next photo">' + svg[2] + '</button></div>'
            + '<p class="lb-caption"></p>';
        d.body.appendChild(box);
        img = box.querySelector('.lb-img');
        cap = box.querySelector('.lb-caption');
        count = box.querySelector('.lb-count');
        img.addEventListener('load', function () { img.classList.remove('is-loading'); });
        box.addEventListener('click', function (e) {
            if (e.target.closest('.lb-close') || e.target === box || e.target.classList.contains('lb-stage')) close();
            else if (e.target.closest('.lb-prev')) show(index - 1);
            else if (e.target.closest('.lb-next')) show(index + 1);
        });
        box.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') close();
            else if (e.key === 'ArrowLeft') show(index - 1);
            else if (e.key === 'ArrowRight') show(index + 1);
            else if (e.key === 'Tab') { // keep focus inside
                var f = box.querySelectorAll('button'), first = f[0], last = f[f.length - 1];
                if (e.shiftKey && d.activeElement === first) { e.preventDefault(); last.focus(); }
                else if (!e.shiftKey && d.activeElement === last) { e.preventDefault(); first.focus(); }
            }
        });
        box.addEventListener('pointerdown', function (e) { startX = e.clientX; });
        box.addEventListener('pointerup', function (e) {
            if (startX !== null && Math.abs(e.clientX - startX) > 50) show(index + (e.clientX < startX ? 1 : -1));
            startX = null;
        });
    }

    function show(i) {
        index = (i + items.length) % items.length;
        var a = items[index], thumb = a.querySelector('img');
        img.classList.add('is-loading');
        img.src = a.getAttribute('href');
        img.alt = (thumb && thumb.alt) || '';
        cap.textContent = a.getAttribute('data-caption') || '';
        count.textContent = (index + 1) + ' / ' + items.length;
        var multi = items.length > 1;
        box.querySelector('.lb-prev').hidden = !multi;
        box.querySelector('.lb-next').hidden = !multi;
    }

    function close() {
        box.hidden = true;
        d.documentElement.style.overflow = '';
        img.removeAttribute('src');
        if (opener) opener.focus();
    }

    d.addEventListener('click', function (e) {
        var a = e.target.closest('[data-lightbox]');
        if (!a || e.ctrlKey || e.metaKey || e.shiftKey) return;
        e.preventDefault();
        if (!box) build();
        items = [].slice.call(d.querySelectorAll('[data-lightbox="' + a.getAttribute('data-lightbox') + '"]'));
        opener = a;
        box.hidden = false;
        d.documentElement.style.overflow = 'hidden';
        show(items.indexOf(a));
        box.querySelector('.lb-close').focus();
    });
})();
