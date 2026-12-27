<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require_once HUDSON_ROOT . '/app/Support/cart_products.php';

function hudson_checkout_period(int $months): string
{
    if ($months === 1) return 'per month';
    if ($months === 12) return 'per year';
    return $months % 12 === 0 ? 'every ' . intdiv($months, 12) . ' years' : 'every ' . $months . ' months';
}

function hudson_checkout_countries(): array
{
    static $countries = null;
    if ($countries !== null) return $countries;
    $countries = [];
    $codes = 'AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS XK YE YT ZA ZM ZW';
    foreach (explode(' ', $codes) as $code) {
        $name = class_exists('Locale') ? (string) Locale::getDisplayRegion('-' . $code, 'en') : '';
        $countries[$code] = $name !== '' && $name !== $code ? $name : $code;
    }
    asort($countries, SORT_NATURAL | SORT_FLAG_CASE);
    return ['US' => $countries['US'], 'CA' => $countries['CA']] + $countries;
}


$user = hudson_current_user();
if($user&&($user['role']??'')==='customer'&&($user['status']??'')==='cancelled'&&!hudson_is_impersonating())hudson_redirect('/account/?view=tickets');
$errors = [];
$billing = [];
$authMode = (string) ($_POST['checkout_action'] ?? '');

if (empty($_SESSION['hudson_checkout_token'])) {
    $_SESSION['hudson_checkout_token'] = bin2hex(random_bytes(32));
}
$checkoutToken = (string) $_SESSION['hudson_checkout_token'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hudson_verify_csrf()) throw new RuntimeException('Your session expired. Please try again.');
        if ($authMode === 'update_term') {
            hudson_cart_update_term((string) ($_POST['item_key'] ?? ''), (int) ($_POST['term'] ?? 0));
            hudson_redirect('/account/checkout.php');
        }
        if ($authMode === 'remove_item') {
            hudson_cart_remove((string) ($_POST['item_key'] ?? ''));
            hudson_redirect('/account/checkout.php');
        }
        if($authMode==='resend_email'){
            if(!$user)throw new RuntimeException('Sign in before requesting verification.');
            if((int)($_SESSION['verification_email_sent_at']??0)>time()-60)throw new RuntimeException('Wait one minute before requesting another verification email.');
            $_SESSION['checkout_verification_return']='/account/checkout.php';
            $_SESSION['verification_email_sent_at']=time();
            if(!hudson_send_email_verification((int)$user['id']))throw new RuntimeException('The email could not be sent. Open a signup Help Center ticket below.');
            hudson_redirect('/account/checkout.php?verification_sent=1');
        }
        if($authMode==='save_domain'){
            // Always tell the customer what happened to the domain they entered.
            unset($_SESSION['checkout_domain_result']);
            $domain='';try{$domain=hudson_domain_normalize((string)($_POST['domain']??''));}catch(Throwable $e){}
            if($domain===''||!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/',$domain)){$_SESSION['checkout_domain_notice']=['type'=>'error','text'=>'Enter a domain name like example.com.'];hudson_redirect('/account/checkout.php?domain_next=1');}
            $notice=['type'=>'success','text'=>'We’ll use '.$domain.' for this plan.'];$available=false;
            try{$prices=hudson_domains_enabled()?hudson_domain_prices():[];if(!$prices)$notice['text']='We’ll use '.$domain.' for this plan.';elseif(!hudson_domain_tld($domain,$prices))$notice['text']='We’ll use '.$domain.'. We don’t register this domain ending, so keep it with your current registrar and point it to us after checkout.';else{$result=hudson_domain_search([$domain])[0];if($result['available']===null)$notice['text']='We’ll use '.$domain.'. We couldn’t check whether it’s registered right now. If you don’t own it yet, you can register it later from Domains.';elseif($result['available']){$available=true;$notice['text']='Good news: '.$domain.' is available. Add registration below, or skip it if you’ll register it somewhere else.';}else$notice['text']='We’ll use '.$domain.'. It’s already registered, which is fine if you own it. You’ll point it to us after checkout.';}}catch(Throwable $e){$notice['text']='We’ll use '.$domain.'. We couldn’t check whether it’s registered right now.';}
            try{hudson_cart_set_domain($domain,false);}catch(Throwable $e){$_SESSION['checkout_domain_notice']=['type'=>'error','text'=>$e instanceof RuntimeException||$e instanceof InvalidArgumentException?$e->getMessage():'That domain could not be saved. Please try again.'];hudson_redirect('/account/checkout.php?domain_next=1');}
            if($available)$_SESSION['checkout_domain_result']=['domain'=>$domain,'available'=>true];
            $_SESSION['checkout_domain_notice']=$notice;
            hudson_redirect('/account/checkout.php?'.($available?'domain_available=1':'domain_next=1'));
        }
        if($authMode==='register_domain'){
            $domain=hudson_domain_normalize((string)($_POST['domain']??''));$checked=(array)($_SESSION['checkout_domain_result']??[]);if(empty($checked['available'])||!hash_equals((string)($checked['domain']??''),$domain))throw new RuntimeException('Check the domain again before adding registration.');hudson_cart_set_domain($domain,true,(int)($_POST['years']??1),!empty($_POST['privacy']));unset($_SESSION['checkout_domain_result']);$_SESSION['checkout_domain_notice']=['type'=>'success','text'=>'Registration for '.$domain.' is in your order.'];hudson_redirect('/account/checkout.php?domain_next=1');
        }
        if($authMode==='save_addons'){hudson_cart_set_addons((array)($_POST['addons']??[]));hudson_redirect('/account/checkout.php?addons_saved=1');}
        if($authMode==='switch_account'){
            unset($_SESSION['user_id'],$_SESSION['sms_signup_user_id'],$_SESSION['sms_signup_started']);
            session_regenerate_id(true);
            hudson_redirect('/account/checkout.php?account_switched=1');
        }
        if ($authMode === 'login') {
            if (!hudson_login((string)($_POST['email']??''),(string)($_POST['password']??''))) throw new RuntimeException('Email or password is incorrect, or the account is not active.');
            hudson_redirect('/account/checkout.php');
        }
        if ($authMode === 'register') {
            $validation=hudson_validate_user($_POST);
            $checkoutPhone=hudson_checkout_phone((string)($_POST['phone']??''));
            if($checkoutPhone==='')$validation[]='Enter a valid mobile number. Outside the US and Canada, start with your country code, for example +44.';
            if($validation)throw new InvalidArgumentException(implode(' ',$validation));
            if(empty($_POST['checkout_terms']))throw new InvalidArgumentException('Accept the Terms of Service and Privacy Policy to continue.');
            $_POST['status']='pending';$_POST['phone']=$checkoutPhone;
            try{$userId=hudson_create_user($_POST);}catch(PDOException $e){if((string)$e->getCode()==='23000')throw new InvalidArgumentException('An account already uses that email address. Sign in instead.');throw $e;}
            session_regenerate_id(true);
            $_SESSION['user_id']=$userId;
            $_SESSION['checkout_verification_return']='/account/checkout.php';
            $sent=false;try{$sent=hudson_send_email_verification($userId);}catch(Throwable $e){error_log('HudsonBilling checkout verification email failed.');}
            $_SESSION['verification_email_sent_at']=time();
            hudson_redirect('/account/checkout.php?account_created=1'.($sent?'':'&verification_failed=1'));
        }
        if($authMode==='verify_sms'){$smsUserId=(int)($_SESSION['sms_signup_user_id']??0);if($smsUserId<1||!hudson_sms_check_signup($smsUserId,trim((string)($_POST['code']??''))))throw new RuntimeException('That authorization code is invalid or expired.');$_SESSION['user_id']=$smsUserId;unset($_SESSION['sms_signup_user_id'],$_SESSION['sms_signup_started']);hudson_redirect('/account/checkout.php?phone_verified=1');}
        if($authMode==='resend_sms'){$smsUserId=(int)($_SESSION['sms_signup_user_id']??0);if($smsUserId<1||!hudson_sms_send_signup($smsUserId))throw new RuntimeException('A new code could not be sent yet. Wait one minute, then try again.');hudson_redirect('/account/checkout.php?sms_sent=1');}
        if ($authMode !== 'place_order') throw new RuntimeException('Choose sign in, create an account, or place the order.');
        $user = hudson_current_user();
        if(!$user)throw new RuntimeException('Sign in or create an account before placing the order.');
        if(trim((string)($_POST['checkout_domain']??''))!=='')hudson_cart_set_domain((string)$_POST['checkout_domain'],false);
        $quote=hudson_cart_quote((int)$user['id']);
        $submittedToken = (string) ($_POST['checkout_token'] ?? '');
        $completed = (array) ($_SESSION['hudson_completed_checkout_tokens'] ?? []);
        if ($submittedToken !== '' && isset($completed[$submittedToken])) hudson_redirect('/account/?view=billing&created=' . (int) $completed[$submittedToken] . '&duplicate=1');
        if ($submittedToken === '' || !hash_equals($checkoutToken, $submittedToken)) throw new RuntimeException('This checkout session is no longer valid. Please review your cart.');
        if (!$quote['items']) throw new RuntimeException('Your cart is empty.');
        // Paid orders may be paid before email verification; activation still requires it. Free orders still verify first.
        if((float)$quote['total']<=0&&!hudson_account_is_verified($user))throw new RuntimeException('Verify your email before completing checkout. Your account and cart are saved.');
        foreach(hudson_cart_items()as$checkoutItem)if(($checkoutItem['type']??'')==='hosting'&&!preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/',(string)($checkoutItem['primary_domain']??'')))throw new RuntimeException('Add and save the domain you will use before placing the order.');
        if ((string) ($_POST['payment_method'] ?? '') !== 'pay_later') throw new RuntimeException('The order could not be placed. Please try again.');
        if ((float) $quote['total'] > 0 && !hudson_pay_later_allowed()) throw new RuntimeException('Choose PayPal to pay for this order.');

        $isFreeCheckout=(float)$quote['total']<=0;if(!$isFreeCheckout){$billing=hudson_billing_profile_save((int)$user['id'],$_POST);$billingPhone=(string)$billing['phone'];$phoneChanged=$billingPhone!==(string)($user['phone']??'');hudson_database()->prepare('UPDATE users SET company=?,phone=? WHERE id=?')->execute([$billing['company']?:null,$billingPhone,(int)$user['id']]);if($phoneChanged)hudson_database()->prepare('DELETE FROM sms_signup_verifications WHERE user_id=?')->execute([(int)$user['id']]);$user['phone']=$billingPhone;}
        $orderId = hudson_cart_checkout_create((int) $user['id'],$billing);
        // Pay Later is a real unpaid invoice: payable from Billing, activated only after payment.
        if(!$isFreeCheckout)hudson_database()->prepare("UPDATE orders SET status='pending_payment',due_date=DATE_ADD(CURDATE(),INTERVAL ? DAY),invoice_date=COALESCE(invoice_date,CURDATE()),updated_at=NOW() WHERE id=? AND status='pending_admin_approval'")->execute([max(0,(int)hudson_setting('pay_later_days')),$orderId]);
        if(!$isFreeCheckout)hudson_order_notify_admin($orderId,'new_pay_later_order');

        $completed[$submittedToken] = $orderId;
        if (count($completed) > 20) $completed = array_slice($completed, -20, null, true);
        $_SESSION['hudson_completed_checkout_tokens'] = $completed;
        hudson_report_cart(hudson_cart_items(), true, $orderId);
        hudson_cart_clear();
        hudson_domain_send_notice((string)$user['email'],'order_received','We received your order',$isFreeCheckout?'Your order is saved and no payment is needed. We will set it up shortly.':'Your order is saved. You can see and pay the invoice under Billing in your account, and we set up your plan after it is paid.',null,(int)$user['id']);
        hudson_redirect('/account/?view=billing&created=' . $orderId);
    } catch (Throwable $e) {
        $errors[] = $e instanceof InvalidArgumentException || $e instanceof RuntimeException ? $e->getMessage() : 'Checkout could not be completed safely.';
    }
}

