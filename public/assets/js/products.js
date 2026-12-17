/**
 * Products page: expand a row, edit, watch the SEO counters and flags update as you type,
 * see the Google preview, and save one product without reloading.
 * The limits come from the server (app/Core/Seo.php) through data-seo, so they are never typed twice.
 */
(function () {
    'use strict';

    var root = document.getElementById('productsRoot');
    if (!root) { return; }

    var L = JSON.parse(root.getAttribute('data-seo'));
    var store = root.getAttribute('data-store') || '';
    var domain = root.getAttribute('data-domain') || 'yourstore.com';
    var leaving = false;

    function len(s) { return Array.from(s).length; }

    // Same rules and wording as Seo::check() in PHP
    function check(text, kind) {
        var n = len(text);
        var min = kind === 'title' ? L.titleMin : L.descMin;
        var warn = kind === 'title' ? L.titleWarn : L.descWarn;
        var max = kind === 'title' ? L.titleMax : L.descMax;
        if (n === 0) { return { level: 'empty', n: n, msg: 'No meta ' + kind + ' yet. Search engines will make one up.' }; }
        if (n > max) { return { level: 'over', n: n, msg: 'Over the limit by ' + (n - max) + ' characters (max ' + max + '). Shorten it to save.' }; }
        if (n > warn) { return { level: 'long', n: n, msg: 'Too long: Google will cut it off after ' + warn + ' characters (' + (n - warn) + ' extra).' }; }
        if (n < min) { return { level: 'short', n: n, msg: 'A bit short: aim for ' + min + ' to ' + warn + ' characters.' }; }
        return { level: 'good', n: n, msg: 'Good length.' };
    }

    function cut(text, max) {
        text = text.replace(/<[^>]*>/g, ' ').replace(/\s+/g, ' ').trim();
        if (len(text) <= max) { return text; }
        var short = Array.from(text).slice(0, max - 1).join('');
        var sp = short.lastIndexOf(' ');
        var base = (sp > max * 0.6) ? short.slice(0, sp) : short;
        return base.replace(/[ ,.;:\-]+$/, '') + '…';
    }

    function slug(text) { return text.toLowerCase().trim().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '').slice(0, 200); }

    var icons = { good: 'check', short: 'alert', long: 'alert', over: 'flag', empty: 'alert' };
    var iconPaths = {
        check: '<path d="M22 11.08V12a10 10 0 1 1-5.93-9.14"/><path d="m22 4-10 10.01-3-3.01"/>',
        alert: '<path d="m21.73 18-8-14a2 2 0 0 0-3.46 0l-8 14A2 2 0 0 0 4 21h16a2 2 0 0 0 1.73-3"/><path d="M12 9v4"/><path d="M12 17h.01"/>',
        flag: '<path d="M4 15s1-1 4-1 5 2 8 2 4-1 4-1V3s-1 1-4 1-5-2-8-2-4 1-4 1z"/><path d="M4 22v-7"/>'
    };

    function paintField(box, text, kind) {
        var c = check(text, kind);
        var warn = kind === 'title' ? L.titleWarn : L.descWarn;
        var max = kind === 'title' ? L.titleMax : L.descMax;
        box.className = 'seo-field lv-' + c.level;
        box.querySelector('.seo-count b').textContent = c.n;
        box.querySelector('.seo-bar i').style.width = Math.min(100, c.n / max * 100) + '%';
        box.querySelector('.flag-msg').textContent = c.msg;
        var svg = box.querySelector('.flag-ico svg');
        if (svg) { svg.innerHTML = iconPaths[icons[c.level]]; }
        return c;
    }

    function paint(prod) {
        var f = prod.querySelector('form');
        var title = f.elements.meta_title.value.trim();
        var meta = f.elements.meta_description.value.trim();
        var name = f.elements.name.value.trim();
        var tc = paintField(f.querySelector('[data-kind="title"]'), title, 'title');
        var dc = paintField(f.querySelector('[data-kind="description"]'), meta, 'description');

        // Google preview: what would really be shown
        var shownTitle = title || name || 'Product title';
        var shownDesc = meta || cut(f.elements.description.value, L.descWarn) || 'No description yet.';
        prod.querySelector('.serp-title').textContent = len(shownTitle) > L.titleWarn ? Array.from(shownTitle).slice(0, L.titleWarn - 1).join('').trimEnd() + '…' : shownTitle;
        prod.querySelector('.serp-desc').textContent = len(shownDesc) > L.descWarn ? Array.from(shownDesc).slice(0, L.descWarn - 1).join('').trimEnd() + '…' : shownDesc;
        prod.querySelector('.serp-handle').textContent = f.elements.handle.value.trim() || slug(name) || 'product';
        prod.querySelector('.serp-desc').classList.toggle('placeholder', !meta);

        // checklist + score (25 points each)
        var ok = {
            titleSet: tc.level !== 'empty', titleGood: tc.level === 'good',
            descSet: dc.level !== 'empty', descGood: dc.level === 'good'
        };
        var score = 0;
        Object.keys(ok).forEach(function (k) {
            prod.querySelector('[data-check="' + k + '"]').classList.toggle('ok', ok[k]);
            score += ok[k] ? 25 : 0;
        });
        prod.querySelector('.js-score').textContent = score;

        // saving is blocked only by errors (over the hard limit)
        var blocked = tc.level === 'over' || dc.level === 'over';
        prod.querySelector('.js-save').disabled = blocked;
        prod.classList.toggle('has-error', blocked);
        return { score: score, issues: (tc.level !== 'good' ? 1 : 0) + (dc.level !== 'good' ? 1 : 0) };
    }

    function snapshot(f) { return new URLSearchParams(new FormData(f)).toString(); }

    function setHead(prod, score, issues) {
        var ring = prod.querySelector('.js-ring');
        ring.style.setProperty('--p', score);
        ring.classList.remove('r-hi', 'r-mid', 'r-lo');
        ring.classList.add(score >= 75 ? 'r-hi' : (score >= 50 ? 'r-mid' : 'r-lo'));
        prod.querySelector('.js-ring b').textContent = score;
        var badge = prod.querySelector('.js-issues');
        badge.hidden = !issues;
        badge.querySelector('b').textContent = issues;
    }

    function markDirty(prod) {
        var f = prod.querySelector('form');
        var dirty = snapshot(f) !== prod._saved;
        prod.querySelector('.dirty-dot').hidden = !dirty;
        prod.classList.toggle('dirty', dirty);
        if (dirty) { prod.querySelector('.save-status').textContent = ''; }
    }

    // ---- open / close ------------------------------------------------------------------------------------
    function setOpen(prod, open) {
        prod.classList.toggle('open', open);
        prod.querySelector('.prod-head').setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open && !prod._ready) { init(prod); }
    }

    function init(prod) {
        prod._ready = true;
        var f = prod.querySelector('form');
        prod._saved = snapshot(f);
        paint(prod);
    }

    root.addEventListener('click', function (e) {
        var head = e.target.closest('.prod-head');
        if (head) { var p = head.closest('.prod'); setOpen(p, !p.classList.contains('open')); return; }

        var suggest = e.target.closest('.js-suggest');
        if (suggest) {
            var prod = suggest.closest('.prod');
            var f = prod.querySelector('form');
            var name = f.elements.name.value.trim();
            var full = store ? name + ' | ' + store : name;
            f.elements.meta_title.value = len(full) <= L.titleWarn ? full : cut(name, L.titleWarn);
            var base = f.elements.description.value.replace(/<[^>]*>/g, ' ').trim() ||
                ('Buy ' + name + (store ? ' from ' + store : '') + '. Quality you can trust, delivered to your door.');
            f.elements.meta_description.value = cut(base, L.descWarn);
            if (!f.elements.handle.value.trim()) { f.elements.handle.value = slug(name); }
            var r = paint(prod);
            markDirty(prod);
            prod.querySelector('.save-status').textContent = 'Drafted. Edit it, then save.';
            return r;
        }
    });

    root.addEventListener('input', function (e) {
        var prod = e.target.closest('.prod');
        if (!prod || !prod._ready) { return; }
        paint(prod);
        markDirty(prod);
        if (e.target.name === 'name') { prod.querySelector('.js-name').textContent = e.target.value || 'Untitled'; }
    });
    root.addEventListener('change', function (e) {
        var prod = e.target.closest('.prod');
        if (prod && prod._ready) { markDirty(prod); }
    });

    // ---- save ---------------------------------------------------------------------------------------------------
    root.addEventListener('submit', function (e) {
        e.preventDefault();
        var f = e.target;
        var prod = f.closest('.prod');
        var status = prod.querySelector('.save-status');
        var btn = prod.querySelector('.js-save');

        f.querySelectorAll('.field-error').forEach(function (n) { n.textContent = ''; });
        status.className = 'save-status';
        status.textContent = 'Saving…';
        btn.disabled = true;

        fetch('/products/save', { method: 'POST', body: new FormData(f), credentials: 'same-origin', headers: { Accept: 'application/json' } })
            .then(function (r) { return r.json().then(function (data) { return { ok: r.ok, data: data }; }); })
            .then(function (res) {
                if (!res.ok || !res.data.ok) {
                    var errors = res.data.errors || {};
                    Object.keys(errors).forEach(function (field) {
                        var slot = f.querySelector('[data-error="' + field + '"]');
                        if (slot) { slot.textContent = errors[field]; }
                    });
                    status.className = 'save-status bad';
                    status.textContent = 'Not saved. Check the red messages.';
                    return;
                }
                var d = res.data;
                prod._saved = snapshot(f);
                f.elements.name.value = d.name;
                f.elements.handle.value = d.handle || '';
                prod.querySelector('.js-name').textContent = d.name;
                prod.querySelector('.js-hidden').hidden = d.active;
                prod.classList.toggle('is-hidden', !d.active);
                setHead(prod, d.score, d.issues);
                paint(prod);
                prod._saved = snapshot(f);
                markDirty(prod);
                status.className = 'save-status ok';
                status.textContent = 'Saved ✓';
                prod.classList.add('just-saved');
                setTimeout(function () { prod.classList.remove('just-saved'); }, 1200);
            })
            .catch(function () {
                status.className = 'save-status bad';
                status.textContent = 'Could not reach the server. Try again.';
            })
            .then(function () { paint(prod); });
    });

    // ---- expand all, deep links, leaving with edits ---------------------------------------------------------------
    var toggleAll = document.getElementById('toggleAll');
    if (toggleAll) {
        toggleAll.addEventListener('click', function () {
            var open = toggleAll.getAttribute('data-open') !== '1';
            root.querySelectorAll('.prod').forEach(function (p) { setOpen(p, open); });
            toggleAll.setAttribute('data-open', open ? '1' : '0');
            toggleAll.textContent = open ? 'Collapse all' : 'Expand all';
        });
    }

    if (location.hash && /^#p\d+$/.test(location.hash)) {
        var target = document.querySelector(location.hash);
        if (target && target.classList.contains('prod')) { setOpen(target, true); target.scrollIntoView({ block: 'center' }); }
    }

    window.addEventListener('beforeunload', function (e) {
        if (!leaving && root.querySelector('.prod.dirty')) { e.preventDefault(); e.returnValue = ''; }
    });
    document.addEventListener('submit', function (e) { if (!e.target.closest('#productsRoot')) { leaving = true; } });
})();
