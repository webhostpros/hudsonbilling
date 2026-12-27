<?php
declare(strict_types=1);

function hudson_text_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value) : strlen($value);
}

function hudson_text_slice(string $value, int $start, int $length): string
{
    return function_exists('mb_substr') ? mb_substr($value, $start, $length) : substr($value, $start, $length);
}

function hudson_validate_ticket(array $input): array
{
    $errors = [];
    $subject = trim((string) ($input['subject'] ?? ''));
    $message = trim((string) ($input['message'] ?? ''));
    if ($subject === '' || hudson_text_length($subject) > 180) $errors[] = 'Enter a ticket subject of 180 characters or fewer.';
    if ($message === '' || hudson_text_length($message) > 10000) $errors[] = 'Enter a message of 10,000 characters or fewer.';
    if (!in_array((string) ($input['priority'] ?? 'medium'), array_keys(hudson_support_priorities()), true)) $errors[] = 'Choose a valid priority.';
    return $errors;
}

function hudson_support_priorities(): array
{
    return ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High'];
}

function hudson_support_statuses(): array
{
    return [
        'open' => 'Open',
        'answered' => 'Answered',
        'customer_reply' => 'Customer Reply',
        'on_hold' => 'On Hold',
        'in_progress' => 'In Progress',
        'closed' => 'Closed',
    ];
}

function hudson_support_departments(bool $customerVisible = false): array
{
    $where = $customerVisible ? "WHERE active=1 AND visibility IN('public','clients')" : '';
    return hudson_database()->query("SELECT * FROM support_departments $where ORDER BY sort_order,name")->fetchAll();
}

function hudson_support_department(int $departmentId, bool $requireActive = true): ?array
{
    $query = 'SELECT * FROM support_departments WHERE id=?' . ($requireActive ? ' AND active=1' : '') . ' LIMIT 1';
    $statement = hudson_database()->prepare($query);
    $statement->execute([$departmentId]);
    return $statement->fetch() ?: null;
}

function hudson_support_services_for_user(int $userId): array
{
    $statement = hudson_database()->prepare("SELECT so.id,so.status,so.requested_domain,sp.name,sp.service_type,o.order_number FROM service_orders so INNER JOIN service_plans sp ON sp.id=so.service_plan_id INNER JOIN orders o ON o.id=so.order_id WHERE so.user_id=? AND so.status<>'cancelled' ORDER BY sp.name,so.id DESC");
    $statement->execute([$userId]);
    return $statement->fetchAll();
}

function hudson_support_admins(): array
{
    return hudson_database()->query("SELECT id,first_name,last_name,email FROM users WHERE role='admin' AND status='active' ORDER BY first_name,last_name,email")->fetchAll();
}

function hudson_support_admin_email(): string
{
    $database = hudson_database();
    $supportEmails = array_map('strtolower',$database->query("SELECT email FROM support_departments WHERE active=1")->fetchAll(PDO::FETCH_COLUMN));
    $administrator = $database->query("SELECT email,alternate_email FROM users WHERE role='admin' AND status='active' ORDER BY id LIMIT 1")->fetch();
    foreach ([(string)($administrator['alternate_email']??''),(string)($administrator['email']??'')] as $email) {
        $email = strtolower(trim($email));
        if (filter_var($email,FILTER_VALIDATE_EMAIL) && !in_array($email,$supportEmails,true)) return $email;
    }
    return '';
}

