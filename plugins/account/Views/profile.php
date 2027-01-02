<section class="content-page account-page account-profile">
<?php // Same breadcrumb insertion point the core page templates use. ?>
    <?= $breadcrumbs ?? '' ?>
    <h1>Your account</h1>
<?php if (($notice ?? '') !== ''): ?>
    <p class="notice notice-<?= htmlspecialchars($notice_type ?: 'info', ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>

    <section class="account-section account-section-profile">
        <h2>Profile</h2>
        <p class="account-identity">Signed in as <strong><?= htmlspecialchars((string)($user['username'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong><?= $email !== null && $email !== '' ? ' · ' . htmlspecialchars($email, ENT_QUOTES, 'UTF-8') : '' ?></p>
        <form method="post" action="<?= htmlspecialchars($url_for('account/profile'), ENT_QUOTES, 'UTF-8') ?>" class="stacked-form account-profile-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token ?? '', ENT_QUOTES, 'UTF-8') ?>">
            <label for="profile-display-name">Display name <input type="text" id="profile-display-name" name="display_name" required maxlength="190" value="<?= htmlspecialchars((string)($user['display_name'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" autocomplete="name"></label>
<?php if (isset($errors['display_name'])): ?>
            <p class="field-error"><?= htmlspecialchars($errors['display_name'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php if (isset($errors['profile'])): ?>
            <p class="field-error"><?= htmlspecialchars($errors['profile'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
            <button type="submit">Save profile</button>
        </form>
    </section>

    <section class="account-section account-section-password">
        <h2>Change password</h2>
        <form method="post" action="<?= htmlspecialchars($url_for('account/password'), ENT_QUOTES, 'UTF-8') ?>" class="stacked-form account-password-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token ?? '', ENT_QUOTES, 'UTF-8') ?>">
            <label for="account-current-password">Current password <input type="password" id="account-current-password" name="current_password" required autocomplete="current-password"></label>
<?php if (isset($errors['current_password'])): ?>
            <p class="field-error"><?= htmlspecialchars($errors['current_password'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
            <label for="account-new-password">New password <input type="password" id="account-new-password" name="password" required maxlength="<?= (int)($password_max_length ?? 1024) ?>" autocomplete="new-password"></label>
            <p class="field-hint">At least <?= (int)($password_min_length ?? 12) ?> characters.</p>
<?php if (isset($errors['password'])): ?>
            <p class="field-error"><?= htmlspecialchars($errors['password'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
            <label for="account-confirm-password">Confirm new password <input type="password" id="account-confirm-password" name="confirm_password" required maxlength="<?= (int)($password_max_length ?? 1024) ?>" autocomplete="new-password"></label>
<?php if (isset($errors['confirm_password'])): ?>
            <p class="field-error"><?= htmlspecialchars($errors['confirm_password'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php // Extension validation errors belong to fields this form does not
// know, so they render as a group rather than next to a control. ?>
<?php foreach ((array)($errors ?? []) as $field => $error): ?>
<?php if (!in_array($field, ['current_password', 'password', 'confirm_password'], true) && $error_section === 'password' && is_string($error) && $error !== ''): ?>
            <p class="field-error"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php endforeach; ?>
            <button type="submit">Change password</button>
        </form>
        <p class="field-hint">Changing the password signs out every other session and remember-me login.</p>
    </section>

    <section class="account-section account-section-email">
        <h2>Email address</h2>
<?php if ($email !== null && $email !== ''): ?>
        <p class="account-current-email">Current address: <strong><?= htmlspecialchars($email, ENT_QUOTES, 'UTF-8') ?></strong></p>
<?php else: ?>
        <p class="account-current-email">This account has no email address yet.</p>
<?php endif; ?>
<?php if (is_array($pending_email ?? null)): ?>
        <p class="notice notice-info">A change to <strong><?= htmlspecialchars((string)($pending_email['new_email'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong> is waiting for confirmation. Open the verification link in that mailbox to complete it.</p>
<?php endif; ?>
<?php if (($mail_available ?? false) === true): ?>
        <form method="post" action="<?= htmlspecialchars($url_for('account/email'), ENT_QUOTES, 'UTF-8') ?>" class="stacked-form account-email-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token ?? '', ENT_QUOTES, 'UTF-8') ?>">
            <label for="account-new-email">New email address <input type="email" id="account-new-email" name="new_email" required maxlength="254" autocomplete="email"></label>
<?php if (isset($errors['new_email'])): ?>
            <p class="field-error"><?= htmlspecialchars($errors['new_email'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
            <label for="account-email-password">Current password <input type="password" id="account-email-password" name="current_password" required autocomplete="current-password"></label>
<?php if (isset($errors['email_current_password'])): ?>
            <p class="field-error"><?= htmlspecialchars($errors['email_current_password'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php if (isset($errors['email'])): ?>
            <p class="field-error"><?= htmlspecialchars($errors['email'], ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
            <button type="submit">Send verification link</button>
        </form>
        <p class="field-hint">The change completes only when the verification link is opened from the new mailbox.</p>
<?php else: ?>
        <p class="notice notice-info">Email changes are temporarily unavailable.</p>
<?php endif; ?>
    </section>

    <section class="account-section account-section-sessions">
        <h2>Remembered sessions</h2>
<?php if (($sessions['available'] ?? false) !== true): ?>
        <p class="notice notice-info">The session overview is not available on this site.</p>
<?php elseif ((array)($sessions['chains'] ?? []) === []): ?>
        <p>No remembered sessions. When you sign in with "remember me" on a device, it appears here.</p>
<?php else: ?>
        <ul class="account-session-list">
<?php foreach ((array)$sessions['chains'] as $chain): ?>
            <li>
                <span class="account-session-detail">Since <?= htmlspecialchars(gmdate('Y-m-d H:i', (int)($chain['created_at'] ?? 0)) . ' UTC', ENT_QUOTES, 'UTF-8') ?><?= (int)($chain['last_used_at'] ?? 0) > 0 ? ', last used ' . htmlspecialchars(gmdate('Y-m-d H:i', (int)$chain['last_used_at']) . ' UTC', ENT_QUOTES, 'UTF-8') : '' ?></span>
<?php if (($sessions['presented'] ?? null) === (string)($chain['selector'] ?? '')): ?>
                <span class="account-session-current">this device</span>
<?php else: ?>
                <form method="post" action="<?= htmlspecialchars($url_for('account/sessions'), ENT_QUOTES, 'UTF-8') ?>" class="account-session-revoke-form">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token ?? '', ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="selector" value="<?= htmlspecialchars((string)($chain['selector'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                    <button type="submit">Sign out</button>
                </form>
<?php endif; ?>
            </li>
<?php endforeach; ?>
        </ul>
        <form method="post" action="<?= htmlspecialchars($url_for('account/sessions'), ENT_QUOTES, 'UTF-8') ?>" class="account-sessions-revoke-others-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token ?? '', ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="revoke_others" value="1">
            <button type="submit">Sign out all other sessions</button>
        </form>
<?php endif; ?>
<?php // Trusted markup from the authentication layer: signing out of the
// current session is session management too, so the control lives in this
// section. It renders only when an authentication layer answers. ?>
<?php if (is_string($logout_control ?? null) && $logout_control !== ''): ?>
        <div class="account-logout">
            <?= $logout_control ?>
        </div>
<?php endif; ?>
    </section>

<?php // The lifecycle entry point is a link rather than an inline form: both
// directions of it carry enough weight to deserve their own page, and the
// danger zone must not share a page with everyday edits. It renders only
// when the lifecycle service genuinely answers on this deployment. ?>
<?php if (($lifecycle_available ?? false) === true): ?>
    <section class="account-section account-section-lifecycle">
        <h2>Deactivation and deletion</h2>
        <p>Pause your account or erase it permanently.</p>
        <p><a href="<?= htmlspecialchars($url_for('account/lifecycle'), ENT_QUOTES, 'UTF-8') ?>">Manage deactivation and deletion</a></p>
    </section>
<?php endif; ?>

<?php // Trusted extension sections: authentication extensions render their
// management here — two-factor enrollment, passkeys. Output is trusted
// plugin markup, never escaped, exactly like the login form slots. ?>
<?php foreach ((array)($extension_sections ?? []) as $extSection): ?>
<?php if (!is_array($extSection) || !is_string($extSection['html'] ?? null)) { continue; } ?>
    <section class="account-section account-section-extension<?= is_string($extSection['id'] ?? null) && preg_match('/^[a-z0-9-]+$/', $extSection['id']) ? ' account-section-' . htmlspecialchars($extSection['id'], ENT_QUOTES, 'UTF-8') : '' ?>">
<?php if (is_string($extSection['title'] ?? null) && $extSection['title'] !== ''): ?>
        <h2><?= htmlspecialchars($extSection['title'], ENT_QUOTES, 'UTF-8') ?></h2>
<?php endif; ?>
        <?= $extSection['html'] ?>
    </section>
<?php endforeach; ?>
</section>
