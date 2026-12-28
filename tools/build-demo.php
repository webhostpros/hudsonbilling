<?php
declare(strict_types=1);

/*
 * Builds the public demo from this copy of HudsonBilling.
 *
 *   php tools/build-demo.php OUTPUT_FOLDER /path/on/the/server/to/private
 *
 * OUTPUT_FOLDER/public goes into the website folder. OUTPUT_FOLDER/private goes to the given path, outside it.
 * Everything that could reach another service, send mail or accept a file is swapped for a stand-in from
 * tools/demo/demo.php, and the build stops if any such call is left.
 */
if (PHP_SAPI !== 'cli') exit;
$root = dirname(__DIR__);
[$out, $private] = [rtrim((string) ($argv[1] ?? ''), '/'), rtrim((string) ($argv[2] ?? ''), '/')];
if ($out === '' || !str_starts_with($private, '/') || is_dir($out)) exit("Give a new output folder and the private path on the server.\n");

const STAND_INS = ['curl_init', 'curl_setopt', 'curl_setopt_array', 'curl_exec', 'curl_getinfo', 'curl_error', 'curl_close', 'mail', 'move_uploaded_file'];
const NEVER = ['curl_errno', 'curl_multi_init', 'curl_multi_exec', 'fsockopen', 'pfsockopen', 'stream_socket_client', 'socket_create', 'exec', 'shell_exec', 'system', 'passthru', 'popen', 'proc_open', 'pcntl_exec', 'dns_get_record', 'gethostbyname', 'get_headers', 'ftp_connect', 'mb_send_mail', 'eval'];
const REPLACED = ['hudson_domain_registrar', 'hudson_run_monitors'];

function demo_php(string $code, string $private): string
{
    $code = preg_replace("/(?:dirname\(__DIR__(?:,\s*\d)?\)|__DIR__)\s*\.\s*'\/app\/bootstrap\.php'/", "'" . $private . "/app/bootstrap.php'", $code);
    $code = str_replace('https://www.paypal.com/web-sdk/v6/core', '/assets/js/demo-paypal.js', $code);
    $result = '';
    $before = '';
    $tokens = token_get_all($code);
    foreach ($tokens as $index => $token) {
        [$type, $text] = is_array($token) ? $token : [0, $token];
        $name = strtolower(ltrim($text, '\\'));
        if (in_array($type, [T_STRING, T_NAME_FULLY_QUALIFIED], true) && !in_array($before, ['->', '?->', '::'], true)) {
            if ($before === 'function' && in_array($name, REPLACED, true)) $text .= '_live';
            elseif ($before !== 'function' && in_array($name, STAND_INS, true)) {
                for ($next = $index + 1; is_array($tokens[$next] ?? null) && $tokens[$next][0] === T_WHITESPACE; $next++);
                if (($tokens[$next] ?? '') === '(') $text = '\\hudson_demo_' . $name;
            }
        }
        if ($type !== T_WHITESPACE) $before = strtolower($text);
        $result .= $text;
    }
    return $result;
}

exec('git -C ' . escapeshellarg($root) . ' ls-files', $files);
$put = static function (string $path, string $data) use ($out): void {
    if (!is_dir(dirname($out . '/' . $path))) mkdir(dirname($out . '/' . $path), 0750, true);
    file_put_contents($out . '/' . $path, $data);
};
foreach ($files as $file) {
    // Setup, updates by cron, and server rule files have no place in the demo.
    if (preg_match('#^(?:tools|install|cron|storage)/|(?:^|/)\.|^(?:README\.md|LICENSE|nginx\.conf\.example)$|^api/v1/(?:paypal/webhook|twilio)/#', $file)) continue;
    $data = (string) file_get_contents($root . '/' . $file);
    if (str_ends_with($file, '.php')) $data = demo_php($data, $private);
    if ($file === 'app/bootstrap.php') {
        $line = 'date_default_timezone_set(hudson_timezone());';
        if (substr_count($data, $line) !== 1) exit("app/bootstrap.php has changed. Check where the demo starts.\n");
        $data = str_replace($line, "require_once HUDSON_ROOT . '/app/Support/demo.php';\nhudson_demo_start();\n" . $line, $data);
    }
    if ($file === 'app/Views/partials/head.php') {
        $data = preg_replace('/(<body [^\n]*>)\s*$/', "$1\n<?php hudson_demo_bar() ?>\n", $data, 1, $count);
        if ($count !== 1) exit("The page header has changed. Check where the demo bar goes.\n");
        $data = str_replace("<link rel=\"stylesheet\" href=\"<?= hudson_asset('css/billing.css') ?>\">", "<link rel=\"stylesheet\" href=\"<?= hudson_asset('css/billing.css') ?>\">\n  <link rel=\"stylesheet\" href=\"<?= hudson_asset('css/demo.css') ?>\">", $data);
    }
    $inside = (bool) preg_match('#^(?:app|config|database)/|^VERSION$#', $file);
    if ($file === 'index.php') $put('public/home.php', $data);
    else $put(($inside ? 'private/' : 'public/') . $file, $data);
    // The app looks up file dates here to refresh cached styles.
    if (str_starts_with($file, 'assets/')) $put('private/' . $file, $data);
}
$demo = __DIR__ . '/demo/';
$put('private/app/Support/demo.php', (string) file_get_contents($demo . 'demo.php'));
$put('private/app/Support/demo_seed.php', (string) file_get_contents($demo . 'seed.php'));
$put('public/index.php', str_replace('PRIVATE_PATH', $private, (string) file_get_contents($demo . 'index.php')));
foreach (['css/demo.css', 'js/demo-paypal.js'] as $asset) foreach (['public/assets/', 'private/assets/'] as $side) $put($side . $asset, (string) file_get_contents($demo . basename($asset)));

$left = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($out, FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() !== 'php') continue;
    $before = '';
    foreach (token_get_all((string) file_get_contents((string) $file)) as $token) {
        [$type, $text] = is_array($token) ? $token : [0, $token];
        $name = strtolower(ltrim($text, '\\'));
        $call = in_array($type, [T_STRING, T_NAME_FULLY_QUALIFIED], true) && !in_array($before, ['->', '?->', '::', 'function'], true);
        if ($type === T_EVAL || $text === '`' || ($call && in_array($name, [...STAND_INS, ...NEVER], true))) $left[] = $file . ': ' . $text;
        if ($type !== T_WHITESPACE) $before = strtolower($text);
    }
}
if ($left) exit("The demo was NOT built safely. Still calling out:\n" . implode("\n", $left) . "\n");
echo 'Demo of ' . trim((string) file_get_contents($root . '/VERSION')) . " built. No outside calls are left.\n";
