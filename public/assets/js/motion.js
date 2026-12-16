/**
 * OrderPilot motion layer. Pure decoration: if this file fails to load, nothing breaks.
 *  1. Headings appear word by word (blur-in) with one serif accent word
 *  2. Cards below the fold fade in when you scroll to them
 *  3. Cursor spotlight, glowing edge and a small 3D tilt on cards (mouse only)
 *  4. A soft glow that follows the cursor (mouse only)
 *  5. Ripple on primary buttons, starting where you pressed
 * Nothing here runs when the device asks for reduced motion.
 */
(function () {
    'use strict';

    var root = document.documentElement;
    if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) { return; }
    var fine = window.matchMedia && window.matchMedia('(hover: hover) and (pointer: fine)').matches;
    root.classList.add('motion');

    // 1. Heading words ---------------------------------------------------------
    var heading = document.querySelector('.content h1');
    if (heading && !heading.querySelector('*:not(span):not(em):not(strong)')) {
        var count = 0;
        var hadAccent = !!heading.querySelector('.serif');
        var label = heading.textContent.trim();
        var walk = function (node, accent) {
            var out = document.createDocumentFragment();
            Array.prototype.forEach.call(node.childNodes, function (child) {
                if (child.nodeType === 3) {
                    child.textContent.split(/(\s+)/).forEach(function (part) {
                        if (part === '') { return; }
                        if (/^\s+$/.test(part)) { out.appendChild(document.createTextNode(' ')); return; }
                        var span = document.createElement('span');
                        span.className = 'w' + (accent ? ' serif' : '');
                        span.style.setProperty('--w', count++);
                        span.setAttribute('aria-hidden', 'true');
                        span.textContent = part;
                        out.appendChild(span);
                    });
                } else if (child.nodeType === 1) {
                    out.appendChild(walk(child, accent || child.classList.contains('serif')));
                }
            });
            return out;
        };
        var words = walk(heading, false);
        heading.setAttribute('aria-label', label);
        heading.textContent = '';
        heading.appendChild(words);
        heading.classList.add('split');
        if (!hadAccent) {   // no accent chosen in the page: the last plain word gets it
            var spans = heading.querySelectorAll('.w');
            var last = spans[spans.length - 1];
            if (last && /^[A-Za-z]+$/.test(last.textContent)) { last.classList.add('serif'); }
        }
    }

    // 2. Reveal cards that start below the fold ---------------------------------
    if ('IntersectionObserver' in window) {
        var below = [];
        document.querySelectorAll('.content .rise').forEach(function (el) {
            if (el.getBoundingClientRect().top > window.innerHeight - 40) { below.push(el); }
        });
        if (below.length) {
            var seen = 0;
            var io = new IntersectionObserver(function (entries) {
                entries.forEach(function (entry) {
                    if (!entry.isIntersecting) { return; }
                    var el = entry.target;
                    io.unobserve(el);
                    el.style.setProperty('--rd', Math.min(seen++ % 4, 3));
                    requestAnimationFrame(function () { el.classList.add('in'); });
                    var done = function (e) {
                        if (e.target !== el || e.propertyName !== 'opacity') { return; }
                        el.removeEventListener('transitionend', done);
                        el.classList.remove('reveal', 'in');   // hand control back to hover effects
                        el.style.removeProperty('--rd');
                    };
                    el.addEventListener('transitionend', done);
                });
            }, { rootMargin: '0px 0px -6% 0px', threshold: 0.05 });
            below.forEach(function (el) {
                el.classList.remove('rise');
                el.classList.add('reveal');
                io.observe(el);
            });
        }
    }

    // 3 + 4. Pointer effects (mouse only) ----------------------------------------
    if (fine) {
        document.querySelectorAll('.content .stat, .content .card.lift').forEach(function (el) { el.classList.add('spot'); });

        document.addEventListener('pointermove', function (e) {
            var el = e.target.closest && e.target.closest('.spot');
            if (!el) { return; }
            var r = el.getBoundingClientRect();
            var x = e.clientX - r.left, y = e.clientY - r.top;
            el.style.setProperty('--mx', x + 'px');
            el.style.setProperty('--my', y + 'px');
            if (el.matches('a.stat')) {
                el.style.setProperty('--ry', ((x / r.width - 0.5) * 6).toFixed(2) + 'deg');
                el.style.setProperty('--rx', ((0.5 - y / r.height) * 5).toFixed(2) + 'deg');
            }
        }, { passive: true });
        document.addEventListener('pointerout', function (e) {
            var el = e.target.closest && e.target.closest('.spot');
            if (el && !el.contains(e.relatedTarget)) { el.style.removeProperty('--rx'); el.style.removeProperty('--ry'); }
        });

        var glow = document.createElement('div');
        glow.className = 'cursor-glow';
        glow.setAttribute('aria-hidden', 'true');
        var mesh = document.querySelector('.bg-mesh');
        if (mesh && mesh.parentNode) { mesh.parentNode.insertBefore(glow, mesh.nextSibling); } else { document.body.insertBefore(glow, document.body.firstChild); }
        var tx = 0, ty = 0, gx = 0, gy = 0, frame = 0, shown = false;
        var follow = function () {                 // follow-through: the glow eases toward the cursor
            gx += (tx - gx) * 0.12; gy += (ty - gy) * 0.12;
            glow.style.transform = 'translate3d(' + gx.toFixed(1) + 'px,' + gy.toFixed(1) + 'px,0)';
            frame = (Math.abs(tx - gx) > 0.4 || Math.abs(ty - gy) > 0.4) ? requestAnimationFrame(follow) : 0;
        };
        window.addEventListener('pointermove', function (e) {
            if (e.pointerType && e.pointerType !== 'mouse') { return; }
            tx = e.clientX; ty = e.clientY;
            if (!shown) { shown = true; gx = tx; gy = ty; glow.classList.add('on'); }
            if (!frame) { frame = requestAnimationFrame(follow); }
        }, { passive: true });
        document.documentElement.addEventListener('mouseleave', function () { shown = false; glow.classList.remove('on'); });
    }

    // 5. Ripple on primary buttons ---------------------------------------------------
    document.addEventListener('pointerdown', function (e) {
        var btn = e.target.closest && e.target.closest('.btn-primary');
        if (!btn || btn.disabled || btn.classList.contains('disabled') || btn.classList.contains('is-busy')) { return; }
        var r = btn.getBoundingClientRect();
        var dot = document.createElement('span');
        dot.className = 'ripple';
        dot.style.left = (e.clientX - r.left) + 'px';
        dot.style.top = (e.clientY - r.top) + 'px';
        dot.style.setProperty('--rs', Math.ceil(Math.max(r.width, r.height) / 6 * 2.4));
        btn.appendChild(dot);
        dot.addEventListener('animationend', function () { dot.remove(); });
    });
})();
