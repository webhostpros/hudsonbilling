<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';
$text = trim(hudson_setting('terms_text'));
hudson_page_start([
    'title' => 'Terms of service | ' . hudson_company(),
    'description' => 'Terms of service for ' . hudson_company() . '.',
    'canonical' => hudson_site_url('terms.php'),
    'page' => 'terms',
]);
?>
<main id="main-content"><header class="page-hero"><div class="container"><h1>Terms of service</h1></div></header>
<div class="container content-wrap"><article class="content">
  <?php if ($text !== ''): ?><div class="plain-text"><?= hudson_escape($text) ?></div><?php else: ?><p><?= hudson_escape(hudson_company()) ?> has not added this page yet. <a href="/contact.php">Contact us</a> with any questions.</p><?php endif ?>
  <?php if (hudson_sms_authorization_enabled()): ?><h2 id="messaging">Text messages</h2>
  <p><?= hudson_escape(hudson_company()) ?> sends one-time codes to verify your account when you ask for them. Message frequency depends on your requests. Message and data rates may apply. Reply STOP to opt out or HELP for help. Carriers are not liable for delayed or undelivered messages.</p><?php endif ?>
</article></div></main>
<?php hudson_page_end(); ?>
