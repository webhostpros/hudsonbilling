<?php
declare(strict_types=1);

/* First-time setup. It answers with "not found" as soon as config/local.php exists. */
define('HUDSON_ROOT', dirname(__DIR__));
if (is_file(HUDSON_ROOT . '/config/local.php')) {
    http_response_code(404);
    exit('HudsonBilling is already installed.');
}
header('Cache-Control: no-store');
header('X-Frame-Options: DENY');

function install_escape(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}

function install_requirements(): array
{
    $checks = ['PHP 8.2 or newer (this server has ' . PHP_VERSION . ')' => PHP_VERSION_ID >= 80200];
    foreach (['pdo_mysql' => 'MySQL support', 'curl' => 'cURL', 'openssl' => 'OpenSSL', 'mbstring' => 'mbstring', 'dom' => 'DOM', 'simplexml' => 'SimpleXML', 'fileinfo' => 'Fileinfo', 'iconv' => 'iconv', 'zip' => 'Zip', 'zlib' => 'zlib'] as $extension => $label) $checks['PHP ' . $label] = extension_loaded($extension);
    $checks['The config folder is writable'] = is_writable(HUDSON_ROOT . '/config');
    $checks['The storage folder is writable'] = is_writable(HUDSON_ROOT . '/storage');
    // Page addresses in the software start at the top of the site.
    $checks['Installed at the top of a domain or subdomain'] = (string) ($_SERVER['SCRIPT_NAME'] ?? '') === '/install/index.php';
    return $checks;
}

