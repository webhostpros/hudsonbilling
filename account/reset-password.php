<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
header('Referrer-Policy: no-referrer');
$token = (string) ($_POST['token'] ?? $_GET['token'] ?? '');
$error = '';
$sent = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!hudson_verify_csrf()) {
        $error = 'Your session expired. Please try again.';
    } elseif ($token === '') {
        hudson_send_password_reset((string) ($_POST['email'] ?? ''));
        $sent = true;
    } elseif (strlen((string) ($_POST['password'] ?? '')) < 10) {
        $error = 'Your new password must be at least 10 characters.';
    } elseif ((string) $_POST['password'] !== (string) ($_POST['password_confirm'] ?? '')) {
        $error = 'The passwords do not match.';
    } elseif (hudson_password_reset($token, (string) $_POST['password'])) {
        hudson_redirect('/account/?view=login&password_reset=1');
    }
}
$validToken = $token !== '' && hudson_password_reset_user($token) !== null;
if ($token !== '' && !$validToken) $error = 'That link is no longer valid. Ask for a new one below.';
hudson_page_start(['title' => 'Reset your password | ' . hudson_company(), 'description' => 'Reset your password.', 'canonical' => hudson_site_url('account/reset-password.php'), 'robots' => 'noindex, nofollow', 'page' => 'account', 'bodyClass' => 'account-page']);
?>
<main id="main-content" class="account-main"><section class="account-stage grid-surface"><div class="container"><div class="auth-layout">
  <div class="auth-copy"><h1><?= $validToken ? 'Choose a new password.' : 'Forgot your password?' ?></h1><p><?= $validToken ? 'Use at least 10 characters.' : 'We will email you a link to choose a new one.' ?></p></div>
  <div class="auth-panel">
    <?php if ($error !== ''): ?><div class="form-status error"><?= hudson_escape($error) ?></div><?php endif ?>
    <?php if ($sent): ?><div class="form-status success">If an account uses that address, a link is on its way. It works for one hour.</div>
    <?php elseif ($validToken): ?><form method="post" class="portal-form"><?= hudson_csrf_field() ?><input type="hidden" name="token" value="<?= hudson_escape($token) ?>"><div class="form-field"><label for="password">New password</label><input id="password" type="password" name="password" minlength="10" autocomplete="new-password" required></div><div class="form-field"><label for="password_confirm">Confirm new password</label><input id="password_confirm" type="password" name="password_confirm" minlength="10" autocomplete="new-password" required></div><button class="button" type="submit">Save password</button></form>
    <?php else: ?><form method="post" class="portal-form" action="/account/reset-password.php"><?= hudson_csrf_field() ?><div class="form-field"><label for="email">Email address</label><input id="email" type="email" name="email" autocomplete="email" required></div><button class="button" type="submit">Email me a link</button></form><?php endif ?>
    <p class="auth-links"><a class="text-link" href="/account/">Back to sign in</a></p>
  </div>
</div></div></section></main>
<?php hudson_page_end(); ?>
