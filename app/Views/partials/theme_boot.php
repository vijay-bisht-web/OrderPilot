<?php /** Applies the saved theme and sidebar size before the page is drawn, so there is no flash. */ ?>
<script nonce="<?= nonce() ?>">
(function () {
    var h = document.documentElement;
    h.classList.add('js', 'no-anim');
    try {
        var t = localStorage.getItem('op-theme') === 'dark' ? 'dark' : 'light';
        h.setAttribute('data-theme', t);
        h.setAttribute('data-bs-theme', t);
        if (localStorage.getItem('op-side') === 'mini') { h.classList.add('side-mini'); }
    } catch (e) { h.setAttribute('data-theme', 'light'); }
})();
</script>
