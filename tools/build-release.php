<?php
declare(strict_types=1);
/*
 * Builds a release from the committed files:
 *   php tools/build-release.php https://example.com/downloads "First note" "Second note"
 * Upload both files from dist/ to that address. Sites find the update through release.json.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
$version = trim((string) file_get_contents($root . '/VERSION'));
$address = rtrim((string) ($argv[1] ?? ''), '/');
if (!preg_match('/^\d+\.\d+\.\d+$/', $version) || !preg_match('#^https?://#', $address)) exit("Give the download address, and check VERSION.\n");
// Only committed files are packaged, so private or half-finished files cannot slip in.
exec('git -C ' . escapeshellarg($root) . ' status --porcelain', $changes, $status);
if ($status !== 0 || $changes) exit("Commit everything first.\n");
exec('git -C ' . escapeshellarg($root) . ' ls-files', $files);
$files = array_values(array_filter($files, static fn (string $file): bool => !str_starts_with($file, 'tools/') && !in_array($file, ['.gitignore', '.gitattributes'], true)));
$files[] = 'package-files.txt';
sort($files);
@mkdir($root . '/dist');
$name = 'hudsonbilling-' . $version . '.zip';
@unlink($root . '/dist/' . $name);
$zip = new ZipArchive();
if ($zip->open($root . '/dist/' . $name, ZipArchive::CREATE) !== true) exit("The zip could not be created.\n");
foreach ($files as $file) {
    if ($file === 'package-files.txt') $zip->addFromString('hudsonbilling/' . $file, implode("\n", $files) . "\n");
    else $zip->addFile($root . '/' . $file, 'hudsonbilling/' . $file);
}
$zip->close();
file_put_contents($root . '/dist/release.json', json_encode(['version' => $version, 'php' => '8.2', 'date' => date('Y-m-d'), 'notes' => array_slice($argv, 2), 'url' => $address . '/' . $name, 'sha256' => hash_file('sha256', $root . '/dist/' . $name)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo 'Built dist/' . $name . ' with ' . count($files) . " files.\n";
