<?php
$emailVerified=hudson_email_is_verified($user);$textVerified=hudson_phone_is_verified($user)||!hudson_setting_on('require_phone_verification');
$q=hudson_database()->prepare("SELECT COUNT(*) FROM orders WHERE user_id=? AND removed_at IS NULL AND status IN('pending_payment','pending_admin_approval','paid','pending_fulfillment')");$q->execute([(int)$user['id']]);$pendingOrders=(int)$q->fetchColumn();
if(!$emailVerified||!$textVerified): ?>
<section class="signup-progress account-signup-progress" aria-labelledby="signup-progress-title">
  <h2 id="signup-progress-title">Verification and approval</h2>
  <p>A quick check keeps your account safe and gets your services set up.</p>
  <ol class="signup-checklist">
    <li><strong>1. Email <?= $emailVerified?'verified':'verification required' ?></strong>
      <?php if(!$emailVerified): ?><p>Open the verification link sent to <?=hudson_escape($user['email'])?>. </p><form method="post" action="/account/"><?=hudson_csrf_field()?><input type="hidden" name="action" value="resend_verification"><button class="button secondary" type="submit">Resend verification email</button></form><?php endif?>
    </li>
    <?php if(hudson_setting_on('require_phone_verification')): ?><li><strong>2. Text <?= $textVerified?'verified':'verification required' ?></strong>
    <?php if(!$emailVerified): ?><p>Verify email first. Then request your text code here.</p>
    <?php elseif(!$textVerified&&!hudson_phone_is_textable($user)&&str_starts_with((string)($user['phone']??''),'+')): ?><p>Text codes can only be sent to US and Canadian mobile numbers. Our team will confirm your account during approval, so there’s nothing more to do here.</p>
    <?php elseif(!$textVerified): ?>
      <?php if(hudson_sms_authorization_enabled()): ?>
        <?php if(!empty($_SESSION['account_sms_verification'])): ?>
          <p>Enter the six-digit code sent to <?=hudson_escape((string)$user['phone'])?>. It expires in 10 minutes.</p>
          <form method="post" action="/account/" class="portal-form signup-code-form"><?=hudson_csrf_field()?><input type="hidden" name="action" value="verify_text"><label for="signup-text-code">Text verification code</label><div class="signup-code-controls"><input id="signup-text-code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required><button class="button" type="submit">Verify text</button></div></form>
          <form method="post" action="/account/"><?=hudson_csrf_field()?><input type="hidden" name="action" value="resend_text"><button class="text-link" type="submit">Resend code (after 60 seconds)</button></form><form method="post" action="/account/"><?=hudson_csrf_field()?><input type="hidden" name="action" value="change_verification_phone"><button class="text-link" type="submit">Change mobile number</button></form>
        <?php else: ?>
          <form method="post" action="/account/" class="portal-form"><?=hudson_csrf_field()?><input type="hidden" name="action" value="start_text_verification"><div class="form-field"><label for="signup-mobile">US mobile number (+1)</label><input id="signup-mobile" type="tel" name="verification_phone" value="<?=hudson_escape((string)($user['phone']??''))?>" autocomplete="tel" required></div><label class="signup-sms-consent"><input type="checkbox" name="sms_consent" value="1" required><span><?=hudson_escape(hudson_sms_consent_text())?> <a href="/terms.php#messaging">SMS Terms</a> · <a href="/privacy.php#sms">Privacy Policy</a></span></label><button class="button" type="submit">Send text verification code</button></form>
        <?php endif?>
      <?php else: ?><p>Text verification is temporarily unavailable. Open a signup Help Center ticket below so our team can help.</p><?php endif?>
    <?php endif?>
    </li><?php endif?>
  </ol>
  <?php if($pendingOrders): ?><p>Your order is saved. We set it up once this is done.</p><?php elseif(hudson_cart_items()): ?><a class="button secondary" href="/account/checkout.php">Return to checkout</a><?php endif?>
  <a class="text-link signup-support-link" href="/help-center/?ticket=1&amp;subject=Signup%20verification%20help">Need signup help? Open a Help Center ticket</a>
</section>
<?php endif?>
