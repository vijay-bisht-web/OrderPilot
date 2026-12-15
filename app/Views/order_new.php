<h1 class="h4 mb-4">New order</h1>

<?php if ($error !== ''): ?>
    <div class="alert alert-danger"><?= e($error) ?></div>
<?php endif; ?>

<div class="row g-3">
    <div class="col-lg-7">
        <form method="post" action="/orders" class="card card-body" id="orderForm">
            <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
            <input type="hidden" name="order_token" value="<?= e($orderToken) ?>">

            <label class="form-label">Customer</label>
            <select name="customer_id" class="form-select mb-3" required>
                <option value="">Select customer</option>
                <?php foreach ($customers as $c): ?>
                    <option value="<?= $c['id'] ?>"
                        data-bill="<?= e($c['name'] . "\n" . $c['phone'] . "\n" . $c['address'] . "\n" . $c['city'] . ', ' . $c['state'] . ' - ' . $c['pincode']) ?>">
                        <?= e($c['name']) ?> (<?= e($c['phone']) ?>)
                    </option>
                <?php endforeach; ?>
            </select>

            <label class="form-label">Products</label>
            <div id="items">
                <div class="row g-2 mb-2 item-row">
                    <div class="col-8">
                        <select name="variant_id[]" class="form-select">
                            <option value="">Select product</option>
                            <?php foreach ($variants as $v): ?>
                                <option value="<?= $v['id'] ?>" data-price="<?= $v['price'] ?>" data-gst="<?= $v['gst_percent'] ?>"
                                    data-name="<?= e($v['product_name'] . ' (' . $v['sku'] . ')') ?>">
                                    <?= e($v['product_name'] . ' | ' . $v['sku'] . ' | ' . $v['size']) ?> | ₹<?= $v['price'] ?> (stock <?= $v['stock'] ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-3"><input type="number" name="quantity[]" class="form-control" min="1" value="1"></div>
                    <div class="col-1"><button type="button" class="btn btn-outline-danger w-100 remove-row" title="Remove">&times;</button></div>
                </div>
            </div>
            <button type="button" id="addRow" class="btn btn-outline-primary btn-sm align-self-start">+ Add product</button>

            <label class="form-label mt-3">Payment</label>
            <select name="method" class="form-select mb-3">
                <option value="cod">COD</option>
                <option value="prepaid">Prepaid</option>
            </select>

            <label class="form-label">Shipping charge</label>
            <input type="number" step="0.01" min="0" name="shipping_charge" value="0" class="form-control mb-3">

            <label class="form-label">Discount</label>
            <input type="number" step="0.01" min="0" name="discount" value="0" class="form-control mb-3">

            <button class="btn btn-primary align-self-start">Create order</button>
        </form>
    </div>

    <div class="col-lg-5">
        <div class="card card-body">
            <img src="/assets/images/logo.png" alt="" style="max-height: 60px; align-self: start;">
            <div class="h5 mb-0"><?= e($company['name']) ?></div>
            <small><?= e($company['address']) ?><br><?= e($company['phone']) ?></small>
            <hr>
            <strong>Bill to:</strong>
            <div id="bill" class="mb-3" style="white-space: pre-line;"></div>
            <table class="table table-sm">
                <tbody id="lines"></tbody>
            </table>
        </div>
    </div>
</div>

<script nonce="<?= nonce() ?>">
const form = document.getElementById('orderForm');
const includeGst = <?= $company['prices_include_gst'] ? 'true' : 'false' ?>;
const money = n => '₹' + n.toLocaleString('en-IN', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

function preview() {
    const lines = document.getElementById('lines');
    lines.replaceChildren();

    const addLine = (label, amount) => {
        const row = lines.insertRow();
        row.insertCell().textContent = label;
        const cell = row.insertCell();
        cell.textContent = amount;
        cell.className = 'text-end';
    };

    document.getElementById('bill').textContent =
        form.customer_id.selectedOptions[0].dataset.bill || 'Select a customer';

    let subtotal = 0;
    let gst = 0;

    form.querySelectorAll('.item-row').forEach(row => {
        const option = row.querySelector('select').selectedOptions[0];
        const quantity = Number(row.querySelector('input').value);

        if (option.value) {
            const amount = Number(option.dataset.price) * quantity;
            subtotal += amount;

            const rate = Number(option.dataset.gst);
            gst += includeGst ? amount * rate / (100 + rate) : amount * rate / 100;
            addLine(option.dataset.name + ' x ' + quantity, money(amount));
        }
    });

    const shipping = Number(form.shipping_charge.value);
    const discount = Number(form.discount.value);

    // GST is charged on the price after discount
    gst = subtotal > 0 ? gst * Math.max(0, subtotal - discount) / subtotal : 0;

    addLine('Subtotal', money(subtotal));
    addLine('Shipping', '+ ' + money(shipping));
    addLine('Discount', '- ' + money(discount));
    if (gst > 0) {
        addLine(includeGst ? 'GST (included)' : 'GST', (includeGst ? '' : '+ ') + money(gst));
    }
    addLine('Final amount', money(subtotal + shipping - discount + (includeGst ? 0 : gst)));
}

const items = document.getElementById('items');

// "+ Add product": copy the first row and reset it
document.getElementById('addRow').addEventListener('click', () => {
    const row = items.firstElementChild.cloneNode(true);
    row.querySelector('select').value = '';
    row.querySelector('input').value = 1;
    items.appendChild(row);
    preview();
});

// "x": remove a row, but always keep at least one
items.addEventListener('click', event => {
    if (event.target.closest('.remove-row') && items.children.length > 1) {
        event.target.closest('.item-row').remove();
        preview();
    }
});

form.addEventListener('input', preview);
preview();
</script>