$user = hudson_current_user();
if($user){try{$billing=hudson_billing_profile((int)$user['id']);}catch(Throwable $e){$errors[]='Billing is temporarily unavailable. Please try again shortly.';}}
try{$quote=hudson_cart_quote($user?(int)$user['id']:null);}catch(Throwable $e){$quote=['items'=>[],'subtotal'=>0.0,'total'=>0.0,'currency'=>hudson_currency()];$errors[]=$e instanceof RuntimeException?$e->getMessage():'The cart is temporarily unavailable.';}
hudson_report_cart(hudson_cart_items(), true);
$paypalReady=hudson_setting('paypal_client_id')!=='';$payLater=hudson_pay_later_allowed();
$isFreeCheckout=(float)$quote['total']<=0;$cartItems=hudson_cart_items();$primaryItem=null;foreach($cartItems as$item)if(in_array((string)($item['type']??''),['hosting','vps','other'],true)){$primaryItem=$item;break;}$domainResult=(array)($_SESSION['checkout_domain_result']??[]);$matchingAddons=[];$selectedAddonIds=[];foreach($cartItems as$item)if(($item['type']??'')==='addon')$selectedAddonIds[]=(int)$item['addon_id'];if($primaryItem){try{$checkoutPlan=hudson_service_plan((string)$primaryItem['plan_slug']);foreach(hudson_service_addons()as$addon)if(!empty($addon['active'])&&in_array((int)$checkoutPlan['id'],array_map('intval',$addon['plan_ids']),true)&&hudson_billing_term_available($addon,hudson_addon_billing_months($addon,(int)$primaryItem['months'])))$matchingAddons[]=$addon;}catch(Throwable $e){}}

