/* Before / after: the range input drives the split position. */
(function () {
    'use strict';
    [].forEach.call(document.querySelectorAll('[data-ba]'), function (frame) {
        var range = frame.querySelector('.ba-range');
        if (!range) return;
        var set = function () { frame.style.setProperty('--pos', range.value + '%'); };
        range.addEventListener('input', set);
        set();
    });
})();
