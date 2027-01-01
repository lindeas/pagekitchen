<section class="content-page account-page">
<?php // Same breadcrumb insertion point the core page templates use. ?>
    <?= $breadcrumbs ?? '' ?>
    <h1>Reset password</h1>
<?php if (($notice ?? '') !== ''): ?>
    <p class="notice notice-<?= htmlspecialchars($notice_type ?: 'info', ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
    <form method="post" action="<?= htmlspecialchars($url_for('password-reset'), ENT_QUOTES, 'UTF-8') ?>" class="stacked-form account-reset-form">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token ?? '', ENT_QUOTES, 'UTF-8') ?>">
        <label for="reset-email">Email address <input type="email" id="reset-email" name="email" value="<?= htmlspecialchars($email ?? '', ENT_QUOTES, 'UTF-8') ?>" required maxlength="254" autocomplete="email"></label>
        <p class="field-hint">The address your account is registered with.</p>
<?php if (isset($errors['email'])): ?>
        <p class="field-error"><?= htmlspecialchars($errors['email'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php // Extension validation errors belong to fields this form does not
// know, so they render as a group rather than next to a control. ?>
<?php foreach ((array)($errors ?? []) as $field => $error): ?>
<?php if ($field !== 'email' && is_string($error) && $error !== ''): ?>
        <p class="field-error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php endforeach; ?>
<?php // Trusted extension HTML: additional input fields render with the
// inputs, before the submit control. ?>
        <?= $extension_fields ?? '' ?>
        <button type="submit">Send reset instructions</button>
<?php // Trusted extension HTML: alternative controls render after the
// submit control inside the form. ?>
        <?= $extension_controls ?? '' ?>
    </form>
<?php // Trusted extension HTML: links render outside the form so they can
// never shadow the reset controls. ?>
    <?= $extension_links ?? '' ?>
</section>
