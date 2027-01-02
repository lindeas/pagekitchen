<?php // The logout control, shared by the session page and the neutral
// `auth.logout.form` filter that account-management features embed. It is a
// POST form because sign-out is a state-changing action, and it carries the
// session CSRF token exactly like the login form does. ?>
<form method="post" action="<?= htmlspecialchars($url_for('logout'), ENT_QUOTES, 'UTF-8') ?>" class="auth-logout-form">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($csrf_token ?? '', ENT_QUOTES, 'UTF-8') ?>">
    <button type="submit">Log out</button>
</form>
