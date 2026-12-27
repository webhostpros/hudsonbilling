<?php
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

function finish(string $status): never
{
    header('Location: contact.php?form=' . rawurlencode($status) . '#contact-form', true, 303);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    finish('invalid');
}

// Only accept browser submissions originating from this host when Origin is sent.
$origin = (string) ($_SERVER['HTTP_ORIGIN'] ?? '');
$requestHost = strtolower(preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')));
$originHost = strtolower((string) parse_url($origin, PHP_URL_HOST));
if ($origin !== '' && ($originHost === '' || !hash_equals($requestHost, $originHost))) {
    http_response_code(403);
    finish('invalid');
}

if (!hudson_verify_csrf()) {
    finish('spam');
}

// Honeypot fields are invisible to people but commonly filled by basic bots.
if (trim((string) ($_POST['company_website'] ?? '')) !== '') {
    finish('sent');
}

$now = time();
$started = filter_var($_POST['contact_started'] ?? null, FILTER_VALIDATE_INT);
if (!$started || $now - $started < 3 || $now - $started > 7200) {
    finish('spam');
}

// Limit repeat submissions from the same browser session.
$lastSubmission = (int) ($_SESSION['last_contact_submission'] ?? 0);
if ($lastSubmission > 0 && $now - $lastSubmission < 30) {
    finish('rate');
}

$name = trim((string) ($_POST['name'] ?? ''));
$email = trim((string) ($_POST['email'] ?? ''));
$subject = trim((string) ($_POST['subject'] ?? ''));
$message = trim((string) ($_POST['message'] ?? ''));
$length = static fn(string $value): int => function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);

if (
    $name === '' || $length($name) > 100 ||
    !filter_var($email, FILTER_VALIDATE_EMAIL) || $length($email) > 254 ||
    $subject === '' || $length($subject) > 150 ||
    $message === '' || $length($message) > 5000
) {
    finish('invalid');
}

$_SESSION['last_contact_submission'] = $now;

$sent = hudson_mail(hudson_support_email(), 'Website message: ' . (string) preg_replace('/[\r\n]+/', ' ', $subject), "Name: {$name}\nEmail: {$email}\n\nMessage:\n{$message}\n", null, ['reply_to' => $email]);
finish($sent ? 'sent' : 'send');
