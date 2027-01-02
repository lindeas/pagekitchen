<section class="content-page account-page account-lifecycle">
<?php // Same breadcrumb insertion point the core page templates use. ?>
    <?= $breadcrumbs ?? '' ?>
    <h1>Deactivation and deletion</h1>

<?php if (($protected ?? false) === true): ?>
    <section class="account-section">
        <p class="notice notice-info">This account carries the administrator role. Administration accounts cannot be deactivated or deleted here, because the account that runs the site must not silence or erase itself through self-service. An operator can remove the administrator role first, which is possible only while at least one other active administrator account exists.</p>
    </section>
<?php else: ?>
    <section class="account-section account-section-deactivation">
        <h2>Deactivate your account</h2>
        <p>Deactivating signs out every session and remember-me login and disables signing in. Your data is preserved, and you can reactivate at any time by signing in with your username and password.</p>
<?php if (($state['can_deactivate'] ?? false) !== true): ?>
        <p class="notice notice-info">Deactivation is not available yet — you can deactivate again in <?= htmlspecialchars($wait_text ?? '', ENT_QUOTES, 'UTF-8') ?>. This waiting period grows each time an account cycles through deactivation, and it resets after <?= (int)($state['reset_after_days'] ?? 90) ?> days without cycling.</p>
<?php else: ?>
<?php if ((int)($state['next_cooldown_hours'] ?? 0) > 0): ?>
        <p class="account-lifecycle-warning">If you deactivate now and later reactivate, you will need to wait at least <?= htmlspecialchars($next_cooldown_text ?? '', ENT_QUOTES, 'UTF-8') ?> before deactivating again.</p>
<?php endif; ?>
        <form method="post" action="<?= htmlspecialchars($url_for('account/deactivate'), ENT_QUOTES, 'UTF-8') ?>" class="stacked-form account-deactivate-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token ?? '', ENT_QUOTES, 'UTF-8') ?>">
            <label for="deactivate-current-password">Current password <input type="password" id="deactivate-current-password" name="current_password" required autocomplete="current-password"></label>
<?php if (isset($errors['deactivate_current_password'])): ?>
            <p class="field-error"><?= htmlspecialchars($errors['deactivate_current_password'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php if (isset($errors['deactivation'])): ?>
            <p class="field-error"><?= htmlspecialchars($errors['deactivation'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
            <button type="submit">Deactivate my account</button>
        </form>
<?php endif; ?>
    </section>

    <section class="account-section account-section-deletion">
        <h2>Delete your account</h2>
        <p>Deletion is permanent. Your personal data is erased, your sessions end, and the email address is freed for a future registration. This cannot be undone.</p>
        <form method="post" action="<?= htmlspecialchars($url_for('account/delete'), ENT_QUOTES, 'UTF-8') ?>" class="stacked-form account-delete-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token ?? '', ENT_QUOTES, 'UTF-8') ?>">
            <label for="delete-confirm">Type DELETE to confirm <input type="text" id="delete-confirm" name="confirm_delete" required autocomplete="off"></label>
<?php if (isset($errors['confirm_delete'])): ?>
            <p class="field-error"><?= htmlspecialchars($errors['confirm_delete'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
            <label for="delete-current-password">Current password <input type="password" id="delete-current-password" name="current_password" required autocomplete="current-password"></label>
<?php if (isset($errors['delete_current_password'])): ?>
            <p class="field-error"><?= htmlspecialchars($errors['delete_current_password'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php if (isset($errors['deletion'])): ?>
            <p class="field-error"><?= htmlspecialchars($errors['deletion'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
            <button type="submit">Delete my account permanently</button>
        </form>
    </section>
<?php endif; ?>
</section>
