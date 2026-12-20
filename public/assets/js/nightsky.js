/*
 * Sign-in background: a Royal Sapphire night sky with twinkling stars and shooting stars, drawn on the graphics card
 * (WebGL2, no images). The sky behaves like still water: moving the pointer (or a finger) makes ripples that bend the
 * stars and catch the light, only where it moves, and they settle again within a second or two.
 *
 * How it works, in short:
 *   - a small grid of numbers ("heights") is the water. Every 1/60 s each cell is pulled towards its neighbours (a wave
 *     equation) and slowly loses energy, so a splash spreads and fades;
 *   - the pointer pushes the cells it passes over down; its speed decides how hard;
 *   - the grid goes to the graphics card as a texture. The shader looks at how steep the water is at every pixel, shifts
 *     where it reads the sky from by that much (the bending) and adds a light glint on the slopes facing the light;
 *   - the sky itself (colour, edge glows, stars, shooting stars) is calculated in the shader from a few formulas.
 * It stops in a hidden tab, shows one still sky when the device asks for reduced motion, and leaves the plain dark blue
 * page background in place if WebGL2 is not available.
 */
(function () {
    'use strict';

    var canvas = document.getElementById('nightsky');
    if (!canvas) { return; }

    var gl = canvas.getContext('webgl2', { alpha: false, antialias: false, powerPreference: 'low-power' });
    if (!gl) { return; }

    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    // ---------- shader ----------
    var VERT = '#version 300 es\nin vec2 a; void main() { gl_Position = vec4(a, 0.0, 1.0); }';

    var FRAG = [
        '#version 300 es',
        'precision highp float;',
        'uniform vec2 uRes;        // canvas size in CSS pixels',
        'uniform float uDpr;',
        'uniform float uTime;',
        'uniform sampler2D uH;     // the water heights',
        'uniform vec2 uGrid;       // water grid size in cells',
        'uniform float uCell;      // size of one water cell in CSS pixels',
        'uniform float uWater;     // 0 when the water is perfectly still (skips the bending)',
        'uniform vec4 uShotA[3];   // shooting star: head x, head y, direction x, direction y',
        'uniform vec2 uShotB[3];   // shooting star: tail length, brightness (0 = not flying)',
        'out vec4 outColor;',
        '',
        'float hash(vec2 p) { p = fract(p * vec2(123.34, 456.21)); p += dot(p, p + 45.32); return fract(p.x * p.y); }',
        'float cellH(ivec2 c) { c = clamp(c, ivec2(0), ivec2(uGrid) - 1); return texelFetch(uH, c, 0).r; }',
        'float height(vec2 p) {',
        '    vec2 g = p / uCell - 0.5; ivec2 i = ivec2(floor(g)); vec2 f = g - vec2(i);',
        '    return mix(mix(cellH(i), cellH(i + ivec2(1, 0)), f.x), mix(cellH(i + ivec2(0, 1)), cellH(i + ivec2(1, 1)), f.x), f.y);',
        '}',
        'vec3 tint(float h) { return h < 0.3 ? vec3(0.49, 0.70, 1.0) : (h < 0.6 ? vec3(0.90, 0.94, 1.0) : vec3(1.0)); }',
        '',
        '// one layer of stars: every square of the sky holds at most one star at a random spot',
        'vec3 stars(vec2 p, float cs, float prob, float rMin, float rMax, bool big) {',
        '    vec2 id = floor(p / cs); vec2 f = p - id * cs;',
        '    float h0 = hash(id), h1 = hash(id + 7.1), h2 = hash(id + 13.7), h3 = hash(id + 29.3), h4 = hash(id + 41.9);',
        '    if (h0 > prob) { return vec3(0.0); }',
        '    float m = big ? 12.0 : 4.0;',
        '    vec2 pos = vec2(m + (cs - 2.0 * m) * h1, m + (cs - 2.0 * m) * h2);',
        '    vec2 d = f - pos; float dist = length(d);',
        '    float r = mix(rMin, rMax, h3), a = 0.35 + 0.65 * h3;',
        '    float tw = 0.55 + 0.45 * sin(uTime * (0.8 + 2.4 * h4) + 40.0 * h1);',
        '    vec3 c = tint(h4);',
        '    float v = smoothstep(r + 0.8, r - 0.1, dist) * a * tw;',
        '    vec3 col = c * v;',
        '    if (big) {',
        '        float L = 5.0 + 3.0 * tw;',
        '        float cross = (1.0 - smoothstep(0.0, 0.8, abs(d.y))) * (1.0 - smoothstep(0.0, L, abs(d.x)))',
        '                    + (1.0 - smoothstep(0.0, 0.8, abs(d.x))) * (1.0 - smoothstep(0.0, L, abs(d.y)));',
        '        col += c * cross * 0.55 * a * tw;',
        '        col += vec3(0.49, 0.70, 1.0) * exp(-dot(d, d) / 18.0) * 0.4 * tw;',
        '    }',
        '    return col;',
        '}',
        '',
        'vec3 shots(vec2 p) {',
        '    vec3 acc = vec3(0.0);',
        '    for (int i = 0; i < 3; i++) {',
        '        vec2 B = uShotB[i]; if (B.y <= 0.0) { continue; }',
        '        vec4 A = uShotA[i]; vec2 rel = p - A.xy; vec2 dir = A.zw;',
        '        float along = -dot(rel, dir); float perp = dot(rel, vec2(-dir.y, dir.x));',
        '        float tail = step(0.0, along) * pow(max(0.0, 1.0 - along / B.x), 1.6);',
        '        float core = exp(-perp * perp / 2.88) * tail;',
        '        float head = exp(-dot(rel, rel) / 50.0);',
        '        vec3 c = mix(vec3(1.0), vec3(0.49, 0.70, 1.0), clamp(along / B.x * 1.5, 0.0, 1.0));',
        '        acc += B.y * (core * c + head);',
        '    }',
        '    return acc;',
        '}',
        '',
        'vec3 sky(vec2 p) {',
        '    vec3 col = vec3(9.0, 23.0, 71.0) / 255.0;                       // Royal Sapphire #091747',
        '    vec3 glow = vec3(13.0, 44.0, 142.0) / 255.0;                    // #0D2C8E, soft light at both edges',
        '    col = mix(col, glow, 0.75 * max(0.0, 1.0 - length(p - vec2(0.0, uRes.y * 0.45)) / 260.0));',
        '    col = mix(col, glow, 0.75 * max(0.0, 1.0 - length(p - vec2(uRes.x, uRes.y * 0.55)) / 260.0));',
        '    col += stars(p, 36.0, 0.90, 0.5, 1.2, false);',
        '    col += stars(p + 500.0, 72.0, 0.40, 0.8, 1.5, false);',
        '    col += stars(p + 900.0, 150.0, 0.55, 1.3, 2.1, true);',
        '    col += shots(p);',
        '    return col;',
        '}',
        '',
        'void main() {',
        '    vec2 p = vec2(gl_FragCoord.x, uRes.y * uDpr - gl_FragCoord.y) / uDpr;',
        '    vec2 q = p; float glint = 0.0;',
        '    if (uWater > 0.5) {',
        '        float dx = height(p + vec2(uCell, 0.0)) - height(p - vec2(uCell, 0.0));',
        '        float dy = height(p + vec2(0.0, uCell)) - height(p - vec2(0.0, uCell));',
        '        float k = 2.0 / uCell;                                      // same look whatever the cell size',
        '        q = p + vec2(dx, dy) * 0.85 * k;                            // bend the sky',
        '        glint = max(0.0, -dx * 0.7 - dy * 0.9) * 3.6 * k;           // light on the slopes facing the light',
        '    }',
        '    vec3 col = sky(q) + glint * vec3(0.85, 0.95, 1.1) / 255.0 * 1.0;',
        '    outColor = vec4(clamp(col, 0.0, 1.0), 1.0);',
        '}'
    ].join('\n');

    function compile(type, src) {
        var s = gl.createShader(type);
        gl.shaderSource(s, src); gl.compileShader(s);
        return gl.getShaderParameter(s, gl.COMPILE_STATUS) ? s : null;
    }
    var vs = compile(gl.VERTEX_SHADER, VERT), fs = compile(gl.FRAGMENT_SHADER, FRAG);
    if (!vs || !fs) { return; }
    var prog = gl.createProgram();
    gl.attachShader(prog, vs); gl.attachShader(prog, fs); gl.linkProgram(prog);
    if (!gl.getProgramParameter(prog, gl.LINK_STATUS)) { return; }
    gl.useProgram(prog);

    var buf = gl.createBuffer();
    gl.bindBuffer(gl.ARRAY_BUFFER, buf);
    gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1, -1, 3, -1, -1, 3]), gl.STATIC_DRAW);   // one big triangle covers the screen
    var loc = gl.getAttribLocation(prog, 'a');
    gl.enableVertexAttribArray(loc);
    gl.vertexAttribPointer(loc, 2, gl.FLOAT, false, 0, 0);

    var U = {};
    ['uRes', 'uDpr', 'uTime', 'uH', 'uGrid', 'uCell', 'uWater', 'uShotA', 'uShotB'].forEach(function (n) { U[n] = gl.getUniformLocation(prog, n); });

    var tex = gl.createTexture();
    gl.activeTexture(gl.TEXTURE0);
    gl.bindTexture(gl.TEXTURE_2D, tex);
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.NEAREST);
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MAG_FILTER, gl.NEAREST);
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, gl.CLAMP_TO_EDGE);
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE);
    gl.pixelStorei(gl.UNPACK_ALIGNMENT, 1);
    gl.uniform1i(U.uH, 0);

    // ---------- water ----------
    var W = 0, H = 0, dpr = 1, cell = 3, gw = 0, gh = 0, h1, h2, active = 0;

    function resize() {
        dpr = Math.min(window.devicePixelRatio || 1, 2);
        W = window.innerWidth; H = window.innerHeight;
        canvas.width = Math.round(W * dpr); canvas.height = Math.round(H * dpr);
        gl.viewport(0, 0, canvas.width, canvas.height);
        cell = Math.max(3, Math.ceil(Math.max(W, H) / 640));     // never more than about 640 cells across
        gw = Math.ceil(W / cell) + 2; gh = Math.ceil(H / cell) + 2;
        h1 = new Float32Array(gw * gh); h2 = new Float32Array(gw * gh);
        active = 0;
        upload();
    }

    function upload() {
        gl.texImage2D(gl.TEXTURE_2D, 0, gl.R32F, gw, gh, 0, gl.RED, gl.FLOAT, h1);
    }

    function poke(x0, y0, x1, y1, strength) {
        var ax = x0 / cell, ay = y0 / cell, bx = x1 / cell, by = y1 / cell;
        var len = Math.hypot(bx - ax, by - ay), n = Math.max(1, Math.ceil(len / 1.5)), r = 14 / cell, amp = -strength * 30 * 0.12;
        for (var k = 0; k <= n; k++) {
            var x = ax + (bx - ax) * k / n, y = ay + (by - ay) * k / n;
            var i0 = Math.max(2, Math.floor(x - r)), i1 = Math.min(gw - 3, Math.ceil(x + r));
            var j0 = Math.max(2, Math.floor(y - r)), j1 = Math.min(gh - 3, Math.ceil(y + r));
            for (var j = j0; j <= j1; j++) {
                for (var i = i0; i <= i1; i++) {
                    var d = Math.hypot(i - x, j - y);
                    if (d <= r) { h1[j * gw + i] += amp * (1 - d / r); }
                }
            }
        }
        active = 360;     // keep simulating for about six seconds after the last touch
    }

    function step() {
        var damp = 0.976, w = gw, hh = gh, a = h1, b = h2;
        for (var y = 1; y < hh - 1; y++) {
            var row = y * w;
            for (var x = 1; x < w - 1; x++) {
                var i = row + x;
                b[i] = ((a[i - 1] + a[i + 1] + a[i - w] + a[i + w]) * 0.5 - b[i]) * damp;
            }
        }
        h1 = b; h2 = a;
    }

    // ---------- pointer ----------
    var last = null;
    function onMove(e) {
        var now = e.timeStamp || performance.now();
        if (last && now - last.t < 500) {
            var dist = Math.hypot(e.clientX - last.x, e.clientY - last.y);
            if (dist > 0.5) {
                var v = dist / Math.max(4, now - last.t) * 1000;      // pixels per second
                poke(last.x, last.y, e.clientX, e.clientY, Math.min(v / 40, 12));
            }
        }
        last = { x: e.clientX, y: e.clientY, t: now };
    }
    function forget() { last = null; }

    // ---------- shooting stars ----------
    var shots = [], nextShot = 1.2;
    function spawnShot(t) {
        var ang = 0.45 + Math.random() * 0.55;
        shots.push({ t0: t, x: -0.05 * W + Math.random() * 0.85 * W, y: Math.random() * 0.35 * H, dx: Math.cos(ang), dy: Math.sin(ang),
                     len: 150 + Math.random() * 100, sp: 480 + Math.random() * 160 });
    }
    var shotA = new Float32Array(12), shotB = new Float32Array(6);
    function updateShots(t) {
        if (t >= nextShot) {
            if (shots.length < 3) { spawnShot(t); if (Math.random() < 0.3 && shots.length < 3) { spawnShot(t + 0.25); } }
            nextShot = t + 2.2 + Math.random() * 3.8;
        }
        shots = shots.filter(function (s) { return t - s.t0 < 1.4; });
        for (var i = 0; i < 3; i++) {
            var s = shots[i];
            if (!s || t < s.t0) { shotB[i * 2] = 1; shotB[i * 2 + 1] = 0; continue; }
            var u = t - s.t0, d = u * s.sp;
            shotA[i * 4] = s.x + s.dx * d; shotA[i * 4 + 1] = s.y + s.dy * d; shotA[i * 4 + 2] = s.dx; shotA[i * 4 + 3] = s.dy;
            shotB[i * 2] = s.len;
            shotB[i * 2 + 1] = u < 0.15 ? u / 0.15 : Math.max(0, 1 - (u - 0.15) / 1.25);
        }
    }

    // ---------- draw ----------
    function draw(t) {
        gl.uniform2f(U.uRes, W, H);
        gl.uniform1f(U.uDpr, dpr);
        gl.uniform1f(U.uTime, t);
        gl.uniform2f(U.uGrid, gw, gh);
        gl.uniform1f(U.uCell, cell);
        gl.uniform1f(U.uWater, active > 0 ? 1 : 0);
        gl.uniform4fv(U.uShotA, shotA);
        gl.uniform2fv(U.uShotB, shotB);
        gl.drawArrays(gl.TRIANGLES, 0, 3);
    }

    resize();
    var rt;
    window.addEventListener('resize', function () { clearTimeout(rt); rt = setTimeout(function () { resize(); if (reduce) { draw(3); } }, 120); });

    if (reduce) {     // one still sky, nothing moves
        for (var z = 0; z < 3; z++) { shotB[z * 2] = 1; shotB[z * 2 + 1] = 0; }
        draw(3);
        return;
    }

    window.addEventListener('pointermove', onMove, { passive: true });
    window.addEventListener('pointerdown', onMove, { passive: true });
    window.addEventListener('pointerup', forget);
    window.addEventListener('blur', forget);
    document.addEventListener('mouseleave', forget);

    var t0 = performance.now(), prev = t0, acc = 0, clock = 0;
    function frame(now) {
        var dt = Math.min(0.05, (now - prev) / 1000); prev = now; clock += dt;
        updateShots(clock);
        if (active > 0) {
            acc += dt;
            var steps = 0;
            while (acc >= 1 / 60 && steps < 4) { step(); acc -= 1 / 60; steps++; active--; }
            if (steps > 0) { upload(); }
            if (acc > 0.1) { acc = 0; }
        }
        draw(clock);
        requestAnimationFrame(frame);
    }
    requestAnimationFrame(function (now) { prev = now; frame(now); });
})();
