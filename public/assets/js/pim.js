/* PIM: add-product form, picture uploads and the catalogue maker. */
(function () {
    'use strict';
    var headers = { 'X-Requested-With': 'fetch', 'Accept': 'application/json' };

    function send(url, data) {
        return fetch(url, { method: 'POST', body: data, headers: headers, credentials: 'same-origin' })
            .then(function (r) { return r.json(); })
            .then(function (j) { if (!j.ok) { throw new Error(j.error || 'Something went wrong.'); } return j; });
    }

    // Phone photos are huge: shrink to 1600px before sending, so uploads are quick and fit the server's limits.
    function shrink(file) {
        if (!window.createImageBitmap) { return Promise.resolve(file); }
        return createImageBitmap(file, { imageOrientation: 'from-image' }).then(function (bmp) {
            var scale = Math.min(1, 1600 / Math.max(bmp.width, bmp.height));
            var canvas = document.createElement('canvas');
            canvas.width = Math.round(bmp.width * scale);
            canvas.height = Math.round(bmp.height * scale);
            var ctx = canvas.getContext('2d');
            ctx.fillStyle = '#fff';
            ctx.fillRect(0, 0, canvas.width, canvas.height);
            ctx.drawImage(bmp, 0, 0, canvas.width, canvas.height);
            return new Promise(function (done) { canvas.toBlob(function (b) { done(b || file); }, 'image/jpeg', 0.88); });
        }).catch(function () { return file; });
    }

    function uploadAll(files, id, csrf) {
        return files.reduce(function (chain, file) {
            return chain.then(function () {
                return shrink(file).then(function (blob) {
                    var data = new FormData();
                    data.append('csrf', csrf);
                    data.append('id', id);
                    data.append('image', blob, 'picture.jpg');
                    return send('/pim/product/image', data);
                });
            });
        }, Promise.resolve());
    }

    function images(list) {
        return Array.prototype.filter.call(list, function (f) { return /^image\/(jpeg|png|webp)$/.test(f.type); });
    }

    function showError(message) {
        var box = document.querySelector('[data-error]');
        if (box) { box.textContent = message; box.hidden = false; box.scrollIntoView({ block: 'center' }); }
    }

    var chosen = [];
    document.querySelectorAll('[data-drop]').forEach(function (drop) {
        var input = drop.querySelector('[data-files]');
        function take(list) {
            var files = images(list);
            if (!files.length) { return; }
            var id = drop.getAttribute('data-upload-to');
            if (id) {
                drop.classList.add('is-busy');
                drop.querySelector('strong').textContent = 'Uploading…';
                uploadAll(files, id, drop.getAttribute('data-csrf'))
                    .then(function () { location.reload(); })
                    .catch(function (e) { drop.classList.remove('is-busy'); drop.querySelector('strong').textContent = 'Drop pictures here or tap to upload'; showError(e.message); });
                return;
            }
            var previews = document.querySelector('[data-previews]');
            files.forEach(function (file) {
                chosen.push(file);
                var img = document.createElement('img');
                img.src = URL.createObjectURL(file);
                img.alt = file.name;
                previews.appendChild(img);
            });
        }
        input.addEventListener('change', function () { take(input.files); input.value = ''; });
        ['dragenter', 'dragover'].forEach(function (n) { drop.addEventListener(n, function (e) { e.preventDefault(); drop.classList.add('is-over'); }); });
        ['dragleave', 'drop'].forEach(function (n) { drop.addEventListener(n, function (e) { e.preventDefault(); drop.classList.remove('is-over'); }); });
        drop.addEventListener('drop', function (e) { take(e.dataTransfer.files); });
    });

    var form = document.getElementById('pimNewProduct');
    if (form) {
        var rows = form.querySelector('[data-variants]');
        var count = 1;
        form.querySelector('[data-add-variant]').addEventListener('click', function () {
            var row = rows.firstElementChild.cloneNode(true);
            row.querySelectorAll('input').forEach(function (i) {
                i.name = i.name.replace(/\[\d+\]/, '[' + count + ']');
                if (!/price|gst/.test(i.name)) { i.value = ''; }
            });
            count++;
            rows.appendChild(row);
        });
        var createdId = 0;
        form.addEventListener('submit', function (e) {
            e.preventDefault();
            var csrf = form.querySelector('[name=csrf]').value;
            var button = form.querySelector('[data-save]');
            button.disabled = true;
            // if only a picture failed last time, do not create the product a second time
            var created = createdId ? Promise.resolve({ id: createdId }) : send('/pim/product/new', new FormData(form));
            created.then(function (j) {
                createdId = j.id;
                return uploadAll(chosen, j.id, csrf).then(function () { location.href = '/pim/product?id=' + j.id; });
            }).catch(function (err) {
                button.disabled = false;
                showError(createdId ? 'The product is saved, but a picture failed: ' + err.message + ' Open it from the catalogue to add pictures.' : err.message);
            });
        });
    }

    var all = document.querySelector('[data-check-all]');
    if (all) {
        all.addEventListener('change', function () {
            document.querySelectorAll('.pim-pick input').forEach(function (i) { i.checked = all.checked; });
        });
    }
})();
