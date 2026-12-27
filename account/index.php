<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$errors = [];
$notice = '';
$view = (string) ($_GET['view'] ?? 'overview');
if ($_SERVER['REQUEST_METHOD'] === 'GET' && in_array($view, ['orders', 'invoices'], true)) {
    $legacyBillingQuery = $_GET;
    $legacyBillingQuery['view'] = 'billing';
    hudson_redirect('/account/?' . http_build_query($legacyBillingQuery));
}
$requestedNext = trim((string) ($_GET['next'] ?? $_POST['next'] ?? ''));
if ($requestedNext !== '' && (!str_starts_with($requestedNext, '/') || str_starts_with($requestedNext, '//') || !preg_match('#^/(?:account|help-center)/#', $requestedNext))) {
    $requestedNext = '';
}
if ($_SERVER['REQUEST_METHOD'] === 'GET' && $view === 'ticket' && (int) ($_GET['id'] ?? 0) > 0) {
    $_SESSION['account_login_return'] = '/account/?view=ticket&id=' . (int) $_GET['id'];
}
if ($requestedNext !== '') {
    $_SESSION['account_login_return'] = $requestedNext;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if (!hudson_verify_csrf()) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        try {
            $actingUser = hudson_current_user();
            $cancelledCustomer = $actingUser
                && ($actingUser['role'] ?? '') === 'customer'
                && ($actingUser['status'] ?? '') === 'cancelled'
                && !hudson_is_impersonating();
            if ($cancelledCustomer && !in_array($action, ['ticket_reply', 'logout'], true)) {
                throw new RuntimeException('This account is cancelled. Help Center access remains available.');
            }
            if ($action === 'register') {
                $errors = hudson_validate_user($_POST);
                if (!$errors) {
                    $registration = $_POST;
                    $registration['status'] = 'pending';
                    $registration['phone'] = hudson_phone_for_storage((string) ($_POST['phone'] ?? ''), (string) ($_POST['country_code'] ?? 'US'));
                    $newUserId = hudson_create_user($registration);
                    $verificationSent = false;
                    try {
                        $verificationSent = hudson_send_email_verification($newUserId);
                    } catch (Throwable $exception) {
                        error_log('HudsonBilling registration verification email error: ' . $exception->getMessage());
                    }
                    session_regenerate_id(true);
                    $_SESSION['user_id']=$newUserId;
                    $_SESSION['verification_email_sent_at']=time();
                    hudson_redirect('/account/?registration_pending=1&' . ($verificationSent ? 'verification_sent=1' : 'verification_failed=1'));
                }
                $view = 'register';
            } elseif ($action === 'login') {
                if (hudson_login((string) ($_POST['email'] ?? ''), (string) ($_POST['password'] ?? ''))) {
                    $returnTo = (string) ($_SESSION['account_login_return'] ?? '/account/');
                    unset($_SESSION['account_login_return']);
                    hudson_redirect($returnTo);
                }
                $errors[] = 'Email or password is incorrect, or the account is not active.';
                $view = 'login';
            } elseif ($action === 'profile' && ($activeUser = hudson_current_user())) {
                $errors = hudson_validate_user($_POST, false);
                $alternateEmail = strtolower(trim((string) ($_POST['alternate_email'] ?? '')));
                if ($alternateEmail !== '' && !filter_var($alternateEmail, FILTER_VALIDATE_EMAIL)) $errors[] = 'Enter a valid alternate email address.';
                if (!$errors) {
                    $newEmail = strtolower(trim((string) $_POST['email']));
                    $emailChanged = strcasecmp($newEmail, (string) $activeUser['email']) !== 0;
                    $newPhone = hudson_phone_for_storage((string) ($_POST['phone'] ?? ''), (string) ($_POST['country_code'] ?? 'US'));
                    $phoneChanged = (string)$newPhone !== (string)($activeUser['phone'] ?? '');
                    $statement = hudson_database()->prepare('UPDATE users SET first_name = ?, last_name = ?, company = ?, email = ?, alternate_email = ?, email_verified_at = ?, phone = ?, support_pin = ?, referral_source = ?, experience_level = ? WHERE id = ?');
                    $statement->execute([
                        trim((string) $_POST['first_name']), trim((string) $_POST['last_name']),
                        trim((string) ($_POST['company'] ?? '')) ?: null,
                        $newEmail, $alternateEmail ?: null, $emailChanged ? null : ($activeUser['email_verified_at'] ?? null), $newPhone,
                        hudson_valid_support_pin((string) ($_POST['support_pin'] ?? '')),
                        hudson_valid_referral_source((string) ($_POST['referral_source'] ?? '')),
                        hudson_valid_experience_level((string) ($_POST['experience_level'] ?? '')),
                        (int) $activeUser['id'],
                    ]);
                    if ($emailChanged) {
                        hudson_database()->prepare('DELETE FROM email_verification_tokens WHERE user_id = ?')->execute([(int) $activeUser['id']]);
                        try {
                            hudson_send_email_verification((int) $activeUser['id']);
                        } catch (Throwable $exception) {
                            error_log('HudsonBilling changed-email verification error: ' . $exception->getMessage());
                        }
                    }
                    if ($phoneChanged) hudson_database()->prepare('DELETE FROM sms_signup_verifications WHERE user_id=?')->execute([(int)$activeUser['id']]);
                    hudson_redirect('/account/?view=profile&' . ($emailChanged ? 'email_changed=1' : 'saved=1'));
                }
                $view = 'profile';
            } elseif ($action === 'profile_addresses' && ($activeUser = hudson_current_user())) {
                $addressFields = ['account_address1','account_address2','account_city','account_state_province','account_postal_code','account_country_code','billing_address1','billing_address2','billing_city','billing_state_province','billing_postal_code','billing_country_code'];
                $addressValues = [];
                foreach ($addressFields as $field) $addressValues[$field] = trim((string) ($_POST[$field] ?? ''));
                foreach (['account_address1','account_city','account_state_province','account_postal_code','account_country_code','billing_address1','billing_city','billing_state_province','billing_postal_code','billing_country_code'] as $field) {
                    if ($addressValues[$field] === '') throw new InvalidArgumentException('Complete both account and billing addresses.');
                }
                $addressValues['account_country_code'] = strtoupper($addressValues['account_country_code']);
                $addressValues['billing_country_code'] = strtoupper($addressValues['billing_country_code']);
                if (!preg_match('/^[A-Z]{2}$/', $addressValues['account_country_code']) || !preg_match('/^[A-Z]{2}$/', $addressValues['billing_country_code'])) throw new InvalidArgumentException('Use two-letter country codes.');
                $database = hudson_database();
                $database->beginTransaction();
                try {
                    $database->prepare('UPDATE users SET account_address1=?,account_address2=?,account_city=?,account_state_province=?,account_postal_code=?,account_country_code=? WHERE id=?')->execute([$addressValues['account_address1'],$addressValues['account_address2']?:null,$addressValues['account_city'],$addressValues['account_state_province'],$addressValues['account_postal_code'],$addressValues['account_country_code'],(int)$activeUser['id']]);
                    $database->prepare("INSERT INTO billing_profiles(user_id,company,phone,address1,address2,city,state_province,postal_code,country_code) VALUES(?,?,?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE address1=VALUES(address1),address2=VALUES(address2),city=VALUES(city),state_province=VALUES(state_province),postal_code=VALUES(postal_code),country_code=VALUES(country_code)")->execute([(int)$activeUser['id'],$activeUser['company']?:null,(string)($activeUser['phone']??''),$addressValues['billing_address1'],$addressValues['billing_address2']?:null,$addressValues['billing_city'],$addressValues['billing_state_province'],$addressValues['billing_postal_code'],$addressValues['billing_country_code']]);
                    $database->commit();
                } catch (Throwable $exception) {
                    if ($database->inTransaction()) $database->rollBack();
                    throw $exception;
                }
                hudson_redirect('/account/?view=profile&addresses_saved=1');
            } elseif ($action === 'profile_photo' && ($activeUser = hudson_current_user())) {
                if (isset($_POST['delete_profile_photo'])) {
                    $oldPhoto = (string) ($activeUser['profile_photo'] ?? '');
                    hudson_database()->prepare('UPDATE users SET profile_photo = NULL, profile_photo_x = 50, profile_photo_y = 50 WHERE id = ?')->execute([(int) $activeUser['id']]);
                    hudson_delete_replaced_profile_photo($oldPhoto, '');
                    hudson_redirect('/account/?view=profile&photo_deleted=1');
                } else {
                    [$profilePhoto, $photoError] = hudson_save_profile_photo($_FILES['profile_photo'] ?? [], $activeUser);
                    [$profilePhotoX, $profilePhotoY] = hudson_profile_photo_position([
                        'profile_photo_x' => $_POST['profile_photo_x'] ?? 50,
                        'profile_photo_y' => $_POST['profile_photo_y'] ?? 50,
                    ]);
                    if ($photoError) {
                        $errors[] = $photoError;
                        $view = 'profile';
                    } else {
                        hudson_database()->prepare('UPDATE users SET profile_photo = ?, profile_photo_x = ?, profile_photo_y = ? WHERE id = ?')->execute([$profilePhoto ?: null, $profilePhotoX, $profilePhotoY, (int) $activeUser['id']]);
                        hudson_delete_replaced_profile_photo((string) ($activeUser['profile_photo'] ?? ''), (string) $profilePhoto);
                        hudson_redirect('/account/?view=profile&photo=1');
                    }
                }
            } elseif ($action === 'mood' && ($activeUser = hudson_current_user())) {
                $mood = (string) ($_POST['mood'] ?? '');
                if (!in_array($mood, ['great', 'good', 'meh', 'frustrated'], true)) {
                    $errors[] = 'Choose how things are going first.';
                } else {
                    $note = trim((string) ($_POST['mood_note'] ?? ''));
                    if (function_exists('mb_strlen') && mb_strlen($note) > 500) {
                        $note = mb_substr($note, 0, 500);
                    } elseif (strlen($note) > 500) {
                        $note = substr($note, 0, 500);
                    }
                    hudson_database()->prepare('INSERT INTO account_checkins (user_id, mood, note) VALUES (?, ?, ?)')->execute([(int) $activeUser['id'], $mood, $note ?: null]);
                    $_SESSION['mood_thanks'] = true;
                    hudson_redirect('/account/' . ($view === 'profile' ? '?view=profile' : ''));
                }
            } elseif ($action === 'password' && ($activeUser = hudson_current_user())) {
                if (strlen((string) ($_POST['password'] ?? '')) < 10) $errors[] = 'New password must be at least 10 characters.';
                if ((string) ($_POST['password'] ?? '') !== (string) ($_POST['password_confirm'] ?? '')) $errors[] = 'New passwords do not match.';
                if (!$errors) {
                    hudson_database()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([
                        password_hash((string) $_POST['password'], PASSWORD_DEFAULT), (int) $activeUser['id'],
                    ]);
                    unset($_SESSION['password_setup_required']);
                    hudson_redirect('/account/?view=profile&password=1');
                }
                $view = 'profile';
            } elseif ($action === 'ticket_reply' && ($activeUser = hudson_current_user())) {
                $ticket = hudson_ticket_for_user((int) ($_POST['ticket_id'] ?? 0), (int) $activeUser['id']);
                $reply = trim((string) ($_POST['message'] ?? ''));
                if (!$ticket) {
                    $errors[] = 'That help ticket is not available.';
                } elseif ($ticket['status'] === 'closed') {
                    $errors[] = 'This ticket is closed. Open a new ticket if you still need help.';
                } elseif ($reply === '' || hudson_text_length($reply) > 10000) {
                    $errors[] = 'Enter a reply of 10,000 characters or fewer.';
                } else {
                    hudson_validate_ticket_attachments((array)($_FILES['attachments']??[]));
                    $replyId=hudson_add_ticket_reply($ticket, $activeUser, $reply, false);
                    hudson_store_ticket_attachments((int)$ticket['id'],$replyId,(array)($_FILES['attachments']??[]));
                    hudson_redirect('/account/?view=ticket&id=' . (int) $ticket['id'] . '&replied=1');
                }
                $view = 'ticket';
            } elseif ($action === 'ticket_close' && ($activeUser = hudson_current_user())) {
                $ticket=hudson_ticket_for_user((int)($_POST['ticket_id']??0),(int)$activeUser['id']);if(!$ticket)throw new RuntimeException('That help ticket is not available.');if(!empty($ticket['prevent_client_closure'])||!empty($ticket['department_prevent_client_closure']))throw new RuntimeException('Our team will close this ticket when the work is finished.');hudson_database()->prepare("UPDATE help_tickets SET status='closed',closed_at=NOW(),updated_at=NOW() WHERE id=?")->execute([(int)$ticket['id']]);hudson_redirect('/account/?view=ticket&id='.(int)$ticket['id'].'&closed=1');
            } elseif ($action === 'stop_impersonation' && hudson_is_impersonating()) {
                hudson_stop_impersonation();
                hudson_redirect(hudson_admin_url(['view' => 'clients']));
            } elseif ($action === 'start_text_verification' && ($activeUser = hudson_current_user())) {
                if(!hudson_email_is_verified($activeUser))throw new RuntimeException('Verify your email first, then request your text code.');
                $phoneVerification = hudson_database()->prepare('SELECT verified_at FROM sms_signup_verifications WHERE user_id=? AND phone=? AND revoked_at IS NULL');
                $phoneVerification->execute([(int)$activeUser['id'],(string)($activeUser['phone']??'')]);
                if ($phoneVerification->fetchColumn()) hudson_redirect('/account/?phone_verified=1');
                if (!hudson_sms_authorization_enabled()) throw new RuntimeException('Text verification is unavailable.');
                if (($_POST['sms_consent'] ?? '') !== '1') throw new InvalidArgumentException('Agree to receive the verification text.');
                $submittedPhone = trim((string) ($_POST['verification_phone'] ?? ''));
                $phone = hudson_sms_phone($submittedPhone !== '' ? $submittedPhone : (string) ($activeUser['phone'] ?? ''));
                if ($phone === '') throw new InvalidArgumentException('Enter a valid US mobile number (+1) to receive your code.');
                if ($phone !== (string) ($activeUser['phone'] ?? '')) {hudson_database()->prepare('UPDATE users SET phone=? WHERE id=?')->execute([$phone,(int)$activeUser['id']]);hudson_database()->prepare('DELETE FROM sms_signup_verifications WHERE user_id=?')->execute([(int)$activeUser['id']]);}
                hudson_database()->prepare('DELETE FROM sms_signup_verifications WHERE user_id=? AND revoked_at IS NOT NULL')->execute([(int)$activeUser['id']]);
                $query = hudson_database()->prepare('SELECT user_id FROM sms_signup_verifications WHERE user_id=?');
                $query->execute([(int) $activeUser['id']]);
                if (!$query->fetchColumn()) hudson_sms_enroll((int) $activeUser['id'], $phone, hudson_site_url('account/'));
                if (!hudson_sms_send_signup((int) $activeUser['id'])) throw new RuntimeException('The verification text could not be sent. Wait 60 seconds and try again, or open a signup Help Center ticket.');
                $_SESSION['account_sms_verification'] = true;
                hudson_redirect(($_POST['verification_return']??'')==='profile'?'/account/?view=profile&text_sent=1':'/account/?text_sent=1');
            } elseif ($action === 'change_verification_phone' && ($activeUser = hudson_current_user())) {
                unset($_SESSION['account_sms_verification']);
                hudson_redirect('/account/?change_verification_phone=1');
            } elseif ($action === 'resend_text' && ($activeUser = hudson_current_user())) {
                if(!hudson_email_is_verified($activeUser)||!hudson_sms_send_signup((int)$activeUser['id']))throw new RuntimeException('A new code could not be sent. Wait 60 seconds, or open a signup Help Center ticket.');
                hudson_redirect('/account/?text_sent=1');
            } elseif ($action === 'verify_text' && ($activeUser = hudson_current_user())) {
                if (!hudson_sms_check_signup((int) $activeUser['id'], trim((string) ($_POST['code'] ?? '')))) throw new RuntimeException('That code is invalid or expired.');
                unset($_SESSION['account_sms_verification']);
                hudson_redirect(($_POST['verification_return']??'')==='profile'?'/account/?view=profile&phone_verified=1':'/account/?phone_verified=1');
            } elseif ($action === 'resend_verification' && ($activeUser = hudson_current_user())) {
                $lastSent = (int) ($_SESSION['verification_email_sent_at'] ?? 0);
                if (hudson_email_is_verified($activeUser)) {
                    hudson_redirect('/account/?verified=1');
                } elseif ($lastSent > time() - 60) {
                    hudson_redirect('/account/?verification_wait=1');
                } else {
                    $sent = hudson_send_email_verification((int) $activeUser['id']);
                    $_SESSION['verification_email_sent_at'] = time();
                    $verificationPath=(($_POST['verification_return']??'')==='profile'?'/account/?view=profile&':'/account/?');hudson_redirect($verificationPath . ($sent ? 'verification_sent=1' : 'verification_failed=1'));
                }
            } elseif ($action === 'dismiss_account_task' && ($activeUser = hudson_current_user())) {
                hudson_dismiss_account_task((int) $activeUser['id'], (string) ($_POST['task_key'] ?? ''));
                hudson_redirect('/account/?task_cleared=1');
            } elseif ($action === 'reset_account_tasks' && ($activeUser = hudson_current_user())) {
                hudson_reset_account_tasks((int) $activeUser['id']);
                hudson_redirect('/account/?tasks_reset=1');
            } elseif ($action === 'remove_payment_method' && ($activeUser = hudson_current_user())) {
                hudson_paypal_method_remove((int)$activeUser['id'],(int)($_POST['payment_method_id']??0));
                hudson_redirect('/account/?view=billing&payment_method_removed=1');
            } elseif ($action === 'pay_invoice' && ($activeUser = hudson_current_user())) {
                $invoiceId = (int) ($_POST['invoice_id'] ?? 0);
                $methodId = (int) ($_POST['payment_method_id'] ?? 0);
                $invoiceQuery = hudson_database()->prepare("SELECT id FROM orders WHERE id=? AND user_id=? AND status='pending_payment' AND removed_at IS NULL LIMIT 1");
                $invoiceQuery->execute([$invoiceId, (int) $activeUser['id']]);
                if (!$invoiceQuery->fetchColumn()) throw new RuntimeException('That invoice is not available for payment.');
                hudson_paypal_charge_vaulted($invoiceId, $methodId);
                hudson_redirect('/account/?view=billing&paid=1');
            } elseif ($action === 'logout') {
                hudson_logout();
                hudson_redirect('/account/?signed_out=1');
            }
        } catch (PDOException $exception) {
            $errors[] = $exception->getCode() === '23000' ? 'An account already uses that email address.' : hudson_database_error($exception);
        } catch (Throwable $exception) {
            $errors[] = $exception instanceof InvalidArgumentException || $exception instanceof RuntimeException ? $exception->getMessage() : hudson_database_error($exception);
        }
    }
}