function hudson_support_bulk_update(array $ticketIds, string $action, int $adminId): int
{
    $ticketIds = array_values(array_unique(array_filter(array_map('intval', $ticketIds), static fn(int $id): bool => $id > 0)));
    if (!$ticketIds) throw new InvalidArgumentException('Select at least one ticket.');
    if (count($ticketIds) > 300) throw new InvalidArgumentException('Update up to 300 tickets at one time.');

    $database = hudson_database();
    $placeholders = implode(',', array_fill(0, count($ticketIds), '?'));
    $statement = $database->prepare("SELECT id FROM help_tickets WHERE id IN ($placeholders)");
    $statement->execute($ticketIds);
    $existingIds = array_map('intval', $statement->fetchAll(PDO::FETCH_COLUMN));
    if (!$existingIds) throw new RuntimeException('The selected tickets are no longer available.');
    $placeholders = implode(',', array_fill(0, count($existingIds), '?'));

    $field = '';
    $value = null;
    $extraSql = '';
    if (str_starts_with($action, 'status:')) {
        $value = substr($action, 7);
        if (!isset(hudson_support_statuses()[$value])) throw new InvalidArgumentException('Choose a valid bulk action.');
        $field = 'status';
        $extraSql = $value === 'closed' ? ',closed_at=NOW()' : ',closed_at=NULL';
    } elseif (str_starts_with($action, 'priority:')) {
        $value = substr($action, 9);
        if (!isset(hudson_support_priorities()[$value])) throw new InvalidArgumentException('Choose a valid bulk action.');
        $field = 'priority';
    } elseif (str_starts_with($action, 'department:')) {
        $value = (int) substr($action, 11);
        $department = hudson_support_department($value, false);
        if (!$department) throw new InvalidArgumentException('Choose a valid department.');
        $field = 'department_id';
        $extraSql = ',category=' . $database->quote((string) $department['name']);
    } elseif ($action === 'assign:me') {
        $statement = $database->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='active' LIMIT 1");
        $statement->execute([$adminId]);
        if (!$statement->fetchColumn()) throw new RuntimeException('The administrator account is unavailable.');
        $field = 'assigned_admin_id';
        $value = $adminId;
    } elseif ($action === 'assign:none') {
        $field = 'assigned_admin_id';
        $value = null;
    } elseif (in_array($action, ['pin:1','pin:0'], true)) {
        $field = 'pinned';
        $value = $action === 'pin:1' ? 1 : 0;
    } else {
        throw new InvalidArgumentException('Choose a bulk action.');
    }

    $database->beginTransaction();
    try {
        $update = $database->prepare("UPDATE help_tickets SET $field=?$extraSql,updated_at=NOW() WHERE id IN ($placeholders)");
        $update->execute([$value, ...$existingIds]);
        $log = $database->prepare("INSERT INTO support_ticket_notes_log(ticket_id,admin_id,action,details_json)VALUES(?,?,'bulk_update',?)");
        $details = json_encode(['action' => $action], JSON_THROW_ON_ERROR);
        foreach ($existingIds as $ticketId) $log->execute([$ticketId,$adminId,$details]);
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) $database->rollBack();
        throw $exception;
    }
    return count($existingIds);
}

function hudson_support_attachment_directory(): string
{
    return hudson_storage_path('attachments');
}

function hudson_support_normalize_uploads(array $files): array
{
    if (!isset($files['name'])) return [];
    if (!is_array($files['name'])) return [$files];
    $normalized = [];
    foreach ($files['name'] as $index => $name) {
        $normalized[] = [
            'name' => $name,
            'type' => $files['type'][$index] ?? '',
            'tmp_name' => $files['tmp_name'][$index] ?? '',
            'error' => $files['error'][$index] ?? UPLOAD_ERR_NO_FILE,
            'size' => $files['size'][$index] ?? 0,
        ];
    }
    return $normalized;
}

