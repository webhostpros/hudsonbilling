<?php
declare(strict_types=1);

function hudson_session_start(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    session_name('hudsonbilling_session');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function hudson_csrf_token(): string
{
    hudson_session_start();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return (string) $_SESSION['csrf_token'];
}

function hudson_csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' . hudson_escape(hudson_csrf_token()) . '">';
}

function hudson_verify_csrf(): bool
{
    hudson_session_start();
    $provided = (string) ($_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    return $provided !== '' && isset($_SESSION['csrf_token']) && hash_equals((string) $_SESSION['csrf_token'], $provided);
}

function hudson_current_user(): ?array
{
    hudson_session_start();
    $id = (int) ($_SESSION['user_id'] ?? 0);
    if ($id < 1) {
        return null;
    }

    try {
        $statement = hudson_database()->prepare('SELECT * FROM users WHERE id = ? LIMIT 1');
        $statement->execute([$id]);
        $user = $statement->fetch();
        $adminId = (int) ($_SESSION['admin_user_id'] ?? 0);
        $adminOverride = false;
        if ($user && $adminId > 0) {
            $adminStatement = hudson_database()->prepare("SELECT id FROM users WHERE id = ? AND role = 'admin' AND status = 'active' LIMIT 1");
            $adminStatement->execute([$adminId]);
            $adminOverride = (bool) $adminStatement->fetchColumn();
        }
        $portalCustomer = $user && $user['role'] === 'customer' && in_array((string) $user['status'], ['pending', 'cancelled'], true);
        if (!$user || ($user['status'] !== 'active' && !$portalCustomer && !$adminOverride)) {
            hudson_logout();
            return null;
        }
        return $user;
    } catch (Throwable $exception) {
        return null;
    }
}

function hudson_is_impersonating(): bool
{
    hudson_session_start();
    return (int) ($_SESSION['admin_user_id'] ?? 0) > 0;
}

function hudson_impersonating_admin(): ?array
{
    hudson_session_start();
    $adminId = (int) ($_SESSION['admin_user_id'] ?? 0);
    if ($adminId < 1) return null;
    try {
        $statement = hudson_database()->prepare("SELECT * FROM users WHERE id = ? AND role = 'admin' AND status = 'active' LIMIT 1");
        $statement->execute([$adminId]);
        return $statement->fetch() ?: null;
    } catch (Throwable $exception) {
        return null;
    }
}

function hudson_start_impersonation(array $admin, int $customerId): bool
{
    if (($admin['role'] ?? '') !== 'admin') return false;
    $statement = hudson_database()->prepare("SELECT id FROM users WHERE id = ? AND role = 'customer' LIMIT 1");
    $statement->execute([$customerId]);
    if (!$statement->fetchColumn()) return false;
    hudson_session_start();
    $_SESSION['admin_user_id'] = (int) $admin['id'];
    $_SESSION['user_id'] = $customerId;
    return true;
}

function hudson_stop_impersonation(): bool
{
    $admin = hudson_impersonating_admin();
    if (!$admin) return false;
    $_SESSION['user_id'] = (int) $admin['id'];
    unset($_SESSION['admin_user_id']);
    return true;
}

function hudson_login(string $email, string $password, bool $adminOnly = false): bool
{
    $attemptKey = ($adminOnly ? 'admin:' : 'customer:') . strtolower(trim($email));
    if (!hudson_login_allowed($attemptKey)) {
        return false;
    }

    $statement = hudson_database()->prepare('SELECT * FROM users WHERE email = ? LIMIT 1');
    $statement->execute([strtolower(trim($email))]);
    $user = $statement->fetch();

    $allowedStatuses = $adminOnly ? ['active'] : ['active', 'pending', 'cancelled'];
    if (!$user || !in_array((string) $user['status'], $allowedStatuses, true) || !password_verify($password, $user['password_hash'])) {
        hudson_record_login_failure($attemptKey);
        return false;
    }
    if ($adminOnly && $user['role'] !== 'admin') {
        hudson_record_login_failure($attemptKey);
        return false;
    }

    hudson_session_start();
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int) $user['id'];
    hudson_database()->prepare('DELETE FROM login_attempts WHERE attempt_key = ? AND ip_address = ?')->execute([hash('sha256', $attemptKey), (string) ($_SERVER['REMOTE_ADDR'] ?? '')]);
    hudson_database()->prepare('UPDATE users SET last_login_at = NOW() WHERE id = ?')->execute([(int) $user['id']]);
    return true;
}

