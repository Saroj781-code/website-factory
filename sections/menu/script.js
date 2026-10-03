// Menu category tabs ([data-menu-tabs]): one category visible at a time. All categories are in
// the HTML; the others carry the `hidden` attribute until their button is pressed.
(function () {
    [].forEach.call(document.querySelectorAll('[data-menu-tabs]'), function (bar) {
        var tabs = [].slice.call(bar.querySelectorAll('[role="tab"]'));
        if (!tabs.length) return;

        function show(tab, focus) {
            tabs.forEach(function (t) {
                var on = t === tab;
                t.setAttribute('aria-selected', on ? 'true' : 'false');
                t.tabIndex = on ? 0 : -1;
                var panel = document.getElementById(t.getAttribute('aria-controls'));
                if (panel) panel.hidden = !on;
            });
            if (focus) tab.focus();
            // Keep the chosen button visible in the scrolling row (phones).
            bar.scrollLeft = tab.offsetLeft - (bar.clientWidth - tab.offsetWidth) / 2;
        }

        bar.addEventListener('click', function (ev) {
            var tab = ev.target.closest ? ev.target.closest('[role="tab"]') : null;
            if (!tab) return;
            show(tab);
            // The new list starts right under the buttons, also after a long previous category.
            if (bar.getBoundingClientRect().top < 0) bar.scrollIntoView({block: 'start'});
        });

        bar.addEventListener('keydown', function (ev) {
            var i = tabs.indexOf(document.activeElement);
            if (i < 0) return;
            var next = {ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: tabs.length - 1}[ev.key];
            if (next === undefined) return;
            ev.preventDefault();
            show(tabs[(next + tabs.length) % tabs.length], true);
        });

        // A link to a category (#menu-soup) opens it.
        function fromHash() {
            var id = decodeURIComponent(location.hash.slice(1));
            var tab = tabs.filter(function (t) { return t.getAttribute('aria-controls') === id; })[0];
            if (tab) show(tab);
        }
        fromHash();
        window.addEventListener('hashchange', fromHash);
    });
})();
