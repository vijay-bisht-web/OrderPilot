<h1 class="h4 mb-3"><?= $id ? 'Edit' : 'Add' ?> <?= e($definition['title']) ?> connection</h1>

<form method="post" action="/settings/save" class="card card-body" style="max-width: 760px;" autocomplete="off">
    <input type="hidden" name="csrf" value="<?= e($_SESSION['csrf']) ?>">
    <input type="hidden" name="id" value="<?= $id ?>">
    <input type="hidden" name="provider" value="<?= e($provider) ?>">

    <label class="form-label">Name</label>
    <input name="label" class="form-control mb-3" maxlength="100" value="<?= e($row['label'] ?? $definition['title']) ?>">

    <?php foreach ($definition['fields'] as $name => $field): ?>
        <?php
        $secret = !empty($field['secret']);
        $value  = $values[$name] ?? ($field['default'] ?? '');
        ?>
        <label class="form-label"><?= e($field['label']) ?></label>
        <?php if (($field['type'] ?? '') === 'select'): ?>
            <select name="<?= e($name) ?>" class="form-select mb-1">
                <?php foreach ($field['options'] as $optionValue => $optionLabel): ?>
                    <option value="<?= e($optionValue) ?>" <?= (string) $value === (string) $optionValue ? 'selected' : '' ?>><?= e($optionLabel) ?></option>
                <?php endforeach; ?>
            </select>
        <?php elseif ($secret): ?>
            <input type="password" name="<?= e($name) ?>" class="form-control mb-1" autocomplete="new-password"
                   placeholder="<?= !empty($values[$name]) ? '•••••• saved (leave blank to keep)' : '' ?>">
        <?php else: ?>
            <input name="<?= e($name) ?>" class="form-control mb-1" value="<?= e((string) $value) ?>">
        <?php endif; ?>
        <div class="form-text mb-3"><?= e($field['help'] ?? '') ?></div>
    <?php endforeach; ?>

    <div class="form-check mb-3">
        <input class="form-check-input" type="checkbox" name="is_active" id="active" <?= (!$row || $row['is_active']) ? 'checked' : '' ?>>
        <label class="form-check-label" for="active">Active</label>
    </div>

    <div class="d-flex gap-2">
        <button class="btn btn-primary">Save</button>
        <a class="btn btn-outline-secondary" href="/settings">Cancel</a>
    </div>
</form>