$user = hudson_current_user();
if (!$user && !in_array($view, ['login', 'register'], true)) $view = 'login';
if ($user && in_array($view, ['login', 'register'], true)) $view = 'overview';
$cancelledAccount = $user
    && ($user['role'] ?? '') === 'customer'
    && ($user['status'] ?? '') === 'cancelled'
    && !hudson_is_impersonating();
if ($cancelledAccount && !in_array($view, ['tickets', 'ticket'], true)) $view = 'tickets';

if (isset($_GET['registration_pending'])) $notice = 'Your account is ready.'.(hudson_setting_on('require_email_verification')?' Open the link we emailed you to verify your address.':'');
if (isset($_GET['saved'])) $notice = 'Your account details were updated.';
if (isset($_GET['email_changed'])) $notice = 'Your email address was updated. Check your new inbox for the verification link.';
if (isset($_GET['phone_verified'])) $notice = 'Your phone is verified.';
if(isset($_GET['change_verification_phone']))$notice='Update your mobile number below, then request a new code.';
if (isset($_GET['text_sent'])) $notice = 'Enter the code from your text message.';
if (isset($_GET['verified'])) $notice = 'Your email address is verified.';
if (isset($_GET['verification_sent'])) $notice = 'A fresh verification link is on its way.';
if (isset($_GET['verification_wait'])) $notice = 'Please wait a minute before requesting another verification email.';
if (isset($_GET['task_cleared'])) $notice = 'That task is cleared.';
if (isset($_GET['tasks_reset'])) $notice = 'Your available tasks are back.';
if (isset($_GET['verification_error'])) {if($user&&hudson_email_is_verified($user))$notice='Your email address is already verified. ';else $errors[]='That verification link is invalid or has expired. Request a new one from your account.';}
if (isset($_GET['verification_failed'])) $errors[] = 'The verification email could not be sent right now. Please try again shortly.';
if (isset($_GET['password_reset'])) $notice = 'Your new password is saved. Sign in below.';
if (isset($_GET['password'])) $notice = 'Your password was updated.';
if (isset($_GET['photo'])) $notice = 'Your profile photo was updated.';
if (isset($_GET['photo_deleted'])) $notice = 'Your profile image was deleted. ';
if (isset($_GET['addresses_saved'])) $notice = 'Your account and billing addresses were updated.';
if (isset($_GET['signed_out'])) $notice = 'You have been signed out.';
if (isset($_GET['paid'])&&$view==='billing') $notice = 'Payment received. Thank you! We’ll take it from here.';
if (isset($_GET['created'])) $notice = $view==='billing'?'Your order is in. If you chose Pay later, you can pay the invoice below before it’s due.':'Help ticket opened. We will email you when there is a reply.';
if (isset($_GET['replied'])) $notice = 'Your reply was added to the help ticket.';
if (isset($_GET['paid'])) $notice = 'Your invoice payment was completed.';
if (isset($_GET['panel_unavailable'])) $errors[] = 'HudsonPanel is temporarily unavailable. Please try again.';
$moodThanks = !empty($_SESSION['mood_thanks']);
unset($_SESSION['mood_thanks']);

