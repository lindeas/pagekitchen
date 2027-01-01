<section class="content-page account-page">
<?php // Same breadcrumb insertion point the core page templates use. ?>
    <?= $breadcrumbs ?? '' ?>
    <h1>Register</h1>
<?php if (($notice ?? '') !== ''): ?>
    <p class="notice notice-<?= htmlspecialchars($notice_type ?: 'info', ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
    <form method="post" action="<?= htmlspecialchars($url_for('register'), ENT_QUOTES, 'UTF-8') ?>" class="stacked-form account-register-form">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token ?? '', ENT_QUOTES, 'UTF-8') ?>">
        <label for="register-email">Email address <input type="email" id="register-email" name="email" value="<?= htmlspecialchars($email ?? '', ENT_QUOTES, 'UTF-8') ?>" required maxlength="254" autocomplete="email"></label>
<?php if (isset($errors['email'])): ?>
        <p class="field-error"><?= htmlspecialchars($errors['email'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php if (($username_mode ?? 'auto') === 'choose'): ?>
        <label for="register-username">Username <input type="text" id="register-username" name="username" value="<?= htmlspecialchars($username ?? '', ENT_QUOTES, 'UTF-8') ?>" required maxlength="64" autocomplete="username"></label>
        <p class="field-hint"><?= (int)($username_min_length ?? 3) ?> to 64 characters: lowercase letters, digits, dot, dash, or underscore.</p>
<?php if (isset($errors['username'])): ?>
        <p class="field-error"><?= htmlspecialchars($errors['username'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php endif; ?>
        <label for="register-password">Password <input type="password" id="register-password" name="password" required maxlength="<?= (int)($password_max_length ?? 1024) ?>" autocomplete="new-password"></label>
        <p class="field-hint">At least <?= (int)($password_min_length ?? 12) ?> characters.</p>
<?php if (isset($errors['password'])): ?>
        <p class="field-error"><?= htmlspecialchars($errors['password'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
        <label for="register-confirm">Confirm password <input type="password" id="register-confirm" name="confirm_password" required maxlength="<?= (int)($password_max_length ?? 1024) ?>" autocomplete="new-password"></label>
<?php if (isset($errors['confirm_password'])): ?>
        <p class="field-error"><?= htmlspecialchars($errors['confirm_password'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php if (($terms_url ?? '') !== ''): ?>
        <label for="register-terms" class="checkbox-label"><input type="checkbox" id="register-terms" name="terms_accepted" value="1" required> I accept the <a href="<?= htmlspecialchars($terms_url, ENT_QUOTES, 'UTF-8') ?>">terms of use</a></label>
<?php if (isset($errors['terms'])): ?>
        <p class="field-error"><?= htmlspecialchars($errors['terms'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php endif; ?>
<?php // Extension validation errors belong to fields this form does not
// know, so they render as a group rather than next to a control. A key is
// excluded here only when this form really renders it next to its control —
// an extension error keyed 'terms' on a form with no terms checkbox would
// otherwise render nowhere at all. ?>
<?php
$knownFields = ['email', 'password', 'confirm_password'];
if (($username_mode ?? 'auto') === 'choose') {
    $knownFields[] = 'username';
}
if (($terms_url ?? '') !== '') {
    $knownFields[] = 'terms';
}
?>
<?php foreach ((array)($errors ?? []) as $field => $error): ?>
<?php if (!in_array($field, $knownFields, true) && is_string($error) && $error !== ''): ?>
        <p class="field-error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php endforeach; ?>
<?php // Trusted extension HTML: additional input fields render with the
// inputs, before the submit control. ?>
        <?= $extension_fields ?? '' ?>
        <button type="submit">Register</button>
<?php // Trusted extension HTML: alternative registration controls render
// after the submit control inside the form. ?>
        <?= $extension_controls ?? '' ?>
    </form>
<?php // Trusted extension HTML: sign-in and recovery links render outside
// the form so they can never shadow the registration controls. ?>
    <?= $extension_links ?? '' ?>
</section>