$checkoutItemsByKey = [];
$checkoutPlansBySlug = [];
foreach ($cartItems as $checkoutItem) {
    $checkoutItemsByKey[hudson_cart_item_key($checkoutItem)] = $checkoutItem;
    $slug = (string) ($checkoutItem['plan_slug'] ?? '');
    if ($slug !== '' && !isset($checkoutPlansBySlug[$slug])) {
        $plan = hudson_service_plan($slug);
        if ($plan) $checkoutPlansBySlug[$slug] = $plan;
    }
}

$domainNotice = is_array($_SESSION['checkout_domain_notice'] ?? null) ? $_SESSION['checkout_domain_notice'] : null;
unset($_SESSION['checkout_domain_notice']);
$registrationPrice = $privacyPrice = null;
if (!empty($domainResult['domain']) && !empty($domainResult['available'])) {
    try {
        $registrationPrices = hudson_domain_prices();
        $registrationTld = hudson_domain_tld((string) $domainResult['domain'], $registrationPrices);
        if ($registrationTld && !empty($registrationPrices[$registrationTld])) {
            $registrationPrice = (float) $registrationPrices[$registrationTld]['registration_price'];
            $privacyPrice = $registrationTld === 'us' ? null : (float) ($registrationPrices[$registrationTld]['privacy_price'] ?? 0);
        }
    } catch (Throwable $e) {}
}

