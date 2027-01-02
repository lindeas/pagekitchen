<section class="content-page account-page">
<?php // Same breadcrumb insertion point the core page templates use. ?>
    <?= $breadcrumbs ?? '' ?>
    <h1>Confirm email change</h1>
<?php if (($notice ?? '') !== ''): ?>
    <p class="notice notice-<?= htmlspecialchars($notice_type ?: 'info', ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php // The address is empty only when the form re-renders after a CSRF
// failure on a forged or expired token — the copy must degrade gracefully. ?>
<?php if ((string)($new_email ?? '') !== ''): ?>
    <p>Confirm that you want to change the email address of your account to <strong><?= htmlspecialchars((string)$new_email, ENT_QUOTES, 'UTF-8') ?></strong>. The change applies immediately and the old address receives a security notice.</p>
<?php else: ?>
    <p>Confirm the email address change of your account. The change applies immediately and the old address receives a security notice.</p>
<?php endif; ?>
    <form method="post" action="<?= htmlspecialchars($url_for('account/email-confirm'), ENT_QUOTES, 'UTF-8') ?>" class="stacked-form account-email-confirm-form">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token ?? '', ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="token" value="<?= htmlspecialchars($token ?? '', ENT_QUOTES, 'UTF-8') ?>">
        <button type="submit">Confirm email change</button>
    </form>
</section>
