<footer class="site-footer">
  <div class="container">
    <div class="billing-footer-links">
      <a href="<?= hudson_url('contact.php') ?>">Contact</a>
      <a href="<?= hudson_url('help-center/') ?>">Help Center</a>
      <a href="<?= hudson_url('knowledgebase/') ?>">Knowledge Base</a>
      <a href="<?= hudson_url('announcements/') ?>">Announcements</a>
      <a href="<?= hudson_url('terms.php') ?>">Terms</a>
      <a href="<?= hudson_url('privacy.php') ?>">Privacy</a>
      <?php if (hudson_setting('main_site_url') !== ''): ?><a href="<?= hudson_escape(hudson_setting('main_site_url')) ?>">Main website</a><?php endif ?>
    </div>
    <p class="billing-footer-note">© <?= date('Y') ?> <?= hudson_escape(hudson_company()) ?></p>
  </div>
</footer>
