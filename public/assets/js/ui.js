/**
 * OrderPilot interface behaviour. Small on purpose: everything still works if this file fails to load.
 *  1. Staggered entrance order for cards and tables
 *  2. Numbers count up once on the dashboard
 *  3. Progress bar + "busy" button, so every click gets an answer at once and forms can't be sent twice
 *  4. Mobile menu, top bar shadow, popups that grow from the button that opened them
 */
(function () {
    'use strict';

    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var body = document.body;

    // 0. Wide tables scroll sideways inside their own box on small screens, not the whole page
    if (window.innerWidth < 992) {
        document.querySelectorAll('.content table.table').forEach(function (table) {
            if (table.closest('.table-responsive, .modal, [id^="invoice"], td') || !table.parentElement) { return; }
            if (table.offsetWidth <= table.parentElement.clientWidth + 1) { return; }
            var wrap = document.createElement('div');
            wrap.className = 'table-responsive';
            table.parentElement.insertBefore(wrap, table);
            wrap.appendChild(table);
        });
    }

    // 1. Stagger -----------------------------------------------------------
    var items = document.querySelectorAll('.content .card, .content > .table, .content .table-responsive, .content .stat');
    var index = 0;
    items.forEach(function (el) {
        if (el.closest('.modal, .dropdown-menu')) { return; }
        el.classList.add('rise');
        el.style.setProperty('--i', Math.min(index, 9));   // capped: the last card never waits long
        index++;
    });

    // 2. Count up ----------------------------------------------------------
    var money = new Intl.NumberFormat('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    var whole = new Intl.NumberFormat('en-IN');
    document.querySelectorAll('[data-count]').forEach(function (el) {
        var target = parseFloat(el.dataset.count);
        var isMoney = el.hasAttribute('data-money');
        var format = function (n) { return (isMoney ? '₹' + money.format(n) : whole.format(Math.round(n))); };
        if (reduce || !isFinite(target) || target === 0) { el.textContent = format(target || 0); return; }
        var start = null, duration = 650;
        function frame(t) {
            if (start === null) { start = t; }
            var p = Math.min((t - start) / duration, 1);
            var eased = 1 - Math.pow(1 - p, 4);            // slow out
            el.textContent = format(target * eased);
            if (p < 1) { requestAnimationFrame(frame); } else { el.textContent = format(target); }
        }
        requestAnimationFrame(frame);
    });

    // 3. Instant feedback --------------------------------------------------
    var bar = document.getElementById('progress');
    function startProgress() {
        if (!bar) { return; }
        bar.className = '';
        void bar.offsetWidth;
        bar.className = 'run';
    }
    function endProgress() {
        if (!bar) { return; }
        bar.className = 'done';
    }

    document.addEventListener('click', function (e) {
        var a = e.target.closest && e.target.closest('a[href]');
        if (!a || e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) { return; }
        if (a.target && a.target !== '_self') { return; }
        if (a.hasAttribute('download') || a.hasAttribute('data-bs-toggle')) { return; }
        var url = new URL(a.href, location.href);
        if (url.origin !== location.origin || (url.pathname === location.pathname && url.search === location.search)) { return; }
        if (/\/(export|template|remittance-template|label)/.test(url.pathname)) { return; }   // downloads stay on the page
        startProgress();
        if (body.classList.contains('nav-open')) { body.classList.remove('nav-open'); }
    });

    document.addEventListener('submit', function (e) {
        var form = e.target;
        if (e.defaultPrevented || form.method.toLowerCase() !== 'post') { return; }
        if (form.dataset.busy) { e.preventDefault(); return; }   // second click on a form already sent
        form.dataset.busy = '1';
        var button = e.submitter || form.querySelector('button:not([type]), button[type=submit]');
        if (button) { button.classList.add('is-busy'); }
        startProgress();
        setTimeout(function () {                                  // safety net, e.g. when the reply is a file download
            delete form.dataset.busy;
            if (button) { button.classList.remove('is-busy'); }
            endProgress();
        }, 12000);
    }, true);

    window.addEventListener('pageshow', function () {            // back button restores the page: reset it
        document.querySelectorAll('form[data-busy]').forEach(function (f) { delete f.dataset.busy; });
        document.querySelectorAll('.btn.is-busy').forEach(function (b) { b.classList.remove('is-busy'); });
        endProgress();
    });

    // 4. Menu, top bar, popups ----------------------------------------------
    var toggle = document.getElementById('menuToggle');
    var scrim = document.getElementById('scrim');
    if (toggle) { toggle.addEventListener('click', function () { body.classList.toggle('nav-open'); }); }
    if (scrim) { scrim.addEventListener('click', function () { body.classList.remove('nav-open'); }); }
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { body.classList.remove('nav-open'); } });

    var topbar = document.querySelector('.topbar');
    if (topbar) {
        var onScroll = function () { topbar.classList.toggle('lifted', window.scrollY > 6); };
        window.addEventListener('scroll', onScroll, { passive: true });
        onScroll();
    }

    document.addEventListener('show.bs.modal', function (e) {    // origin awareness
        var trigger = e.relatedTarget, dialog = e.target.querySelector('.modal-dialog');
        if (!trigger || !dialog) { return; }
        var r = trigger.getBoundingClientRect();
        // The popup is centred and sits 28px below the top, so measure the button against those.
        dialog.style.setProperty('--ox', 'calc(50% + ' + Math.round(r.left + r.width / 2 - window.innerWidth / 2) + 'px)');
        dialog.style.setProperty('--oy', Math.round(r.top + r.height / 2 - 28) + 'px');
    });
})();
