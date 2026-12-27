<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';
$text = trim(hudson_setting('privacy_text'));
hudson_page_start([
    'title' => 'Privacy policy | ' . hudson_company(),
    'description' => 'Privacy policy for ' . hudson_company() . '.',
    'canonical' => hudson_site_url('privacy.php'),
    'page' => 'privacy',
]);
?>
<main id="main-content"><header class="page-hero"><div class="container"><h1>Privacy policy</h1></div></header>
<div class="container content-wrap"><article class="content">
  <?php if ($text !== ''): ?><div class="plain-text"><?= hudson_escape($text) ?></div><?php else: ?><p><?= hudson_escape(hudson_company()) ?> has not added this page yet. <a href="/contact.php">Contact us</a> with any questions.</p><?php endif ?>
  <?php if (hudson_sms_authorization_enabled()): ?><h2 id="sms">Text messages</h2>
  <p>We use your mobile number to send the verification codes you ask for, and share it with our text message provider only to deliver them. We do not share or sell mobile numbers or messaging consent for marketing.</p><?php endif ?>
</article></div></main>
<?php hudson_page_end(); ?>
