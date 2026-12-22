/*
 * Filters and search boxes apply by themselves: pick something or stop typing and the list updates.
 * Works on every page whose filter bar is a plain GET form (Orders, Products, Customers, Shipments, Inventory, Reports).
 */
(function () {
    'use strict';

    var forms = document.querySelectorAll('main form[method="get"]');
    var key = 'op_filter_focus';
    var delay = 500;

    function eligible(form) {
        return !form.target && !form.classList.contains('dropdown-menu') && form.id !== 'labelForm'
            && !/export|label|template/.test(form.getAttribute('action') || '');
    }

    Array.prototype.forEach.call(forms, function (form) {
        if (!eligible(form)) { return; }

        var timer = null;
        var composing = false;

        // The Filter button is not needed any more
        Array.prototype.forEach.call(form.querySelectorAll('button'), function (button) {
            if (/^\s*filter\s*$/i.test(button.textContent) && button.type !== 'button') { button.hidden = true; }
        });

        function send() {
            window.clearTimeout(timer);
            var active = document.activeElement;

            if (active && active.name && form.contains(active) && /^(text|search|tel|number|email)?$/.test(active.type || '')) {
                try {
                    sessionStorage.setItem(key, JSON.stringify({ path: location.pathname, name: active.name, pos: active.selectionStart }));
                } catch (error) { /* private mode: the list still updates */ }
            }

            if (form.requestSubmit) { form.requestSubmit(); } else { form.submit(); }
        }

        form.addEventListener('compositionstart', function () { composing = true; });
        form.addEventListener('compositionend', function () { composing = false; });

        form.addEventListener('input', function (event) {
            var field = event.target;

            if (field.tagName === 'SELECT' || field.type === 'date' || field.type === 'checkbox' || field.type === 'radio') { return; }
            if (field.type === 'hidden' || composing || field.hasAttribute('data-dp-text')) { return; }   // dates apply when complete, see datepicker.js

            window.clearTimeout(timer);
            timer = window.setTimeout(send, delay);
        });

        form.addEventListener('change', function (event) {
            var field = event.target;

            if (field.tagName === 'SELECT' || field.type === 'date' || field.classList.contains('dp-value') || field.type === 'checkbox' || field.type === 'radio') { send(); }
        });
    });

    // After the page reloads with the new results, put the cursor back where you were typing
    try {
        var saved = JSON.parse(sessionStorage.getItem(key) || 'null');
        sessionStorage.removeItem(key);

        if (saved && saved.path === location.pathname) {
            var field = document.querySelector('main form[method="get"] [name="' + saved.name + '"]');

            if (field) {
                field.focus();
                var end = field.value.length;
                if (field.setSelectionRange) { field.setSelectionRange(end, end); }
            }
        }
    } catch (error) { /* ignore */ }
}());
