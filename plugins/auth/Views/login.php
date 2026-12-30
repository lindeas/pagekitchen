<section class="content-page auth-page">
<?php // Same breadcrumb insertion point the core page templates use. ?>
    <?= $breadcrumbs ?? '' ?>
    <h1>Log in</h1>
<?php if (($notice ?? '') !== ''): ?>
    <p class="notice notice-<?= htmlspecialchars($notice_type ?: 'info', ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php if (is_array($user ?? null)): ?>
    <p>You are logged in as <strong><?= htmlspecialchars((string)($user['display_name'] ?? $user['username'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong>.</p>
    <form method="post" action="<?= htmlspecialchars($url_for('logout'), ENT_QUOTES, 'UTF-8') ?>" class="auth-logout-form">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token ?? '', ENT_QUOTES, 'UTF-8') ?>">
        <button type="submit">Log out</button>
    </form>
<?php else: ?>
    <form method="post" action="<?= htmlspecialchars($url_for('login'), ENT_QUOTES, 'UTF-8') ?>" class="stacked-form auth-form">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token ?? '', ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="redirect" value="<?= htmlspecialchars($redirect ?? '', ENT_QUOTES, 'UTF-8') ?>">
        <label for="auth-username">Username <input type="text" id="auth-username" name="username" value="<?= htmlspecialchars($username ?? '', ENT_QUOTES, 'UTF-8') ?>" required maxlength="190" autocomplete="username"></label>
        <label for="auth-password">Password <input type="password" id="auth-password" name="password" required maxlength="1024" autocomplete="current-password"></label>
<?php // Trusted extension HTML: additional credential input fields render
// with the inputs, before the remember-me row. ?>
        <?= $extension_fields ?? '' ?>
<?php // A disabled remember-me feature renders no checkbox: users must never
// be offered a control that silently does nothing. ?>
<?php if (($remember_enabled ?? true) === true): ?>
        <label for="auth-remember" class="auth-remember"><input type="checkbox" id="auth-remember" name="remember_me" value="1"> Remember me</label>
<?php endif; ?>
<?php // Trusted captcha markup: the providing plugin renders the widget only
// when this address must prove humanity, inside the form so the proof token
// submits with the credentials. ?>
        <?= $captcha_widget ?? '' ?>
        <button type="submit">Log in</button>
<?php // Trusted extension HTML: alternative sign-in controls (passkey
// buttons and similar) render after the submit control inside the form. ?>
        <?= $extension_controls ?? '' ?>
    </form>
<?php // Trusted extension HTML: recovery and registration links render
// outside the form so they can never shadow the credential controls. ?>
    <?= $extension_links ?? '' ?>
<?php endif; ?>
</section>
