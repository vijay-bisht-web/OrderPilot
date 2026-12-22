/*
 * One date picker for the whole app (replaces the browser's own, which cannot be typed into and looks different everywhere).
 *  - Click the box or the calendar icon: a calendar opens with a typing box above it.
 *  - Type "22-12-2026", "22/12/26", "221226", "1 nov" or "1 nov 2025": the calendar follows what you type.
 *  - Pick a day, or choose month and year from the two dropdowns.
 * The form still receives a normal yyyy-mm-dd value, so nothing on the server changes.
 */
(function () {
    'use strict';

    var MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    var SHORT = MONTHS.map(function (name) { return name.slice(0, 3).toLowerCase(); });
    var DAYS = ['Mo', 'Tu', 'We', 'Th', 'Fr', 'Sa', 'Su'];
    var ICON = '<svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>';
    var COMMIT_AFTER = 700;

    function pad(n) { return (n < 10 ? '0' : '') + n; }
    function toIso(y, m, d) { return y + '-' + pad(m) + '-' + pad(d); }
    function toText(iso) { if (!iso) { return ''; } var p = iso.split('-'); return p[2] + '-' + p[1] + '-' + p[0]; }
    function isReal(y, m, d) { var date = new Date(y, m - 1, d); return date.getFullYear() === y && date.getMonth() === m - 1 && date.getDate() === d; }
    function today() { var n = new Date(); return toIso(n.getFullYear(), n.getMonth() + 1, n.getDate()); }

    /** Understands what people type. Returns {empty} | {bad} | {d, m, y, yearGiven, ok}. */
    function parse(raw) {
        var t = String(raw).trim().toLowerCase();
        if (t === '') { return { empty: true }; }

        var out = { d: null, m: null, y: null, yearGiven: false, partialYear: false };
        var currentYear = new Date().getFullYear();
        var parts;

        function year(s) {
            if (s.length === 4) { out.y = parseInt(s, 10); out.yearGiven = true; }
            else if (s.length === 2) { out.y = 2000 + parseInt(s, 10); }
            else { out.partialYear = true; }
        }

        var alpha = t.match(/[a-z]+/);

        if (alpha) {
            var index = alpha[0].length >= 3 ? SHORT.indexOf(alpha[0].slice(0, 3)) : -1;
            if (index < 0) { return { bad: true }; }
            out.m = index + 1;
            parts = t.replace(alpha[0], ' ').match(/\d+/g) || [];
            if (parts[0]) { out.d = parseInt(parts[0], 10); }
            if (parts[1]) { year(parts[1]); }
        } else {
            if (/[^0-9\s\-\/.,]/.test(t)) { return { bad: true }; }
            parts = t.split(/[\s\-\/.,]+/).filter(Boolean);

            if (parts.length === 1 && parts[0].length > 2) {      // typed without separators: 221226, 22122026
                var s = parts[0];
                parts = s.length === 3 || s.length === 4 ? [s.slice(0, 2), s.slice(2)] : [s.slice(0, 2), s.slice(2, 4), s.slice(4)];
            }

            if (parts[0]) { out.d = parseInt(parts[0], 10); }
            if (parts[1]) { out.m = parseInt(parts[1], 10); }
            if (parts[2]) { year(parts[2]); }
        }

        if (out.m !== null && (out.m < 1 || out.m > 12)) { out.m = null; }

        var y = out.y !== null ? out.y : currentYear;
        out.y = y;
        out.ok = out.d !== null && out.m !== null && !out.partialYear && y >= 1000 && isReal(y, out.m, out.d);

        return out;
    }

    // ---- the one shared popup -------------------------------------------------
    var pop = null, typeBox, monthSel, yearSel, grid, active = null;

    function buildPopup() {
        pop = document.createElement('div');
        pop.className = 'dp-pop';
        pop.hidden = true;
        pop.setAttribute('role', 'dialog');
        pop.setAttribute('aria-label', 'Choose a date');
        pop.innerHTML =
            '<input type="text" class="dp-type form-control form-control-sm" placeholder="Type a date: 22-12-2026 or 1 nov 2025" autocomplete="off" aria-label="Type a date" data-dp-text>' +
            '<div class="dp-head">' +
                '<button type="button" class="dp-nav" data-nav="-1" aria-label="Previous month">&#8249;</button>' +
                '<select class="dp-month" aria-label="Month"></select>' +
                '<select class="dp-year" aria-label="Year"></select>' +
                '<button type="button" class="dp-nav" data-nav="1" aria-label="Next month">&#8250;</button>' +
            '</div>' +
            '<div class="dp-week">' + DAYS.map(function (d) { return '<span>' + d + '</span>'; }).join('') + '</div>' +
            '<div class="dp-grid"></div>' +
            '<div class="dp-foot"><button type="button" class="btn btn-sm btn-outline-secondary" data-act="today">Today</button>' +
            '<button type="button" class="btn btn-sm btn-outline-secondary" data-act="clear">Clear</button></div>';

        document.body.appendChild(pop);
        typeBox = pop.querySelector('.dp-type');
        monthSel = pop.querySelector('.dp-month');
        yearSel = pop.querySelector('.dp-year');
        grid = pop.querySelector('.dp-grid');

        monthSel.innerHTML = MONTHS.map(function (name, i) { return '<option value="' + (i + 1) + '">' + name + '</option>'; }).join('');

        // Clicks inside the popup must not reach the page: a Bootstrap dropdown around the date box would close under your finger
        pop.addEventListener('click', function (event) { event.stopPropagation(); });

        pop.addEventListener('mousedown', function (event) {
            // keep focus in the typing box while clicking around, but let the dropdowns work
            if (!event.target.closest('select, input')) { event.preventDefault(); }
        });

        pop.querySelector('.dp-head').addEventListener('click', function (event) {
            var nav = event.target.closest('[data-nav]');
            if (!nav || !active) { return; }
            var step = parseInt(nav.getAttribute('data-nav'), 10);
            var m = active.view.m + step, y = active.view.y;
            if (m < 1) { m = 12; y--; } else if (m > 12) { m = 1; y++; }
            active.view = { y: y, m: m };
            render();
        });

        monthSel.addEventListener('change', function () { if (active) { active.view.m = parseInt(monthSel.value, 10); render(); } });
        yearSel.addEventListener('change', function () { if (active) { active.view.y = parseInt(yearSel.value, 10); render(); } });

        grid.addEventListener('click', function (event) {
            var cell = event.target.closest('[data-iso]');
            if (cell && !cell.disabled && active) { commit(active, cell.getAttribute('data-iso')); close(); }
        });

        pop.querySelector('.dp-foot').addEventListener('click', function (event) {
            var act = event.target.closest('[data-act]');
            if (!act || !active) { return; }
            if (act.getAttribute('data-act') === 'today') {
                var now = today();
                if (inRange(active, now)) { commit(active, now); close(); }
            } else {
                commit(active, '');
                close();
            }
        });

        typeBox.addEventListener('input', function () { if (active) { active.text.value = typeBox.value; typed(active); } });
        typeBox.addEventListener('keydown', function (event) { if (active) { keys(event, active); } });
    }

    function inRange(inst, iso) {
        return (!inst.min || iso >= inst.min) && (!inst.max || iso <= inst.max);
    }

    function render() {
        var inst = active;
        if (!inst) { return; }

        var y = inst.view.y, m = inst.view.m;
        var first = new Date(y, m - 1, 1);
        var lead = (first.getDay() + 6) % 7;                 // Monday first
        var start = new Date(y, m - 1, 1 - lead);
        var now = today();
        var html = '';

        for (var i = 0; i < 42; i++) {
            var day = new Date(start.getFullYear(), start.getMonth(), start.getDate() + i);
            var iso = toIso(day.getFullYear(), day.getMonth() + 1, day.getDate());
            var cls = 'dp-day';

            if (day.getMonth() !== m - 1) { cls += ' dp-out'; }
            if (iso === now) { cls += ' dp-today'; }
            if (iso === inst.hidden.value) { cls += ' dp-sel'; }
            if (iso === inst.preview) { cls += ' dp-prev'; }

            html += '<button type="button" class="' + cls + '" data-iso="' + iso + '"' + (inRange(inst, iso) ? '' : ' disabled') + '>' + day.getDate() + '</button>';
        }

        grid.innerHTML = html;
        monthSel.value = String(m);

        var from = inst.min ? parseInt(inst.min.slice(0, 4), 10) : new Date().getFullYear() - 30;
        var to = inst.max ? parseInt(inst.max.slice(0, 4), 10) : new Date().getFullYear() + 10;
        from = Math.min(from, y);
        to = Math.max(to, y);

        var years = '';
        for (var yr = to; yr >= from; yr--) { years += '<option value="' + yr + '">' + yr + '</option>'; }
        yearSel.innerHTML = years;
        yearSel.value = String(y);
    }

    function place(inst) {
        var rect = inst.wrap.getBoundingClientRect();
        var width = pop.offsetWidth || 292;
        var height = pop.offsetHeight || 380;
        var left = rect.left + window.pageXOffset;
        var top = rect.bottom + window.pageYOffset + 6;

        if (rect.left + width > window.innerWidth - 8) { left = Math.max(8, window.innerWidth - width - 8) + window.pageXOffset; }
        if (rect.bottom + height + 12 > window.innerHeight && rect.top > height + 12) { top = rect.top + window.pageYOffset - height - 6; }

        pop.style.left = left + 'px';
        pop.style.top = top + 'px';
    }

    function open(inst) {
        if (!pop) { buildPopup(); }
        if (active && active !== inst) { settle(active); }

        active = inst;
        inst.preview = '';
        var base = inst.hidden.value || today();
        if (!inRange(inst, base)) { base = inst.min || inst.max || base; }
        inst.view = { y: parseInt(base.slice(0, 4), 10), m: parseInt(base.slice(5, 7), 10) };

        typeBox.value = inst.text.value;
        pop.hidden = false;
        render();
        place(inst);
        inst.wrap.classList.add('dp-open');
    }

    function close() {
        if (!pop || pop.hidden) { return; }
        if (active) {
            window.clearTimeout(active.timer);
            active.wrap.classList.remove('dp-open');
        }
        pop.hidden = true;
        active = null;
    }

    /** Writes the chosen day to the real field and tells the page (filters listen for "change"). */
    function commit(inst, iso) {
        window.clearTimeout(inst.timer);
        inst.preview = '';
        inst.wrap.classList.remove('dp-bad');
        inst.text.value = toText(iso);
        if (pop && active === inst) { typeBox.value = inst.text.value; }

        if (inst.hidden.value !== iso) {
            inst.hidden.value = iso;
            inst.hidden.dispatchEvent(new Event('change', { bubbles: true }));
        }

        if (active === inst) { render(); }
    }

    /** What is typed right now: move the calendar, and commit by itself once a full date with a 4-digit year is there. */
    function typed(inst) {
        window.clearTimeout(inst.timer);
        var result = parse(inst.text.value);
        inst.preview = '';
        inst.wrap.classList.toggle('dp-bad', !!result.bad || (result.d !== undefined && result.d !== null && result.m !== null && !result.ok && !result.partialYear));

        if (pop && pop.hidden) { open(inst); }

        if (result.m) {
            inst.view = { y: result.y || inst.view.y, m: result.m };
        }

        if (result.ok) {
            var iso = toIso(result.y, result.m, result.d);

            if (inRange(inst, iso)) {
                inst.preview = iso;
                if (result.yearGiven) { inst.timer = window.setTimeout(function () { commit(inst, iso); }, COMMIT_AFTER); }
            } else {
                inst.wrap.classList.add('dp-bad');
            }
        }

        if (pop && active === inst) { typeBox.value !== inst.text.value && (typeBox.value = inst.text.value); render(); }
    }

    /** Takes whatever is typed as the final answer (Enter, Tab or clicking away); puts the old value back if it makes no sense. */
    function settle(inst) {
        window.clearTimeout(inst.timer);
        var result = parse(inst.text.value);

        if (result.empty) { commit(inst, ''); return false; }

        if (result.ok) {
            var iso = toIso(result.y, result.m, result.d);

            if (inRange(inst, iso)) {
                var changed = inst.hidden.value !== iso;
                commit(inst, iso);
                return changed;
            }
        }

        inst.wrap.classList.remove('dp-bad');
        inst.text.value = toText(inst.hidden.value);
        return false;
    }

    function keys(event, inst) {
        if (event.key === 'Escape') { event.preventDefault(); close(); inst.text.focus(); }
        else if (event.key === 'Enter') {
            var changed = settle(inst);
            close();
            if (changed) { event.preventDefault(); }       // the change already updated the page; do not submit twice
        } else if (event.key === 'Tab') { settle(inst); close(); }
    }

    function enhance(input) {
        if (input.dataset.dp) { return; }
        input.dataset.dp = '1';

        var wrap = document.createElement('div');
        wrap.className = 'dp';

        var text = document.createElement('input');
        text.type = 'text';
        text.className = (input.className + ' dp-text').trim();
        text.placeholder = 'dd-mm-yyyy';
        text.autocomplete = 'off';
        text.value = toText(input.value);
        text.setAttribute('data-dp-text', '');
        ['title', 'aria-label', 'required', 'disabled'].forEach(function (name) {
            if (input.hasAttribute(name)) { text.setAttribute(name, input.getAttribute(name)); }
        });
        if (input.id) { text.id = input.id; input.removeAttribute('id'); }

        var button = document.createElement('button');
        button.type = 'button';
        button.className = 'dp-btn';
        button.setAttribute('aria-label', 'Open calendar');
        button.innerHTML = ICON;

        var inst = {
            wrap: wrap, text: text, hidden: input, preview: '', timer: null, view: { y: 2000, m: 1 },
            min: input.getAttribute('min') || '', max: input.getAttribute('max') || ''
        };

        input.parentNode.insertBefore(wrap, input);
        wrap.appendChild(text);
        wrap.appendChild(button);
        wrap.appendChild(input);
        input.classList.add('dp-value');
        input.removeAttribute('required');
        input.type = 'hidden';

        text.addEventListener('click', function () { if (active !== inst) { open(inst); } });
        button.addEventListener('click', function () { if (active === inst) { close(); } else { open(inst); text.focus(); } });
        text.addEventListener('input', function () { typed(inst); });
        text.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowDown' && active !== inst) { event.preventDefault(); open(inst); return; }
            keys(event, inst);
        });
    }

    document.addEventListener('mousedown', function (event) {
        if (!active) { return; }
        if (pop.contains(event.target) || active.wrap.contains(event.target)) { return; }
        var inst = active;
        settle(inst);
        close();
    }, true);

    window.addEventListener('resize', close);

    Array.prototype.forEach.call(document.querySelectorAll('input[type="date"]'), enhance);
}());
