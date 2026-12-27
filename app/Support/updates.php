<?php
declare(strict_types=1);

/*
 * Free updates. A release is a zip plus a small release.json file:
 * {"version":"1.1.0","php":"8.2","date":"2027-01-15","notes":["..."],"url":"https://...zip","sha256":"..."}
 * Every update makes a full backup first and puts it back if anything fails.
 */
const HUDSON_UPDATE_ADDRESS = 'https://github.com/webhostpros/hudsonbilling/releases/latest/download/release.json';

function hudson_update_address(): string
{
    return hudson_setting('update_url') ?: HUDSON_UPDATE_ADDRESS;
}

/* Updates may only come over HTTPS. Plain HTTP is accepted from this computer for testing. */
function hudson_update_url_allowed(string $url): bool
{
    $parts = parse_url($url);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    return $scheme === 'https' || ($scheme === 'http' && in_array($parts['host'] ?? '', ['127.0.0.1', 'localhost'], true));
}

function hudson_update_download(string $url, ?string $saveTo = null): string
{
    if (!hudson_update_url_allowed($url)) throw new RuntimeException('The update address must start with https://');
    $file = $saveTo !== null ? fopen($saveTo, 'wb') : null;
    if ($saveTo !== null && !$file) throw new RuntimeException('The update could not be saved. Check the permissions of the storage folder.');
    $body = '';
    $size = 0;
    $curl = curl_init($url);
    curl_setopt_array($curl, [
        CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => $file ? 300 : 15,
        CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, CURLOPT_USERAGENT => 'HudsonBilling',
        CURLOPT_WRITEFUNCTION => static function ($curl, string $chunk) use (&$body, &$size, $file): int {
            $size += strlen($chunk);
            if ($size > ($file ? 100 * 1024 * 1024 : 262144)) return 0;
            if ($file) return (int) fwrite($file, $chunk);
            $body .= $chunk;
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($curl);
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    if ($file) fclose($file);
    if ($status === 404) throw new RuntimeException('No release has been published at the update address yet.');
    if ($ok === false || $status !== 200) throw new RuntimeException('The update server could not be reached. Please try again later.');
    return $body;
}

/* The newest published release, or null when it has not been checked yet. The nightly job checks once a day. */
function hudson_update_check(bool $refresh = false): ?array
{
    $cache = hudson_storage_path('updates') . '/latest.json';
    if (!$refresh) {
        $saved = is_file($cache) ? json_decode((string) file_get_contents($cache), true) : null;
        return is_array($saved) ? $saved : null;
    }
    $release = json_decode(hudson_update_download(hudson_update_address()), true);
    if (!is_array($release) || !preg_match('/^\d+\.\d+\.\d+$/', (string) ($release['version'] ?? '')) || !preg_match('/^[a-f0-9]{64}$/', (string) ($release['sha256'] ?? '')) || !hudson_update_url_allowed((string) ($release['url'] ?? ''))) {
        throw new RuntimeException('The update server sent an answer this version does not understand.');
    }
    $release = [
        'version' => (string) $release['version'], 'php' => (string) ($release['php'] ?? '8.2'), 'date' => (string) ($release['date'] ?? ''),
        'notes' => array_slice(array_map('strval', (array) ($release['notes'] ?? [])), 0, 50), 'url' => (string) $release['url'], 'sha256' => (string) $release['sha256'],
    ];
    hudson_update_folder(dirname($cache));
    file_put_contents($cache, json_encode($release, JSON_UNESCAPED_SLASHES), LOCK_EX);
    return $release;
}

function hudson_update_available(): ?array
{
    $release = hudson_update_check();
    return $release && version_compare($release['version'], HUDSON_BILLING_VERSION, '>') ? $release : null;
}

function hudson_update_folder(string $path): void
{
    if (!is_dir($path) && !@mkdir($path, 0750, true) && !is_dir($path)) throw new RuntimeException('The storage folder is not writable, so updates cannot be installed from here.');
}

/* Files that belong to a release, as listed in its package-files.txt. */
function hudson_update_file_list(string $root): array
{
    $files = [];
    foreach (file($root . '/package-files.txt', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $path = trim($line);
        if ($path === '') continue;
        // Never let a package reach outside the site or touch your settings and stored files.
        if (!preg_match('#^[A-Za-z0-9._-][A-Za-z0-9._/-]*$#', $path) || preg_match('#(^|/)\.\.?(/|$)#', $path) || $path === 'config/local.php' || (str_starts_with($path, 'storage/') && !in_array($path, ['storage/.htaccess', 'storage/check.txt'], true))) {
            throw new RuntimeException('The update contains an unexpected file and was not installed.');
        }
        $files[] = $path;
    }
    if (!$files) throw new RuntimeException('The update package is incomplete and was not installed.');
    return $files;
}

function hudson_update_migrations_pending(): array
{
    $names = array_map('basename', array_merge(glob(HUDSON_ROOT . '/database/migrations/*.sql') ?: [], glob(HUDSON_ROOT . '/database/migrations/*.php') ?: []));
    sort($names, SORT_NATURAL);
    return array_values(array_diff($names, hudson_database()->query('SELECT migration FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN)));
}

function hudson_update_migrate(): int
{
    $db = hudson_database();
    $pending = hudson_update_migrations_pending();
    foreach ($pending as $name) {
        $file = HUDSON_ROOT . '/database/migrations/' . $name;
        if (str_ends_with($name, '.php')) (require $file)($db);
        else hudson_sql_run($db, (string) file_get_contents($file));
        $db->prepare('INSERT INTO schema_migrations(migration)VALUES(?)')->execute([$name]);
    }
    return count($pending);
}

/* Runs a .sql file. Statements must end with a semicolon at the end of a line. */
function hudson_sql_run(PDO $db, string $sql): void
{
    $statement = '';
    foreach (preg_split('/\R/', $sql) ?: [] as $line) {
        if ($statement === '' && (trim($line) === '' || str_starts_with(ltrim($line), '--'))) continue;
        $statement .= $line . "\n";
        if (!str_ends_with(rtrim($line), ';')) continue;
        $db->exec($statement);
        $statement = '';
    }
    if (trim($statement) !== '') $db->exec($statement);
}

/* Writes every table to a compressed .sql file, one statement per line. */
function hudson_database_backup(string $file): void
{
    $db = hudson_database();
    $out = gzopen($file, 'wb6');
    if (!$out) throw new RuntimeException('The database backup could not be written.');
    $write = static function (string $text) use ($out): void {
        if (gzwrite($out, $text) !== strlen($text)) throw new RuntimeException('The database backup could not be written. Check the free disk space.');
    };
    $write("SET FOREIGN_KEY_CHECKS=0;\n");
    foreach ($db->query("SHOW FULL TABLES WHERE Table_type='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $name = '`' . str_replace('`', '``', (string) $table) . '`';
        $create = (string) $db->query('SHOW CREATE TABLE ' . $name)->fetch(PDO::FETCH_NUM)[1];
        $write('DROP TABLE IF EXISTS ' . $name . ";\n" . preg_replace('/\R/', ' ', $create) . ";\n");
        $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
        try {
            $rows = $db->query('SELECT * FROM ' . $name);
            $columns = [];
            for ($index = 0; $index < $rows->columnCount(); $index++) $columns[] = '`' . str_replace('`', '``', $rows->getColumnMeta($index)['name']) . '`';
            while ($row = $rows->fetch(PDO::FETCH_NUM)) {
                // Hex keeps line breaks and binary data intact, so each row stays on one line.
                $values = array_map(static fn ($value): string => $value === null ? 'NULL' : (is_int($value) || is_float($value) ? (string) $value : ($value === '' ? "''" : 'CONVERT(0x' . bin2hex((string) $value) . ' USING utf8mb4)')), $row);
                $write('INSERT INTO ' . $name . '(' . implode(',', $columns) . ')VALUES(' . implode(',', $values) . ");\n");
            }
            $rows->closeCursor();
        } finally {
            $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }
    }
    $write("SET FOREIGN_KEY_CHECKS=1;\n");
    if (!gzclose($out)) throw new RuntimeException('The database backup could not be finished.');
}

function hudson_database_restore(string $file): void
{
    $db = hudson_database();
    $in = gzopen($file, 'rb');
    if (!$in) throw new RuntimeException('The database backup could not be opened.');
    $existing = $db->query("SHOW FULL TABLES WHERE Table_type='BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN);
    $restored = [];
    while (($line = gzgets($in)) !== false) {
        if (trim($line) === '') continue;
        if (preg_match('/^DROP TABLE IF EXISTS `(.+)`;$/', trim($line), $match)) $restored[] = $match[1];
        $db->exec($line);
    }
    gzclose($in);
    // Tables the failed update added were not part of the backup.
    $db->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach (array_diff($existing, $restored) as $table) $db->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', (string) $table) . '`');
    $db->exec('SET FOREIGN_KEY_CHECKS=1');
}

function hudson_update_copy(string $from, string $to): void
{
    hudson_update_folder(dirname($to));
    // Write next to the target, then swap, so a half-copied file is never served.
    $temporary = $to . '.new';
    if (!@copy($from, $temporary) || !@rename($temporary, $to)) {
        @unlink($temporary);
        throw new RuntimeException('A file could not be updated: ' . str_replace(HUDSON_ROOT . '/', '', $to));
    }
    if (function_exists('opcache_invalidate')) @opcache_invalidate($to, true);
}

function hudson_update_remove(string $path): void
{
    if (!is_dir($path) || is_link($path)) {
        @unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $name) if ($name !== '.' && $name !== '..') hudson_update_remove($path . '/' . $name);
    @rmdir($path);
}

function hudson_update_lock()
{
    hudson_update_folder(hudson_storage_path('updates'));
    $lock = fopen(hudson_storage_path('updates') . '/lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException('Another update is already running.');
    return $lock;
}

function hudson_update_install(string $version): string
{
    @set_time_limit(0);
    ignore_user_abort(true);
    $release = hudson_update_check(true);
    if (!$release || $release['version'] !== $version) throw new RuntimeException('A different version is available now. Check the update again.');
    if (version_compare($version, HUDSON_BILLING_VERSION, '<=')) throw new RuntimeException('This version is already installed.');
    if (version_compare(PHP_VERSION, $release['php'], '<')) throw new RuntimeException('Version ' . $version . ' needs PHP ' . $release['php'] . ' or newer. This site runs PHP ' . PHP_VERSION . '.');
    $lock = hudson_update_lock();
    $work = hudson_storage_path('updates') . '/' . $version;
    hudson_update_remove($work);
    hudson_update_folder($work);
    try {
        $zipFile = $work . '/package.zip';
        hudson_update_download($release['url'], $zipFile);
        if (!hash_equals($release['sha256'], (string) hash_file('sha256', $zipFile))) throw new RuntimeException('The download did not match the published release, so nothing was changed.');
        $zip = new ZipArchive();
        if ($zip->open($zipFile) !== true || !$zip->extractTo($work . '/files')) throw new RuntimeException('The update package could not be opened.');
        $zip->close();
        $source = $work . '/files/hudsonbilling';
        $new = hudson_update_file_list($source);
        if (trim((string) @file_get_contents($source . '/VERSION')) !== $version) throw new RuntimeException('The update package is incomplete and was not installed.');
        foreach ($new as $path) {
            if (!is_file($source . '/' . $path) || is_link($source . '/' . $path)) throw new RuntimeException('The update package is incomplete and was not installed.');
            $target = HUDSON_ROOT . '/' . $path;
            for ($folder = dirname($target); !is_dir($folder); $folder = dirname($folder));
            if (is_file($target) ? !is_writable($target) || !is_writable($folder) : !is_writable($folder)) throw new RuntimeException('The site files are not writable, so nothing was changed. Update by hand, or fix the permissions of ' . $path . '.');
        }
        $old = is_file(HUDSON_ROOT . '/package-files.txt') ? hudson_update_file_list(HUDSON_ROOT) : [];
        $backup = hudson_storage_path('backups') . '/' . HUDSON_BILLING_VERSION . '-' . date('Ymd-His');
        hudson_update_folder($backup . '/files');
        $flag = HUDSON_ROOT . '/storage/maintenance.flag';
        file_put_contents($flag, $version);
        try {
            foreach (array_unique([...$old, ...$new]) as $path) if (is_file(HUDSON_ROOT . '/' . $path)) hudson_update_copy(HUDSON_ROOT . '/' . $path, $backup . '/files/' . $path);
            hudson_database_backup($backup . '/database.sql.gz');
            touch($flag);
            file_put_contents($backup . '/backup.json', json_encode(['from' => HUDSON_BILLING_VERSION, 'to' => $version, 'added' => array_values(array_diff($new, $old))]));
            try {
                foreach ($new as $path) hudson_update_copy($source . '/' . $path, HUDSON_ROOT . '/' . $path);
                foreach (array_diff($old, $new) as $path) @unlink(HUDSON_ROOT . '/' . $path);
                hudson_update_migrate();
            } catch (Throwable $exception) {
                error_log('HudsonBilling update to ' . $version . ' failed: ' . $exception->getMessage());
                hudson_update_put_back($backup);
                hudson_database_restore($backup . '/database.sql.gz');
                throw new RuntimeException('The update could not be finished, so version ' . HUDSON_BILLING_VERSION . ' was put back. The reason is in the error log.');
            }
        } finally {
            @unlink($flag);
        }
        if (function_exists('opcache_reset')) @opcache_reset();
        // Keep the five newest backups.
        foreach (array_slice(hudson_update_backups(), 5) as $old) hudson_update_remove(hudson_storage_path('backups') . '/' . $old['name']);
        return $version;
    } finally {
        hudson_update_remove($work);
        flock($lock, LOCK_UN);
    }
}

function hudson_update_put_back(string $backup): void
{
    $info = json_decode((string) @file_get_contents($backup . '/backup.json'), true);
    $files = hudson_update_tree($backup . '/files');
    foreach ((array) ($info['added'] ?? []) as $path) if (!in_array($path, $files, true)) @unlink(HUDSON_ROOT . '/' . $path);
    foreach ($files as $path) hudson_update_copy($backup . '/files/' . $path, HUDSON_ROOT . '/' . $path);
    if (function_exists('opcache_reset')) @opcache_reset();
}

function hudson_update_tree(string $root): array
{
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile()) $files[] = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
    }
    return $files;
}

function hudson_update_backups(): array
{
    $backups = [];
    foreach (glob(hudson_storage_path('backups') . '/*/backup.json') ?: [] as $file) {
        $info = json_decode((string) file_get_contents($file), true);
        if (is_array($info)) $backups[] = ['name' => basename(dirname($file)), 'from' => (string) ($info['from'] ?? ''), 'date' => (int) filemtime($file)];
    }
    usort($backups, static fn (array $a, array $b): int => $b['date'] <=> $a['date']);
    return $backups;
}

/* Puts the program files of an earlier version back. Customers, orders and settings stay as they are now. */
function hudson_update_restore(string $name): string
{
    if (!in_array($name, array_column(hudson_update_backups(), 'name'), true)) throw new RuntimeException('That backup was not found.');
    $lock = hudson_update_lock();
    $backup = hudson_storage_path('backups') . '/' . $name;
    $flag = HUDSON_ROOT . '/storage/maintenance.flag';
    file_put_contents($flag, $name);
    try {
        hudson_update_put_back($backup);
    } finally {
        @unlink($flag);
        flock($lock, LOCK_UN);
    }
    return (string) (json_decode((string) file_get_contents($backup . '/backup.json'), true)['from'] ?? '');
}
