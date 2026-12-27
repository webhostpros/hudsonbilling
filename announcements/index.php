<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

$requestPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/announcements/'), PHP_URL_PATH);
$announcementId = (int) ($_GET['id'] ?? 0);
if ($announcementId < 1 && preg_match('#/(?:index\.php/)?announcements/(\d+)(?:/|$)#', $requestPath, $match)) $announcementId = (int) $match[1];
$announcement = $announcementId > 0 ? hudson_announcement_public($announcementId) : null;

if ($announcementId > 0 && !$announcement) {
    http_response_code(404);
    hudson_page_start([
        'title' => 'Announcement not found | '.hudson_company(),
        'description' => 'The requested announcement could not be found.',
        'canonical' => hudson_site_url('announcements/'),
        'robots' => 'noindex, follow',
        'page' => 'announcements',
        'bodyClass' => 'announcements-page',
    ]);
    ?><main id="main-content" class="announcement-main"><section class="container announcement-shell announcement-not-found"><h1>Announcement not found</h1><a class="button" href="/announcements/">View announcements</a></section></main><?php
    hudson_page_end();
    exit;
}

if ($announcement) {
    $canonical = hudson_site_url(hudson_announcement_url($announcement));
    hudson_page_start([
        'title' => (string) $announcement['title'] . ' | '.hudson_company(),
        'description' => hudson_announcement_excerpt((string) $announcement['body_html'], 155),
        'canonical' => $canonical,
        'page' => 'announcements',
        'type' => 'article',
        'bodyClass' => 'announcements-page announcement-detail-page',
    ]);
    ?>
    <main id="main-content" class="announcement-main">
      <article class="container announcement-shell announcement-detail">
        <a class="announcement-back" href="/announcements/"><i class="fa-solid fa-arrow-left" aria-hidden="true"></i> Announcements</a>
        <header><h1><?=hudson_escape($announcement['title'])?></h1><time datetime="<?=hudson_escape(date('Y-m-d',strtotime((string)$announcement['published_at'])))?>"><?=hudson_escape(hudson_announcement_date((string)$announcement['published_at']))?></time></header>
        <div class="announcement-content"><?=hudson_announcement_html((string)$announcement['body_html'])?></div>
      </article>
    </main>
    <?php
    hudson_page_end();
    exit;
}

$announcements = hudson_announcements_public();
hudson_page_start([
    'title' => 'Announcements | '.hudson_company(),
    'description' => 'News from '.hudson_company().'.',
    'canonical' => hudson_site_url('announcements/'),
    'page' => 'announcements',
    'bodyClass' => 'announcements-page announcement-archive-page',
]);
?>
<main id="main-content" class="announcement-main">
  <section class="container announcement-shell">
    <div class="announcement-page-heading"><h1>Announcements</h1><a href="/announcements/rss.php" aria-label="Announcements RSS feed"><i class="fa-solid fa-rss" aria-hidden="true"></i> RSS</a></div>
    <div class="announcement-list">
      <?php foreach($announcements as $item): ?>
      <article class="announcement-list-row">
        <time datetime="<?=hudson_escape(date('Y-m-d',strtotime((string)$item['published_at'])))?>"><?=hudson_escape(hudson_announcement_date((string)$item['published_at']))?></time>
        <h2><a href="<?=hudson_escape(hudson_announcement_url($item))?>"><?=hudson_escape($item['title'])?></a></h2>
        <p><?=hudson_escape(hudson_announcement_excerpt((string)$item['body_html']))?></p>
        <a class="announcement-read-link" href="<?=hudson_escape(hudson_announcement_url($item))?>">Read announcement <i class="fa-solid fa-arrow-right" aria-hidden="true"></i></a>
      </article>
      <?php endforeach; ?>
      <?php if(!$announcements): ?><div class="announcement-empty"><p>No announcements have been published yet.</p></div><?php endif; ?>
    </div>
  </section>
</main>
<?php hudson_page_end(); ?>
