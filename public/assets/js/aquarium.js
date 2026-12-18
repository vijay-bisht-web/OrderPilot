/* OrderPilot login aquarium: a slow, calm fish tank drawn on one canvas behind the sign-in card.
   Everything is drawn with code (no images). It pauses when the tab is hidden, draws one still frame
   for people who asked their device for reduced motion, and follows the light/dark theme. */
(function () {
    'use strict';

    var canvas = document.getElementById('aquarium');
    var ctx = canvas && canvas.getContext && canvas.getContext('2d');
    if (!ctx) { return; }

    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    var W = 0, H = 0, dpr = 1, sandY = 0, time = 0, last = 0, raf = 0, dark = false;
    var backdrop = null;                     // water, sand and rocks are drawn once and reused every frame
    var plants = [], fish = [], jellies = [], bubbles = [], specks = [], rays = [];

    // A small seeded random generator, so the tank layout is the same after every resize
    function seeded(seed) {
        return function () {
            seed |= 0; seed = (seed + 0x6D2B79F5) | 0;
            var t = Math.imul(seed ^ (seed >>> 15), 1 | seed);
            t = (t + Math.imul(t ^ (t >>> 7), 61 | t)) ^ t;
            return ((t ^ (t >>> 14)) >>> 0) / 4294967296;
        };
    }
    var rnd = seeded(20261218);
    function rand(a, b) { return a + Math.random() * (b - a); }
    function pick(list) { return list[Math.floor(Math.random() * list.length)]; }

    function palette() {
        return dark
            ? { top: '#16688b', mid: '#0f3f5b', low: '#0a2538', floor: '#06151f', sand: ['#3b4a52', '#26343b'], ray: 0.07 }
            : { top: '#25c4c0', mid: '#0d8a8e', low: '#07575b', floor: '#043438', sand: ['#d9c79a', '#b79f6b'], ray: 0.12 };
    }

    /* ---------- Static layer: water, sand, rocks, coral ---------- */
    function buildBackdrop() {
        var c = document.createElement('canvas');
        c.width = Math.max(1, W * dpr | 0); c.height = Math.max(1, H * dpr | 0);
        var g = c.getContext('2d');
        g.setTransform(dpr, 0, 0, dpr, 0, 0);
        var p = palette();

        var water = g.createLinearGradient(0, 0, 0, H);
        water.addColorStop(0, p.top); water.addColorStop(0.45, p.mid); water.addColorStop(0.85, p.low); water.addColorStop(1, p.floor);
        g.fillStyle = water; g.fillRect(0, 0, W, H);

        // Soft light pooling near the surface
        var glow = g.createRadialGradient(W * 0.3, -H * 0.1, 0, W * 0.3, -H * 0.1, H * 0.9);
        glow.addColorStop(0, 'rgba(255,255,255,' + (dark ? 0.16 : 0.34) + ')'); glow.addColorStop(1, 'rgba(255,255,255,0)');
        g.fillStyle = glow; g.fillRect(0, 0, W, H);

        // Sand bed with gentle dunes
        var sand = g.createLinearGradient(0, sandY - 30, 0, H);
        sand.addColorStop(0, p.sand[0]); sand.addColorStop(1, p.sand[1]);
        g.fillStyle = sand;
        g.beginPath(); g.moveTo(0, H);
        for (var x = 0; x <= W + 20; x += 20) { g.lineTo(x, sandY + Math.sin(x * 0.011) * 9 + Math.sin(x * 0.027 + 1) * 5); }
        g.lineTo(W, H); g.closePath(); g.fill();
        g.fillStyle = 'rgba(0,20,25,' + (dark ? 0.45 : 0.22) + ')'; g.fillRect(0, sandY + 24, W, H);   // shade the bottom edge

        // Pebbles
        var r = seeded(7);
        for (var i = 0; i < W / 14; i++) {
            var px = r() * W, py = sandY + 6 + r() * (H - sandY - 8), pr = 2 + r() * 5;
            g.fillStyle = 'rgba(' + (dark ? '120,140,150' : '255,246,220') + ',' + (0.12 + r() * 0.25) + ')';
            g.beginPath(); g.ellipse(px, py, pr * 1.4, pr, 0, 0, 6.3); g.fill();
        }

        // Rocks
        [[0.08, 70, 46], [0.17, 44, 28], [0.62, 90, 58], [0.71, 50, 30], [0.93, 76, 50]].forEach(function (rk) {
            var rx = W * rk[0], ry = sandY + 18;
            var rg = g.createLinearGradient(0, ry - rk[2], 0, ry + 8);
            rg.addColorStop(0, dark ? '#4b6270' : '#7e9a98'); rg.addColorStop(1, dark ? '#1e2f3a' : '#3d5b5b');
            g.fillStyle = rg;
            g.beginPath(); g.ellipse(rx, ry, rk[1], rk[2], 0, Math.PI, 0); g.closePath(); g.fill();
            g.fillStyle = 'rgba(255,255,255,0.12)';
            g.beginPath(); g.ellipse(rx - rk[1] * 0.25, ry - rk[2] * 0.55, rk[1] * 0.35, rk[2] * 0.2, -0.3, 0, 6.3); g.fill();
        });

        // Branching coral
        function branch(x, y, len, ang, depth, colour) {
            if (depth === 0) {
                g.fillStyle = colour; g.beginPath(); g.arc(x, y, 4.5, 0, 6.3); g.fill(); return;
            }
            var nx = x + Math.cos(ang) * len, ny = y + Math.sin(ang) * len;
            g.strokeStyle = colour; g.lineWidth = depth * 2.6; g.lineCap = 'round';
            g.beginPath(); g.moveTo(x, y); g.lineTo(nx, ny); g.stroke();
            branch(nx, ny, len * 0.72, ang - 0.5 - r() * 0.25, depth - 1, colour);
            branch(nx, ny, len * 0.72, ang + 0.5 + r() * 0.25, depth - 1, colour);
        }
        g.globalAlpha = dark ? 0.8 : 0.95;
        branch(W * 0.12, sandY + 16, 30, -Math.PI / 2, 4, dark ? '#d1527c' : '#ff6f91');
        branch(W * 0.66, sandY + 20, 36, -Math.PI / 2, 4, dark ? '#d98a3d' : '#ff9a4a');
        branch(W * 0.89, sandY + 18, 26, -Math.PI / 2, 3, dark ? '#8a6fd1' : '#b189ff');
        g.globalAlpha = 1;

        backdrop = c;
    }

    /* ---------- Scene ---------- */
    function buildScene() {
        sandY = H * 0.9;
        rnd = seeded(20261218);

        plants = [];
        var count = Math.round(W / 38);
        for (var i = 0; i < count; i++) {
            var back = rnd() < 0.45;
            plants.push({
                x: rnd() * W, h: (back ? 70 : 110) + rnd() * (back ? 90 : 150), w: back ? 5 : 8 + rnd() * 3,
                phase: rnd() * 6.3, speed: 0.5 + rnd() * 0.5, back: back,
                hue: pick([150, 165, 175, 140, 185]), sat: 45 + rnd() * 25
            });
        }

        rays = [];
        for (var j = 0; j < 6; j++) { rays.push({ x: rnd() * W, w: 60 + rnd() * 120, phase: rnd() * 6.3, speed: 0.12 + rnd() * 0.1 }); }

        specks = [];
        for (var k = 0; k < Math.round(W / 22); k++) { specks.push({ x: Math.random() * W, y: Math.random() * H, r: 0.6 + Math.random() * 1.4, v: 2 + Math.random() * 6, p: Math.random() * 6.3 }); }

        bubbles = [];
        for (var b = 0; b < 26; b++) { bubbles.push(newBubble(true)); }

        fish = [];
        var kinds = [
            ['shark', 1], ['angel', 2], ['tang', 2], ['clown', 3], ['gold', 2], ['puffer', 1]
        ];
        kinds.forEach(function (k) { for (var n = 0; n < k[1]; n++) { fish.push(newFish(k[0], true)); } });
        for (var s = 0; s < 2; s++) { fish.push(newSchool(true)); }
        fish.sort(function (a, b) { return a.z - b.z; });

        jellies = [];
        for (var q = 0; q < 3; q++) {
            jellies.push({ x: (q + 0.5) * W / 3 + rand(-80, 80), base: rand(H * 0.2, H * 0.62), r: rand(20, 34), phase: rand(0, 6.3), z: rand(0.7, 1), hue: pick([320, 285, 190]) });
        }

        buildBackdrop();
    }

    function newBubble(anywhere) {
        return { x: Math.random() * W, y: anywhere ? Math.random() * H : sandY + Math.random() * 30, r: 1.5 + Math.random() * 5, v: 22 + Math.random() * 40, p: Math.random() * 6.3, wob: 4 + Math.random() * 10 };
    }

    var SIZE = { shark: 380, angel: 62, tang: 80, clown: 64, gold: 72, puffer: 56, tetra: 22 };
    var SPEED = { shark: [9, 14], angel: [14, 22], tang: [20, 30], clown: [16, 26], gold: [14, 22], puffer: [10, 16], tetra: [28, 38] };

    function newFish(kind, onScreen) {
        var dir = Math.random() < 0.5 ? -1 : 1;
        var z = kind === 'shark' ? 0.5 : rand(0.62, 1.12);
        var f = {
            kind: kind, dir: dir, facing: dir, z: z, L: SIZE[kind],
            speed: rand(SPEED[kind][0], SPEED[kind][1]) * (0.7 + z * 0.4),
            phase: rand(0, 6.3), wag: rand(3, 4.6), amp: rand(18, 46), wspd: rand(0.18, 0.4),
            turnAt: time + rand(25, 60), school: null
        };
        placeFish(f, onScreen);
        return f;
    }

    function placeFish(f, onScreen) {
        var margin = f.L * f.z + 60;
        f.x = onScreen ? rand(margin, W - margin) : (f.dir > 0 ? -margin : W + margin);
        var top = H * 0.08, bottom = sandY - 50 - f.L * 0.2;
        f.base = f.kind === 'shark' ? rand(H * 0.22, H * 0.4) : rand(top + f.amp, Math.max(top + f.amp + 10, bottom - f.amp));
    }

    function newSchool(onScreen) {
        var f = newFish('tetra', onScreen);
        f.z = rand(0.8, 1.05); f.speed = rand(26, 34); f.amp = rand(30, 60);
        f.school = [];
        for (var i = 0; i < 9; i++) { f.school.push({ ox: rand(-70, 70), oy: rand(-34, 34), p: rand(0, 6.3), s: rand(0.8, 1.15) }); }
        placeFish(f, onScreen);
        return f;
    }

    /* ---------- Drawing helpers (fish face right; the caller flips them) ---------- */
    function bodyPath(L, H2) {
        ctx.beginPath();
        ctx.moveTo(L * 0.5, 0);
        ctx.bezierCurveTo(L * 0.36, -H2 * 0.62, -L * 0.12, -H2 * 0.62, -L * 0.36, -H2 * 0.14);
        ctx.lineTo(-L * 0.36, H2 * 0.14);
        ctx.bezierCurveTo(-L * 0.12, H2 * 0.62, L * 0.36, H2 * 0.62, L * 0.5, 0);
        ctx.closePath();
    }

    function tailShape(L, H2, wag, style, fill, edge) {
        ctx.save(); ctx.translate(-L * 0.34, 0); ctx.rotate(wag);
        ctx.beginPath();
        if (style === 'fork') {
            ctx.moveTo(0, -H2 * 0.1); ctx.quadraticCurveTo(-L * 0.16, -H2 * 0.2, -L * 0.3, -H2 * 0.66);
            ctx.quadraticCurveTo(-L * 0.2, 0, -L * 0.3, H2 * 0.66); ctx.quadraticCurveTo(-L * 0.16, H2 * 0.2, 0, H2 * 0.1);
        } else if (style === 'flow') {
            ctx.moveTo(0, -H2 * 0.08);
            ctx.bezierCurveTo(-L * 0.18, -H2 * 1.0, -L * 0.46, -H2 * 0.9, -L * 0.52, -H2 * 0.42);
            ctx.bezierCurveTo(-L * 0.4, -H2 * 0.2, -L * 0.5, 0, -L * 0.42, H2 * 0.15);
            ctx.bezierCurveTo(-L * 0.5, H2 * 0.5, -L * 0.4, H2 * 0.95, -L * 0.14, H2 * 0.8);
            ctx.bezierCurveTo(-L * 0.08, H2 * 0.4, -L * 0.04, H2 * 0.15, 0, H2 * 0.08);
        } else {
            ctx.moveTo(0, -H2 * 0.1); ctx.bezierCurveTo(-L * 0.18, -H2 * 0.5, -L * 0.34, -H2 * 0.42, -L * 0.3, 0);
            ctx.bezierCurveTo(-L * 0.34, H2 * 0.42, -L * 0.18, H2 * 0.5, 0, H2 * 0.1);
        }
        ctx.closePath(); ctx.fillStyle = fill; ctx.fill();
        if (edge) { ctx.strokeStyle = edge; ctx.lineWidth = 1.4; ctx.stroke(); }
        ctx.restore();
    }

    function fin(path, fill, edge) {
        ctx.beginPath(); path(); ctx.closePath(); ctx.fillStyle = fill; ctx.fill();
        if (edge) { ctx.strokeStyle = edge; ctx.lineWidth = 1.2; ctx.stroke(); }
    }

    function eye(L, H2, size) {
        var ex = L * 0.31, ey = -H2 * 0.1, er = size || H2 * 0.12;
        ctx.fillStyle = '#fff'; ctx.beginPath(); ctx.arc(ex, ey, er, 0, 6.3); ctx.fill();
        ctx.fillStyle = '#10222c'; ctx.beginPath(); ctx.arc(ex + er * 0.18, ey, er * 0.58, 0, 6.3); ctx.fill();
        ctx.fillStyle = 'rgba(255,255,255,.9)'; ctx.beginPath(); ctx.arc(ex + er * 0.35, ey - er * 0.25, er * 0.2, 0, 6.3); ctx.fill();
    }

    function sheen(L, H2) {   // a soft light along the back, makes the bodies look rounded
        var g = ctx.createLinearGradient(0, -H2 * 0.6, 0, H2 * 0.6);
        g.addColorStop(0, 'rgba(255,255,255,.38)'); g.addColorStop(0.45, 'rgba(255,255,255,0)'); g.addColorStop(1, 'rgba(0,20,40,.22)');
        bodyPath(L, H2); ctx.fillStyle = g; ctx.fill();
    }

    function vgrad(H2, a, b) { var g = ctx.createLinearGradient(0, -H2 * 0.6, 0, H2 * 0.6); g.addColorStop(0, a); g.addColorStop(1, b); return g; }

    var DRAW = {
        clown: function (f, wag) {
            var L = f.L, H2 = L * 0.52;
            tailShape(L, H2, wag, 'round', '#ff8a1f', '#111');
            fin(function () { ctx.moveTo(L * 0.2, -H2 * 0.5); ctx.quadraticCurveTo(0, -H2 * 1.0, -L * 0.22, -H2 * 0.42); }, '#ff8a1f', '#111');
            bodyPath(L, H2); ctx.fillStyle = vgrad(H2, '#ffa13a', '#f0620d'); ctx.fill();
            ctx.save(); bodyPath(L, H2); ctx.clip();
            [[0.2, 0.1], [-0.07, 0.11], [-0.3, 0.07]].forEach(function (s) {
                ctx.fillStyle = '#141414'; ctx.fillRect(L * s[0] - L * s[1] / 2 - 2, -H2, L * s[1] + 4, H2 * 2);
                ctx.fillStyle = '#fff'; ctx.fillRect(L * s[0] - L * s[1] / 2, -H2, L * s[1], H2 * 2);
            });
            ctx.restore();
            bodyPath(L, H2); ctx.strokeStyle = '#141414'; ctx.lineWidth = 1.4; ctx.stroke();
            sheen(L, H2);
            fin(function () { ctx.moveTo(L * 0.1, H2 * 0.2); ctx.quadraticCurveTo(-L * 0.04, H2 * 0.75 + wag * 8, -L * 0.14, H2 * 0.3); }, '#ff8a1f', '#111');
            eye(L, H2, H2 * 0.13);
        },
        tang: function (f, wag) {
            var L = f.L, H2 = L * 0.7;
            tailShape(L, H2 * 0.8, wag, 'fork', '#ffd23a', '#1b2a6b');
            fin(function () { ctx.moveTo(L * 0.28, -H2 * 0.45); ctx.quadraticCurveTo(0, -H2 * 1.05, -L * 0.34, -H2 * 0.25); }, '#2c6bf0', '#10215e');
            fin(function () { ctx.moveTo(L * 0.15, H2 * 0.45); ctx.quadraticCurveTo(-L * 0.05, H2 * 0.95, -L * 0.3, H2 * 0.2); }, '#2c6bf0', '#10215e');
            bodyPath(L, H2); ctx.fillStyle = vgrad(H2, '#4d96ff', '#1747c4'); ctx.fill();
            ctx.save(); bodyPath(L, H2); ctx.clip();
            ctx.strokeStyle = '#0d1b55'; ctx.lineWidth = H2 * 0.2; ctx.lineCap = 'round';
            ctx.beginPath(); ctx.moveTo(L * 0.22, -H2 * 0.32); ctx.bezierCurveTo(L * 0.05, -H2 * 0.5, -L * 0.08, H2 * 0.05, -L * 0.28, H2 * 0.0); ctx.stroke();
            ctx.restore();
            sheen(L, H2);
            fin(function () { ctx.moveTo(L * 0.08, H2 * 0.15); ctx.quadraticCurveTo(-L * 0.04, H2 * 0.6 + wag * 6, -L * 0.14, H2 * 0.22); }, '#ffd23a', null);
            eye(L, H2, H2 * 0.1);
        },
        angel: function (f, wag) {
            var L = f.L, H2 = L * 0.78;
            tailShape(L, H2 * 0.55, wag, 'fork', 'rgba(233,226,190,.85)', null);
            fin(function () { ctx.moveTo(L * 0.14, -H2 * 0.4); ctx.quadraticCurveTo(-L * 0.12, -H2 * 1.7, -L * 0.5, -H2 * 0.95); ctx.quadraticCurveTo(-L * 0.3, -H2 * 0.45, -L * 0.28, -H2 * 0.08); }, 'rgba(240,232,190,.88)', 'rgba(70,60,30,.5)');
            fin(function () { ctx.moveTo(L * 0.1, H2 * 0.4); ctx.quadraticCurveTo(-L * 0.12, H2 * 1.6, -L * 0.48, H2 * 0.9); ctx.quadraticCurveTo(-L * 0.28, H2 * 0.45, -L * 0.28, H2 * 0.08); }, 'rgba(240,232,190,.88)', 'rgba(70,60,30,.5)');
            bodyPath(L, H2); ctx.fillStyle = vgrad(H2, '#fff7d1', '#d5c07a'); ctx.fill();
            ctx.save(); bodyPath(L, H2); ctx.clip();
            ctx.fillStyle = 'rgba(30,30,35,.78)';
            [0.18, -0.04, -0.24].forEach(function (x) { ctx.fillRect(L * x, -H2, L * 0.07, H2 * 2); });
            ctx.restore();
            sheen(L, H2);
            eye(L, H2, H2 * 0.09);
        },
        gold: function (f, wag) {
            var L = f.L, H2 = L * 0.62;
            tailShape(L, H2, wag * 1.6, 'flow', 'rgba(255,140,40,.72)', 'rgba(255,200,120,.5)');
            fin(function () { ctx.moveTo(L * 0.18, -H2 * 0.5); ctx.quadraticCurveTo(-L * 0.05, -H2 * 1.1, -L * 0.3, -H2 * 0.35); }, 'rgba(255,150,50,.8)', null);
            bodyPath(L, H2); ctx.fillStyle = vgrad(H2, '#ffbf4d', '#f06a12'); ctx.fill();
            sheen(L, H2);
            fin(function () { ctx.moveTo(L * 0.08, H2 * 0.2); ctx.quadraticCurveTo(-L * 0.08, H2 * 0.8 + wag * 9, -L * 0.2, H2 * 0.3); }, 'rgba(255,170,70,.85)', null);
            eye(L, H2, H2 * 0.11);
        },
        puffer: function (f, wag) {
            var L = f.L, H2 = L * 0.84;
            tailShape(L * 0.8, H2 * 0.55, wag * 1.4, 'round', '#f0b23c', null);
            ctx.beginPath(); ctx.ellipse(0, 0, L * 0.46, H2 * 0.5, 0, 0, 6.3);
            ctx.fillStyle = vgrad(H2, '#ffe9a8', '#e8a93a'); ctx.fill();
            ctx.save(); ctx.beginPath(); ctx.ellipse(0, 0, L * 0.46, H2 * 0.5, 0, 0, 6.3); ctx.clip();
            ctx.fillStyle = 'rgba(255,250,235,.85)'; ctx.beginPath(); ctx.ellipse(L * 0.04, H2 * 0.42, L * 0.4, H2 * 0.3, 0, 0, 6.3); ctx.fill();
            ctx.fillStyle = 'rgba(120,70,20,.45)';
            [[-0.2, -0.18], [-0.05, -0.3], [0.1, -0.2], [-0.28, 0.0], [0.0, -0.05], [-0.12, 0.12], [0.2, -0.04]].forEach(function (s) { ctx.beginPath(); ctx.arc(L * s[0], H2 * s[1], L * 0.028, 0, 6.3); ctx.fill(); });
            ctx.restore();
            ctx.fillStyle = 'rgba(255,255,255,.28)'; ctx.beginPath(); ctx.ellipse(-L * 0.04, -H2 * 0.3, L * 0.22, H2 * 0.09, -0.1, 0, 6.3); ctx.fill();
            fin(function () { ctx.moveTo(L * 0.02, H2 * 0.05); ctx.quadraticCurveTo(-L * 0.12, H2 * 0.3 + Math.sin(time * 14) * 3, -L * 0.2, H2 * 0.02); }, 'rgba(255,205,110,.9)', null);
            eye(L * 1.15, H2, H2 * 0.085);
            ctx.strokeStyle = 'rgba(120,60,20,.7)'; ctx.lineWidth = 1.4; ctx.beginPath(); ctx.arc(L * 0.44, H2 * 0.08, 2.5, -0.8, 0.8); ctx.stroke();
        },
        tetra: function (f, wag) {
            var L = f.L, H2 = L * 0.4;
            tailShape(L, H2, wag, 'fork', 'rgba(170,210,255,.8)', null);
            bodyPath(L, H2); ctx.fillStyle = vgrad(H2, '#cfe2ff', '#7fa5e6'); ctx.fill();
            ctx.save(); bodyPath(L, H2); ctx.clip();
            ctx.fillStyle = '#ff4d5e'; ctx.fillRect(-L * 0.5, 0, L * 0.62, H2);
            ctx.fillStyle = '#1ee3ff'; ctx.fillRect(-L * 0.4, -H2 * 0.2, L * 0.9, H2 * 0.28);
            ctx.restore();
            ctx.fillStyle = '#10222c'; ctx.beginPath(); ctx.arc(L * 0.32, -H2 * 0.05, H2 * 0.16, 0, 6.3); ctx.fill();
        }
    };

    function drawShark(f, wag) {
        var L = f.L, H2 = L * 0.22;
        ctx.save();
        ctx.fillStyle = dark ? 'rgba(140,190,210,.2)' : 'rgba(210,245,245,.22)';
        ctx.beginPath(); ctx.moveTo(L * 0.5, 0);
        ctx.bezierCurveTo(L * 0.4, -H2 * 0.7, L * 0.1, -H2 * 0.62, -L * 0.2, -H2 * 0.2);
        ctx.lineTo(-L * 0.36, -H2 * 0.08); ctx.lineTo(-L * 0.36, H2 * 0.08); ctx.lineTo(-L * 0.2, H2 * 0.2);
        ctx.bezierCurveTo(L * 0.1, H2 * 0.55, L * 0.4, H2 * 0.5, L * 0.5, 0); ctx.fill();
        ctx.beginPath(); ctx.moveTo(L * 0.1, -H2 * 0.5); ctx.lineTo(-L * 0.02, -H2 * 1.5); ctx.lineTo(-L * 0.12, -H2 * 0.4); ctx.fill();
        ctx.beginPath(); ctx.moveTo(L * 0.16, H2 * 0.4); ctx.lineTo(L * 0.02, H2 * 1.2); ctx.lineTo(-L * 0.06, H2 * 0.3); ctx.fill();
        ctx.save(); ctx.translate(-L * 0.34, 0); ctx.rotate(wag * 0.6);
        ctx.beginPath(); ctx.moveTo(0, -H2 * 0.08); ctx.lineTo(-L * 0.1, -H2 * 1.5); ctx.lineTo(-L * 0.16, -H2 * 1.4); ctx.lineTo(-L * 0.06, 0); ctx.lineTo(-L * 0.12, H2 * 0.9); ctx.lineTo(0, H2 * 0.08); ctx.fill();
        ctx.restore();
        ctx.fillStyle = 'rgba(255,255,255,.12)';
        for (var i = 0; i < 16; i++) { ctx.beginPath(); ctx.arc(L * (0.38 - i * 0.045), -H2 * (0.15 + (i % 3) * 0.1), 2.4, 0, 6.3); ctx.fill(); }
        ctx.restore();
    }

    function drawFishObj(f) {
        var tail = Math.sin(time * f.wag + f.phase) * (f.kind === 'shark' ? 0.12 : 0.28);
        var y = f.base + Math.sin(time * f.wspd + f.phase) * f.amp;
        var tilt = Math.cos(time * f.wspd + f.phase) * f.amp * f.wspd / Math.max(f.speed, 1) * 0.5;   // nose follows the path

        if (f.school) {
            for (var i = 0; i < f.school.length; i++) {
                var m = f.school[i];
                var mx = f.x + (m.ox + Math.sin(time * 0.7 + m.p) * 12) * f.facing;
                var my = y + m.oy + Math.cos(time * 0.9 + m.p) * 8;
                ctx.save(); ctx.translate(mx, my); ctx.scale(f.facing * f.z * m.s, f.z * m.s);
                ctx.globalAlpha = 0.92;
                DRAW.tetra(f, Math.sin(time * 6 + m.p) * 0.35);
                ctx.restore();
            }
            return;
        }

        ctx.save();
        ctx.translate(f.x, y);
        ctx.scale(f.facing * f.z, f.z);
        ctx.rotate(Math.max(-0.3, Math.min(0.3, tilt)) * f.dir * (f.facing < 0 ? -1 : 1));
        ctx.globalAlpha = f.z < 0.75 ? 0.78 : 1;
        if (f.kind === 'shark') { drawShark(f, tail); } else { DRAW[f.kind](f, tail); }
        ctx.restore();
    }

    function drawJelly(j) {
        var pulse = Math.sin(time * 1.5 + j.phase);
        var y = j.base + Math.sin(time * 0.3 + j.phase) * 40 - pulse * 3;
        var x = j.x + Math.sin(time * 0.22 + j.phase) * 36;
        var r = j.r * j.z, bw = r * (1 + pulse * 0.1), bh = r * (0.85 - pulse * 0.09);
        ctx.save(); ctx.translate(x, y);
        // tentacles
        ctx.lineCap = 'round';
        for (var i = -3; i <= 3; i++) {
            ctx.strokeStyle = 'hsla(' + j.hue + ',90%,82%,' + (i % 2 ? 0.34 : 0.5) + ')'; ctx.lineWidth = i % 2 ? 1.2 : 2;
            ctx.beginPath(); var sx = i * bw * 0.28; ctx.moveTo(sx, bh * 0.2);
            for (var s = 1; s <= 8; s++) { ctx.lineTo(sx + Math.sin(time * 1.6 + s * 0.7 + i) * 4 * s * 0.4, bh * 0.2 + s * r * 0.32); }
            ctx.stroke();
        }
        // bell
        var g = ctx.createRadialGradient(0, -bh * 0.4, 1, 0, 0, bw);
        g.addColorStop(0, 'hsla(' + j.hue + ',95%,90%,.8)'); g.addColorStop(1, 'hsla(' + j.hue + ',85%,62%,.34)');
        ctx.fillStyle = g; ctx.beginPath(); ctx.moveTo(-bw, bh * 0.25);
        ctx.bezierCurveTo(-bw, -bh * 1.5, bw, -bh * 1.5, bw, bh * 0.25);
        for (var k = 4; k >= -4; k--) { ctx.quadraticCurveTo(k * bw / 4 + bw / 8, bh * 0.55, k * bw / 4 - bw / 4 + bw / 4, bh * 0.25); }
        ctx.closePath(); ctx.fill();
        ctx.strokeStyle = 'rgba(255,255,255,.35)'; ctx.lineWidth = 1; ctx.stroke();
        ctx.restore();
    }

    function drawPlants() {
        for (var layer = 0; layer < 2; layer++) {
            for (var i = 0; i < plants.length; i++) {
                var p = plants[i]; if ((p.back ? 0 : 1) !== layer) { continue; }
                var sway = Math.sin(time * p.speed + p.phase), sway2 = Math.sin(time * p.speed * 0.7 + p.phase + 1.2);
                var bx = p.x, by = sandY + 14, tx = bx + sway * p.h * 0.18, ty = by - p.h;
                ctx.strokeStyle = 'hsla(' + p.hue + ',' + p.sat + '%,' + (dark ? (p.back ? 24 : 32) : (p.back ? 32 : 42)) + '%,' + (p.back ? 0.7 : 0.95) + ')';
                ctx.lineWidth = p.w; ctx.lineCap = 'round';
                ctx.beginPath(); ctx.moveTo(bx, by);
                ctx.bezierCurveTo(bx + sway2 * p.h * 0.22, by - p.h * 0.35, bx - sway * p.h * 0.2, by - p.h * 0.68, tx, ty);
                ctx.stroke();
            }
        }
    }

    function drawRays() {
        var p = palette();
        for (var i = 0; i < rays.length; i++) {
            var r = rays[i], x = r.x + Math.sin(time * r.speed + r.phase) * 60, w = r.w * (0.8 + 0.25 * Math.sin(time * 0.3 + r.phase));
            var g = ctx.createLinearGradient(0, 0, 0, H * 0.85);
            g.addColorStop(0, 'rgba(255,255,255,' + p.ray + ')'); g.addColorStop(1, 'rgba(255,255,255,0)');
            ctx.fillStyle = g;
            ctx.beginPath(); ctx.moveTo(x - w * 0.25, 0); ctx.lineTo(x + w * 0.25, 0); ctx.lineTo(x + w * 1.1 + 80, H * 0.85); ctx.lineTo(x - w * 0.9 + 80, H * 0.85); ctx.closePath(); ctx.fill();
        }
    }

    function drawBubbles() {
        for (var i = 0; i < bubbles.length; i++) {
            var b = bubbles[i], x = b.x + Math.sin(time * 1.3 + b.p) * b.wob;
            ctx.strokeStyle = 'rgba(255,255,255,.42)'; ctx.lineWidth = 1;
            ctx.beginPath(); ctx.arc(x, b.y, b.r, 0, 6.3); ctx.stroke();
            ctx.fillStyle = 'rgba(255,255,255,.12)'; ctx.fill();
            ctx.fillStyle = 'rgba(255,255,255,.7)'; ctx.beginPath(); ctx.arc(x - b.r * 0.3, b.y - b.r * 0.3, Math.max(0.6, b.r * 0.2), 0, 6.3); ctx.fill();
        }
    }

    /* ---------- Frame ---------- */
    function update(dt) {
        var i;
        for (i = 0; i < fish.length; i++) {
            var f = fish[i];
            f.x += f.dir * f.speed * dt;
            f.facing += (f.dir - f.facing) * Math.min(1, dt * 2.2);          // a slow, smooth turn
            var margin = f.L * f.z + 120;
            if ((f.dir > 0 && f.x > W + margin) || (f.dir < 0 && f.x < -margin)) {
                f.dir = Math.random() < 0.5 ? -f.dir : f.dir; f.facing = f.dir; placeFish(f, false);
            } else if (time > f.turnAt && f.x > margin && f.x < W - margin) {
                f.dir = -f.dir; f.turnAt = time + rand(30, 70);
            }
        }
        for (i = 0; i < bubbles.length; i++) {
            var b = bubbles[i]; b.y -= b.v * dt;
            if (b.y < -10) { bubbles[i] = newBubble(false); }
        }
        for (i = 0; i < specks.length; i++) {
            var s = specks[i]; s.y -= s.v * dt; s.x += Math.sin(time * 0.4 + s.p) * 4 * dt;
            if (s.y < -4) { s.y = H + 4; s.x = Math.random() * W; }
        }
    }

    function render() {
        ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
        ctx.clearRect(0, 0, W, H);
        ctx.drawImage(backdrop, 0, 0, W, H);
        drawRays();

        ctx.fillStyle = 'rgba(255,255,255,.28)';
        for (var i = 0; i < specks.length; i++) { var s = specks[i]; ctx.beginPath(); ctx.arc(s.x, s.y, s.r, 0, 6.3); ctx.fill(); }

        drawPlants();
        var drawn = false;
        for (var k = 0; k < fish.length; k++) {
            if (!drawn && fish[k].z >= 0.8) { jellies.forEach(drawJelly); drawn = true; }   // jellyfish sit between far and near fish
            drawFishObj(fish[k]);
        }
        if (!drawn) { jellies.forEach(drawJelly); }
        drawBubbles();

        // Gentle vignette keeps the eye on the centre and the sign-in card
        var v = ctx.createRadialGradient(W / 2, H / 2, Math.min(W, H) * 0.35, W / 2, H / 2, Math.max(W, H) * 0.75);
        v.addColorStop(0, 'rgba(0,18,26,0)'); v.addColorStop(1, 'rgba(0,18,26,' + (dark ? 0.5 : 0.34) + ')');
        ctx.fillStyle = v; ctx.fillRect(0, 0, W, H);
    }

    function frame(now) {
        raf = requestAnimationFrame(frame);
        var dt = Math.min(0.05, (now - last) / 1000 || 0.016); last = now;
        time += dt; update(dt); render();
    }

    function start() { if (!raf && !reduce && !document.hidden) { last = performance.now(); raf = requestAnimationFrame(frame); } }
    function stop() { if (raf) { cancelAnimationFrame(raf); raf = 0; } }

    function size() {
        W = window.innerWidth; H = window.innerHeight;
        dpr = Math.min(window.devicePixelRatio || 1, W < 700 ? 1.25 : 2);
        canvas.width = Math.max(1, W * dpr | 0); canvas.height = Math.max(1, H * dpr | 0);
        canvas.style.width = W + 'px'; canvas.style.height = H + 'px';
        buildScene();
        if (reduce || !raf) { render(); }
    }

    function theme() { dark = document.documentElement.getAttribute('data-theme') === 'dark'; }

    theme(); size();
    if (reduce) { time = 12; update(0); render(); } else { start(); }
    canvas.setAttribute('data-ready', '1');

    var resizeTimer = 0;
    window.addEventListener('resize', function () { clearTimeout(resizeTimer); resizeTimer = setTimeout(size, 150); });
    window.addEventListener('themechange', function () { theme(); buildBackdrop(); if (!raf) { render(); } });
    document.addEventListener('visibilitychange', function () { if (document.hidden) { stop(); } else { start(); } });
})();
