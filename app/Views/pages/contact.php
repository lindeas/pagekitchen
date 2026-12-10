<section class="content-page">
  <h1>Contact</h1>
  <?php if ($notice !== ''): ?>
    <p class="notice"><?= htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') ?></p>
  <?php endif; ?>
  <form method="post" action="<?= htmlspecialchars($base_path ?? '', ENT_QUOTES, 'UTF-8') ?>/contact-submit" class="contact-form">
    <label>Email <input type="email" name="email" required maxlength="320"></label>
    <label>Message <textarea name="message" required maxlength="5000" rows="8"></textarea></label>
    <button type="submit">Send</button>
  </form>
</section>
