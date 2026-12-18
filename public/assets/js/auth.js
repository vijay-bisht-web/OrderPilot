/* Sign-in page behaviour: sends the form without reloading, shows a sliding popup when something is wrong
   (what the visitor typed stays in the boxes), and gives the glass card a soft tilt that follows the pointer.
   Without JavaScript the form still works as a normal page post. */
(function () {
    'use strict';

    var form = document.querySelector('form[data-auth]');
    var card = document.querySelector('.auth-card');
    var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    /* ---------- Popup ---------- */
    var stack = null;
    function ntf(message, kind) {
        if (!stack) {
            stack = document.createElement('div');
            stack.className = 'ntfs';
            stack.setAttribute('aria-live', 'assertive');
            document.body.appendChild(stack);
        }
        while (stack.children.length >= 3) { stack.removeChild(stack.firstChild); }

        var box = document.createElement('div');
        box.className = 'ntf ntf-' + (kind || 'error');
        box.setAttribute('role', 'alert');

        var icon = document.createElement('span');
        icon.className = 'ntf-icon';
        icon.textContent = kind === 'ok' ? '\u2713' : '!';
        var text = document.createElement('span');
        text.className = 'ntf-text';
        text.textContent = message;
        var close = document.createElement('button');
        close.type = 'button'; close.className = 'ntf-close'; close.setAttribute('aria-label', 'Dismiss');
        close.textContent = '\u00D7';
        var bar = document.createElement('span');
        bar.className = 'ntf-bar';

        box.appendChild(icon); box.appendChild(text); box.appendChild(close); box.appendChild(bar);
        stack.appendChild(box);
        requestAnimationFrame(function () { requestAnimationFrame(function () { box.classList.add('in'); }); });

        var timer = 0, left = 5200, started = 0;
        function dismiss() {
            clearTimeout(timer);
            box.classList.remove('in'); box.classList.add('out');
            setTimeout(function () { if (box.parentNode) { box.parentNode.removeChild(box); } }, 380);
        }
        function arm() { started = Date.now(); timer = setTimeout(dismiss, left); bar.style.animationPlayState = 'running'; }
        bar.style.animationDuration = left + 'ms';
        box.addEventListener('mouseenter', function () { clearTimeout(timer); left -= Date.now() - started; bar.style.animationPlayState = 'paused'; });
        box.addEventListener('mouseleave', function () { if (left < 400) { left = 400; } arm(); });
        close.addEventListener('click', dismiss);
        arm();
    }

    /* ---------- Ajax sign-in ---------- */
    if (form && window.fetch && window.FormData) {
        var button = form.querySelector('button[type="submit"]');
        var busy = false;

        var setBusy = function (on) {
            busy = on;
            button.disabled = on;
            button.classList.toggle('is-busy', on);
        };

        // Coming back with the Back button should not leave the button stuck
        window.addEventListener('pageshow', function () { setBusy(false); });

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            if (busy) { return; }
            setBusy(true);

            fetch(form.getAttribute('action') || window.location.pathname, {
                method: 'POST',
                body: new FormData(form),
                credentials: 'same-origin',
                headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' }
            }).then(function (response) {
                return response.json().then(function (data) { return { data: data }; }, function () { return { data: null }; });
            }).then(function (result) {
                var data = result.data;

                if (data && data.ok && data.redirect) {
                    if (card) { card.classList.add('done'); }
                    window.location.assign(data.redirect);       // the button stays busy until the next page opens
                    return;
                }

                fail((data && data.error) || 'Something went wrong. Please try again.');
            }).catch(function () {
                fail('Could not reach the server. Check your connection and try again.');
            });
        });

        var fail = function (message) {
            setBusy(false);
            ntf(message, 'error');
            if (card && !reduce) {
                card.classList.remove('shake'); void card.offsetWidth; card.classList.add('shake');
            }
            if (window.turnstile) { try { window.turnstile.reset(); } catch (e) { /* the check will reload itself */ } }
            // Keep what was typed; put the cursor back on the last box so it can be corrected
            var fields = form.querySelectorAll('input:not([type="hidden"])');
            var target = fields[fields.length - 1];
            if (target) { target.focus(); if (target.select) { target.select(); } }
        };
    }

    /* ---------- Glass tilt and light that follows the pointer ---------- */
    if (card && !reduce && window.matchMedia && window.matchMedia('(hover: hover) and (pointer: fine)').matches) {
        var frame = 0, px = 0, py = 0;
        var apply = function () {
            frame = 0;
            var r = card.getBoundingClientRect();
            var nx = (px - (r.left + r.width / 2)) / Math.max(window.innerWidth, 1);
            var ny = (py - (r.top + r.height / 2)) / Math.max(window.innerHeight, 1);
            card.style.setProperty('--ry', (nx * 7).toFixed(2) + 'deg');
            card.style.setProperty('--rx', (-ny * 7).toFixed(2) + 'deg');
            card.style.setProperty('--mx', Math.max(0, Math.min(100, ((px - r.left) / r.width) * 100)).toFixed(1) + '%');
            card.style.setProperty('--my', Math.max(0, Math.min(100, ((py - r.top) / r.height) * 100)).toFixed(1) + '%');
        };
        window.addEventListener('pointermove', function (e) {
            px = e.clientX; py = e.clientY;
            if (!frame) { frame = requestAnimationFrame(apply); }
        }, { passive: true });
    }
})();