// Renewal disclosure shown before payment: plans and recurring add-ons renew at the same term price.
$renewals = [];
$checkoutAddonsById = [];
try { foreach (hudson_service_addons() as $addon) $checkoutAddonsById[(int) $addon['id']] = $addon; } catch (Throwable $e) {}
foreach ($quote['items'] as $line) {
    $item = $checkoutItemsByKey[$line['key']] ?? [];
    $type = (string) ($item['type'] ?? '');
    $months = 0;
    if (in_array($type, ['hosting', 'vps', 'other'], true) && ($checkoutPlansBySlug[(string) ($item['plan_slug'] ?? '')]['billing_mode'] ?? 'recurring') === 'recurring') $months = (int) ($item['months'] ?? 0);
    elseif ($type === 'addon' && $primaryItem && isset($checkoutAddonsById[(int) ($item['addon_id'] ?? 0)]) && ($checkoutAddonsById[(int) $item['addon_id']]['billing_mode'] ?? 'recurring') === 'recurring') $months = (int) ($primaryItem['months'] ?? 0);
    if ($months < 1 || (float) $line['price'] <= 0) continue;
    $renewals[] = $line['name'] . ' renews on ' . date('M j, Y', strtotime('+' . $months . ' months')) . ' at ' . hudson_money($line['price']) . ' ' . hudson_checkout_period($months) . '.';
}

