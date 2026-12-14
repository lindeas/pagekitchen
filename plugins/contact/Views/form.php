<section class="content-page contact-page">
<?php // Same breadcrumb insertion point the core page templates use. ?>
    <?= $breadcrumbs ?? '' ?>
    <h1>Contact</h1>
    <p>Have a question or need help? Send us a message and we will get back to you as soon as we can.</p>
<?php if (($notice ?? '') !== ''): ?>
    <p class="notice notice-<?= htmlspecialchars($notice_type ?: 'info', ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
<?php if (($errors ?? []) !== []): ?>
    <ul class="form-errors">
<?php foreach ($errors as $error): ?>
        <li><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></li>
<?php endforeach; ?>
    </ul>
<?php endif; ?>
    <form method="post" action="<?= htmlspecialchars($url_for('contact'), ENT_QUOTES, 'UTF-8') ?>" class="stacked-form">
        <label for="contact-name">Your name <input type="text" id="contact-name" name="name" value="<?= htmlspecialchars($values['name'] ?? '', ENT_QUOTES, 'UTF-8') ?>" required maxlength="120" autocomplete="name"></label>
        <label for="contact-email">Email address <input type="email" id="contact-email" name="email" value="<?= htmlspecialchars($values['email'] ?? '', ENT_QUOTES, 'UTF-8') ?>" required maxlength="320" autocomplete="email"></label>
        <label for="contact-subject">Subject <input type="text" id="contact-subject" name="subject" value="<?= htmlspecialchars($values['subject'] ?? '', ENT_QUOTES, 'UTF-8') ?>" required maxlength="150"></label>
        <label for="contact-message">Message <textarea id="contact-message" name="message" required maxlength="5000" rows="8"><?= htmlspecialchars($values['message'] ?? '', ENT_QUOTES, 'UTF-8') ?></textarea></label>
<?php // Protection fields — nonce, honeypot, captcha widget — arrive as
      // server-generated HTML from whatever implements the antispam hook
      // contract. With no antispam plugin enabled this is an empty string. ?>
        <?= $protection_fields ?? '' ?>
        <button type="submit">Send message</button>
    </form>
</section>
