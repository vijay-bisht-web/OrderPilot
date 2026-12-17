/**
 * Inventory page behaviour:
 *  - the - / + buttons and typing change a number on the page only; one "Save changes" sends everything
 *  - selecting rows (or "all matching this filter") opens the bulk bar: add, remove or set
 *  - the History button shows the stock ledger of a variant
 * Nothing is saved until a button is pressed, and leaving the page with unsaved edits asks first.
 */
(function () {
    'use strict';

    var table = document.getElementById('invTable');
    if (!table) { return; }

    var low = parseInt(table.getAttribute('data-low'), 10) || 5;
    var rows = Array.prototype.slice.call(table.querySelectorAll('tr.inv-row'));
    var dock = document.getElementById('dock');
    var dockSave = document.getElementById('dockSave');
    var dockSelect = document.getElementById('dockSelect');
    var leaving = false;
    var scopeAll = false;

    var labels = { in: 'In stock', low: 'Low stock', out: 'Out of stock' };
    function stateOf(n) { return n <= 0 ? 'out' : (n <= low ? 'low' : 'in'); }
    function valueOf(row) {
        var raw = row.querySelector('.stock-input').value.trim();
        return /^\d+$/.test(raw) ? parseInt(raw, 10) : NaN;
    }

    // ---- editing -------------------------------------------------------------------------------
    function refresh(row) {
        var orig = parseInt(row.getAttribute('data-orig'), 10);
        var origShown = Math.max(0, orig);
        var v = valueOf(row);
        var bad = isNaN(v) || v > 9999999;
        var changed = !bad && v !== origShown;

        row.classList.toggle('dirty', changed);
        row.classList.toggle('invalid', bad);

        var delta = row.querySelector('.delta');
        delta.textContent = changed ? (v - origShown > 0 ? '+' : '') + (v - origShown) : '';
        delta.className = 'delta' + (changed ? (v > origShown ? ' up' : ' down') : '');

        if (!bad) {   // live preview of the status badge
            var badge = row.querySelector('.stock-badge');
            var s = stateOf(v);
            badge.className = 'stock-badge ' + s;
            badge.textContent = labels[s];
        }
        updateDock();
    }

    function dirtyRows() { return rows.filter(function (r) { return r.classList.contains('dirty'); }); }
    function invalidRows() { return rows.filter(function (r) { return r.classList.contains('invalid'); }); }

    function updateDock() {
        var n = dirtyRows().length;
        var invalid = invalidRows().length;
        dockSave.hidden = !(n || invalid);
        document.getElementById('chgCount').textContent = n;
        document.getElementById('chgPlural').textContent = n === 1 ? '' : 's';
        document.getElementById('chgWarn').hidden = !invalid;
        document.getElementById('saveBtn').disabled = !!invalid || !n;
        syncDock();
    }

    function syncDock() { dock.classList.toggle('show', !dockSave.hidden || !dockSelect.hidden); }

    table.addEventListener('input', function (e) {
        if (e.target.classList.contains('stock-input')) { refresh(e.target.closest('tr')); }
    });
    table.addEventListener('click', function (e) {
        var step = e.target.closest('.step');
        if (!step) { return; }
        var row = step.closest('tr');
        var input = row.querySelector('.stock-input');
        var current = valueOf(row);
        current = isNaN(current) ? 0 : current;
        var by = parseInt(step.getAttribute('data-step'), 10) * (e.shiftKey ? 10 : 1);   // Shift = 10 at a time
        input.value = Math.max(0, current + by);
        refresh(row);
        input.focus();
    });
    table.addEventListener('keydown', function (e) {
        if (e.key === 'Enter' && e.target.classList.contains('stock-input')) { e.preventDefault(); e.target.blur(); }
    });

    document.getElementById('discardBtn').addEventListener('click', function () {
        rows.forEach(function (row) {
            row.querySelector('.stock-input').value = Math.max(0, parseInt(row.getAttribute('data-orig'), 10));
            refresh(row);
        });
    });

    document.getElementById('saveBtn').addEventListener('click', function () {
        var changes = {};
        dirtyRows().forEach(function (row) {
            changes[row.getAttribute('data-id')] = { from: parseInt(row.getAttribute('data-orig'), 10), to: valueOf(row) };
        });
        if (!Object.keys(changes).length) { return; }
        document.getElementById('changesField').value = JSON.stringify(changes);
        leaving = true;
        document.getElementById('saveForm').requestSubmit();
    });

    window.addEventListener('beforeunload', function (e) {
        if (!leaving && dirtyRows().length) { e.preventDefault(); e.returnValue = ''; }
    });

    // ---- selecting rows + bulk bar -------------------------------------------------------------------
    var checkAll = document.getElementById('checkAll');
    var banner = document.getElementById('selectAllBanner');
    var totalMatching = parseInt((document.getElementById('selectAllMatching') || {}).textContent.replace(/\D/g, ''), 10) || rows.length;

    function checked() { return rows.filter(function (r) { return r.querySelector('.row-check').checked; }); }

    function updateSelection() {
        var picked = checked();
        rows.forEach(function (r) { r.classList.toggle('picked', r.querySelector('.row-check').checked); });
        checkAll.checked = rows.length > 0 && picked.length === rows.length;
        checkAll.indeterminate = picked.length > 0 && picked.length < rows.length;

        if (!checkAll.checked) { scopeAll = false; }
        var offer = checkAll.checked && totalMatching > rows.length;
        banner.hidden = !offer;
        if (offer) {
            document.getElementById('selectAllText').textContent = scopeAll
                ? 'All ' + totalMatching.toLocaleString('en-IN') + ' variants matching this filter are selected.'
                : 'All ' + rows.length + ' on this page are selected.';
            document.getElementById('selectAllMatching').hidden = scopeAll;
        }

        var count = scopeAll ? totalMatching : picked.length;
        document.getElementById('selCount').textContent = count.toLocaleString('en-IN');
        dockSelect.hidden = count === 0;
        document.getElementById('scopeField').value = scopeAll ? 'filter' : 'ids';
        document.getElementById('idsField').value = picked.map(function (r) { return r.getAttribute('data-id'); }).join(',');
        updateBulkConfirm();
        syncDock();
    }

    function updateBulkConfirm() {
        var form = document.getElementById('bulkForm');
        var mode = (document.querySelector('input[name="mode"]:checked') || {}).value;
        var qty = document.getElementById('bulkQty').value;
        var count = document.getElementById('selCount').textContent;
        var verb = { add: 'Add ' + qty + ' to', remove: 'Remove ' + qty + ' from', set: 'Set stock to ' + qty + ' for' }[mode];
        form.setAttribute('data-confirm', verb + ' ' + count + ' variant(s)? You can undo this right after.');
    }

    checkAll.addEventListener('change', function () {
        rows.forEach(function (r) { r.querySelector('.row-check').checked = checkAll.checked; });
        updateSelection();
    });
    table.addEventListener('change', function (e) { if (e.target.classList.contains('row-check')) { updateSelection(); } });
    document.getElementById('selectAllMatching').addEventListener('click', function () { scopeAll = true; updateSelection(); });
    document.getElementById('selClear').addEventListener('click', function () {
        rows.forEach(function (r) { r.querySelector('.row-check').checked = false; });
        scopeAll = false;
        updateSelection();
    });
    dockSelect.addEventListener('input', updateBulkConfirm);
    dockSelect.addEventListener('change', updateBulkConfirm);

    document.getElementById('bulkForm').addEventListener('submit', function (e) {
        var mode = (document.querySelector('input[name="mode"]:checked') || {}).value;
        var qty = document.getElementById('bulkQty');
        if (!/^\d+$/.test(qty.value) || (mode !== 'set' && parseInt(qty.value, 10) < 1)) {
            e.preventDefault();
            e.stopImmediatePropagation();
            qty.classList.add('is-invalid');
            qty.focus();
            return;
        }
        qty.classList.remove('is-invalid');
        leaving = true;
    }, true);

    // ---- history popup -----------------------------------------------------------------------------------
    var modalEl = document.getElementById('historyModal');
    var modal = null;
    table.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-history]');
        if (!btn) { return; }
        var body = document.getElementById('historyBody');
        body.textContent = '';
        document.getElementById('historySub').textContent = 'Loading...';
        modal = modal || new window.bootstrap.Modal(modalEl);
        modal.show();

        fetch('/inventory/history?id=' + encodeURIComponent(btn.getAttribute('data-history')), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (data) {
                var v = data.variant;
                document.getElementById('historySub').textContent = v.name + ' · ' + v.sku + (v.size ? ' · ' + v.size : '') + (v.colour ? ' · ' + v.colour : '') + ' · now ' + v.stock;
                if (!data.moves.length) {
                    var empty = body.insertRow().insertCell();
                    empty.colSpan = 4; empty.className = 'text-center text-muted py-4'; empty.textContent = 'No stock changes recorded yet.';
                    return;
                }
                data.moves.forEach(function (m) {
                    var tr = body.insertRow();
                    if (m.undone) { tr.className = 'undone'; }
                    tr.insertCell().textContent = m.at;
                    var change = tr.insertCell();
                    change.textContent = (m.change > 0 ? '+' : '') + m.change;
                    change.className = 'tnum fw-semibold ' + (m.change > 0 ? 'text-up' : 'text-down');
                    tr.insertCell().textContent = m.after;
                    var why = tr.insertCell();
                    why.textContent = m.reason + (m.order ? ' ' + m.order : '') + (m.note ? ' · ' + m.note : '') + (m.undone ? ' (undone)' : '');
                });
            })
            .catch(function () { document.getElementById('historySub').textContent = 'Could not load the history. Refresh and try again.'; });
    });

    updateSelection();
})();