hudson_page_start([
    'title' => 'Checkout | '.hudson_company(),
    'description' => 'Complete your order.',
    'canonical' => hudson_site_url('account/checkout.php'),
    'robots' => 'noindex, nofollow',
    'page' => 'account',
    'styles' => ['cart-products.css'],
    'bodyClass' => 'account-page checkout-page',
]);
?>
<main id="main-content" class="account-main cart-main checkout-main"><section class="account-stage grid-surface"><div class="container checkout-shell">
  <div class="workspace-heading checkout-heading"><div><h2>Checkout</h2></div><a class="text-link" href="/cart/">Edit cart</a></div>
  <?php foreach($errors as$error):?><div class="form-status error"><?=hudson_escape($error)?></div><?php endforeach;?>
  <?php if(isset($_GET['verified'])):?><div class="form-status success">Email verified. Complete checkout below.</div><?php endif?>
  <?php if(isset($_GET['verification_error'])):?><?php if($user&&hudson_email_is_verified($user)):?><div class="form-status success">Your email is already verified. Complete checkout below.</div><?php else:?><div class="form-status error">That verification link is invalid or has expired. Request a new verification email below; your account and cart are saved.</div><?php endif?><?php endif?>
  <?php if(isset($_GET['verification_sent'])):?><div class="form-status success">Verification email sent. Open the link, then return to checkout.</div><?php endif?>
  <?php if(isset($_GET['verification_failed'])):?><div class="form-status error">Your account is saved, but the email could not be sent. Request another email below or open a signup Help Center ticket.</div><?php endif?>
  <?php if(isset($_GET['account_created'])):?><div class="form-status success"><?=$isFreeCheckout?'Account created. Check your email for a verification link, then finish your free checkout here. Your cart is saved.':'Account created. You can finish payment below now. We also emailed you a verification link; open it so we can activate your plan.'?></div><?php endif;?>
  <?php if(isset($_GET['phone_verified'])):?><div class="form-status success">Phone authorized. You can complete billing and payment below.</div><?php endif;?>
  <?php if(isset($_GET['sms_unavailable'])):?><div class="form-status error">Your account was saved, but the authorization text could not be sent. Try again below after one minute.</div><?php endif;?>
  <?php if($quote['items']):?>
  <div class="checkout-grid checkout-one-page"><div class="checkout-steps">
  <section class="admin-card commerce-item-list" aria-label="Your order">
    <?php foreach ($quote['items'] as $line):
        $product = hudson_cart_product_from_item($line, $checkoutItemsByKey[$line['key']] ?? [], $checkoutPlansBySlug, 'checkout');
        require HUDSON_ROOT . '/app/Views/partials/commerce-item-row.php';
    endforeach; ?>
  </section>

    <?php if($primaryItem&&$primaryItem['type']==='hosting'):?><section class="checkout-step admin-card checkout-domain-picker"><div class="checkout-step-body"><h2>Add your domain</h2><p class="checkout-domain-help">Enter the domain this plan will use.<?=hudson_domains_enabled()?' Don’t have one yet? Type the name you want and we’ll check if it’s available.':''?></p><?php if($domainNotice):?><div class="form-status <?=$domainNotice['type']==='error'?'error':'success'?>" role="status"><?=hudson_escape((string)$domainNotice['text'])?></div><?php endif?><form method="post" class="portal-form checkout-domain-form"><?=hudson_csrf_field()?><input type="hidden" name="checkout_action" value="save_domain"><div class="form-field"><div class="checkout-domain-input"><input id="checkout-domain" name="domain" aria-label="Domain name" value="<?=hudson_escape((string)($primaryItem['primary_domain']??$domainResult['domain']??''))?>" placeholder="example.com" required><button class="button" type="submit">Next</button></div></div></form></div></section><?php endif?>
    <?php if(!empty($domainResult['domain'])&&!empty($domainResult['available'])):?><section class="checkout-step admin-card checkout-registration-options"><div class="checkout-step-body"><h2>Domain registration</h2><form method="post" class="portal-form checkout-register-domain"><?=hudson_csrf_field()?><input type="hidden" name="checkout_action" value="register_domain"><input type="hidden" name="domain" value="<?=hudson_escape($domainResult['domain'])?>"><label>Registration term<span class="cart-product-control"><select name="years"><?php for($year=1;$year<=10;$year++):?><option value="<?=$year?>"><?=$year?> <?=$year===1?'year':'years'?><?=$registrationPrice!==null?' · '.hudson_escape(hudson_money($registrationPrice*$year)):''?></option><?php endfor?></select><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></span></label><label class="checkout-consent"><input type="checkbox" name="privacy" value="1"><span>Add advanced privacy<?=$privacyPrice!==null&&$privacyPrice>0?' · '.hudson_escape(hudson_money($privacyPrice)).' per year':''?> <small>(basic privacy is included free)</small></span></label><button class="button secondary" type="submit">Add registration</button></form></div></section><?php endif?>
    <?php if($matchingAddons):?><section class="checkout-step admin-card"><div class="checkout-step-body"><h2>Optional add-ons</h2><form method="post" class="portal-form checkout-addon-options"><?=hudson_csrf_field()?><input type="hidden" name="checkout_action" value="save_addons"><?php foreach($matchingAddons as$addon):$column=hudson_addon_price_column($addon,(int)$primaryItem['months']);?><label class="checkout-consent"><input type="checkbox" name="addons[]" value="<?=(int)$addon['id']?>" <?=in_array((int)$addon['id'],$selectedAddonIds,true)?'checked':''?>><span><strong><?=hudson_escape($addon['name'])?></strong> · <?=hudson_escape($addon['description'])?> · <?=hudson_escape(hudson_money($addon[$column]))?> <?=hudson_escape(($addon['billing_mode']??'recurring')==='one_time'?'one time':hudson_checkout_period(hudson_addon_billing_months($addon,(int)$primaryItem['months'])))?></span></label><?php endforeach?></form></div></section><?php endif?>
    <details class="checkout-step admin-card" <?=$user?'':'open'?>>
      <summary><span><strong><?=$user?'Your account':'Your account'?></strong><small><?=$user?hudson_escape($user['email']):'Sign in or create a new account'?></small></span><i class="fa-solid fa-chevron-down"></i></summary>
      <div class="checkout-step-body"><?php if($user):?><div class="checkout-account-confirmed"><i class="fa-solid fa-circle-check"></i><div><strong><?=hudson_escape($user['first_name'].' '.$user['last_name'])?></strong><span><?=hudson_escape($user['email'])?></span></div><form method="post" class="checkout-switch-account"><?=hudson_csrf_field()?><input type="hidden" name="checkout_action" value="switch_account"><button class="text-link" type="submit">Use another account</button></form></div><?php elseif(isset($_SESSION['sms_signup_user_id'])&&hudson_sms_authorization_enabled()):?><form method="post" class="portal-form"><?=hudson_csrf_field()?><input type="hidden" name="checkout_action" value="verify_sms"><h2>Enter your authorization code</h2><p>We sent a six-digit code to the phone number you provided.</p><div class="form-field"><label for="checkout_sms_code">Authorization code</label><input id="checkout_sms_code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></div><button class="button" type="submit">Authorize and continue</button><button class="text-link" type="submit" name="checkout_action" value="resend_sms" formnovalidate>Get a new code</button></form><?php else:?><div class="checkout-auth-grid">
        <form method="post" class="portal-form"><?=hudson_csrf_field()?><input type="hidden" name="checkout_action" value="login"><h2>Sign in</h2><div class="form-field"><label>Email</label><input type="email" name="email" autocomplete="email" required></div><div class="form-field"><label>Password</label><input type="password" name="password" autocomplete="current-password" required></div><button class="button secondary" type="submit">Sign in and continue</button><p class="auth-links"><a class="text-link" href="/account/reset-password.php">Forgot your password?</a></p></form>
        <form method="post" class="portal-form checkout-register-form"><?=hudson_csrf_field()?><input type="hidden" name="checkout_action" value="register"><h2>Create account</h2><div class="form-grid"><div class="form-field"><label>First name</label><input name="first_name" autocomplete="given-name" required></div><div class="form-field"><label>Last name</label><input name="last_name" autocomplete="family-name" required></div></div><div class="form-field"><label>Email</label><input type="email" name="email" autocomplete="email" required></div><div class="form-field"><label for="checkout_phone">Mobile phone</label><input id="checkout_phone" name="phone" type="tel" autocomplete="tel" placeholder="Outside the US or Canada? Start with +country code" required></div><div class="form-grid"><div class="form-field"><label>Password</label><input type="password" name="password" minlength="10" autocomplete="new-password" required></div><div class="form-field"><label>Confirm password</label><input type="password" name="password_confirm" minlength="10" autocomplete="new-password" required></div></div><label class="checkout-consent"><input type="checkbox" name="checkout_terms" value="1" required><span>I agree to the <a href="/terms.php" target="_blank">Terms</a> and <a href="/privacy.php" target="_blank">Privacy Policy</a>.</span></label><button class="button" type="submit">Create account and continue</button></form>
      </div><?php endif;?></div>
    </details>
    <?php if($isFreeCheckout):require HUDSON_ROOT.'/app/Views/partials/checkout-free.php';else:?>
    <details class="checkout-step admin-card" <?=$user?'open':''?>><summary><span><strong>Billing and payment</strong><small><?=$user?'Complete your order':'Available after account setup'?></small></span><i class="fa-solid fa-chevron-down"></i></summary><div class="checkout-step-body"><?php if(!$user):?><p class="checkout-locked-copy">Sign in or create your account above to enter billing information and pay.</p><?php else:?><?php if(hudson_setting_on('require_email_verification')&&!hudson_email_is_verified($user)):?><div class="form-status checkout-verify-note">You can pay now. Please also open the verification link we sent to <?=hudson_escape($user['email'])?>; we activate plans after the email is verified.<form method="post" class="checkout-inline-form"><?=hudson_csrf_field()?><input type="hidden" name="checkout_action" value="resend_email"><button class="text-link" type="submit">Resend verification email</button></form></div><?php endif?><form id="checkout-details" method="post" class="portal-form checkout-details"><?=hudson_csrf_field()?><input type="hidden" name="checkout_action" value="place_order"><input type="hidden" name="payment_method" value="pay_later"><input type="hidden" name="checkout_token" value="<?=hudson_escape($checkoutToken)?>"><div class="form-grid"><div class="form-field"><label>Company <span>optional</span></label><input name="company" value="<?=hudson_escape($billing['company']??$user['company']??'')?>" autocomplete="organization"></div><div class="form-field"><label>Phone</label><input name="phone" required value="<?=hudson_escape($billing['phone']??$user['phone']??'')?>" autocomplete="tel"></div></div><div class="form-field"><label>Address</label><input name="address1" required value="<?=hudson_escape($billing['address1']??$user['address1']??'')?>" autocomplete="address-line1"></div><div class="form-field"><label>Address line 2 <span>optional</span></label><input name="address2" value="<?=hudson_escape($billing['address2']??$user['address2']??'')?>" autocomplete="address-line2"></div><div class="form-grid"><div class="form-field"><label>City</label><input name="city" required value="<?=hudson_escape($billing['city']??$user['city']??'')?>" autocomplete="address-level2"></div><div class="form-field"><label>State or province</label><input name="state_province" required value="<?=hudson_escape($billing['state_province']??$user['state_province']??'')?>" autocomplete="address-level1"></div></div><div class="form-grid"><div class="form-field"><label>Postal code</label><input name="postal_code" required value="<?=hudson_escape($billing['postal_code']??$user['postal_code']??'')?>" autocomplete="postal-code"></div><div class="form-field"><label for="checkout-country">Country</label><?php $selectedCountry=strtoupper((string)($billing['country_code']??$user['country_code']??'US'));?><span class="cart-product-control"><select id="checkout-country" name="country_code" required autocomplete="country"><?php foreach(hudson_checkout_countries() as$code=>$countryName):?><option value="<?=hudson_escape($code)?>" <?=$code===$selectedCountry?'selected':''?>><?=hudson_escape($countryName)?></option><?php endforeach?></select><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></span></div></div><?php if($renewals):?><div class="checkout-renewal-note"><strong>Renewal</strong><?php foreach($renewals as$renewal):?><span><?=hudson_escape($renewal)?></span><?php endforeach?></div><?php endif?><div class="checkout-payment-choice"><?php if($paypalReady):?><h3>Pay online</h3><p>Pay securely with PayPal or Venmo.</p><label><input id="save-payment-method" type="checkbox"> Save my PayPal account and renew automatically</label><div id="paypal-buttons"></div><div id="paypal-status" class="form-status" hidden></div><?php endif?><?php if($payLater&&$paypalReady):?><div class="checkout-payment-divider"><span>or</span></div><?php endif?><?php if($payLater):?><p class="checkout-pay-later-copy">We’ll add an invoice to your Billing page<?php if((int)hudson_setting('pay_later_days')>0):?>, due in <?=(int)hudson_setting('pay_later_days')?> days<?php endif?>. Your plan is set up after it’s paid.</p><button class="button secondary checkout-pay-later" type="submit"><?=$paypalReady?'Pay later':'Place order'?></button><?php endif?></div></form><?php endif;?></div></details><?php endif?>
  </div><aside class="admin-card cart-summary checkout-summary"><h2>Total</h2><div><span>Subtotal</span><strong><?=hudson_escape(hudson_money($quote['subtotal']))?></strong></div><div class="cart-total checkout-total"><span>Order total</span><strong><?=hudson_escape(hudson_money($quote['total']))?></strong></div></aside></div><?php else:?><article class="admin-card cart-empty"><h2>Your cart is empty.</h2><p>Add a plan before checkout.</p><a class="button" href="/cart/">See plans</a></article><?php endif;?>
