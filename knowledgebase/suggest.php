<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
$term = hudson_text_slice(trim((string) ($_GET['q'] ?? '')), 0, 180);
if (hudson_text_length($term) < 3) { echo json_encode(['results'=>[]]); exit; }
$user = hudson_current_user();
$results = array_map(static fn(array $article): array => ['title'=>$article['title'],'url'=>hudson_kb_article_url($article)], array_slice(hudson_kb_search($term,$user,5),0,5));
echo json_encode(['results'=>$results],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
