/*
 * Keeps orders fresh without anyone pressing a button.
 *  - While OrderPilot is open and visible, asks the server every 5 minutes whether a sync is due (the server decides).
 *  - The "Sync now" button (Orders page) forces one and shows the result.
 *  - If new orders arrived, a small note offers a refresh instead of reloading the page under your hands.
 */
(function () {
    'use strict';

    var meta = document.querySelector('meta[name="csrf"]');
    if (!meta || !window.fetch) { return; }

    var token = meta.getAttribute('content');
    var button = document.getElementById('syncNow');
    var running = false;
    var toastBox = null;

    function toast(text, offerReload) {
        if (toastBox) { toastBox.remove(); }
        toastBox = document.createElement('div');
        toastBox.className = 'sync-toast';
        toastBox.setAttribute('role', 'status');

        var span = document.createElement('span');
        span.textContent = text;
        toastBox.appendChild(span);

        if (offerReload) {
            var reload = document.createElement('button');
            reload.type = 'button';
            reload.className = 'btn btn-primary btn-sm';
            reload.textContent = 'Refresh';
            reload.addEventListener('click', function () { window.location.reload(); });
            toastBox.appendChild(reload);
        }

        var close = document.createElement('button');
        close.type = 'button';
        close.className = 'sync-toast-x';
        close.setAttribute('aria-label', 'Close');
        close.textContent = '\u00d7';
        close.addEventListener('click', function () { toastBox.remove(); toastBox = null; });
        toastBox.appendChild(close);

        document.body.appendChild(toastBox);
        window.requestAnimationFrame(function () { toastBox && toastBox.classList.add('show'); });

        var mine = toastBox;
        window.setTimeout(function () { if (toastBox === mine) { mine.remove(); toastBox = null; } }, offerReload ? 20000 : 6000);
    }

    function setBusy(on) {
        if (!button) { return; }
        button.disabled = on;
        button.classList.toggle('is-syncing', on);
        button.querySelector('.sync-label').textContent = on ? 'Syncing...' : 'Sync now';
    }

    function run(force) {
        if (running) { return Promise.resolve(); }
        running = true;
        if (force) { setBusy(true); }

        var body = new FormData();
        body.append('csrf', token);
        body.append('force', force ? '1' : '0');

        return fetch('/sync/run', {
            method: 'POST',
            body: body,
            credentials: 'same-origin',
            headers: { 'X-Requested-With': 'fetch', 'Accept': 'application/json' }
        }).then(function (response) {
            return response.json();
        }).then(function (data) {
            if (data.ran) {
                if (button) { button.title = 'Last synced ' + data.at; }
                if (data.problems && data.problems.length) {
                    toast('Synced with problems: ' + data.problems[0], false);
                } else if (data.new > 0) {
                    toast(data.message, true);
                } else if (force) {
                    toast(data.message, false);
                }
            } else if (force) {
                toast(data.message || 'Could not sync.', false);
            }
        }).catch(function () {
            if (force) { toast('Could not reach the server. Try again.', false); }
        }).then(function () {
            running = false;
            setBusy(false);
        });
    }

    if (button) {
        button.addEventListener('click', function () { run(true); });
    }

    // Quiet automatic check: shortly after opening a page, then every 5 minutes while the tab is visible.
    function auto() { if (document.visibilityState === 'visible') { run(false); } }

    window.setTimeout(auto, 4000);
    window.setInterval(auto, 5 * 60 * 1000);
    document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible') { window.setTimeout(auto, 1500); } });
}());
