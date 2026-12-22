/*
 * Shipments: a live "N selected" counter, "Select all" across every page of the current filter, and label printing.
 * "All pages" is remembered while you move between pages with the same filters.
 */
(function () {
    'use strict';

    var bar = document.getElementById('selBar');
    if (!bar) { return; }

    var total = parseInt(bar.getAttribute('data-total'), 10) || 0;
    var labelMax = parseInt(bar.getAttribute('data-labelmax'), 10) || 200;
    var count = document.getElementById('selCount');
    var selAll = document.getElementById('selAll');
    var clear = document.getElementById('selClear');
    var head = document.getElementById('pickAll');
    var boxes = function () { return Array.prototype.slice.call(document.querySelectorAll('.pick')); };

    // Same filters = same selection. Page number and page size do not count.
    var params = new URLSearchParams(location.search);
    params.delete('page');
    params.delete('per');
    var signature = params.toString();
    var key = 'op_ship_all';
    var allPages = false;

    try { allPages = sessionStorage.getItem(key) === signature; } catch (error) { /* ignore */ }

    function remember() {
        try {
            if (allPages) { sessionStorage.setItem(key, signature); } else { sessionStorage.removeItem(key); }
        } catch (error) { /* ignore */ }
    }

    function refresh() {
        var ticked = boxes().filter(function (box) { return box.checked; }).length;
        var shown = allPages ? total : ticked;

        count.textContent = shown.toLocaleString('en-IN');
        bar.classList.toggle('show', shown > 0);    // the little popup only exists while something is ticked
        selAll.hidden = allPages || total === 0 || total === ticked;

        if (head) { head.checked = ticked > 0 && ticked === boxes().length; head.indeterminate = ticked > 0 && ticked < boxes().length && !allPages; }
    }

    if (allPages) { boxes().forEach(function (box) { box.checked = true; }); if (head) { head.checked = true; } }

    document.addEventListener('change', function (event) {
        var target = event.target;

        if (target.classList && (target.classList.contains('pick') || target.id === 'pickAll')) {
            // The top checkbox ticks or unticks this page
            if (target.id === 'pickAll') { boxes().forEach(function (box) { box.checked = target.checked; }); }

            // Changing a tick by hand means "just these", not "everything"
            allPages = false;
            remember();
            refresh();
        }
    });

    selAll.addEventListener('click', function () {
        boxes().forEach(function (box) { box.checked = true; });
        allPages = true;
        remember();
        refresh();
    });

    clear.addEventListener('click', function () {
        boxes().forEach(function (box) { box.checked = false; });
        allPages = false;
        remember();
        refresh();
    });

    document.addEventListener('click', function (event) {
        if (!event.target.closest('[data-print-labels]')) { return; }

        if (allPages) {
            if (total > labelMax && !window.confirm('Labels print ' + labelMax + ' at a time. Print the first ' + labelMax + ' of ' + total + '?')) { return; }

            var query = new URLSearchParams(signature);
            query.set('all', '1');
            window.open('/shipments/label?' + query.toString(), '_blank');
            return;
        }

        var ids = boxes().filter(function (box) { return box.checked; }).map(function (box) { return box.value; });

        if (!ids.length) { window.alert('Tick at least one shipment, or press Select all.'); return; }
        if (ids.length > labelMax) { ids = ids.slice(0, labelMax); }

        window.open('/shipments/label?ids=' + ids.join(','), '_blank');
    });

    refresh();

    // After pressing Track the page reloads to the same row: show the result as a small note instead of at the top of the page
    if (/^#s\d+$/.test(location.hash)) {
        var note = document.querySelector('main > .alert');

        if (note) {
            var text = note.textContent.trim();
            note.remove();

            var box = document.createElement('div');
            box.className = 'sync-toast show';
            box.setAttribute('role', 'status');
            box.textContent = text;
            document.body.appendChild(box);
            window.setTimeout(function () { box.remove(); }, 9000);
        }
    }
}());
