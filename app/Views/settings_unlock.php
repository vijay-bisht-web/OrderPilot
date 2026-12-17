<h1 class="h4 mb-3">Confirm your password</h1>
<div class="card" style="max-width: 460px;"><div class="card-body">
    <p class="text-muted small mb-3">
        Your Shopify, Delhivery and WooCommerce keys control your shop. To add, change or remove one,
        confirm it is really you. This stays unlocked for 10 minutes.
    </p>
    <form method="post" action="/settings/unlock">
        <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
        <input type="hidden" name="next" value="<?= e($next) ?>">
        <label class="form-label" for="unlockPassword">Your password</label>
        <input type="password" id="unlockPassword" name="password" class="form-control mb-3" autocomplete="current-password" required autofocus>
        <button class="btn btn-primary">Unlock</button>
        <a class="btn btn-outline-secondary" href="/settings">Cancel</a>
    </form>
</div></div>