/* Failed attempts are stored in the database, so clearing cookies does not reset the limit. */
function hudson_login_allowed(string $key): bool
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    $statement = hudson_database()->prepare('SELECT SUM(attempt_key = ? AND ip_address = ?) AS same_pair, SUM(attempt_key = ?) AS same_key, SUM(ip_address = ?) AS same_ip FROM login_attempts WHERE attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE) AND (attempt_key = ? OR ip_address = ?)');
    $hash = hash('sha256', $key);
    $statement->execute([$hash, $ip, $hash, $ip, $hash, $ip]);
    $counts = $statement->fetch() ?: [];
    return (int) ($counts['same_pair'] ?? 0) < 5 && (int) ($counts['same_key'] ?? 0) < 30 && (int) ($counts['same_ip'] ?? 0) < 50;
}

function hudson_record_login_failure(string $key): void
{
    hudson_database()->prepare('INSERT INTO login_attempts (attempt_key, ip_address) VALUES (?, ?)')->execute([hash('sha256', $key), (string) ($_SERVER['REMOTE_ADDR'] ?? '')]);
    if (random_int(1, 50) === 1) hudson_database()->exec('DELETE FROM login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
}

function hudson_logout(): void
{
    hudson_session_start();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'] ?? '', (bool) $params['secure'], (bool) $params['httponly']);
    }
    session_destroy();
}

function hudson_create_user(array $input, string $role = 'customer'): int
{
    $requestedStatus = (string) ($input['status'] ?? 'active');
    $status = in_array($requestedStatus, ['active', 'pending', 'cancelled', 'fraud'], true) ? $requestedStatus : 'active';
    $statement = hudson_database()->prepare(
        'INSERT INTO users (role, status, first_name, last_name, company, email, phone, support_pin, referral_source, password_hash, admin_notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $statement->execute([
        $role === 'admin' ? 'admin' : 'customer',
        $status,
        trim((string) ($input['first_name'] ?? '')),
        trim((string) ($input['last_name'] ?? '')),
        trim((string) ($input['company'] ?? '')) ?: null,
        strtolower(trim((string) ($input['email'] ?? ''))),
        hudson_phone_for_storage((string) ($input['phone'] ?? ''), (string) ($input['country_code'] ?? 'US')),
        hudson_valid_support_pin((string) ($input['support_pin'] ?? '')),
        hudson_valid_referral_source((string) ($input['referral_source'] ?? '')),
        password_hash((string) ($input['password'] ?? ''), PASSWORD_DEFAULT),
        trim((string) ($input['admin_notes'] ?? '')) ?: null,
    ]);
    $userId = (int) hudson_database()->lastInsertId();
    if ($role !== 'admin') {
        hudson_database()->exec('INSERT INTO customer_number_sequence VALUES ()');
        hudson_database()->prepare('UPDATE users SET customer_number = ? WHERE id = ?')->execute([(int) hudson_database()->lastInsertId(), $userId]);
    }
    return $userId;
}

function hudson_email_is_verified(array $user): bool
{
    return !empty($user['email_verified_at']);
}

function hudson_send_email_verification(int $userId): bool
{
    $statement = hudson_database()->prepare('SELECT id, first_name, email FROM users WHERE id = ? LIMIT 1');
    $statement->execute([$userId]);
    $user = $statement->fetch();
    if (!$user || !filter_var((string) $user['email'], FILTER_VALIDATE_EMAIL)) return false;

    $token = bin2hex(random_bytes(32));
    $tokenHash = hash('sha256', $token);
    $database = hudson_database();
    $database->beginTransaction();
    try {
        $database->prepare('DELETE FROM email_verification_tokens WHERE user_id = ? OR expires_at < NOW()')->execute([$userId]);
        $database->prepare('INSERT INTO email_verification_tokens (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 24 HOUR))')->execute([$userId, $tokenHash]);
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) $database->rollBack();
        throw $exception;
    }

    $url = hudson_site_url('account/verify-email.php?token=' . rawurlencode($token));
    $company = hudson_company();
    $html = hudson_mail_html('Verify your email address', '<p>Hi ' . hudson_escape((string) $user['first_name']) . ', please confirm this address for your ' . hudson_escape($company) . ' account.</p>', 'Verify email address', $url);
    $plain = 'Hi ' . (string) $user['first_name'] . ",\n\nPlease confirm this address for your " . $company . " account:\n" . $url . "\n\nThis link expires in 24 hours.\n";
    return hudson_mail((string) $user['email'], 'Verify your email address', $plain, $html);
}

