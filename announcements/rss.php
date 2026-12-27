<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

header('Content-Type: application/rss+xml; charset=UTF-8');
$items = hudson_announcements_public(50);
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_XML1 | ENT_QUOTES, 'UTF-8');
echo '<?xml version="1.0" encoding="UTF-8"?>';
?>
<rss version="2.0"><channel>
  <title><?=htmlspecialchars(hudson_company(),ENT_XML1)?> announcements</title>
  <link><?=htmlspecialchars(hudson_site_url('announcements/'),ENT_XML1)?></link>
  <description>News from <?=htmlspecialchars(hudson_company(),ENT_XML1)?></description>
  <language>en-us</language>
  <?php foreach($items as $item): $url=hudson_site_url(hudson_announcement_url($item)); ?>
  <item>
    <title><?=$escape((string)$item['title'])?></title>
    <link><?=$escape($url)?></link>
    <guid isPermaLink="true"><?=$escape($url)?></guid>
    <pubDate><?=$escape(date(DATE_RSS,strtotime((string)$item['published_at'])))?></pubDate>
    <description><?=$escape(hudson_announcement_excerpt((string)$item['body_html'],500))?></description>
  </item>
  <?php endforeach; ?>
</channel></rss>