$tickets = [];
$ticket = null;
$ticketReplies = [];
$ticketAttachments = [];
$accountTasks = [];
$orders = [];
$invoices = [];
$hostingAccounts = [];
$accountServiceOrders = [];
$accountDomains = [];
$overviewServiceCount = 0;
$unpaidInvoiceCount = 0;
$openTicketCount = 0;
$serviceDetail = null;
$invoiceServiceLinks = [];
$billingUpcoming = [];
$billingHistory = [];
$billingRecord = null;
$profileBilling = [];
$profilePhoneVerified = false;
$accountDownloads = [];
$activeNetworkIssues = [];
if ($user && in_array($view, ['tickets', 'ticket'], true)) {
    try {
        if ($view === 'tickets') {
            $statement = hudson_database()->prepare('SELECT * FROM help_tickets WHERE user_id = ? ORDER BY updated_at DESC LIMIT 200');
            $statement->execute([(int) $user['id']]);
            $tickets = $statement->fetchAll();
        } else {
            $ticket = hudson_ticket_for_user((int) ($_GET['id'] ?? $_POST['ticket_id'] ?? 0), (int) $user['id']);
            if ($ticket) {$ticketReplies=hudson_ticket_replies((int)$ticket['id']);$ticketAttachments=hudson_ticket_attachments((int)$ticket['id']);}
        }
    } catch (Throwable $exception) {
        $errors[] = hudson_database_error($exception);
    }
}
if ($user && in_array($view, ['overview', 'services'], true)) {
    try {
        $accountTasks = hudson_account_tasks($user);
        $hostingQuery = hudson_database()->prepare("SELECT h.*,sp.slug AS plan_slug FROM hosting_accounts h LEFT JOIN service_orders so ON so.id=h.service_order_id LEFT JOIN service_plans sp ON sp.id=so.service_plan_id WHERE h.user_id=? AND h.status<>'cancelled' ORDER BY h.created_at DESC");
        $hostingQuery->execute([(int) $user['id']]);
        $hostingAccounts = $hostingQuery->fetchAll();
        $accountServiceOrders = hudson_account_service_orders((int) $user['id']);
        $accountDomains = hudson_domains_for_user((int) $user['id']);
        if ($view === 'overview') {
            $countQuery = hudson_database()->prepare("SELECT COUNT(*) FROM orders WHERE user_id=? AND status NOT IN('draft','paid','pending_fulfillment','fulfilled','cancelled','refunded') AND removed_at IS NULL");
            $countQuery->execute([(int) $user['id']]);
            $unpaidInvoiceCount = (int) $countQuery->fetchColumn();
            $countQuery = hudson_database()->prepare("SELECT COUNT(*) FROM help_tickets WHERE user_id=? AND status<>'closed'");
            $countQuery->execute([(int) $user['id']]);
            $openTicketCount = (int) $countQuery->fetchColumn();
        }
    } catch (Throwable $exception) {
        $errors[] = hudson_database_error($exception);
    }
}
if ($user) {
    if(in_array($view,['overview','billing'],true))try{$orders=hudson_orders_for_user((int)$user['id']);if($view==='billing'){$paymentMethods=hudson_paypal_methods_for_user((int)$user['id']);$billingRecords=hudson_billing_records_for_user((int)$user['id']);$today=date('Y-m-d');foreach($billingRecords as$billingRow){$paid=!empty($billingRow['paid_at'])||in_array((string)$billingRow['status'],['paid','pending_fulfillment','fulfilled'],true);$historical=$paid||in_array((string)$billingRow['status'],['refunded','cancelled'],true);if($historical)$billingHistory[]=$billingRow;else$billingUpcoming[]=$billingRow;}usort($billingUpcoming,static function(array$a,array$b)use($today):int{$ad=(string)($a['due_date']?:$today);$bd=(string)($b['due_date']?:$today);return strcmp($ad,$bd);});$billingUpcomingServices=hudson_upcoming_service_charges_for_user((int)$user['id']);foreach($billingUpcomingServices as$serviceCharge)$billingUpcoming[]=['upcoming_service'=>$serviceCharge,'due_date'=>$serviceCharge['next_invoice_date']];usort($billingUpcoming,static fn(array$a,array$b):int=>strcmp((string)$a['due_date'],(string)$b['due_date']));$recordId=(int)($_GET['record']??$_GET['id']??0);if($recordId>0)$billingRecord=hudson_billing_record_for_user((int)$user['id'],$recordId);}}catch(Throwable$exception){$orders=[];$paymentMethods=[];$billingUpcoming=[];$billingHistory=[];if($view==='billing')$errors[]='Billing records are temporarily unavailable. Please try again shortly.';}
    if ($view === 'overview') {
        $hostingServiceIdsForCount = array_map(static fn($row): int => (int) ($row['service_order_id'] ?? 0), $hostingAccounts);
        $overviewServiceCount = count($hostingAccounts);
        foreach ($accountServiceOrders as $row) {
            if (in_array((int) $row['id'], $hostingServiceIdsForCount, true)) continue;
            $overviewServiceCount++;
        }
    }
    if ($view === 'profile') {
        try { $profileBilling = hudson_billing_profile((int) $user['id']);$phoneVerification=hudson_database()->prepare('SELECT verified_at FROM sms_signup_verifications WHERE user_id=? AND phone=? AND revoked_at IS NULL');$phoneVerification->execute([(int)$user['id'],(string)($user['phone']??'')]);$profilePhoneVerified=(bool)$phoneVerification->fetchColumn(); }
        catch (Throwable $exception) { $errors[] = 'Address details are temporarily unavailable. Please try again shortly.'; }
    }
}
if ($user && $view === 'service') {
    try {
        $serviceId = (int) ($_GET['id'] ?? 0);$hostingId=(int)($_GET['hosting']??0);
        $q = hudson_database()->prepare("SELECT so.*,sp.name,sp.slug AS plan_slug,sp.description,sp.service_type,sp.billing_mode,o.order_number,o.status AS order_status,ha.id AS hosting_id,ha.primary_domain,ha.system_username,ha.provider_account_id,ha.external_server_id,ha.status AS hosting_status FROM service_orders so INNER JOIN service_plans sp ON sp.id=so.service_plan_id INNER JOIN orders o ON o.id=so.order_id LEFT JOIN hosting_accounts ha ON ha.service_order_id=so.id WHERE ".($serviceId>0?'so.id=?':'ha.id=?')." AND so.user_id=? LIMIT 1");
        $q->execute([$serviceId>0?$serviceId:$hostingId, (int) $user['id']]);
        $serviceDetail = $q->fetch() ?: null;
    } catch (Throwable $exception) {
        $errors[] = hudson_database_error($exception);
    }
}
if ($user && $view === 'downloads') {
    try { $accountDownloads=hudson_downloads_for_user($user); }
    catch(Throwable$exception){$errors[]='Downloads are temporarily unavailable. Please try again shortly.';}
}
if($user){try{$activeNetworkIssues=hudson_network_issues_active();}catch(Throwable$exception){$activeNetworkIssues=[];}}

