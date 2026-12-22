/*
 * Tick any row box on Orders or RTO and a small popup appears: how many are ticked, Select all, Clear, and the page's main action.
 * (Shipments has its own version of this in shipments.js, with "all pages"; Inventory has its own bulk bar.)
 */
(function () {
    'use strict';

    if (document.getElementById('selBar')) { return; }

    var selector = 'main input.pick, main input[name="ids[]"]';
    var boxes = function () { return Array.prototype.slice.call(document.querySelectorAll(selector)).filter(function (box) { return !box.disabled; }); };
    if (!boxes().length) { return; }

    var action = document.querySelector('[data-sel-action]');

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
        go.addEventListener('click', function () { action.click(); });
    }

    document.body.appendChild(pop);

    function refresh() {
        var list = boxes();
        var ticked = list.filter(function (box) { return box.checked; }).length;

        count.textContent = ticked.toLocaleString('en-IN');
        all.textContent = 'Select all ' + list.length.toLocaleString('en-IN');
        all.hidden = ticked === list.length;
        pop.classList.toggle('show', ticked > 0);
    }

    function later() { window.setTimeout(refresh, 0); }   // let the page's own "tick all" box finish first

    document.addEventListener('change', function (event) {
        var target = event.target;
        if (target.matches && (target.matches(selector) || target.hasAttribute('data-toggle-all'))) { later(); }
    });

    all.addEventListener('click', function () { boxes().forEach(function (box) { box.checked = true; }); refresh(); });
    pop.querySelector('[data-clear]').addEventListener('click', function () {
        boxes().forEach(function (box) { box.checked = false; });
        Array.prototype.forEach.call(document.querySelectorAll('main input[data-toggle-all]'), function (box) { box.checked = false; });
        refresh();
    });

    refresh();
}());