function install_run(array $input): array
{
    $text = static fn (string $key): string => trim((string) ($input[$key] ?? ''));
    $adminPath = strtolower($text('admin_path'));
    if (!preg_match('/^[a-z0-9][a-z0-9-]{3,39}$/', $adminPath) || is_dir(HUDSON_ROOT . '/' . $adminPath)) throw new InvalidArgumentException('Choose an admin address of 4 to 40 letters, numbers or dashes that is not already a page.');
    if (strlen((string) ($input['password'] ?? '')) < 10) throw new InvalidArgumentException('The admin password must be at least 10 characters.');
    if ((string) $input['password'] !== (string) ($input['password_confirm'] ?? '')) throw new InvalidArgumentException('The admin passwords do not match.');
    if (!filter_var($text('email'), FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid admin email address.');
    if ($text('first_name') === '' || $text('last_name') === '') throw new InvalidArgumentException('Enter your first and last name.');
    if (!preg_match('/^[A-Za-z0-9._:-]+$/', $text('db_host')) || !preg_match('/^[A-Za-z0-9_$-]+$/', $text('db_name'))) throw new InvalidArgumentException('Check the database host and name.');

    $host = $text('db_host');
    $port = '';
    if (preg_match('/^([^:]+):(\d+)$/', $host, $match)) [$host, $port] = [$match[1], ';port=' . $match[2]];
    try {
        $db = new PDO('mysql:host=' . $host . $port . ';dbname=' . $text('db_name') . ';charset=utf8mb4', $text('db_user'), (string) ($input['db_password'] ?? ''), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    } catch (PDOException $exception) {
        throw new InvalidArgumentException('The database did not accept those details. Check the name, user and password.');
    }
    if ($db->query('SHOW TABLES')->fetchColumn() !== false) throw new InvalidArgumentException('That database already has tables in it. Use a new, empty database.');
    $db = null;

    $config = ['database' => ['host' => $host . $port, 'name' => $text('db_name'), 'username' => $text('db_user'), 'password' => (string) ($input['db_password'] ?? ''), 'charset' => 'utf8mb4'], 'app_key' => bin2hex(random_bytes(32)), 'admin_path' => $adminPath];
    $file = HUDSON_ROOT . '/config/local.php';
    // "x" refuses to replace a file, so two setups can never run over each other.
    $handle = @fopen($file, 'x');
    if (!$handle) throw new RuntimeException('The settings file could not be created in the config folder.');
    chmod($file, 0640);
    fwrite($handle, "<?php\n// Written by the installer. Keep a private copy: app_key unlocks saved passwords and keys.\nreturn " . var_export($config, true) . ";\n");
    fclose($handle);

    $finished = false;
    $db = null;
    $undo = static function () use (&$finished, &$db, $file): void {
        if ($finished) return;
        $finished = true;
        // The database was empty when we started, so everything in it is ours.
        try {
            $db?->exec('SET FOREIGN_KEY_CHECKS=0');
            foreach ($db?->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) ?? [] as $table) $db->exec('DROP TABLE `' . $table . '`');
        } catch (Throwable $exception) {
            error_log('HudsonBilling setup cleanup: ' . $exception->getMessage());
        }
        @unlink($file);
    };
    register_shutdown_function($undo);
    try {
        foreach (['settings', 'helpers', 'database', 'mail', 'auth', 'domains', 'updates'] as $name) require_once HUDSON_ROOT . '/app/Support/' . $name . '.php';
        $db = hudson_database();
        hudson_sql_run($db, (string) file_get_contents(HUDSON_ROOT . '/database/schema.sql'));
        hudson_sql_run($db, (string) file_get_contents(HUDSON_ROOT . '/database/seed.sql'));
        if (isset($input['sample_plans'])) hudson_sql_run($db, (string) file_get_contents(HUDSON_ROOT . '/database/sample-plans.sql'));
        // A new database already has every change, so older updates are marked as done.
        foreach (hudson_update_migrations_pending() as $migration) $db->prepare('INSERT INTO schema_migrations(migration)VALUES(?)')->execute([$migration]);

        $errors = hudson_settings_save_group('company', ['company_name' => $text('company_name'), 'site_url' => $text('site_url'), 'support_email' => $text('support_email'), 'timezone' => $text('timezone')]);
        if ($errors) throw new InvalidArgumentException(implode(' ', $errors));
        hudson_setting_save('currency', isset(hudson_setting_fields()['currency'][4][$text('currency')]) ? $text('currency') : 'USD');
        $db->prepare("INSERT INTO support_departments(name,slug,description,email,visibility)VALUES('Support','general','Questions about your services.',?,'public')")->execute([$text('support_email')]);
        $adminId = hudson_create_user(['first_name' => $text('first_name'), 'last_name' => $text('last_name'), 'email' => $text('email'), 'password' => (string) $input['password'], 'status' => 'active'], 'admin');
        $db->prepare('UPDATE users SET email_verified_at=NOW() WHERE id=?')->execute([$adminId]);
        $finished = true;
    } catch (Throwable $exception) {
        $undo();
        if (!$exception instanceof InvalidArgumentException) error_log('HudsonBilling setup failed: ' . $exception->getMessage());
        throw $exception instanceof InvalidArgumentException ? $exception : new RuntimeException('Setup could not be finished and was undone, so you can try again. The reason is in the PHP error log.');
    }
    return ['admin' => rtrim($text('site_url'), '/') . '/' . $adminPath . '/', 'site' => rtrim($text('site_url'), '/') . '/'];
}

$requirements = install_requirements();
$ready = !in_array(false, $requirements, true);
$error = '';
$done = null;
if ($ready && $_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $done = install_run($_POST);
    } catch (InvalidArgumentException | RuntimeException $exception) {
        $error = $exception->getMessage();
    }
}
$scheme = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https' ? 'https' : 'http';
$defaults = ['db_host' => 'localhost', 'site_url' => $scheme . '://' . preg_replace('/[^A-Za-z0-9.:-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? '')), 'timezone' => 'America/New_York', 'currency' => 'USD', 'admin_path' => 'admin-' . bin2hex(random_bytes(3))];
$value = static fn (string $key): string => install_escape((string) ($_POST[$key] ?? $defaults[$key] ?? ''));
$field = static function (string $key, string $label, string $type = 'text', string $help = '', string $extra = 'required') use ($value): void {
    echo '<div class="field"><label for="' . $key . '">' . $label . '</label><input id="' . $key . '" name="' . $key . '" type="' . $type . '" ' . ($type === 'password' ? 'autocomplete="new-password"' : 'value="' . $value($key) . '"') . ' ' . $extra . '>' . ($help !== '' ? '<small>' . $help . '</small>' : '') . '</div>';
};
$php = is_executable(PHP_BINDIR . '/php') ? PHP_BINDIR . '/php' : 'php';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow">
<title>Set up HudsonBilling</title>
<link rel="icon" type="image/svg+xml" href="/assets/img/icon.svg">
<link rel="stylesheet" href="/assets/css/checkbox/checkbox.css">
<style>
*{box-sizing:border-box}
body{margin:0;background:#17252a;color:#f4f1ea;font:16px/1.6 'Space Grotesk',system-ui,sans-serif}
main{width:min(680px,100% - 32px);margin:56px auto}
h1{margin:0 0 8px;font-size:2.2rem;line-height:1.15}h2{margin:0 0 16px;font-size:1.25rem}
p{margin:0 0 16px}a{color:#fa8705}
section{margin:16px 0;padding:28px;border-radius:16px;background:#20343a}
.field{margin:0 0 18px}.field label{display:block;margin-bottom:6px;font-weight:600}
input:not([type=checkbox]),select{width:100%;height:56px;padding:0 16px;border:0;border-radius:12px;background:#2c444b;color:inherit;font:inherit}
input:not([type=checkbox]):focus,select:focus{outline:3px solid #fa8705}
small{display:block;margin-top:6px;color:#b9c8c8}
.pair{display:grid;grid-template-columns:1fr 1fr;gap:0 16px}
button{height:56px;padding:0 28px;border:0;border-radius:12px;background:#fa8705;color:#17252a;font:inherit;font-weight:700;cursor:pointer}
.message{padding:16px;border-radius:12px;background:#5b2b26}
.check{display:flex;align-items:center;gap:8px;cursor:pointer}
code{display:block;margin:0 0 12px;padding:14px;border-radius:10px;background:#2c444b;overflow-wrap:anywhere}
ul{margin:0;padding-left:20px}
@media(max-width:560px){.pair{grid-template-columns:1fr}}
</style>
</head>
<body><main>
<?php if ($done): ?>
  <h1>HudsonBilling is ready</h1><p>Sign in with the email and password you just chose.</p>
  <section><h2>Your admin area</h2><code><?= install_escape($done['admin']) ?></code><p>Save this address. It is not linked from your site.</p><a href="<?= install_escape($done['admin']) ?>">Open the admin area</a></section>
  <section><h2>One last step</h2><p>Add these two lines to your hosting account's cron jobs. They send renewal invoices and look for updates.</p><code>15 2 * * * <?= install_escape($php . ' ' . HUDSON_ROOT) ?>/cron/nightly.php &gt;/dev/null 2&gt;&amp;1</code><code>*/15 * * * * <?= install_escape($php . ' ' . HUDSON_ROOT) ?>/cron/monitors.php &gt;/dev/null 2&gt;&amp;1</code><p>Then open Settings in the admin area to add PayPal and your logo.</p></section>
<?php elseif (!$ready): ?>
  <h1>Almost ready to set up</h1><p>Your server needs a few things first. Fix these, then reload this page.</p>
  <section><ul><?php foreach ($requirements as $label => $passed) if (!$passed): ?><li><?= install_escape($label) ?></li><?php endif ?></ul></section>
<?php else: ?>
  <h1>Set up HudsonBilling</h1><p>You need an empty MySQL or MariaDB database. This takes about a minute.</p>
  <?php if ($error !== ''): ?><p class="message"><?= install_escape($error) ?></p><?php endif ?>
  <p class="message" id="private-warning" hidden>Your web server is showing private files to visitors. Turn on .htaccess support, or add the lines from nginx.conf.example, then reload this page.</p>
  <p class="message" id="rewrite-warning" hidden>Your web server is not using the address rules, so the admin area would not open. Turn on mod_rewrite for Apache, or add the lines from nginx.conf.example, then reload this page.</p>
  <form method="post" id="setup">
    <section><h2>Database</h2><div class="pair"><?php $field('db_name', 'Database name'); $field('db_host', 'Host'); $field('db_user', 'User'); $field('db_password', 'Password', 'password'); ?></div></section>
    <section><h2>Your company</h2><?php $field('company_name', 'Company name'); $field('site_url', 'Address of this billing site', 'url'); $field('support_email', 'Support email', 'email', 'Customers see this address and all email is sent from it.'); ?>
      <div class="pair"><div class="field"><label for="timezone">Time zone</label><select id="timezone" name="timezone"><?php foreach (DateTimeZone::listIdentifiers() as $zone): ?><option<?= $value('timezone') === $zone ? ' selected' : '' ?>><?= $zone ?></option><?php endforeach ?></select></div>
      <div class="field"><label for="currency">Currency</label><select id="currency" name="currency"><?php foreach (['USD' => 'US dollar', 'EUR' => 'Euro', 'GBP' => 'British pound', 'CAD' => 'Canadian dollar', 'AUD' => 'Australian dollar', 'NZD' => 'New Zealand dollar'] as $code => $label): ?><option value="<?= $code ?>"<?= $value('currency') === $code ? ' selected' : '' ?>><?= $label ?></option><?php endforeach ?></select></div></div>
      <label class="check"><input type="checkbox" name="sample_plans" value="1" <?= $_SERVER['REQUEST_METHOD'] !== 'POST' || isset($_POST['sample_plans']) ? 'checked' : '' ?>><span>Add sample plans I can edit</span></label></section>
    <section><h2>Your admin account</h2><div class="pair"><?php $field('first_name', 'First name'); $field('last_name', 'Last name'); ?></div><?php $field('email', 'Email', 'email'); ?><div class="pair"><?php $field('password', 'Password', 'password', 'At least 10 characters.', 'minlength="10" required'); $field('password_confirm', 'Confirm password', 'password', '', 'minlength="10" required'); ?></div><?php $field('admin_path', 'Private admin address', 'text', 'The part after your domain, such as example.com/<strong>' . $value('admin_path') . '</strong>'); ?></section>
    <button type="submit">Install</button>
  </form>
  <script>
  fetch('/storage/check.txt',{cache:'no-store'}).then(async reply=>{if(reply.ok&&(await reply.text()).includes('must not be reachable')){document.getElementById('private-warning').hidden=false;document.querySelector('#setup button').disabled=true}}).catch(()=>{});
  // Before setup, any admin-style address leads back here. A 404 means the address rules are off.
  fetch('/setup-check/',{cache:'no-store'}).then(reply=>{if(reply.status===404){document.getElementById('rewrite-warning').hidden=false;document.querySelector('#setup button').disabled=true}}).catch(()=>{});
  document.getElementById('setup').addEventListener('submit',event=>{const button=event.target.querySelector('button');button.disabled=true;button.textContent='Installing, please wait'});
  </script>
<?php endif ?>
</main></body></html>
