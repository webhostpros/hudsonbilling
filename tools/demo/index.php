<?php
declare(strict_types=1);

/* Friendly addresses for the demo, whatever rules the web server has. */
$path = trim((string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH), '/');
$open = static function (string $file, array $query = []): never {
    $_GET = $query + $_GET;
    require __DIR__ . '/' . $file;
    exit;
};
if ($path === '' || $path === 'index.php') $open('home.php');
if (preg_match('#^announcements/([0-9]+)/[^/]+$#', $path, $match)) $open('announcements/index.php', ['id' => $match[1]]);
if ($path === 'knowledgebase/search') $open('knowledgebase/index.php', ['action' => 'search']);
if (preg_match('#^knowledgebase/tag/([a-z0-9-]+)$#', $path, $match)) $open('knowledgebase/index.php', ['tag' => $match[1]]);
if (preg_match('#^knowledgebase/([0-9]+)/[^/]+\.html$#', $path, $match)) $open('knowledgebase/index.php', ['article' => $match[1]]);
if (preg_match('#^knowledgebase/([0-9]+)/[^/.]+$#', $path, $match)) $open('knowledgebase/index.php', ['category' => $match[1]]);
if ($path === 'admin') $open('admin.php');

require 'PRIVATE_PATH/app/bootstrap.php';
if (preg_match('#^demo/(admin|customer|store)$#', $path, $match)) hudson_demo_enter($match[1]);
if (str_starts_with($path, 'hosting-platform')) hudson_demo_panel_page();
http_response_code(404);
hudson_page_start(['title' => 'Page not found | ' . hudson_company(), 'description' => 'Page not found.', 'canonical' => hudson_site_url(), 'page' => 'demo']);
echo '<main id="main-content"><section class="store-hero"><div class="container"><h1>Page not found</h1><p class="lead"><a class="text-link" href="/">Back to the store</a></p></div></section></main>';
hudson_page_end();
