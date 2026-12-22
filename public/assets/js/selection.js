/*
 * Tick any row box on Orders or RTO and a small popup appears: how many are ticked, Select all, Clear, and the page's main action.
 * On Orders, "Select all" covers every page of the current filter (not only the 25 you can see) and the choice follows you from page to page.
 * (Shipments has its own version of this in shipments.js; Inventory has its own bulk bar.)
 */
(function () {
    'use strict';

    if (document.getElementById('selBar')) { return; }

    var selector = 'main input.pick, main input[name="ids[]"]';
    var boxes = function () { return Array.prototype.slice.call(document.querySelectorAll(selector)).filter(function (box) { return !box.disabled; }); };
    if (!boxes().length) { return; }

    var meta = document.getElementById('selMeta');
    var total = meta ? parseInt(meta.getAttribute('data-sel-total'), 10) || 0 : 0;
    var batch = meta ? parseInt(meta.getAttribute('data-sel-batch'), 10) || 50 : 50;
    var action = document.querySelector('[data-sel-action]');

    // Same filters = same selection. Page number and page size do not count.
    var params = new URLSearchParams(location.search);
    params.delete('page');
    params.delete('per');
    var signature = params.toString();
    var key = 'op_sel_all_' + location.pathname;
    var allPages = false;

    try { allPages = total > 0 && sessionStorage.getItem(key) === signature; } catch (error) { /* ignore */ }

    function remember() {
        try {
            if (allPages) { sessionStorage.setItem(key, signature); } else { sessionStorage.removeItem(key); }
        } catch (error) { /* ignore */ }
    }

    var pop = document.createElement('div');
    pop.className = 'sel-pop';
    pop.setAttribute('role', 'status');
    pop.setAttribute('aria-live', 'polite');
    pop.innerHTML = '<span class="sel-count"><strong data-n>0</strong> selected</span>' +
        '<button type="button" class="btn btn-outline-secondary btn-sm" data-all>Select all</button>' +
        '<button type="button" class="btn btn-outline-secondary btn-sm" data-clear>Clear</button>';

    var count = pop.querySelector('[data-n]');
    var all = pop.querySelector('[data-all]');
    var go = null;

    if (action) {
        go = document.createElement('button');
        go.type = 'button';
        go.className = 'btn btn-primary btn-sm';
        go.textContent = action.getAttribute('data-sel-label') || action.textContent.trim();
        go.disabled = action.disabled;
        if (action.title) { go.title = action.title; }
        pop.appendChild(go);

        go.addEventListener('click', function () {
            if (allPages && action.form) {
                var n = Math.min(batch, total);

                if (!window.confirm(go.textContent + ' for the first ' + n + ' of the ' + total.toLocaleString('en-IN') + ' orders in this selection? (' + batch + ' at a time; orders that cannot be shipped are skipped.)')) { return; }

                // tell the server to work from the filter instead of the ticked boxes
                Array.prototype.forEach.call(action.form.querySelectorAll('[data-sel-extra]'), function (field) { field.remove(); });
                var extra = new URLSearchParams(signature);
                extra.set('all', '1');
                extra.forEach(function (value, name) {
                    if (['all', 'q', 'status', 'payment', 'source', 'from', 'to'].indexOf(name) === -1) { return; }
                    var field = document.createElement('input');
                    field.type = 'hidden';
                    field.name = name;
                    field.value = value;
                    field.setAttribute('data-sel-extra', '');
                    action.form.appendChild(field);
                });
            }

            action.click();
        });
    }

    document.body.appendChild(pop);

    function refresh() {
        var list = boxes();
        var ticked = list.filter(function (box) { return box.checked; }).length;
        var everything = total > list.length ? total : list.length;

        count.textContent = (allPages ? total : ticked).toLocaleString('en-IN');
        all.textContent = 'Select all ' + everything.toLocaleString('en-IN');
        all.hidden = allPages || (ticked === list.length && total <= list.length);
        pop.classList.toggle('show', allPages || ticked > 0);
    }

    function later() { window.setTimeout(refresh, 0); }   // let the page's own "tick all" box finish first

    if (allPages) { boxes().forEach(function (box) { box.checked = true; }); }

    document.addEventListener('change', function (event) {
        var target = event.target;

        if (target.matches && (target.matches(selector) || target.hasAttribute('data-toggle-all'))) {
            allPages = false;    // changing ticks by hand means "just these"
            remember();
            later();
        }
    });

    all.addEventListener('click', function () {
        boxes().forEach(function (box) { box.checked = true; });
        Array.prototype.forEach.call(document.querySelectorAll('main input[data-toggle-all]'), function (box) { box.checked = true; });
        allPages = total > boxes().length;
        remember();
        refresh();
    });

    pop.querySelector('[data-clear]').addEventListener('click', function () {
        boxes().forEach(function (box) { box.checked = false; });
        Array.prototype.forEach.call(document.querySelectorAll('main input[data-toggle-all]'), function (box) { box.checked = false; });
        allPages = false;
        remember();
        refresh();
    });

    refresh();
}());