/* Always behaves the same for known and unknown addresses so it cannot be used to look up customers. */
function hudson_send_password_reset(string $email): void
{
    $email = strtolower(trim($email));
    $key = 'reset:' . $email;
    if (!hudson_login_allowed($key)) return;
    hudson_record_login_failure($key);
    $statement = hudson_database()->prepare("SELECT id, first_name, email FROM users WHERE email = ? AND status IN ('active','pending','cancelled') LIMIT 1");
    $statement->execute([$email]);
    $user = $statement->fetch();
    if (!$user) return;
    $token = bin2hex(random_bytes(32));
    hudson_database()->prepare('DELETE FROM password_reset_tokens WHERE user_id = ? OR expires_at < NOW()')->execute([(int) $user['id']]);
    hudson_database()->prepare('INSERT INTO password_reset_tokens (user_id, token_hash, expires_at) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL 1 HOUR))')->execute([(int) $user['id'], hash('sha256', $token)]);
    $url = hudson_site_url('account/reset-password.php?token=' . $token);
    $html = hudson_mail_html('Choose a new password', '<p>Hi ' . hudson_escape((string) $user['first_name']) . ', use the button below to choose a new password. If you did not ask for this, you can ignore this email.</p>', 'Choose a new password', $url);
    hudson_mail((string) $user['email'], 'Choose a new password', 'Hi ' . $user['first_name'] . ",\n\nOpen this address to choose a new password:\n" . $url . "\n\nThe link expires in one hour. If you did not ask for this, you can ignore this email.\n", $html);
}

function hudson_password_reset_user(string $token): ?int
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $statement = hudson_database()->prepare('SELECT user_id FROM password_reset_tokens WHERE token_hash = ? AND expires_at >= NOW() LIMIT 1');
    $statement->execute([hash('sha256', $token)]);
    return (int) ($statement->fetchColumn() ?: 0) ?: null;
}

