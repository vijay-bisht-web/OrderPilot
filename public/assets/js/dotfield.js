/*
 * Login background: a grid of tiny dots. Dots under the pointer rise in a dome and glow white, then settle again.
 * WebGL, one small canvas script, no libraries. It draws only while something is moving.
 * The numbers to tune are in the settings block below.
 */
(function () {
    'use strict';

    var canvas = document.getElementById('dotfield');
    var gl = canvas && canvas.getContext('webgl', { alpha: false, antialias: true, powerPreference: 'low-power' });
    if (!gl) { return; }                                        // the CSS dot pattern stays

    var coarse = window.matchMedia('(pointer: coarse)').matches;
    var reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    // settings
    var SPACING = coarse ? 26 : 20;   // px between dots
    var RADIUS = coarse ? 100 : 150;   // size of the dome
    var LIFT = coarse ? 34 : 52;      // how high the middle rises
    var RISE = 0.075, FALL = 0.22;    // seconds: how quickly a dot goes up and comes back down

    var VERT = [
        'attribute vec3 a;',                                    // x, y of the grid point, and how far it is raised (0..1)
        'uniform vec2 uRes; uniform float uDpr, uLift;',
        'varying float vH;',
        'void main() {',
        '    vH = a.z;',
        '    vec2 p = vec2(a.x, a.y - a.z * uLift);',           // straight up: no sideways stretching
        '    gl_Position = vec4(p.x / uRes.x * 2.0 - 1.0, 1.0 - p.y / uRes.y * 2.0, 0.0, 1.0);',
        '    gl_PointSize = (2.2 + a.z * 13.0) * uDpr;',        // nearer to the eye = bigger, with room for the glow
        '}'
    ].join('\n');

    var FRAG = [
        'precision mediump float;',
        'varying float vH;',
        'void main() {',
        '    vec2 q = (gl_PointCoord - 0.5) * 2.0; float d = length(q);',
        '    float core = mix(0.82, 0.34, clamp(vH * 3.0, 0.0, 1.0));',   // the solid bead inside the point
        '    float bead = 1.0 - smoothstep(core - 0.14, core + 0.14, d);',
        '    float light = 0.78 + 0.22 * max(0.0, 1.0 - length(q / core - vec2(-0.35, -0.45)));',   // lit from the top left
        '    float halo = exp(-d * d * 5.0) * vH * vH * 0.42 * (1.0 - smoothstep(0.75, 1.0, d));',
        '    float a = clamp(bead * (0.17 + 0.83 * vH) + halo, 0.0, 1.0);',
        '    gl_FragColor = vec4(vec3(a * mix(1.0, mix(light, 1.0, halo), min(1.0, vH * 3.0))), a);',
        '}'
    ].join('\n');

    var U, loc, buffer;
    var W = 0, H = 0, cols = 0, rows = 0, count = 0, dots;
    var pointer = null, smooth = null, frameId = 0, previous = 0, live = new Set();

    function shader(type, source) {
        var s = gl.createShader(type);
        gl.shaderSource(s, source);
        gl.compileShader(s);
        return s;
    }

    function setup() {
        var program = gl.createProgram();
        gl.attachShader(program, shader(gl.VERTEX_SHADER, VERT));
        gl.attachShader(program, shader(gl.FRAGMENT_SHADER, FRAG));
        gl.linkProgram(program);
        if (!gl.getProgramParameter(program, gl.LINK_STATUS)) { return false; }
        gl.useProgram(program);
        U = {};
        ['uRes', 'uDpr', 'uLift'].forEach(function (n) { U[n] = gl.getUniformLocation(program, n); });
        loc = gl.getAttribLocation(program, 'a');
        gl.enableVertexAttribArray(loc);
        buffer = gl.createBuffer();
        gl.bindBuffer(gl.ARRAY_BUFFER, buffer);
        gl.enable(gl.BLEND);
        gl.blendFunc(gl.ONE, gl.ONE_MINUS_SRC_ALPHA);
        gl.clearColor(0, 0, 0, 1);
        return true;
    }

    function resize() {
        var dpr = Math.min(window.devicePixelRatio || 1, coarse ? 1.5 : 2);
        W = window.innerWidth;
        H = window.innerHeight;
        canvas.width = Math.round(W * dpr);
        canvas.height = Math.round(H * dpr);
        gl.viewport(0, 0, canvas.width, canvas.height);
        gl.uniform2f(U.uRes, W, H);
        gl.uniform1f(U.uDpr, dpr);
        gl.uniform1f(U.uLift, LIFT);

        cols = Math.floor(W / SPACING) + 1;
        rows = Math.floor(H / SPACING) + 1;
        count = cols * rows;
        dots = new Float32Array(count * 3);                     // x, y, height of every dot
        live.clear();
        var left = (W - (cols - 1) * SPACING) / 2, top = (H - (rows - 1) * SPACING) / 2;
        for (var i = 0; i < count; i++) {
            dots[i * 3] = left + (i % cols) * SPACING;
            dots[i * 3 + 1] = top + Math.floor(i / cols) * SPACING;
        }
        wake();
    }

    function target(i) {
        if (!smooth || !pointer) { return 0; }
        var dx = dots[i * 3] - smooth.x, dy = dots[i * 3 + 1] - smooth.y;
        var t = 1 - (dx * dx + dy * dy) / (RADIUS * RADIUS);
        return t > 0 ? t * t : 0;                               // a soft dome, highest under the pointer
    }

    function frame(now) {
        var dt = Math.min(0.05, previous ? (now - previous) / 1000 : 0.016);
        previous = now;

        if (pointer) {
            // follow the pointer with a tiny lag, which removes jitter
            var k = 1 - Math.exp(-dt / 0.045);
            smooth = smooth ? { x: smooth.x + (pointer.x - smooth.x) * k, y: smooth.y + (pointer.y - smooth.y) * k } : { x: pointer.x, y: pointer.y };
            var c0 = Math.max(0, Math.floor((smooth.x - RADIUS) / SPACING) - 1), c1 = Math.min(cols - 1, Math.ceil((smooth.x + RADIUS) / SPACING) + 1);
            var r0 = Math.max(0, Math.floor((smooth.y - RADIUS) / SPACING) - 1), r1 = Math.min(rows - 1, Math.ceil((smooth.y + RADIUS) / SPACING) + 1);
            for (var r = r0; r <= r1; r++) {
                for (var c = c0; c <= c1; c++) {
                    if (target(r * cols + c) > 0) { live.add(r * cols + c); }
                }
            }
        }

        var moving = !!pointer && (Math.abs(pointer.x - smooth.x) + Math.abs(pointer.y - smooth.y) > 0.3);
        live.forEach(function (i) {
            var goal = target(i), h = dots[i * 3 + 2];
            h += (goal - h) * (1 - Math.exp(-dt / (goal > h ? RISE : FALL)));
            if (Math.abs(goal - h) > 0.002) { moving = true; }
            if (goal === 0 && h < 0.004) { h = 0; live.delete(i); }
            dots[i * 3 + 2] = h;
        });

        // one dot per grid point: a raised dot moves up, leaving nothing behind
        gl.clear(gl.COLOR_BUFFER_BIT);
        gl.bufferData(gl.ARRAY_BUFFER, dots, gl.DYNAMIC_DRAW);
        gl.vertexAttribPointer(loc, 3, gl.FLOAT, false, 0, 0);
        gl.drawArrays(gl.POINTS, 0, count);

        if (moving) {
            frameId = requestAnimationFrame(frame);
        } else {
            frameId = 0;                                        // resting: no work until the pointer moves again
            previous = 0;
        }
    }

    function wake() {
        if (!frameId) { frameId = requestAnimationFrame(frame); }
    }

    var release;
    function move(e) {
        clearTimeout(release);
        pointer = { x: e.clientX, y: e.clientY };
        wake();
    }

    function leave() {
        pointer = null;
        smooth = null;
        wake();
    }

    if (!setup()) { return; }
    resize();

    var timer;
    window.addEventListener('resize', function () { clearTimeout(timer); timer = setTimeout(resize, 120); });
    canvas.addEventListener('webglcontextlost', function (e) { e.preventDefault(); cancelAnimationFrame(frameId); frameId = 0; });
    canvas.addEventListener('webglcontextrestored', function () { if (setup()) { resize(); } });

    if (reduce) { return; }                                     // still grid when the device asks for less motion

    window.addEventListener('pointermove', move, { passive: true });
    window.addEventListener('pointerdown', move, { passive: true });
    window.addEventListener('pointerup', function (e) { if (e.pointerType !== 'mouse') { release = setTimeout(leave, 450); } });   // let a quick tap rise first
    window.addEventListener('pointercancel', leave);
    window.addEventListener('blur', leave);
    document.documentElement.addEventListener('mouseleave', leave);
})();
