<?php
declare(strict_types=1);
$release = hudson_update_available();
$pendingMigrations = hudson_update_migrations_pending();
$backups = hudson_update_backups();
?>
<div class="admin-heading"><div><h1>Updates</h1></div></div>
<?php if (isset($_GET['updated'])): ?><div class="form-status success">Version <?= hudson_escape((string) $_GET['updated']) ?> is installed.</div><?php endif ?>
<?php if (isset($_GET['restored'])): ?><div class="form-status success">Version <?= hudson_escape((string) $_GET['restored']) ?> is back in place.</div><?php endif ?>
<?php if (isset($_GET['finished'])): ?><div class="form-status success">The database is up to date.</div><?php endif ?>
<?php if ($pendingMigrations): ?>
<section class="admin-card"><h2>Finish the update</h2><p>New files are in place, but the database still needs its changes. Back up your database first.</p><form method="post"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="finish_update"><button class="button" type="submit">Update database</button></form></section>
<?php endif ?>
<section class="admin-card">
  <?php if ($release): ?>
    <h2>Version <?= hudson_escape($release['version']) ?> is ready</h2>
    <p>You have version <?= hudson_escape(HUDSON_BILLING_VERSION) ?>. Your files and database are backed up first, and your site shows a short wait message for a moment.</p>
    <?php if ($release['notes']): ?><ul><?php foreach ($release['notes'] as $note): ?><li><?= hudson_escape($note) ?></li><?php endforeach ?></ul><?php endif ?>
    <form method="post" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Updating, please wait'"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="install_update"><input type="hidden" name="version" value="<?= hudson_escape($release['version']) ?>"><button class="button" type="submit">Update now</button></form>
  <?php else: ?>
    <h2>Version <?= hudson_escape(HUDSON_BILLING_VERSION) ?></h2>
    <p><?= isset($_GET['checked']) ? 'You have the newest version.' : 'Updates are free. New versions are looked for once a day.' ?></p>
    <form method="post"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="check_updates"><button class="button" type="submit">Check now</button></form>
  <?php endif ?>
</section>
<?php if ($backups): ?>
<section class="admin-card"><h2>Go back to an earlier version</h2><p>Only the program files change. Customers, orders and settings stay as they are.</p>
  <?php foreach ($backups as $backup): ?><form method="post" class="settings-toggle" onsubmit="return confirm('Go back to version <?= hudson_escape($backup['from']) ?>?')"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="restore_update"><input type="hidden" name="backup" value="<?= hudson_escape($backup['name']) ?>"><span>Version <?= hudson_escape($backup['from']) ?>, saved <?= date('M j, Y g:i a', $backup['date']) ?></span><button class="button secondary" type="submit">Go back</button></form><?php endforeach ?>
</section>
<?php endif ?>
