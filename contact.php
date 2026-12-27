<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';
hudson_page_start([
    'title' => 'Contact | ' . hudson_company(),
    'description' => 'Send ' . hudson_company() . ' a message.',
    'canonical' => hudson_site_url('contact.php'),
    'page' => 'contact',
]);
$address = hudson_setting('company_address');
$phone = hudson_setting('company_phone');
?>
<main id="main-content">
  <header class="page-hero"><div class="container"><h1>Contact us</h1><p class="lead">Ask a question before you order, or tell us how we can help.</p></div></header>
  <section class="section contact-section"><div class="container"><div class="contact-layout">
    <div class="contact-form-panel">
      <p class="contact-support-route"><a class="text-link" href="/help-center/?ticket=1">Already a customer? Open a support ticket</a></p>
      <div class="form-status" role="status" aria-live="polite" hidden></div>
      <form class="contact-form" id="contact-form" action="contact-form.php" method="post" accept-charset="UTF-8">
        <?= hudson_csrf_field() ?><input type="hidden" name="contact_started" value="">
        <div class="hp-field" aria-hidden="true"><label for="company-website">Website</label><input id="company-website" name="company_website" type="text" tabindex="-1" autocomplete="off"></div>
        <div class="form-grid">
          <div class="form-field"><label for="name">Name</label><input id="name" name="name" type="text" autocomplete="name" maxlength="100" required></div>
          <div class="form-field"><label for="email">Email</label><input id="email" name="email" type="email" autocomplete="email" maxlength="254" required></div>
          <div class="form-field full"><label for="subject">Subject</label><input id="subject" name="subject" type="text" maxlength="150" required></div>
          <div class="form-field full"><label for="message">Message</label><textarea id="message" name="message" rows="7" maxlength="5000" required></textarea></div>
        </div>
        <button class="button" type="submit">Send message</button>
      </form>
    </div>
    <?php if ($address !== '' || $phone !== ''): ?><div class="contact-details"><h2><?= hudson_escape(hudson_company()) ?></h2><?php if ($address !== ''): ?><p class="plain-text"><?= hudson_escape($address) ?></p><?php endif ?><?php if ($phone !== ''): ?><p><a href="tel:<?= hudson_escape((string) preg_replace('/[^0-9+]/', '', $phone)) ?>"><?= hudson_escape($phone) ?></a></p><?php endif ?></div><?php endif ?>
  </div></div></section>
</main>
<?php hudson_page_end(); ?>
