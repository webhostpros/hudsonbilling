<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$user = hudson_current_user();
if (!$user) hudson_redirect('/account/?view=login&next=' . rawurlencode('/account/support-attachment.php?id=' . (int)($_GET['id'] ?? 0)));
$attachmentId = (int) ($_GET['id'] ?? 0);
$statement = hudson_database()->prepare('SELECT a.*,t.user_id FROM support_ticket_attachments a INNER JOIN help_tickets t ON t.id=a.ticket_id WHERE a.id=? LIMIT 1');
$statement->execute([$attachmentId]);
$attachment = $statement->fetch();
if (!$attachment || (($user['role'] ?? '') !== 'admin' && (int)$attachment['user_id'] !== (int)$user['id'])) {
    http_response_code(404);
    exit('Attachment not found.');
}
$path = hudson_support_attachment_directory() . '/' . basename((string)$attachment['storage_name']);
if (!is_file($path) || !is_readable($path)) {
    http_response_code(404);
    exit('Attachment not found.');
}
$name = str_replace(["\r","\n",'"'],'',basename((string)$attachment['original_name']));
header('Content-Type: ' . (string)$attachment['mime_type']);
header('Content-Length: ' . filesize($path));
header('Content-Disposition: attachment; filename="' . $name . '"; filename*=UTF-8\'\'' . rawurlencode($name));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($path);
