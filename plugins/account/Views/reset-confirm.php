<section class="content-page account-page">
<?php // Same breadcrumb insertion point the core page templates use. ?>
    <?= $breadcrumbs ?? '' ?>
    <h1>Choose a new password</h1>
<?php if (($notice ?? '') !== ''): ?>
    <p class="notice notice-<?= htmlspecialchars($notice_type ?: 'info', ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
    <form method="post" action="<?= htmlspecialchars($url_for('password-reset/confirm'), ENT_QUOTES, 'UTF-8') ?>" class="stacked-form account-reset-completion-form">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token ?? '', ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="token" value="<?= htmlspecialchars($token ?? '', ENT_QUOTES, 'UTF-8') ?>">
        <label for="reset-password">New password <input type="password" id="reset-password" name="password" required maxlength="<?= (int)($password_max_length ?? 1024) ?>" autocomplete="new-password"></label>
        <p class="field-hint">At least <?= (int)($password_min_length ?? 12) ?> characters.</p>
<?php if (isset($errors['password'])): ?>
        <p class="field-error"><?= htmlspecialchars($errors['password'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
        <label for="reset-confirm">Confirm new password <input type="password" id="reset-confirm" name="confirm_password" required maxlength="<?= (int)($password_max_length ?? 1024) ?>" autocomplete="new-password"></label>
<?php if (isset($errors['confirm_password'])): ?>
        <p class="field-error"><?= htmlspecialchars($errors['confirm_password'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php // Extension validation errors belong to fields this form does not
// know, so they render as a group rather than next to a control. ?>
<?php foreach ((array)($errors ?? []) as $field => $error): ?>
<?php if (!in_array($field, ['password', 'confirm_password'], true) && is_string($error) && $error !== ''): ?>
        <p class="field-error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php endforeach; ?>
<?php // Trusted extension HTML: additional input fields render with the
// inputs, before the submit control. ?>
        <?= $extension_fields ?? '' ?>
        <button type="submit">Update password</button>
<?php // Trusted extension HTML: alternative controls render after the
// submit control inside the form. ?>
        <?= $extension_controls ?? '' ?>
    </form>
<?php // Trusted extension HTML: links render outside the form so they can
// never shadow the completion controls. ?>
    <?= $extension_links ?? '' ?>
</section>