</div></section></main>
<input id="checkout-domain-final" type="hidden" name="checkout_domain" form="checkout-details" value="<?=hudson_escape((string)($primaryItem['primary_domain']??''))?>">
<input id="checkout-domain-paypal" type="hidden" name="domain" form="checkout-details" value="<?=hudson_escape((string)($primaryItem['primary_domain']??''))?>">
<?php if(isset($_GET['domain_next'])):?><script>requestAnimationFrame(()=>window.scrollBy({top:90,behavior:'smooth'}));</script><?php endif?>
<script>document.querySelectorAll('.checkout-addon-options input[type="checkbox"]').forEach(input=>input.addEventListener('change',()=>input.form.requestSubmit()));const checkoutDomain=document.getElementById('checkout-domain'),checkoutDomainFinal=document.getElementById('checkout-domain-final'),checkoutDomainPaypal=document.getElementById('checkout-domain-paypal');if(checkoutDomain)checkoutDomain.addEventListener('input',()=>{if(checkoutDomainFinal)checkoutDomainFinal.value=checkoutDomain.value;if(checkoutDomainPaypal)checkoutDomainPaypal.value=checkoutDomain.value});const paymentChoice=document.querySelector('.checkout-payment-choice');if(paymentChoice&&paymentChoice.querySelector('.checkout-payment-divider')){const heading=paymentChoice.querySelector('h3'),copy=paymentChoice.querySelector('p'),save=paymentChoice.querySelector('label'),paypalBox=document.getElementById('paypal-buttons'),status=document.getElementById('paypal-status'),divider=paymentChoice.querySelector('.checkout-payment-divider'),payLater=paymentChoice.querySelector('.checkout-pay-later'),cardColumn=document.createElement('div'),altColumn=document.createElement('div'),altHeading=document.createElement('h3');cardColumn.className='checkout-payment-column checkout-card-payment';altColumn.className='checkout-payment-column checkout-alt-payment';const payLaterCopy=paymentChoice.querySelector('.checkout-pay-later-copy');heading.textContent='Pay now';altHeading.textContent='Pay later';cardColumn.append(heading,copy,paypalBox,save,status);altColumn.append(altHeading,...(payLaterCopy?[payLaterCopy]:[]),payLater);paymentChoice.replaceChildren(cardColumn,divider,altColumn);}</script>

