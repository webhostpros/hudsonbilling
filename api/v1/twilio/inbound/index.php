<?php
declare(strict_types=1);
require dirname(__DIR__,4) . '/app/bootstrap.php';
header('Content-Type: text/xml; charset=UTF-8');
header('Cache-Control: no-store');
$smsSettings=hudson_sms_settings();$twilioAccount=(string)($smsSettings['twilio_account_sid']?:getenv('TWILIO_ACCOUNT_SID'));$twilioService=(string)($smsSettings['twilio_messaging_service_sid']?:getenv('TWILIO_MESSAGING_SERVICE_SID'));
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !hudson_sms_valid_signature($_POST,(string)($_SERVER['HTTP_X_TWILIO_SIGNATURE']??''))
    || ($_POST['AccountSid']??'') !== $twilioAccount
    || ($twilioService!==''&&($_POST['MessagingServiceSid']??'') !== $twilioService)) {
    http_response_code(403); echo '<Response/>'; exit;
}
// Advanced Opt-Out sends its own configured STOP/START/HELP replies. Returning
// empty TwiML avoids duplicate replies and unsolicited texts.
$type = strtoupper((string)($_POST['OptOutType']??''));
$phone = hudson_sms_phone((string)($_POST['From']??''));
try {
    if ($phone !== '' && $type === 'STOP') {
        $db = hudson_database();
        $db->beginTransaction();
        $db->prepare('INSERT INTO sms_opt_outs(phone) VALUES(?) ON DUPLICATE KEY UPDATE opted_out_at=NOW()')->execute([$phone]);
        $db->prepare('UPDATE sms_signup_verifications SET revoked_at=NOW(),code_hash=NULL WHERE phone=?')->execute([$phone]);
        $db->commit();
    } elseif ($phone !== '' && $type === 'START') {
        // START lifts transport suppression, but never revives an old signup consent.
        hudson_database()->prepare('DELETE FROM sms_opt_outs WHERE phone=?')->execute([$phone]);
    }
    echo '<Response/>';
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('HudsonBilling Twilio opt-out update failed.');
    http_response_code(503); echo '<Response/>';
}
