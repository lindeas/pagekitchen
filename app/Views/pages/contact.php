<section class="content-page">
<?php // Delivery protection is added with the future email module; this form is validation-only for now. ?>
    <h1>Contact</h1>
<?php if ($notice !== ''): ?>
    <p class="notice"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></p>
<?php endif; ?>
    <form method="post" action="<?= htmlspecialchars($url_for('contact-submit'), ENT_QUOTES, 'UTF-8') ?>" class="contact-form">
        <label>Email <input type="email" name="email" required maxlength="320"></label>
        <label>Message <textarea name="message" required maxlength="5000" rows="8"></textarea></label>
        <button type="submit">Send</button>
    </form>
</section>
