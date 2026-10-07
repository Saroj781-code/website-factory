/* Prospects: tick-all + counter in the table, drag between stages on the board. */
(function () {
    'use strict';

    // ---- table: bulk selection
    var form = document.getElementById('bulkForm');
    if (form) {
        var all = form.querySelector('[data-bulk-all]');
        var count = form.querySelector('[data-bulk-count]');
        var boxes = function () { return form.querySelectorAll('input[name="ids[]"]'); };
        var refresh = function () {
            var n = [].filter.call(boxes(), function (b) { return b.checked; }).length;
            count.textContent = n ? n + ' ticked' : '';
        };
        if (all) {
            all.addEventListener('change', function () {
                boxes().forEach(function (b) { b.checked = all.checked; });
                refresh();
            });
        }
        form.addEventListener('change', function (ev) { if (ev.target.name === 'ids[]') refresh(); });
        form.addEventListener('submit', function (ev) {
            var what = form.elements['do'].value;
            var n = [].filter.call(boxes(), function (b) { return b.checked; }).length;
            if (!what || !n) { return; } // the server says what is missing
            if (what === 'delete' && !window.confirm('Delete ' + n + ' prospect(s)? This cannot be undone.')) { ev.preventDefault(); }
            if (what === 'stage:dnc' && !window.confirm('Mark ' + n + ' prospect(s) as “Do not contact”? No demo or pitch will ever be made for them.')) { ev.preventDefault(); }
        });
    }

    // ---- board: drag a card to another stage
    var board = document.querySelector('[data-board]');
    if (board && window.Sortable) {
        var toast = function (text) {
            var el = document.createElement('div');
            el.className = 'alert alert-danger shadow-sm wf-toast';
            el.textContent = text;
            document.body.appendChild(el);
            setTimeout(function () { el.remove(); }, 5000);
        };
        var recount = function () {
            board.querySelectorAll('.wf-board-col').forEach(function (col) {
                var shown = col.querySelectorAll('.wf-board-card').length;
                var badge = col.querySelector('[data-col-count]');
                badge.textContent = Math.max(shown, parseInt(badge.dataset.total || badge.textContent, 10) + (parseInt(badge.dataset.delta || '0', 10)));
            });
        };
        board.querySelectorAll('[data-col-count]').forEach(function (b) { b.dataset.total = b.textContent; b.dataset.delta = '0'; });
        board.querySelectorAll('[data-stage]').forEach(function (list) {
            Sortable.create(list, {
                group: 'prospects', animation: 150, sort: false,
                onAdd: function (ev) {
                    var body = new FormData();
                    body.append('_csrf', board.dataset.csrf);
                    body.append('action', 'move');
                    body.append('id', ev.item.dataset.id);
                    body.append('stage', list.dataset.stage);
                    var from = ev.from.closest('.wf-board-col').querySelector('[data-col-count]');
                    var to = list.closest('.wf-board-col').querySelector('[data-col-count]');
                    fetch(board.dataset.url, {method: 'POST', body: body, credentials: 'same-origin'})
                        .then(function (r) { return r.json(); })
                        .then(function (json) {
                            if (!json.ok) { throw new Error(json.error || 'Could not move it.'); }
                            from.dataset.delta = String(parseInt(from.dataset.delta, 10) - 1);
                            to.dataset.delta = String(parseInt(to.dataset.delta, 10) + 1);
                            recount();
                        })
                        .catch(function (err) {
                            ev.from.insertBefore(ev.item, ev.from.children[ev.oldIndex] || null); // put it back
                            toast(err.message || 'Could not move it. Reload the page.');
                        });
                }
            });
        });
    }
})();