function hudson_store_ticket_attachments(int $ticketId, int $replyId, array $files): void
{
    $uploads = array_values(array_filter(hudson_support_normalize_uploads($files), static fn(array $file): bool => (int) $file['error'] !== UPLOAD_ERR_NO_FILE));
    if (!$uploads) return;
    $allowed = [
        'application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif',
        'image/webp' => 'webp', 'text/plain' => 'txt', 'text/csv' => 'csv', 'application/zip' => 'zip',
    ];
    hudson_validate_ticket_attachments($files);
    $directory = hudson_support_attachment_directory();
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) throw new RuntimeException('The attachment storage directory is unavailable.');
    $database = hudson_database();
    $stored = [];
    try {
        foreach ($uploads as $upload) {
            if ((int) $upload['error'] !== UPLOAD_ERR_OK) throw new InvalidArgumentException('One of the attachments could not be uploaded.');
            if ((int) $upload['size'] < 1 || (int) $upload['size'] > 8 * 1024 * 1024) throw new InvalidArgumentException('Each attachment must be 8 MB or smaller.');
            $temporary = (string) $upload['tmp_name'];
            $mime = (new finfo(FILEINFO_MIME_TYPE))->file($temporary) ?: '';
            if (!isset($allowed[$mime])) throw new InvalidArgumentException('Attach a PDF, image, text, CSV, or ZIP file.');
            $original = trim(basename((string) $upload['name']));
            if ($original === '') $original = 'attachment.' . $allowed[$mime];
            $storage = bin2hex(random_bytes(24)) . '.' . $allowed[$mime];
            $destination = $directory . '/' . $storage;
            if (!move_uploaded_file($temporary, $destination)) throw new RuntimeException('The attachment could not be stored.');
            chmod($destination, 0600);
            $stored[] = $destination;
            $database->prepare('INSERT INTO support_ticket_attachments(ticket_id,reply_id,original_name,storage_name,mime_type,file_size)VALUES(?,?,?,?,?,?)')->execute([$ticketId,$replyId,hudson_text_slice($original,0,255),$storage,$mime,(int)$upload['size']]);
        }
    } catch (Throwable $exception) {
        foreach ($stored as $path) @unlink($path);
        $database->prepare('DELETE FROM support_ticket_attachments WHERE reply_id=?')->execute([$replyId]);
        throw $exception;
    }
}

function hudson_validate_ticket_attachments(array $files): void
{
    $uploads=array_values(array_filter(hudson_support_normalize_uploads($files),static fn(array$file):bool=>(int)$file['error']!==UPLOAD_ERR_NO_FILE));
    if(count($uploads)>3)throw new InvalidArgumentException('Attach up to three files per message.');
    $allowed=['application/pdf','image/png','image/jpeg','image/gif','image/webp','text/plain','text/csv','application/zip'];
    foreach($uploads as$upload){if((int)$upload['error']!==UPLOAD_ERR_OK)throw new InvalidArgumentException('One of the attachments could not be uploaded.');if((int)$upload['size']<1||(int)$upload['size']>8*1024*1024)throw new InvalidArgumentException('Each attachment must be 8 MB or smaller.');$mime=(new finfo(FILEINFO_MIME_TYPE))->file((string)$upload['tmp_name'])?:'';if(!in_array($mime,$allowed,true))throw new InvalidArgumentException('Attach a PDF, image, text, CSV, or ZIP file.');}
}

function hudson_ticket_attachments(int $ticketId): array
{
    $statement = hudson_database()->prepare('SELECT * FROM support_ticket_attachments WHERE ticket_id=? ORDER BY id');
    $statement->execute([$ticketId]);
    $rows = [];
    foreach ($statement->fetchAll() as $row) $rows[(int) $row['reply_id']][] = $row;
    return $rows;
}

function hudson_create_ticket(array $user, array $input): int
{
    $database = hudson_database();
    $department = hudson_support_department((int) ($input['department_id'] ?? 0));
    if (!$department || !in_array($department['visibility'], ['public','clients'], true)) throw new InvalidArgumentException('Choose a support department.');
    $priority = (string) ($input['priority'] ?? $department['default_priority']);
    if (!isset(hudson_support_priorities()[$priority])) $priority = (string) $department['default_priority'];
    $serviceOrderId = (int) ($input['service_order_id'] ?? 0);
    if ($serviceOrderId > 0) {
        $statement = $database->prepare("SELECT id FROM service_orders WHERE id=? AND user_id=? AND status<>'cancelled'");
        $statement->execute([$serviceOrderId,(int)$user['id']]);
        if (!$statement->fetchColumn()) throw new InvalidArgumentException('Choose a service from your account.');
    }
    $database->beginTransaction();
    try {
        $statement = $database->prepare('INSERT INTO help_tickets(user_id,subject,category,department_id,priority,service_order_id,status,last_reply_by,prevent_client_closure)VALUES(?,?,?,?,?,?,\'open\',\'customer\',?)');
        $statement->execute([(int)$user['id'],trim((string)$input['subject']),(string)$department['name'],(int)$department['id'],$priority,$serviceOrderId ?: null,(int)$department['prevent_client_closure']]);
        $ticketId = (int) $database->lastInsertId();
        $database->prepare('INSERT INTO help_ticket_replies (ticket_id, user_id, author_role, message) VALUES (?, ?, ?, ?)')->execute([$ticketId, (int) $user['id'], 'customer', trim((string) $input['message'])]);
        $replyId = (int) $database->lastInsertId();
        hudson_store_ticket_attachments($ticketId,$replyId,(array)($_FILES['attachments']??[]));
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) $database->rollBack();
        throw $exception;
    }
    $adminEmail = hudson_support_admin_email();
    if ($adminEmail !== '') hudson_send_ticket_email($adminEmail, 'New help ticket #' . $ticketId, $user['first_name'] . ' ' . $user['last_name'] . ' opened a new help ticket.', $ticketId, true);
    return $ticketId;
}