hudson_page_start([
    'title' => 'Account Manager | '.hudson_company(),
    'description' => 'Manage your account and services.',
    'canonical' => hudson_site_url('account/'),
    'page' => 'account',
    'robots' => 'noindex, nofollow',
    'bodyClass' => 'account-page',
]);
?>
<main id="main-content" class="account-main">
  <section class="account-stage grid-surface">
    <div class="container">
      <?php if (!$user): ?>
        <div class="auth-layout">
          <div class="auth-copy"><p class="eyebrow"><?= hudson_escape(hudson_company()) ?> account</p><h1><?= $view === 'register' ? 'Create your account.' : 'Welcome back.' ?></h1><p><?= $view === 'register' ? 'One account for your services, billing and support.' : 'Sign in to manage your services, domains, billing, and Help Center tickets.' ?></p></div>
          <div class="auth-panel">
            <div class="auth-tabs"><a class="<?= $view === 'login' ? 'active' : '' ?>" href="?view=login">Sign in</a><a class="<?= $view === 'register' ? 'active' : '' ?>" href="?view=register">Create account</a></div>
            <?php if ($notice): ?><div class="form-status success"><?= hudson_escape($notice) ?></div><?php endif; ?>
            <?php foreach ($errors as $error): ?><div class="form-status error"><?= hudson_escape($error) ?></div><?php endforeach; ?>
            <?php if ($view === 'register'): ?>
              <form method="post" class="portal-form">
                <?= hudson_csrf_field() ?><input type="hidden" name="action" value="register"><?php if($requestedNext):?><input type="hidden" name="next" value="<?=hudson_escape($requestedNext)?>"><?php endif?>
                <div class="form-grid"><div class="form-field"><label for="first_name">First name</label><input id="first_name" name="first_name" autocomplete="given-name" required value="<?= hudson_escape((string) ($_POST['first_name'] ?? '')) ?>"></div><div class="form-field"><label for="last_name">Last name</label><input id="last_name" name="last_name" autocomplete="family-name" required value="<?= hudson_escape((string) ($_POST['last_name'] ?? '')) ?>"></div></div>
                <div class="form-field"><label for="company">Company <span>optional</span></label><input id="company" name="company" autocomplete="organization" value="<?= hudson_escape((string) ($_POST['company'] ?? '')) ?>"></div>
                <div class="form-field"><label for="email">Email address</label><input id="email" type="email" name="email" autocomplete="email" required value="<?= hudson_escape((string) ($_POST['email'] ?? '')) ?>"></div>
                <div class="form-field"><label for="phone">Mobile phone</label><input id="phone" type="tel" name="phone" autocomplete="tel" placeholder="+1 555 555 5555" required value="<?= hudson_escape((string) ($_POST['phone'] ?? '')) ?>"></div>
                <div class="form-field"><label for="referral_source">How did you find us? <span>optional</span></label><select id="referral_source" name="referral_source"><option value="">Choose one</option><?php foreach (hudson_referral_sources() as $value => $label): ?><option value="<?= hudson_escape($value) ?>" <?= ($_POST['referral_source'] ?? '') === $value ? 'selected' : '' ?>><?= hudson_escape($label) ?></option><?php endforeach; ?></select></div>
                <div class="form-grid"><div class="form-field"><label for="password">Password</label><input id="password" type="password" name="password" autocomplete="new-password" minlength="10" required></div><div class="form-field"><label for="password_confirm">Confirm password</label><input id="password_confirm" type="password" name="password_confirm" autocomplete="new-password" minlength="10" required></div></div>
                <button class="button" type="submit">Create account</button>
              </form>
            <?php else: ?>
              <form method="post" class="portal-form">
                <?= hudson_csrf_field() ?><input type="hidden" name="action" value="login"><?php if ($requestedNext): ?><input type="hidden" name="next" value="<?= hudson_escape($requestedNext) ?>"><?php endif; ?>
                <div class="form-field"><label for="login_email">Email address</label><input id="login_email" type="email" name="email" autocomplete="email" required></div>
                <div class="form-field"><label for="login_password">Password</label><input id="login_password" type="password" name="password" autocomplete="current-password" required></div>
                <button class="button" type="submit">Sign in</button>
                <p class="auth-links"><a class="text-link" href="/account/reset-password.php">Forgot your password?</a></p>
              </form>
            <?php endif; ?>
          </div>
        </div>
      <?php else: ?>
        <?php if($activeNetworkIssues):?><?php $networkIssueAdmin=false;require HUDSON_ROOT.'/app/Views/partials/network-issue-banners.php';?><?php endif?>
        <?php if (hudson_is_impersonating()): ?><div class="admin-account-mode"><span><i class="fa-solid fa-user-gear" aria-hidden="true"></i> You are using <?= hudson_escape($user['first_name'] . ' ' . $user['last_name']) ?>'s Account Manager.</span><form method="post"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="stop_impersonation"><button type="submit">Return to admin</button></form></div><?php endif; ?>
        <?php $publicAccountStatus = $user['status'] === 'active' ? 'Active' : ($user['status'] === 'pending' ? 'Pending' : 'Cancelled'); ?>
        <?php if(!$cancelledAccount&&($user['role']??'')==='customer')require HUDSON_ROOT.'/app/Views/partials/signup-verification.php'; ?>
        <?php if ($notice): ?><div class="form-status success portal-notice"><?= hudson_escape($notice) ?></div><?php endif; ?>
        <?php foreach ($errors as $error): ?><div class="form-status error portal-notice"><?= hudson_escape($error) ?></div><?php endforeach; ?>
        <div class="account-shell" id="services">
          <aside class="account-sidebar">
            <div class="account-profile-card">
              <a class="account-profile-photo-frame" href="/account/" aria-label="Return to account overview"><div class="account-profile-photo-crop"><img src="<?= hudson_escape(hudson_profile_photo_url($user)) ?>" style="<?= hudson_escape(hudson_profile_photo_position_style($user)) ?>" alt="<?= hudson_escape($user['first_name'] . ' ' . $user['last_name']) ?> profile photo"></div></a>
              <div class="account-profile-identity"><strong><?= hudson_escape($user['first_name'] . ' ' . $user['last_name']) ?></strong><?php if(!empty($user['customer_number'])):?><span>Customer #<?=(int)$user['customer_number']?></span><?php endif?><a class="account-profile-meta" href="?view=profile"><span><?=hudson_escape($user['email'])?></span></a></div>
            </div>
            <?php require HUDSON_ROOT . '/app/Views/partials/account-navigation.php'; ?>
          </aside>
          <div class="account-workspace">
            <?php if ($view === 'billing'): ?>
              <div class="workspace-heading"><div><h2>Billing</h2></div></div>
              <?php if($billingRecord):$recordPaid=!empty($billingRecord['paid_at'])||in_array((string)$billingRecord['status'],['paid','pending_fulfillment','fulfilled'],true);$recordStatus=$recordPaid?'Paid':((string)$billingRecord['status']==='refunded'?'Refunded':((string)$billingRecord['status']==='failed'?'Failed':(!empty($billingRecord['due_date'])&&(string)$billingRecord['due_date']<date('Y-m-d')?'Past Due':'Due')));?>
                <a class="text-link billing-back" href="?view=billing"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Back to Billing</a><section class="billing-detail"><div class="billing-detail-heading"><div class="billing-detail-title"><span class="billing-icon"><i class="fa-solid fa-file-invoice-dollar" aria-hidden="true"></i></span><div><span>Billing record</span><h3><?=hudson_escape($billingRecord['order_number'])?></h3></div></div><span class="billing-status <?=hudson_escape(strtolower(str_replace(' ','-',$recordStatus)))?>"><?=hudson_escape($recordStatus)?></span></div><dl class="billing-detail-facts"><div><dt>Issued</dt><dd><?=hudson_escape(date('M j, Y',strtotime((string)($billingRecord['invoice_date']?:$billingRecord['created_at']))))?></dd></div><?php if(!empty($billingRecord['due_date'])):?><div><dt>Due</dt><dd><?=hudson_escape(date('M j, Y',strtotime($billingRecord['due_date'])))?></dd></div><?php endif?><div><dt>Payment status</dt><dd><?=hudson_escape($recordStatus)?></dd></div><?php if(!empty($billingRecord['service_statuses'])):?><div><dt>Service status</dt><dd><?=hudson_escape(ucwords(str_replace('_',' ',explode(',',(string)$billingRecord['service_statuses'])[0])))?></dd></div><?php endif?></dl><div class="billing-line-items"><?php foreach($billingRecord['items']as$item):?><div><span><?=hudson_escape($item['description'])?><?=(int)$item['quantity']>1?' × '.(int)$item['quantity']:''?></span><strong><?=hudson_escape(hudson_money($item['line_total']))?></strong></div><?php endforeach?><div class="billing-total"><span>Total</span><strong><?=hudson_escape(hudson_money($billingRecord['total']))?></strong></div></div></section>
              <?php else:?>
                <section class="billing-section"><h3><i class="fa-solid fa-calendar-days" aria-hidden="true"></i> Upcoming &amp; Due</h3><?php if(!$billingUpcoming):?><div class="billing-empty"><span class="billing-icon"><i class="fa-solid fa-calendar-check" aria-hidden="true"></i></span><span>No upcoming payments.</span></div><?php else:?><div class="billing-list"><?php foreach($billingUpcoming as$row):?><?php if(isset($row['upcoming_service'])):$charge=$row['upcoming_service'];?>
                  <article class="billing-row"><span class="billing-icon"><i class="fa-solid fa-calendar-day" aria-hidden="true"></i></span><div class="billing-row-main"><strong><?=hudson_escape($charge['name'])?></strong><span><?=hudson_escape(trim((string)($charge['requested_domain']?:$charge['requested_hostname']))?:'Service')?> · <?=hudson_escape(hudson_billing_terms()[(int)$charge['billing_term_months']]??((int)$charge['billing_term_months'].' months'))?></span><small>Next invoice: <?=hudson_escape(date('M j, Y',strtotime($charge['next_invoice_date'])))?></small><div class="billing-row-statuses"><span class="billing-status upcoming">Upcoming</span><span class="billing-status service-active">Active</span></div></div><div class="billing-row-side"><strong><?=hudson_escape(hudson_money($charge['amount']))?></strong></div></article>
                <?php else:$rowPaid=!empty($row['paid_at'])||in_array((string)$row['status'],['paid','pending_fulfillment','fulfilled'],true);$rowPastDue=!empty($row['due_date'])&&(string)$row['due_date']<date('Y-m-d');$paymentLabel=(string)$row['status']==='failed'?'Failed':($rowPastDue?'Past Due':(!empty($row['due_date'])&&(string)$row['due_date']>date('Y-m-d')?'Upcoming':'Due'));$payable=(string)$row['status']==='pending_payment';?>
                  <article class="billing-row"><span class="billing-icon"><i class="fa-solid fa-file-invoice-dollar" aria-hidden="true"></i></span><div class="billing-row-main"><strong><?=hudson_escape($row['service_name']?:$row['item_descriptions']?:'Service')?></strong><span><?=hudson_escape(trim(implode(' · ',array_filter([hudson_billing_terms()[(int)($row['billing_term_months']??0)]??null,$row['service_identifier']??null]))))?></span><small><?=hudson_escape($row['order_number'])?> · Issued <?=hudson_escape(date('M j, Y',strtotime((string)($row['invoice_date']?:$row['created_at']))))?><?=!empty($row['due_date'])?' · Due '.hudson_escape(date('M j, Y',strtotime($row['due_date']))):''?></small><div class="billing-row-statuses"><span class="billing-status <?=hudson_escape(strtolower(str_replace(' ','-',$paymentLabel)))?>"><?=hudson_escape($paymentLabel)?></span><?php if(!empty($row['service_statuses'])):?><span class="billing-status service-status"><?=hudson_escape(ucwords(str_replace('_',' ',explode(',',(string)$row['service_statuses'])[0])))?></span><?php endif?></div></div><div class="billing-row-side"><strong><?=hudson_escape(hudson_money($row['total']))?></strong><a class="text-link" href="?view=billing&amp;record=<?=(int)$row['id']?>">View</a><?php if($payable&&$paymentMethods):?><form method="post" onsubmit="return confirm('Pay this invoice using your saved payment method?')"><?=hudson_csrf_field()?><input type="hidden" name="action" value="pay_invoice"><input type="hidden" name="invoice_id" value="<?=(int)$row['id']?>"><input type="hidden" name="payment_method_id" value="<?=(int)$paymentMethods[0]['id']?>"><button class="button" type="submit">Pay now</button></form><?php endif?><?php if($payable&&(float)$row['total']>0):$invoicePayPalNeeded=true;?><div class="invoice-paypal" data-invoice-id="<?=(int)$row['id']?>"></div><?php endif?></div></article>
                <?php endif?><?php endforeach?></div><?php endif?></section>
                <section class="billing-section billing-history" id="billing-history"><h3><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i> Billing History</h3><?php if(!$billingHistory):?><div class="billing-empty"><span class="billing-icon"><i class="fa-solid fa-receipt" aria-hidden="true"></i></span><span>No billing history yet.</span></div><?php else:?><div class="billing-list"><?php foreach($billingHistory as$row):$paid=!empty($row['paid_at'])||in_array((string)$row['status'],['paid','pending_fulfillment','fulfilled'],true);$paymentLabel=$paid?'Paid':((string)$row['status']==='refunded'?'Refunded':'Cancelled');?>
                  <article class="billing-row"><span class="billing-icon"><i class="fa-solid fa-receipt" aria-hidden="true"></i></span><div class="billing-row-main"><strong><?=hudson_escape($row['order_number'])?></strong><span><?=hudson_escape($row['item_descriptions']?:'Order')?><?php if(!empty($row['service_identifier'])):?> · <?=hudson_escape($row['service_identifier'])?><?php endif?></span><small>Issued <?=hudson_escape(date('M j, Y',strtotime((string)($row['invoice_date']?:$row['created_at']))))?><?php if(!empty($row['paid_at'])):?> · Paid <?=hudson_escape(date('M j, Y',strtotime($row['paid_at'])))?><?php endif?></small><div class="billing-row-statuses"><span class="billing-status <?=hudson_escape(strtolower($paymentLabel))?>"><?=hudson_escape($paymentLabel)?></span><?php if(!empty($row['service_statuses'])):?><span class="billing-status service-status"><?=hudson_escape(ucwords(str_replace('_',' ',explode(',',(string)$row['service_statuses'])[0])))?></span><?php endif?></div></div><div class="billing-row-side"><strong><?=hudson_escape(hudson_money($row['total']))?></strong><a class="text-link" href="?view=billing&amp;record=<?=(int)$row['id']?>">View</a></div></article>
                <?php endforeach?></div><?php endif?></section>
              <?php endif?>
            <?php elseif ($view === 'downloads'): ?>
              <div class="workspace-heading"><div><h2>Downloads</h2></div></div>
              <?php if(!$accountDownloads):?><div class="download-library-empty"><i class="fa-solid fa-download" aria-hidden="true"></i><h3>No downloads are available yet.</h3></div><?php else:$downloadCategoryId=0;?>
              <div class="download-library"><?php foreach($accountDownloads as$downloadIndex=>$item):?><?php if($downloadCategoryId!==(int)$item['category_id']):$downloadCategoryId=(int)$item['category_id'];?><section class="download-library-category"><div class="download-library-category-heading"><h3><?=hudson_escape($item['category_name'])?></h3></div><div class="download-library-list"><?php endif?><article class="download-library-row"><span class="download-library-icon"><i class="fa-solid <?=hudson_escape(hudson_download_icon((string)$item['file_extension']))?>" aria-hidden="true"></i></span><div><strong><?=hudson_escape($item['title'])?></strong><?php if(!empty($item['description'])):?><p><?=nl2br(hudson_escape((string)$item['description']))?></p><?php endif?><small><?=hudson_escape(strtoupper((string)$item['file_extension']))?> · <?=hudson_escape(hudson_download_size((int)$item['file_size']))?></small></div><a class="button" href="/account/download.php?id=<?=(int)$item['id']?>"><i class="fa-solid fa-download" aria-hidden="true"></i> Download</a></article><?php $next=$accountDownloads[$downloadIndex+1]??null;if(!$next||(int)$next['category_id']!==$downloadCategoryId):?></div></section><?php endif?><?php endforeach?></div>
              <?php endif?>
            <?php elseif ($view === 'tickets'): ?>
              <div class="workspace-heading"><div><h2>Help Center</h2></div><div class="workspace-heading-actions"><a class="button secondary" href="/help-center/">Visit the Help Center</a><a class="button" href="/help-center/?ticket=1">Open help ticket</a></div></div>
              <div class="ticket-list">
                <?php if (!$tickets): ?><article class="help-center-empty-card universal-empty-row"><div class="help-center-card-icon"><i class="fa-solid fa-life-ring" aria-hidden="true"></i></div><div><h3>No support tickets here yet.</h3><p>Use the Help Center for a quick answer or open a private ticket when account-specific help is needed.</p></div></article><?php endif; ?>
                <?php foreach ($tickets as $ticketRow): ?><a class="ticket-list-card" href="?view=ticket&amp;id=<?= (int) $ticketRow['id'] ?>"><span class="ticket-id">#<?= (int) $ticketRow['id'] ?></span><div><strong><?= hudson_escape($ticketRow['subject']) ?></strong><small><?= hudson_escape($ticketRow['category']) ?> · <?=hudson_escape(hudson_support_priorities()[$ticketRow['priority']]??'Medium')?> · Updated <?= hudson_escape(date('M j, Y g:i a', strtotime($ticketRow['updated_at']))) ?></small></div><span class="ticket-status <?= hudson_escape($ticketRow['status']) ?>"><?= hudson_escape(hudson_support_statuses()[$ticketRow['status']]??ucwords(str_replace('_',' ',$ticketRow['status']))) ?></span></a><?php endforeach; ?>
              </div>
            <?php elseif ($view === 'ticket' && $ticket): ?>
              <div class="workspace-heading"><div><span>Help ticket #<?= (int) $ticket['id'] ?></span><h2><?= hudson_escape($ticket['subject']) ?></h2><p><?= hudson_escape($ticket['department_name']?:$ticket['category']) ?> · <?=hudson_escape(hudson_support_priorities()[$ticket['priority']]??'Medium')?> · Opened <?= hudson_escape(date('M j, Y g:i a', strtotime($ticket['created_at']))) ?></p></div><span class="ticket-status <?= hudson_escape($ticket['status']) ?>"><?= hudson_escape(hudson_support_statuses()[$ticket['status']]??ucwords(str_replace('_',' ',$ticket['status']))) ?></span></div>
              <div class="ticket-thread"><?php foreach ($ticketReplies as $reply):if(!empty($reply['is_note']))continue;?><article class="ticket-reply <?= $reply['author_role'] === 'admin' ? 'admin' : 'customer' ?>"><header><strong><?= $reply['author_role'] === 'admin' ? hudson_escape(hudson_company()) : 'You' ?></strong><span><?= hudson_escape(date('M j, Y g:i a', strtotime($reply['created_at']))) ?></span></header><p><?= nl2br(hudson_escape($reply['message'])) ?></p><?php if(!empty($ticketAttachments[(int)$reply['id']])):?><div class="ticket-attachments"><?php foreach($ticketAttachments[(int)$reply['id']]as$file):?><a href="/account/support-attachment.php?id=<?=(int)$file['id']?>"><i class="fa-solid fa-paperclip" aria-hidden="true"></i><?=hudson_escape($file['original_name'])?></a><?php endforeach?></div><?php endif?></article><?php endforeach; ?></div>
              <?php if ($ticket['status'] !== 'closed'): ?><form method="post" enctype="multipart/form-data" class="workspace-card portal-form ticket-reply-form"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="ticket_reply"><input type="hidden" name="ticket_id" value="<?= (int) $ticket['id'] ?>"><label for="ticket-reply"><strong>Add a reply</strong></label><textarea id="ticket-reply" name="message" maxlength="10000" required></textarea><div class="ticket-compose-actions"><div class="form-field"><div class="profile-field-label"><label for="ticket-reply-attachments">Attachments</label><button class="profile-help-tip" type="button" aria-label="Up to three files. Eight MB each." data-tooltip="Up to three files. Eight MB each."><i class="fa-solid fa-question" aria-hidden="true"></i></button></div><input id="ticket-reply-attachments" type="file" name="attachments[]" multiple accept=".pdf,.png,.jpg,.jpeg,.gif,.webp,.txt,.log,.csv,.zip"></div><button class="button" type="submit">Send reply</button></div></form><?php if(empty($ticket['prevent_client_closure'])&&empty($ticket['department_prevent_client_closure'])):?><form method="post" class="ticket-close-form" onsubmit="return confirm('Close this ticket?')"><?=hudson_csrf_field()?><input type="hidden" name="action" value="ticket_close"><input type="hidden" name="ticket_id" value="<?=(int)$ticket['id']?>"><button class="button secondary" type="submit">Close ticket</button></form><?php endif?><?php else: ?><div class="workspace-card"><p>This ticket is closed. Open a new help ticket if you need anything else.</p><a class="button" href="/help-center/?ticket=1">Open help ticket</a></div><?php endif; ?>
              <p><a class="text-link" href="?view=tickets">Back to all help tickets</a></p>
            <?php elseif ($view === 'ticket'): ?>
              <div class="workspace-card"><h2>Help ticket not found.</h2><p>This ticket is not available to your account.</p><a class="text-link" href="?view=tickets">View your help tickets</a></div>
            <?php elseif ($view === 'profile'): ?>
              <div class="workspace-heading"><div><h2>Profile</h2></div></div>
              <div class="profile-settings-grid">
                <form method="post" class="workspace-card portal-form profile-details-card" id="profile-details"><h3>Contact details</h3><?=hudson_csrf_field()?><input type="hidden" name="action" value="profile"><div class="form-grid"><div class="form-field"><label for="profile_first">First name</label><input id="profile_first" name="first_name" required value="<?=hudson_escape($user['first_name'])?>"></div><div class="form-field"><label for="profile_last">Last name</label><input id="profile_last" name="last_name" required value="<?=hudson_escape($user['last_name'])?>"></div></div><div class="form-field profile-full-row"><label for="profile_company">Company</label><input id="profile_company" name="company" value="<?=hudson_escape((string)$user['company'])?>"></div><div class="form-field profile-full-row"><div class="profile-field-label"><label for="profile_phone">Phone</label><?php if($profilePhoneVerified):?><span class="contact-verified-icon" title="Phone verified" aria-label="Phone verified"><i class="fa-solid fa-check" aria-hidden="true"></i></span><?php elseif(!empty($user['phone'])):?><button class="profile-verify-link" type="button" data-verify-dialog="phone">Verify</button><?php endif?></div><input id="profile_phone" name="phone" value="<?=hudson_escape((string)$user['phone'])?>"></div><div class="form-field profile-full-row"><div class="profile-field-label"><label for="profile_email">Email</label><?php if(hudson_email_is_verified($user)):?><span class="contact-verified-icon" title="Email verified" aria-label="Email verified"><i class="fa-solid fa-check" aria-hidden="true"></i></span><?php else:?><button class="profile-verify-link" type="button" data-verify-dialog="email">Verify</button><?php endif?></div><input id="profile_email" type="email" name="email" required value="<?=hudson_escape($user['email'])?>"></div><div class="form-grid"><div class="form-field"><div class="profile-field-label"><label for="profile_support_pin">Four-digit help PIN</label><button class="profile-help-tip" type="button" aria-label="Used to confirm your identity when receiving account help. It is not needed for Help Center tickets." data-tooltip="Used to confirm your identity when receiving account help. It is not needed for Help Center tickets."><i class="fa-solid fa-question" aria-hidden="true"></i></button></div><input id="profile_support_pin" name="support_pin" inputmode="numeric" pattern="[0-9]{4}" maxlength="4" autocomplete="off" value="<?=hudson_escape((string)($user['support_pin']??''))?>"></div><div class="form-field"><label for="profile_referral_source">How did you find us?</label><select id="profile_referral_source" name="referral_source"><option value="">Choose one</option><?php foreach(hudson_referral_sources()as$value=>$label):?><option value="<?=hudson_escape($value)?>" <?=($user['referral_source']??'')===$value?'selected':''?>><?=hudson_escape($label)?></option><?php endforeach?></select></div></div><div class="form-field profile-full-row"><label for="profile_experience_level">Experience level</label><select id="profile_experience_level" name="experience_level"><option value="">None</option><?php foreach(hudson_experience_levels()as$value=>$label):?><option value="<?=hudson_escape($value)?>" <?=($user['experience_level']??'')===$value?'selected':''?>><?=hudson_escape($label)?></option><?php endforeach?></select></div><div class="form-field profile-full-row"><div class="profile-field-label"><label for="profile_alternate_email">Alternate email</label><button class="profile-help-tip" type="button" aria-label="Used only if your primary email isn’t working and we need to reach you about something time-sensitive." data-tooltip="Used only if your primary email isn’t working and we need to reach you about something time-sensitive."><i class="fa-solid fa-question" aria-hidden="true"></i></button></div><input id="profile_alternate_email" type="email" name="alternate_email" value="<?=hudson_escape((string)($user['alternate_email']??''))?>" autocomplete="email"></div><button class="button" type="submit">Save details</button></form>
                <dialog class="profile-verify-dialog" data-profile-dialog="email"><button class="profile-dialog-close" type="button" data-dialog-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button><i class="fa-solid fa-envelope-circle-check" aria-hidden="true"></i><h3>Verify your email</h3><p>We’ll send a verification link to <?=hudson_escape($user['email'])?>.</p><form method="post"><?=hudson_csrf_field()?><input type="hidden" name="action" value="resend_verification"><input type="hidden" name="verification_return" value="profile"><button class="button" type="submit">Send verification email</button></form></dialog>
                <dialog class="profile-verify-dialog" data-profile-dialog="phone"><button class="profile-dialog-close" type="button" data-dialog-close aria-label="Close"><i class="fa-solid fa-xmark" aria-hidden="true"></i></button><i class="fa-solid fa-mobile-screen-button" aria-hidden="true"></i><h3>Verify your phone</h3><?php if(!empty($_SESSION['account_sms_verification'])):?><p>Enter the six-digit code sent to <?=hudson_escape((string)$user['phone'])?>.</p><form method="post" class="portal-form"><?=hudson_csrf_field()?><input type="hidden" name="action" value="verify_text"><input type="hidden" name="verification_return" value="profile"><div class="form-field"><label for="profile_phone_code">Verification code</label><input id="profile_phone_code" name="code" inputmode="numeric" autocomplete="one-time-code" pattern="[0-9]{6}" maxlength="6" required></div><button class="button" type="submit">Verify phone</button></form><?php elseif(hudson_sms_authorization_enabled()):?><p>We’ll text a six-digit verification code to <?=hudson_escape((string)$user['phone'])?>.</p><form method="post"><?=hudson_csrf_field()?><input type="hidden" name="action" value="start_text_verification"><input type="hidden" name="verification_return" value="profile"><input type="hidden" name="verification_phone" value="<?=hudson_escape((string)$user['phone'])?>"><label class="profile-sms-consent"><input type="checkbox" name="sms_consent" value="1" required><span>I agree to receive the verification text.</span></label><button class="button" type="submit">Send verification text</button></form><?php else:?><p>Text verification is temporarily unavailable.</p><?php endif?></dialog>
                <div class="profile-security-stack">
                  <?php [$profilePhotoX, $profilePhotoY] = hudson_profile_photo_position($user); ?>
                  <form method="post" enctype="multipart/form-data" class="workspace-card portal-form profile-upload-card" id="profile-image">
                    <h3>Profile image</h3>
                    <?= hudson_csrf_field() ?><input type="hidden" name="action" value="profile_photo">
                    <input type="hidden" id="profile_photo_x" name="profile_photo_x" value="<?= $profilePhotoX ?>">
                    <input type="hidden" id="profile_photo_y" name="profile_photo_y" value="<?= $profilePhotoY ?>">
                    <div class="profile-upload-box">
                      <div class="profile-upload-copy">
                        <small>Drag the image to center it in the circle.</small>
                      </div>
                      <div class="profile-positioner" tabindex="0" aria-label="Profile image preview. Drag the image or use the arrow keys to center it.">
                        <img id="profile_photo_preview" src="<?= hudson_escape(hudson_profile_photo_url($user)) ?>" style="<?= hudson_escape(hudson_profile_photo_position_style($user)) ?>" alt="Current profile photo">
                      </div>
                      <div class="profile-image-actions"><label class="profile-photo-picker" for="profile_photo">Add image</label><button class="profile-photo-delete" type="submit" name="delete_profile_photo" value="1" <?= empty($user['profile_photo']) ? 'disabled aria-disabled="true"' : '' ?>>Delete image</button></div>
                      <small id="profile_photo_note">JPG, PNG, or WebP up to 5 MB</small>
                    </div>
                    <input class="sr-only" id="profile_photo" type="file" name="profile_photo" accept="image/jpeg,image/png,image/webp">
                    <button class="button secondary" type="submit">Save image</button>
                  </form>
                  <span class="account-nav-anchor" id="profile-security" aria-hidden="true"></span>
                  <form method="post" class="workspace-card portal-form profile-password-card"><h3><?= !empty($_SESSION['password_setup_required']) ? 'Set your password' : 'Change password' ?></h3><?= hudson_csrf_field() ?><input type="hidden" name="action" value="password"><div class="form-field"><label for="new_password"><?= !empty($_SESSION['password_setup_required']) ? 'Password' : 'New password' ?></label><input id="new_password" type="password" name="password" autocomplete="new-password" minlength="10" required></div><div class="form-field"><label for="new_password_confirm">Confirm new password</label><input id="new_password_confirm" type="password" name="password_confirm" autocomplete="new-password" minlength="10" required></div><button class="button" type="submit"><?= !empty($_SESSION['password_setup_required']) ? 'Save password' : 'Update password' ?></button></form>
                </div>
              </div>
              <details class="workspace-card profile-address-card" id="profile-addresses" data-profile-address-card>
                <summary><span>Account and billing addresses</span><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
                <form method="post" class="portal-form profile-address-form" data-profile-addresses><?=hudson_csrf_field()?><input type="hidden" name="action" value="profile_addresses">
                  <section><h3>Account address</h3><div class="form-field"><label for="profile_account_address1">Address</label><input id="profile_account_address1" name="account_address1" value="<?=hudson_escape((string)($user['account_address1']??''))?>" required></div><div class="form-field"><label for="profile_account_address2">Address line 2</label><input id="profile_account_address2" name="account_address2" value="<?=hudson_escape((string)($user['account_address2']??''))?>"></div><div class="form-grid"><div class="form-field"><label for="profile_account_city">City</label><input id="profile_account_city" name="account_city" value="<?=hudson_escape((string)($user['account_city']??''))?>" required></div><div class="form-field"><label for="profile_account_state">State or province</label><input id="profile_account_state" name="account_state_province" value="<?=hudson_escape((string)($user['account_state_province']??''))?>" required></div></div><div class="form-grid"><div class="form-field"><label for="profile_account_postal">Postal code</label><input id="profile_account_postal" name="account_postal_code" value="<?=hudson_escape((string)($user['account_postal_code']??''))?>" required></div><div class="form-field"><label for="profile_account_country">Country code</label><input id="profile_account_country" name="account_country_code" maxlength="2" value="<?=hudson_escape((string)($user['account_country_code']??'US'))?>" required></div></div></section>
                  <section><h3>Billing address</h3><label class="profile-address-same"><input type="checkbox" data-profile-same-address><span>Same as account address</span></label><div class="form-field"><label for="profile_billing_address1">Address</label><input id="profile_billing_address1" name="billing_address1" value="<?=hudson_escape((string)($profileBilling['address1']??''))?>" required></div><div class="form-field"><label for="profile_billing_address2">Address line 2</label><input id="profile_billing_address2" name="billing_address2" value="<?=hudson_escape((string)($profileBilling['address2']??''))?>"></div><div class="form-grid"><div class="form-field"><label for="profile_billing_city">City</label><input id="profile_billing_city" name="billing_city" value="<?=hudson_escape((string)($profileBilling['city']??''))?>" required></div><div class="form-field"><label for="profile_billing_state">State or province</label><input id="profile_billing_state" name="billing_state_province" value="<?=hudson_escape((string)($profileBilling['state_province']??''))?>" required></div></div><div class="form-grid"><div class="form-field"><label for="profile_billing_postal">Postal code</label><input id="profile_billing_postal" name="billing_postal_code" value="<?=hudson_escape((string)($profileBilling['postal_code']??''))?>" required></div><div class="form-field"><label for="profile_billing_country">Country code</label><input id="profile_billing_country" name="billing_country_code" maxlength="2" value="<?=hudson_escape((string)($profileBilling['country_code']??'US'))?>" required></div></div></section>
                  <button class="button" type="submit">Save addresses</button>
                </form>
              </details>
            <?php elseif ($view === 'service'): ?>
              <?php if (!$serviceDetail): ?>
                <div class="workspace-card"><h2>Service not found</h2><p>This service is not available to your account.</p><a class="text-link" href="/account/">Back to your account</a></div>
              <?php else: $serviceDomain=trim((string)($serviceDetail['primary_domain']?:$serviceDetail['requested_domain']));$serviceHost=trim((string)($serviceDetail['requested_hostname']??''));$isActive=(($serviceDetail['status']??'')==='active'||($serviceDetail['hosting_status']??'')==='active'||($serviceDetail['order_status']??'')==='fulfilled');$months=max(1,(int)$serviceDetail['billing_term_months']);$nextBillingAt=strtotime((string)$serviceDetail['created_at'].' +'.$months.' months');while($nextBillingAt<time())$nextBillingAt=strtotime('+'.$months.' months',$nextBillingAt);$nextBilling=date('M j, Y',$nextBillingAt);$panelAccount=(string)($serviceDetail['provider_account_id']??''); ?>
                <div class="workspace-heading"><div><span>Plan details</span><h2><?=hudson_escape($serviceDetail['name'])?></h2></div><a class="text-link" href="/account/">Back to services</a></div>
                <?php if(!$isActive):?><div class="workspace-card service-pending-message"><h3>Your plan is still pending, we'll have you ready to go soon!</h3><p>Contact us if you have any questions or are in a blazing hurry.</p></div><?php endif?>
                <div class="workspace-grid service-detail-grid">
                  <article class="workspace-card workspace-card-wide"><h3>Plan information</h3><dl class="service-facts"><div><dt>Plan</dt><dd><?=hudson_escape($serviceDetail['name'])?></dd></div><div><dt>Billing</dt><dd><?=hudson_escape(hudson_billing_term_label($serviceDetail,$months))?></dd></div><?php if(($serviceDetail['billing_mode']??'recurring')==='recurring'):?><div><dt>Next billing day</dt><dd><?=hudson_escape($nextBilling)?></dd></div><?php endif?><div><dt>Order</dt><dd><?=hudson_escape($serviceDetail['order_number'])?></dd></div><?php if($serviceDomain!==''):?><div><dt>Domain</dt><dd><a href="https://<?=hudson_escape($serviceDomain)?>" target="_blank" rel="noopener"><?=hudson_escape($serviceDomain)?></a></dd></div><?php endif?><?php if($serviceHost!==''):?><div><dt>Hostname</dt><dd><?=hudson_escape($serviceHost)?></dd></div><?php endif?><?php if(!empty($serviceDetail['system_username'])):?><div><dt>Username</dt><dd><?=hudson_escape($serviceDetail['system_username'])?></dd></div><?php endif?></dl></article>
                  <?php if($serviceDetail['service_type']==='hosting'&&$isActive&&$panelAccount!==''):?><article class="workspace-card workspace-card-wide"><h3>Hosting tools</h3><div class="service-tool-links"><a href="/account/panel.php?service=<?=(int)$serviceDetail['id']?>&amp;tool=websites" target="_blank" rel="noopener">Websites</a><a href="/account/panel.php?service=<?=(int)$serviceDetail['id']?>&amp;tool=email" target="_blank" rel="noopener">Email</a><a href="/account/panel.php?service=<?=(int)$serviceDetail['id']?>&amp;tool=databases" target="_blank" rel="noopener">Databases</a><a href="/account/panel.php?service=<?=(int)$serviceDetail['id']?>&amp;tool=panel" target="_blank" rel="noopener">Open HudsonPanel</a></div></article><?php endif?>
                  <article class="workspace-card"><h3>Need help?</h3><p>Ask us a question about this plan.</p><a class="text-link" href="?view=tickets">Support</a></article><article class="workspace-card"><h3>Cancel plan</h3><p>Send a Help Center ticket and we’ll take care of it.</p><a class="text-link" href="/help-center/?ticket=1&amp;subject=<?=rawurlencode('Cancel '.$serviceDetail['name'])?>&amp;message=<?=rawurlencode('Please cancel my '.$serviceDetail['name'].' plan. Order: '.$serviceDetail['order_number'].'.')?>">Request cancellation</a></article>
                </div>
              <?php endif?>
            <?php else: ?>
              <div class="workspace-heading"><div><h2><?= $view === 'services' ? 'Services' : 'Welcome, ' . hudson_escape($user['first_name']) . '.' ?></h2></div><?php if($view==='services'):?><div class="workspace-heading-actions"><a class="button" href="/cart/">Add another service</a></div><?php endif?></div>
              <?php if ($view === 'overview'): ?>
              <div class="overview-summary-grid">
                <a class="overview-summary-card summary-services" href="?view=services"><i class="fa-solid fa-server" aria-hidden="true"></i><div><h3>Services</h3><strong><?= $overviewServiceCount ?></strong></div></a>
                <a class="overview-summary-card summary-domains" href="/account/domains.php"><i class="fa-solid fa-globe" aria-hidden="true"></i><div><h3>Domains</h3><strong><?= count($accountDomains) ?></strong></div></a>
                <a class="overview-summary-card summary-invoices" href="?view=billing"><i class="fa-solid fa-file-invoice-dollar" aria-hidden="true"></i><div><h3>Unpaid Invoices</h3><strong><?= $unpaidInvoiceCount ?></strong></div></a>
                <a class="overview-summary-card summary-tickets" href="?view=tickets"><i class="fa-solid fa-life-ring" aria-hidden="true"></i><div><h3>Open Tickets</h3><strong><?= $openTicketCount ?></strong></div></a>
              </div>
              <?php endif; ?>
              <div class="workspace-grid">
                <section class="workspace-card-wide account-services-card <?= $view === 'services' ? 'universal-product-section' : 'workspace-card' ?>"><?php if($view==='overview'):?><div class="card-heading"><div><h3>Your services</h3></div><a class="text-link" href="/cart/">Add another service</a></div><?php endif?>
                  <?php if (!$hostingAccounts && !$accountServiceOrders): ?><div class="account-service-row universal-empty-row"><div class="account-service-summary"><i class="fa-solid fa-server" aria-hidden="true"></i><div><strong>No services here yet.</strong><span>Add a service whenever you are ready.</span></div></div></div><?php else: ?>
                  <div class="account-service-list <?= $view === 'services' ? 'universal-product-list' : '' ?>">
                    <?php $hostingServiceIds=array_map(static fn($hostingRow)=>(int)($hostingRow['service_order_id']??0),$hostingAccounts);foreach($hostingAccounts as$hostingAccount):$hostingStatus=['active'=>'Active','pending'=>'Getting ready','past_due'=>'Needs attention','suspended'=>'Paused'][$hostingAccount['status']]??'Inactive';?>
                      <section class="account-service-row hosting-service-row"><div class="account-service-summary"><i class="fa-solid fa-server" aria-hidden="true"></i><div><strong><?=hudson_escape($hostingAccount['service_name'])?></strong><span><?php if(!empty($hostingAccount['primary_domain'])):?><a href="https://<?=hudson_escape($hostingAccount['primary_domain'])?>" target="_blank" rel="noopener"><?=hudson_escape($hostingAccount['primary_domain'])?></a><?php else:?><?=hudson_escape($hostingAccount['plan_code']?:'Hosting')?><?php endif?> · <?=hudson_escape($hostingStatus)?></span></div></div><div class="account-service-actions"><?php if($hostingAccount['status']==='active'&&!empty($hostingAccount['provider_account_id'])):?><a href="/account/panel.php?service=<?=(int)$hostingAccount['service_order_id']?>&amp;tool=panel" target="_blank" rel="noopener"><i class="fa-solid fa-gauge-high" aria-hidden="true"></i><span>AccountPanel</span></a><?php endif?><a href="?view=service&amp;<?=!empty($hostingAccount['service_order_id'])?'id='.(int)$hostingAccount['service_order_id']:'hosting='.(int)$hostingAccount['id']?>"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><span>Details</span></a><a href="?view=billing"><i class="fa-solid fa-receipt" aria-hidden="true"></i><span>Billing</span></a><a href="?view=tickets"><i class="fa-solid fa-life-ring" aria-hidden="true"></i><span>Support</span></a></div></section>
                    <?php endforeach; ?>
                    <?php foreach($accountServiceOrders as$serviceOrder):if(in_array((int)$serviceOrder['id'],$hostingServiceIds,true))continue;$serviceStatus=$serviceOrder['order_status']==='fulfilled'||$serviceOrder['status']==='active'?'Active':'Processing';$serviceIcon=$serviceOrder['service_type']==='vps'?'fa-cloud':'fa-server';?>
                      <section class="account-service-row"><div class="account-service-summary"><i class="fa-solid <?=hudson_escape($serviceIcon)?>" aria-hidden="true"></i><div><strong><?=hudson_escape($serviceOrder['name'])?></strong><span><?php $listedDomain=trim((string)($serviceOrder['requested_domain']??''));if($listedDomain!==''):?><a href="https://<?=hudson_escape($listedDomain)?>" target="_blank" rel="noopener"><?=hudson_escape($listedDomain)?></a> · <?php endif?><?=hudson_escape(hudson_billing_terms()[(int)$serviceOrder['billing_term_months']]??'Service plan')?> · <?=hudson_escape($serviceStatus)?></span></div></div><div class="account-service-actions"><a href="?view=service&amp;id=<?=(int)$serviceOrder['id']?>"><i class="fa-solid fa-circle-info" aria-hidden="true"></i><span>Details</span></a><a href="?view=billing"><i class="fa-solid fa-receipt" aria-hidden="true"></i><span>Billing</span></a><a href="?view=tickets"><i class="fa-solid fa-life-ring" aria-hidden="true"></i><span>Support</span></a></div></section>
                    <?php endforeach; ?>
                  </div><?php endif; ?>
                </section>
                <?php if ($view === 'overview'): ?>
                <article class="workspace-card workspace-card-wide account-domains-card"><div class="card-heading"><div><h3>Your domains</h3></div></div><?php if(!$accountDomains):?><div class="account-domain-empty"><div class="account-domain-empty-icon"><i class="fa-solid fa-globe" aria-hidden="true"></i></div><div class="account-domain-empty-copy"><strong>No domains connected yet</strong><p>Add a domain when you are ready to connect a website, create email addresses, or manage DNS.</p></div><?php if(hudson_domains_enabled()):?><a class="button" href="/domains/">Find a new domain</a><?php endif?></div><?php else:?><div class="account-service-list"><?php foreach($accountDomains as$accountDomain):?><section class="account-service-row"><div class="account-service-summary"><i class="fa-solid fa-globe" aria-hidden="true"></i><div><strong><?=hudson_escape($accountDomain['domain_name'])?></strong><span><?=hudson_escape(ucwords(str_replace('_',' ',(string)$accountDomain['registration_status'])))?></span></div></div><div class="account-service-actions"><a href="/account/domains.php"><i class="fa-solid fa-gear" aria-hidden="true"></i> Manage</a></div></section><?php endforeach?></div><?php endif?></article>
                <article class="workspace-card workspace-card-wide account-tasks-card">
                  <div class="card-heading"><div><h3>Things to do</h3></div></div>
                  <?php if ($accountTasks): ?>
                    <div class="account-task-list">
                      <?php foreach ($accountTasks as $taskKey => $task): ?>
                        <div class="account-task-row">
                          <i class="fa-solid <?= hudson_escape($task['icon']) ?>" aria-hidden="true"></i>
                          <div><strong><?= hudson_escape($task['title']) ?></strong><span><?= hudson_escape($task['copy']) ?></span></div>
                          <div class="account-task-actions">
                            <?php if ($taskKey === 'verify_email'): ?><form method="post"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="resend_verification"><button class="text-link account-task-action" type="submit">Send email</button></form><?php endif; ?>
                            <?php if ($taskKey === 'support_pin'): ?><a class="text-link account-task-action" href="?view=profile#profile_support_pin">Add PIN</a><?php endif; ?>
                            <form method="post"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="dismiss_account_task"><input type="hidden" name="task_key" value="<?= hudson_escape($taskKey) ?>"><button class="account-task-clear" type="submit" aria-label="Clear <?= hudson_escape($task['title']) ?>"><i class="fa-solid fa-check" aria-hidden="true"></i></button></form>
                          </div>
                        </div>
                      <?php endforeach; ?>
                    </div>
                  <?php else: ?>
                    <div class="account-tasks-complete"><i class="fa-solid fa-circle-check" aria-hidden="true"></i><div><strong>You’re all caught up.</strong><form method="post"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="reset_account_tasks"><button class="account-tasks-reset" type="submit">Start over with new tasks</button></form></div></div>
                  <?php endif; ?>
                </article>
                <?php endif; ?>
              </div>
            <?php endif; ?>
          </div>
        </div>
      <?php endif; ?>
    </div>
  </section>
