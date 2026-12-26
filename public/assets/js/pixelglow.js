/*
 * Sign-in background: plain black. The small square under the pointer (or a finger) glows, each new square in the next
 * colour of the saved palettes, and fades out behind it. Canvas 2D; it only draws while something is lit.
 */
(function () {
    'use strict';

    var canvas = document.getElementById('pixelglow');
    var ctx = canvas && canvas.getContext('2d');
    if (!ctx) { return; }

    // Emerald, Coral, Arctic, Sapphire, Gold, Rose, Lime, Teal, Copper, Cherry
    var COLOURS = ['#5EBE97', '#FF806A', '#4DB6D6', '#3B82F6', '#D1A450', '#C27C92', '#8FD728', '#2ED4C7', '#D2693C', '#D4193C'];
    var SIZE = 30, FADE = 1100;
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var lit = {}, current = null, next = 0, last = null, running = false, W = 0, H = 0;

    function resize() {
        var dpr = Math.min(window.devicePixelRatio || 1, 2);
        W = window.innerWidth; H = window.innerHeight;
        canvas.width = Math.round(W * dpr); canvas.height = Math.round(H * dpr);
        ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        draw(performance.now());
    }

    function draw(now) {
        ctx.shadowBlur = 0; ctx.globalAlpha = 1;
        ctx.fillStyle = '#000'; ctx.fillRect(0, 0, W, H);

        // a barely visible grid, so the black does not look empty
        ctx.fillStyle = 'rgba(255,255,255,.045)';
        for (var x = 0; x <= W; x += SIZE) { ctx.fillRect(x, 0, 1, H); }
        for (var y = 0; y <= H; y += SIZE) { ctx.fillRect(0, y, W, 1); }

        var fading = false;
        Object.keys(lit).forEach(function (key) {
            var box = lit[key];
            var alpha = key === current ? 1 : (reduce ? 0 : 1 - (now - box.t) / FADE);
            if (alpha <= 0) { delete lit[key]; return; }
            if (key !== current) { fading = true; }
            ctx.globalAlpha = alpha;
            ctx.fillStyle = ctx.shadowColor = box.colour;
            ctx.shadowBlur = 24;
            ctx.fillRect(box.x + 2, box.y + 2, SIZE - 3, SIZE - 3);
        });
        return fading;
    }

    function frame(now) {
        running = draw(now);
        if (running) { requestAnimationFrame(frame); }
    }

    function wake() {
        if (!running) { running = true; requestAnimationFrame(frame); }
    }

    function light(px, py) {
        var cx = Math.floor(px / SIZE), cy = Math.floor(py / SIZE), key = cx + ':' + cy, now = performance.now();
        if (key === current) { return; }
        if (lit[current]) { lit[current].t = now; }
        current = key;
        lit[key] = { x: cx * SIZE, y: cy * SIZE, t: now, colour: COLOURS[next++ % COLOURS.length] };
    }

    function onMove(e) {
        // fill the gaps of a fast swipe, so the trail has no holes
        var from = last || { x: e.clientX, y: e.clientY };
        var steps = Math.max(1, Math.ceil(Math.hypot(e.clientX - from.x, e.clientY - from.y) / (SIZE / 2)));
        for (var i = 1; i <= steps; i++) {
            light(from.x + (e.clientX - from.x) * i / steps, from.y + (e.clientY - from.y) * i / steps);
        }
        last = { x: e.clientX, y: e.clientY };
        wake();
    }

    function leave() {
        if (lit[current]) { lit[current].t = performance.now(); }
        current = null; last = null;
        wake();
    }

    window.addEventListener('pointermove', onMove, { passive: true });
    window.addEventListener('pointerdown', onMove, { passive: true });
    window.addEventListener('pointerup', function (e) { if (e.pointerType === 'touch') { leave(); } });
    window.addEventListener('pointercancel', leave);
    window.addEventListener('blur', leave);
    document.addEventListener('mouseleave', leave);
    window.addEventListener('resize', resize);
    resize();
})();