function hudson_ticket_for_user(int $ticketId, int $userId): ?array
{
    $statement = hudson_database()->prepare('SELECT t.*,u.first_name,u.last_name,u.email,u.alternate_email,d.name AS department_name,d.email AS department_email,d.prevent_client_closure AS department_prevent_client_closure,sp.name AS service_name,so.requested_domain FROM help_tickets t INNER JOIN users u ON u.id=t.user_id LEFT JOIN support_departments d ON d.id=t.department_id LEFT JOIN service_orders so ON so.id=t.service_order_id LEFT JOIN service_plans sp ON sp.id=so.service_plan_id WHERE t.id=? AND t.user_id=? LIMIT 1');
    $statement->execute([$ticketId, $userId]);
    return $statement->fetch() ?: null;
}

function hudson_ticket_for_admin(int $ticketId): ?array
{
    $statement = hudson_database()->prepare('SELECT t.*,u.first_name,u.last_name,u.email,u.alternate_email,d.name AS department_name,d.email AS department_email,sp.name AS service_name,so.requested_domain,a.first_name AS assigned_first_name,a.last_name AS assigned_last_name FROM help_tickets t INNER JOIN users u ON u.id=t.user_id LEFT JOIN support_departments d ON d.id=t.department_id LEFT JOIN service_orders so ON so.id=t.service_order_id LEFT JOIN service_plans sp ON sp.id=so.service_plan_id LEFT JOIN users a ON a.id=t.assigned_admin_id WHERE t.id=? LIMIT 1');
    $statement->execute([$ticketId]);
    return $statement->fetch() ?: null;
}

function hudson_ticket_replies(int $ticketId): array
{
    $statement = hudson_database()->prepare('SELECT r.*,u.first_name,u.last_name FROM help_ticket_replies r LEFT JOIN users u ON u.id=r.user_id WHERE r.ticket_id=? AND r.deleted_at IS NULL ORDER BY r.created_at,r.id');
    $statement->execute([$ticketId]);
    return $statement->fetchAll();
}

function hudson_add_ticket_reply(array $ticket, array $author, string $message, bool $adminReply, bool $isNote = false): int
{
    $message = trim($message);
    if ($message === '' || hudson_text_length($message) > 10000) {
        throw new InvalidArgumentException('Enter a reply of 10,000 characters or fewer.');
    }
    $role = $adminReply ? 'admin' : 'customer';
    $database = hudson_database();
    $database->beginTransaction();
    try {
        $database->prepare('INSERT INTO help_ticket_replies(ticket_id,user_id,author_role,is_note,message)VALUES(?,?,?,?,?)')->execute([(int)$ticket['id'],(int)$author['id'],$role,$isNote?1:0,$message]);
        $replyId=(int)$database->lastInsertId();
        if (!$isNote) {
            $status=$adminReply?'answered':'customer_reply';
            $database->prepare('UPDATE help_tickets SET status=?,last_reply_by=?,first_staff_reply_at=CASE WHEN ?=\'admin\' THEN COALESCE(first_staff_reply_at,NOW()) ELSE first_staff_reply_at END,closed_at=NULL,updated_at=NOW() WHERE id=?')->execute([$status,$role,$role,(int)$ticket['id']]);
        } else {
            $database->prepare('UPDATE help_tickets SET updated_at=NOW() WHERE id=?')->execute([(int)$ticket['id']]);
        }
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) $database->rollBack();
        throw $exception;
    }
    if ($isNote) {
        $database->prepare('INSERT INTO support_ticket_notes_log(ticket_id,admin_id,action)VALUES(?,?,\'note_added\')')->execute([(int)$ticket['id'],(int)$author['id']]);
    } elseif ($adminReply) {
        hudson_send_ticket_email((string) $ticket['email'], 'Reply to help ticket #' . $ticket['id'], 'There is a new reply to your help ticket.', (int) $ticket['id'], false);
    } else {
        $adminEmail = hudson_support_admin_email();
        if ($adminEmail !== '') hudson_send_ticket_email($adminEmail, 'Customer reply to help ticket #' . $ticket['id'], $author['first_name'] . ' ' . $author['last_name'] . ' replied to a help ticket.', (int) $ticket['id'], true);
    }
    return $replyId;
}