<?php if($user):?><script>(()=>{const form=document.querySelector('[data-profile-addresses]'),same=form?.querySelector('[data-profile-same-address]'),map=[['account_address1','billing_address1'],['account_address2','billing_address2'],['account_city','billing_city'],['account_state_province','billing_state_province'],['account_postal_code','billing_postal_code'],['account_country_code','billing_country_code']];same?.addEventListener('change',()=>{if(!same.checked)return;map.forEach(([source,target])=>{form.elements[target].value=form.elements[source].value})});document.querySelectorAll('[data-verify-dialog]').forEach(button=>button.addEventListener('click',()=>document.querySelector('[data-profile-dialog="'+button.dataset.verifyDialog+'"]')?.showModal()));document.querySelectorAll('[data-dialog-close]').forEach(button=>button.addEventListener('click',()=>button.closest('dialog')?.close()));<?php if($view==='profile'&&!empty($_SESSION['account_sms_verification'])):?>document.querySelector('[data-profile-dialog="phone"]')?.showModal();<?php endif?>})()</script><?php endif?>
</main>
<?php hudson_page_end(); ?>
<?php if(!empty($invoicePayPalNeeded)&&!empty(hudson_config('config')['paypal']['client_id'])): ?><script src="https://www.paypal.com/web-sdk/v6/core"></script><script>
(async()=>{const boxes=[...document.querySelectorAll('.invoice-paypal[data-invoice-id]')];if(!boxes.length||!window.paypal)return;const csrf=<?=json_encode(hudson_csrf_token())?>,clientId=<?=json_encode((string)hudson_config('config')['paypal']['client_id'])?>;try{const sdk=await window.paypal.createInstance({clientId,components:['paypal-payments'],pageType:'checkout',locale:'en-US',clientMetadataId:crypto.randomUUID()});const methods=await sdk.findEligibleMethods({currencyCode:<?=json_encode(hudson_currency())?>});if(!methods.isEligible('paypal'))return;boxes.forEach(box=>{const invoiceId=Number(box.dataset.invoiceId),button=document.createElement('paypal-button'),status=document.createElement('div');button.type='pay';status.className='form-status error';status.hidden=true;box.replaceChildren(button,status);const show=m=>{status.hidden=false;status.textContent=m};const createOrder=async()=>{const r=await fetch('/api/v1/paypal/create-order/',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({invoice_id:invoiceId})}),j=await r.json();if(!r.ok)throw new Error(j.error||'PayPal could not start.');return{orderId:j.id}};const captureOrder=async({orderId})=>{const r=await fetch('/api/v1/paypal/capture-order/',{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify({order_id:orderId})}),j=await r.json();if(!r.ok)throw new Error(j.error||'PayPal could not confirm the payment.');location.href='/account/?view=billing&paid='+encodeURIComponent(j.order_id)};button.addEventListener('click',async()=>{status.hidden=true;try{const session=sdk.createPayPalOneTimePaymentSession({onApprove:captureOrder,onCancel:()=>show('Payment cancelled. Your invoice is still open.'),onError:e=>show(e?.message||'PayPal could not complete the payment.')});await session.start({presentationMode:'auto'},createOrder())}catch(e){show(e?.message||'PayPal could not start.')}})})}catch(e){console.warn('PayPal is unavailable for invoice payment.',e)}})();
</script><?php endif; ?>
