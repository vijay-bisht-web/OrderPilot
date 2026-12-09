<div class="d-flex justify-content-between align-items-center mb-4">
    <h1 class="h4 mb-0">Customers</h1>
    <div class="d-flex gap-2">
        <a href="/import" class="btn btn-outline-primary btn-sm">Bulk import</a>
        <a href="/customers/export" class="btn btn-outline-success btn-sm">Export CSV</a>
    </div>
</div>

<?php if ($error !== ''): ?>
    <div class="alert alert-danger"><?= e($error) ?></div>
<?php endif; ?>

<form method="post" action="/customers" class="card card-body mb-4">
    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
    <div class="row g-2">
        <div class="col-md-4"><input name="name" class="form-control" placeholder="Name" maxlength="150" required></div>
        <div class="col-md-4"><input name="phone" class="form-control" placeholder="Phone" maxlength="20" required></div>
        <div class="col-md-4"><input type="email" name="email" class="form-control" placeholder="Email (optional)" maxlength="150"></div>
        <div class="col-12"><input name="address" class="form-control" placeholder="Address" maxlength="255"></div>
        <div class="col-md-4"><input name="city" class="form-control" placeholder="City" maxlength="100"></div>
        <div class="col-md-4"><input name="state" class="form-control" placeholder="State" maxlength="100"></div>
        <div class="col-md-4"><input name="pincode" class="form-control" placeholder="Pincode" maxlength="10"></div>
        <div class="col-12"><button class="btn btn-primary">Add customer</button></div>
    </div>
</form>

<form method="get" action="/customers" class="d-flex gap-2 mb-3">
    <input name="search" class="form-control" placeholder="Search name or phone" value="<?= e($search) ?>">
    <button class="btn btn-outline-primary">Search</button>
</form>

<table class="table table-bordered bg-white">
    <tr><th>Name</th><th>Phone</th><th>Email</th><th>City</th><th>Pincode</th></tr>
    <?php foreach ($customers as $customer): ?>
        <tr>
            <td><?= e($customer['name']) ?></td>
            <td><?= e($customer['phone']) ?></td>
            <td><?= e($customer['email']) ?></td>
            <td><?= e($customer['city']) ?></td>
            <td><?= e($customer['pincode']) ?></td>
        </tr>
    <?php endforeach; ?>
</table>
<script src="/assets/js/pincode.js"></script>