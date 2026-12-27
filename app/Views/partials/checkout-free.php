<section class="checkout-step admin-card"><div class="checkout-step-body">
  <h2>Complete free checkout</h2>
  <?php if(!$user): ?><p>Create your account above to continue.</p>
  <?php elseif(hudson_setting_on('require_email_verification')&&!hudson_email_is_verified($user)): ?><p>Verify the email sent to <?=hudson_escape($user['email'])?> before completing checkout.</p>
    <form method="post"><?=hudson_csrf_field()?><input type="hidden" name="checkout_action" value="resend_email"><button class="button" type="submit">Resend verification email</button></form>
    <p>Already opened the link? <a class="text-link" href="/account/checkout.php">Refresh verification status</a>.</p>
  <?php else: ?><p>No payment is needed. Complete checkout to order your free plan.</p>
    <form id="checkout-details" method="post" class="portal-form"><?=hudson_csrf_field()?><input type="hidden" name="checkout_action" value="place_order"><input type="hidden" name="payment_method" value="pay_later"><input type="hidden" name="checkout_token" value="<?=hudson_escape($checkoutToken)?>"><button class="button" type="submit">Complete free checkout</button></form>
  <?php endif?>
</div></section>