<?php hudson_page_end(); ?>
<?php if($quote['items']&&!$isFreeCheckout&&$user&&!empty(hudson_config('config')['paypal']['client_id'])): ?><script src="https://www.paypal.com/web-sdk/v6/core"></script><script>
(async()=>{const form=document.querySelector('.checkout-details'),container=document.getElementById('paypal-buttons'),status=document.getElementById('paypal-status'),csrf=<?=json_encode(hudson_csrf_token())?>,clientId=<?=json_encode((string)hudson_config('config')['paypal']['client_id'])?>;const payload=()=>Object.fromEntries(new FormData(form));const show=m=>{status.hidden=false;status.className='form-status error';status.textContent=m};const createOrder=async()=>{const data=payload();data.save_payment_method=document.getElementById('save-payment-method').checked;data.funding_source='paypal';const response=await fetch('/api/v1/paypal/create-order/',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(data)}),result=await response.json();if(!response.ok)throw new Error(result.error||'PayPal checkout could not start.');return{orderId:result.id}};const captureOrder=async({orderId})=>{const response=await fetch('/api/v1/paypal/capture-order/',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({order_id:orderId})}),result=await response.json();if(!response.ok)throw new Error(result.error||'PayPal could not confirm the payment.');location.href='/account/?view=billing&created='+result.order_id};try{const sdk=await window.paypal.createInstance({clientId,components:['paypal-payments'],pageType:'checkout',locale:'en-US',clientMetadataId:crypto.randomUUID()});const methods=await sdk.findEligibleMethods({currencyCode:<?=json_encode(hudson_currency())?>});if(!methods.isEligible('paypal'))throw new Error('PayPal is not available for this checkout.');const button=document.createElement('paypal-button');button.type='pay';button.className='paypal-gold';container.replaceChildren(button);button.addEventListener('click',async()=>{try{const session=sdk.createPayPalOneTimePaymentSession({onApprove:captureOrder,onCancel:()=>show('PayPal checkout was cancelled. Your cart is still here.'),onError:error=>show(error?.message||'PayPal could not complete the payment.'),savePayment:document.getElementById('save-payment-method').checked});await session.start({presentationMode:'auto'},createOrder())}catch(error){show(error?.message||'PayPal could not start.')}})}catch(error){show(error?.message||'PayPal checkout could not load.')}})();
</script><?php endif; ?>
<?php if($quote['items']&&!$isFreeCheckout&&$user&&!empty(hudson_config('config')['paypal']['client_id'])): ?><script>
(()=>{const form=document.querySelector('.checkout-details'),container=document.getElementById('paypal-buttons');if(!form||!container)return;container.addEventListener('click',event=>{if(form.checkValidity())return;event.preventDefault();event.stopImmediatePropagation();form.reportValidity()},true)})();
(async()=>{const form=document.querySelector('.checkout-details'),container=document.getElementById('paypal-buttons'),status=document.getElementById('paypal-status'),csrf=<?=json_encode(hudson_csrf_token())?>,clientId=<?=json_encode((string)hudson_config('config')['paypal']['client_id'])?>;if(!form||!container)return;const show=message=>{status.hidden=false;status.className='form-status error';status.textContent=message};const createOrder=async()=>{if(!form.reportValidity())throw new Error('Complete the required billing fields.');const data=Object.fromEntries(new FormData(form));data.save_payment_method=false;data.funding_source='venmo';const response=await fetch('/api/v1/paypal/create-order/',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(data)}),result=await response.json();if(!response.ok)throw new Error(result.error||'Venmo checkout could not start.');return{orderId:result.id}};const captureOrder=async({orderId})=>{const response=await fetch('/api/v1/paypal/capture-order/',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({order_id:orderId})}),result=await response.json();if(!response.ok)throw new Error(result.error||'Venmo could not confirm the payment.');location.href='/account/?view=billing&created='+result.order_id};try{const sdk=await window.paypal.createInstance({clientId,components:['venmo-payments'],pageType:'checkout',locale:'en-US',clientMetadataId:crypto.randomUUID()});const methods=await sdk.findEligibleMethods({currencyCode:<?=json_encode(hudson_currency())?>});if(!methods.isEligible('venmo'))return;const button=document.createElement('venmo-button');button.type='pay';container.append(button);const session=sdk.createVenmoOneTimePaymentSession({onApprove:captureOrder,onCancel:()=>show('Venmo checkout was cancelled. Your cart is still here.'),onError:error=>show(error?.message||'Venmo could not complete the payment.')});button.addEventListener('click',async()=>{if(!form.reportValidity())return;try{await session.start({presentationMode:'auto'},createOrder())}catch(error){show(error?.message||'Venmo could not start.')}})}catch(error){console.warn('Venmo is unavailable for this checkout.',error)}})();
</script><?php endif; ?>
