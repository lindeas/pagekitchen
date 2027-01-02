<section class="content-page account-page account-reactivate">
    <?= $breadcrumbs ?? '' ?>
    <h1>Reactivate your account?</h1>
    <p>Your account is currently deactivated. Reactivating restores full access with the data exactly as you left it.</p>
<?php if ((int)($next_cooldown_hours ?? 0) > 0): ?>
    <p class="account-lifecycle-warning">If you reactivate now and deactivate again later, you will need to wait at least <?= htmlspecialchars($next_cooldown_text ?? '', ENT_QUOTES, 'UTF-8') ?> before deactivating again. After <?= (int)($reset_after_days ?? 90) ?> days without deactivation cycling, this progression resets.</p>
<?php endif; ?>
    <form method="post" action="<?= htmlspecialchars($url_for('reactivate'), ENT_QUOTES, 'UTF-8') ?>" class="stacked-form account-reactivate-form">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token ?? '', ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="reactivate_action" value="confirm">
        <button type="submit">Yes, reactivate my account</button>
    </form>
    <form method="post" action="<?= htmlspecialchars($url_for('reactivate'), ENT_QUOTES, 'UTF-8') ?>" class="stacked-form account-reactivate-cancel-form">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token ?? '', ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="reactivate_action" value="cancel">
        <button type="submit" class="button-secondary">Not now</button>
    </form>
</section>