function hudson_support_update_ticket(array $ticket, array $input, int $adminId): void
{
    $status=(string)($input['status']??$ticket['status']);$priority=(string)($input['priority']??$ticket['priority']);$departmentId=(int)($input['department_id']??$ticket['department_id']);$assigned=(int)($input['assigned_admin_id']??0);$service=(int)($input['service_order_id']??0);
    if(!isset(hudson_support_statuses()[$status]))throw new InvalidArgumentException('Choose a valid status.');
    if(!isset(hudson_support_priorities()[$priority]))throw new InvalidArgumentException('Choose a valid priority.');
    if(!hudson_support_department($departmentId,false))throw new InvalidArgumentException('Choose a valid department.');
    if($assigned>0){$q=hudson_database()->prepare("SELECT id FROM users WHERE id=? AND role='admin' AND status='active'");$q->execute([$assigned]);if(!$q->fetchColumn())throw new InvalidArgumentException('Choose an active staff member.');}
    if($service>0){$q=hudson_database()->prepare('SELECT id FROM service_orders WHERE id=? AND user_id=?');$q->execute([$service,(int)$ticket['user_id']]);if(!$q->fetchColumn())throw new InvalidArgumentException('Choose a service owned by this customer.');}
    $closed=$status==='closed'?date('Y-m-d H:i:s'):null;
    hudson_database()->prepare('UPDATE help_tickets SET department_id=?,category=(SELECT name FROM support_departments WHERE id=?),priority=?,assigned_admin_id=?,service_order_id=?,status=?,pinned=?,prevent_client_closure=?,closed_at=?,updated_at=NOW() WHERE id=?')->execute([$departmentId,$departmentId,$priority,$assigned?:null,$service?:null,$status,isset($input['pinned'])?1:0,isset($input['prevent_client_closure'])?1:0,$closed,(int)$ticket['id']]);
    hudson_database()->prepare('INSERT INTO support_ticket_notes_log(ticket_id,admin_id,action,details_json)VALUES(?,?,\'ticket_updated\',?)')->execute([(int)$ticket['id'],$adminId,json_encode(['status'=>$status,'priority'=>$priority,'department_id'=>$departmentId,'assigned_admin_id'=>$assigned?:null,'service_order_id'=>$service?:null],JSON_THROW_ON_ERROR)]);
}

function hudson_send_ticket_email(string $recipient, string $subject, string $intro, int $ticketId, bool $adminLink): bool
{
    // The [Ticket#1] tag lets an email reply find its ticket again.
    $subject = '[Ticket#' . $ticketId . '] ' . preg_replace('/^\[Ticket#\d+\]\s*/', '', $subject);
    $url = hudson_site_url($adminLink ? hudson_admin_url(['view' => 'ticket', 'id' => $ticketId]) : 'account/?view=ticket&id=' . $ticketId);
    $statement = hudson_database()->prepare('SELECT d.email FROM help_tickets t INNER JOIN support_departments d ON d.id=t.department_id WHERE t.id=?');
    $statement->execute([$ticketId]);
    $department = (string) $statement->fetchColumn();
    return hudson_mail($recipient, $subject, $intro . "\n\nOpen the ticket:\n" . $url . "\n", hudson_mail_html('Help Center', '<p>' . hudson_escape($intro) . '</p>', 'Open ticket', $url), filter_var($department, FILTER_VALIDATE_EMAIL) ? ['reply_to' => $department] : []);
}