function hudson_password_reset(string $token, string $password): bool
{
    $userId = hudson_password_reset_user($token);
    if (!$userId || strlen($password) < 10) return false;
    $delete = hudson_database()->prepare('DELETE FROM password_reset_tokens WHERE token_hash = ?');
    $delete->execute([hash('sha256', $token)]);
    if ($delete->rowCount() !== 1) return false;
    hudson_database()->prepare('UPDATE users SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
    hudson_database()->prepare('DELETE FROM password_reset_tokens WHERE user_id = ?')->execute([$userId]);
    return true;
}

function hudson_verify_email_token(string $token): bool
{
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return false;
    $database = hudson_database();
    $database->beginTransaction();
    try {
        $statement = $database->prepare('SELECT t.user_id FROM email_verification_tokens t JOIN users u ON u.id=t.user_id WHERE t.token_hash = ? AND t.expires_at >= NOW() AND u.status IN ("pending","active") LIMIT 1 FOR UPDATE');
        $statement->execute([hash('sha256', $token)]);
        $userId = (int) ($statement->fetchColumn() ?: 0);
        if ($userId < 1) {
            $database->rollBack();
            return false;
        }
        $database->prepare("UPDATE users SET email_verified_at = NOW() WHERE id = ?")->execute([$userId]);
        $database->prepare('DELETE FROM email_verification_tokens WHERE user_id = ?')->execute([$userId]);
        hudson_verification_enqueue($userId, 'email');
        $database->commit();
        hudson_verification_dispatch($userId);
        hudson_session_start();
        session_regenerate_id(true);
        $_SESSION['user_id'] = $userId;
        // Registration already sets the customer's password.
        return true;
    } catch (Throwable $exception) {
        if ($database->inTransaction()) $database->rollBack();
        throw $exception;
    }
}

function hudson_dismiss_account_task(int $userId, string $taskKey): bool
{
    if (!in_array($taskKey, ['verify_email', 'support_pin'], true)) return false;
    hudson_database()->prepare('INSERT INTO account_task_dismissals (user_id, task_key) VALUES (?, ?) ON DUPLICATE KEY UPDATE dismissed_at = CURRENT_TIMESTAMP')->execute([$userId, $taskKey]);
    return true;
}

function hudson_reset_account_tasks(int $userId): void
{
    hudson_database()->prepare('DELETE FROM account_task_dismissals WHERE user_id = ?')->execute([$userId]);
}

function hudson_account_tasks(array $user): array
{
    $tasks = [];
    if (!hudson_email_is_verified($user)) {
        $tasks['verify_email'] = ['title' => 'Verify your email address', 'copy' => 'Confirm where we should send account updates.', 'icon' => 'fa-envelope-circle-check'];
    }
    if (empty($user['support_pin'])) {
        $tasks['support_pin'] = ['title' => 'Add a PIN for account help', 'copy' => 'Create a four-digit PIN in your profile.', 'icon' => 'fa-key'];
    }

    $statement = hudson_database()->prepare('SELECT task_key FROM account_task_dismissals WHERE user_id = ?');
    $statement->execute([(int) $user['id']]);
    $dismissed = array_fill_keys(array_map('strval', $statement->fetchAll(PDO::FETCH_COLUMN)), true);
    $tasks = array_filter($tasks, static fn (string $key): bool => !isset($dismissed[$key]), ARRAY_FILTER_USE_KEY);
    uksort($tasks, static fn (string $left, string $right): int => (crc32(date('Y-m-d') . $user['id'] . $left) <=> crc32(date('Y-m-d') . $user['id'] . $right)));
    return array_slice($tasks, 0, 3, true);
}

function hudson_validate_user(array $input, bool $passwordRequired = true): array
{
    $errors = [];
    if (trim((string) ($input['first_name'] ?? '')) === '') $errors[] = 'First name is required.';
    if (trim((string) ($input['last_name'] ?? '')) === '') $errors[] = 'Last name is required.';
    if (!filter_var((string) ($input['email'] ?? ''), FILTER_VALIDATE_EMAIL)) $errors[] = 'Enter a valid email address.';
    if ((string) ($input['support_pin'] ?? '') !== '' && !preg_match('/^\d{4}$/', (string) $input['support_pin'])) $errors[] = 'Help PIN must contain exactly four numbers.';
    if ((string) ($input['referral_source'] ?? '') !== '' && hudson_valid_referral_source((string) $input['referral_source']) === null) $errors[] = 'Choose a valid referral source.';
    if ((string) ($input['experience_level'] ?? '') !== '' && hudson_valid_experience_level((string) $input['experience_level']) === null) $errors[] = 'Choose a valid experience level.';
    if ($passwordRequired && strlen((string) ($input['password'] ?? '')) < 10) $errors[] = 'Password must be at least 10 characters.';
    if ($passwordRequired && array_key_exists('password_confirm',$input) && (string) ($input['password'] ?? '') !== (string) $input['password_confirm']) $errors[] = 'Passwords do not match.';
    return $errors;
}

function hudson_referral_sources(): array
{
    return [
        'search_engine' => 'Google or another search engine',
        'friend_or_colleague' => 'Friend or colleague',
        'existing_customer' => 'Existing customer',
        'web_designer' => 'Web designer or developer',
        'ai_service' => 'An AI service',
        'social_media' => 'Social media',
        'youtube_or_podcast' => 'YouTube or podcast',
        'hosting_review' => 'Hosting review or comparison website',
        'online_community' => 'Forum or online community',
        'advertisement' => 'Online advertisement',
        'previous_customer' => 'Previous customer',
        'event_or_networking' => 'Event or networking',
        'other' => 'Other',
    ];
}

function hudson_valid_referral_source(string $source): ?string
{
    $source = trim($source);
    return $source !== '' && isset(hudson_referral_sources()[$source]) ? $source : null;
}

function hudson_experience_levels(): array
{
    return ['new_to_hosting'=>'New to hosting','some_experience'=>'Some experience','experienced'=>'Experienced','dev_level'=>'Dev level'];
}

function hudson_valid_experience_level(string $level): ?string
{
    $level=trim($level);return $level!==''&&isset(hudson_experience_levels()[$level])?$level:null;
}

function hudson_valid_support_pin(string $pin): ?string
{
    $pin = trim($pin);
    return preg_match('/^\d{4}$/', $pin) ? $pin : null;
}

function hudson_profile_photo_url(array $user): string
{
    $photo = ltrim((string) ($user['profile_photo'] ?? ''), '/');
    return $photo !== '' ? hudson_url($photo) : hudson_asset('img/profile.svg');
}

function hudson_profile_photo_position(array $user): array
{
    $x = filter_var($user['profile_photo_x'] ?? 50, FILTER_VALIDATE_INT);
    $y = filter_var($user['profile_photo_y'] ?? 50, FILTER_VALIDATE_INT);

    return [
        max(0, min(100, $x === false ? 50 : $x)),
        max(0, min(100, $y === false ? 50 : $y)),
    ];
}

function hudson_profile_photo_position_style(array $user): string
{
    [$x, $y] = hudson_profile_photo_position($user);
    $shiftX = number_format((50 - $x) * 0.6, 3, '.', '');
    $shiftY = number_format((50 - $y) * 0.6, 3, '.', '');
    return '--profile-shift-x: ' . $shiftX . '%; --profile-shift-y: ' . $shiftY . '%;';
}

function hudson_save_profile_photo(array $file, array $user): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return [(string) ($user['profile_photo'] ?? ''), null];
    }
    if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK) {
        return [null, 'The profile photo could not be uploaded.'];
    }
    if ((int) ($file['size'] ?? 0) > 5 * 1024 * 1024) {
        return [null, 'Profile photos must be 5 MB or smaller.'];
    }

    $temporaryPath = (string) ($file['tmp_name'] ?? '');
    $mime = $temporaryPath !== '' && class_exists('finfo') ? (new finfo(FILEINFO_MIME_TYPE))->file($temporaryPath) : false;
    $extensions = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
    if (!$mime || !isset($extensions[$mime]) || @getimagesize($temporaryPath) === false) {
        return [null, 'Choose a JPG, PNG, or WebP profile photo.'];
    }

    $relativeDirectory = 'uploads/profile-pictures';
    $directory = HUDSON_ROOT . '/' . $relativeDirectory;
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
        return [null, 'The profile photo folder is not writable.'];
    }

    $filename = 'profile-' . (int) $user['id'] . '-' . bin2hex(random_bytes(6)) . '.' . $extensions[$mime];
    $relativePath = $relativeDirectory . '/' . $filename;
    if (!move_uploaded_file($temporaryPath, HUDSON_ROOT . '/' . $relativePath)) {
        return [null, 'The profile photo could not be saved.'];
    }

    return [$relativePath, null];
}

function hudson_delete_replaced_profile_photo(string $oldPhoto, string $newPhoto): void
{
    $oldPhoto = ltrim($oldPhoto, '/');
    $newPhoto = ltrim($newPhoto, '/');
    if ($oldPhoto !== '' && $oldPhoto !== $newPhoto && str_starts_with($oldPhoto, 'uploads/profile-pictures/') && is_file(HUDSON_ROOT . '/' . $oldPhoto)) {
        unlink(HUDSON_ROOT . '/' . $oldPhoto);
    }
}

function hudson_redirect(string $url): never
{
    header('Location: ' . $url, true, 303);
    exit;
}

function hudson_admin_path(): string
{
    return trim((string) (hudson_config('config')['paths']['admin'] ?? 'admin'), '/');
}

function hudson_admin_url(array $query = []): string
{
    $url = '/' . rawurlencode(hudson_admin_path()) . '/';
    return $query ? $url . '?' . http_build_query($query) : $url;
}
