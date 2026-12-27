<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
header('Cache-Control: no-store');
$userId = (int)($_SESSION['sms_signup_user_id'] ?? 0);
if ($userId < 1 || (int)($_SESSION['sms_signup_started'] ?? 0) < time()-3600) {
    unset($_SESSION['sms_signup_user_id'],$_SESSION['sms_signup_started']);
    hudson_redirect('/account/?view=login');
}
$error = '';
$notice = isset($_GET['sent']) ? 'Your code was requested. It expires in 10 minutes.' : '';
if (isset($_GET['unavailable'])) $error = 'We could not send a text. Verify your email first using the button below, then request a text code in Account Manager.';
try {
    $q = hudson_database()->prepare('SELECT u.status,u.email_verified_at,s.phone,s.verified_at FROM users u JOIN sms_signup_verifications s ON s.user_id=u.id WHERE u.id=?');
    $q->execute([$userId]);
    $pending = $q->fetch();
    if (!$pending || $pending['status'] !== 'pending' || $pending['verified_at']) {
        unset($_SESSION['sms_signup_user_id'],$_SESSION['sms_signup_started']);
        hudson_redirect('/account/?view=login');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        if (!hudson_verify_csrf()) $error = 'Your session expired. Reload this page and try again.';
        elseif (($_POST['action'] ?? '') === 'email') {
            if ((int)($_SESSION['sms_fallback_sent_at']??0) > time()-60) $error = 'Please wait a minute before requesting another email.';
            else {
                $_SESSION['sms_fallback_sent_at'] = time();
                // Revoke this enrollment before falling back, even if email delivery fails.
                hudson_database()->prepare('UPDATE sms_signup_verifications SET revoked_at=NOW(),code_hash=NULL WHERE user_id=?')->execute([$userId]);
                if (hudson_send_email_verification($userId)) {
                    unset($_SESSION['sms_signup_user_id'],$_SESSION['sms_signup_started']);
                    hudson_redirect('/account/?view=login&registration_pending=1&verification_sent=1');
                }
                $error = 'Email could not be sent. Please try again shortly or contact '.hudson_support_email().'.';
            }
        } elseif (($_POST['action'] ?? '') === 'resend') {
            if (hudson_sms_send_signup($userId)) $notice = 'A new code was requested. Use the most recent code.';
            else $error = 'Text verification is unavailable or the resend limit was reached. Open a signup Help Center ticket or try again later.';
        } elseif (($_POST['action'] ?? '') === 'verify') {
            if (hudson_sms_check_signup($userId,trim((string)($_POST['code']??'')))) {
                unset($_SESSION['sms_signup_user_id'],$_SESSION['sms_signup_started']);
                hudson_redirect('/account/?view=login&phone_verified=1');
            }
            $error = 'That code could not be verified. It may be incorrect, expired, or unavailable. Verify email first, then request a new text code from Account Manager.';
        }
    }
} catch (Throwable $e) {
    error_log('HudsonBilling phone verification operation failed.');
    $error = 'Verification is temporarily unavailable. Please try again shortly.';
}
hudson_page_start(['title'=>'Verify your new account | '.hudson_company(),'description'=>'Verify your new account.','canonical'=>hudson_site_url('account/verify-phone.php'),'robots'=>'noindex, nofollow','page'=>'account']);
?>
<main id="main-content"><section class="page-hero"><div class="container"><h1>Verify your new account</h1><p>Verify your email first, then your mobile number.</p></div></section>
<div class="container content-wrap"><div class="content">
<?php if ($error): ?><p class="form-status error"><?=hudson_escape($error)?></p><?php endif; ?>
<?php if ($notice): ?><p class="form-status success"><?=hudson_escape($notice)?></p><?php endif; ?>
<?php if (!empty($pending['email_verified_at']) && hudson_sms_authorization_enabled()): ?>
<form method="post" class="portal-form"><?=hudson_csrf_field()?><input type="hidden" name="action" value="verify"><div class="form-field"><label for="code">Six-digit code</label><input id="code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></div><button class="button" type="submit">Verify account</button></form>
<form method="post" class="portal-form"><?=hudson_csrf_field()?><input type="hidden" name="action" value="resend"><p>You can request another code after 60 seconds.</p><button class="button secondary" type="submit">Resend code</button></form>
<?php else: ?><p>Verify your email first, then request a text code from Account Manager. If text verification is unavailable, open a signup Help Center ticket.</p><?php endif; ?>
<form method="post" class="portal-form"><?=hudson_csrf_field()?><input type="hidden" name="action" value="email"><p>Start with your email verification link. After opening it, continue in Account Manager to verify text.</p><button class="button secondary" type="submit">Send email verification link</button></form>
<p><a href="/help-center/?ticket=1&amp;subject=Signup%20verification%20help">Open a signup Help Center ticket</a></p>
<p>Message and data rates may apply. Reply STOP to opt out or HELP for help. <a href="/terms.php#messaging">SMS Terms</a> · <a href="/privacy.php#sms">Privacy Policy</a></p>
</div></div></main>
<?php hudson_page_end(); ?>
