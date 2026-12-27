<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

$user = hudson_current_user();
$requestPath = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/knowledgebase/'), PHP_URL_PATH);
$articleId = (int) ($_GET['article'] ?? 0);
$categoryId = (int) ($_GET['category'] ?? 0);
$tagSlug = strtolower(trim((string) ($_GET['tag'] ?? '')));
if ($articleId < 1 && preg_match('#/(?:index\.php/)?knowledgebase/(\d+)/[^/]+\.html$#', $requestPath, $match)) $articleId = (int) $match[1];
if ($categoryId < 1 && $articleId < 1 && preg_match('#/(?:index\.php/)?knowledgebase/(\d+)/[^/.]+/?$#', $requestPath, $match)) $categoryId = (int) $match[1];
if ($tagSlug === '' && preg_match('#/(?:index\.php/)?knowledgebase/tag/([a-z0-9-]+)/?$#', $requestPath, $match)) $tagSlug = $match[1];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (($_POST['action'] ?? '') === 'search_kb' || ($_GET['action'] ?? '') === 'search')) {
    $term = trim((string) ($_POST['search'] ?? ''));
    hudson_redirect('/knowledgebase/' . ($term !== '' ? '?q=' . rawurlencode(hudson_text_slice($term, 0, 180)) : ''));
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'vote_kb') {
    $voteArticle = hudson_kb_public_article((int) ($_POST['article_id'] ?? 0), $user);
    if (!$voteArticle || !hudson_verify_csrf()) {
        http_response_code(400);
    } else {
        hudson_kb_vote((int) $voteArticle['id'], (string) ($_POST['helpful'] ?? '') === '1');
        hudson_redirect(hudson_kb_article_url($voteArticle) . '?voted=1');
    }
}

if ($articleId > 0) {
    $article = hudson_kb_public_article($articleId, $user);
    if (!$article) {
        http_response_code(404);
        hudson_page_start(['title'=>'Article not found | '.hudson_company(),'description'=>'The requested Knowledge Base article could not be found.','canonical'=>hudson_site_url('knowledgebase/'),'robots'=>'noindex, follow','page'=>'knowledgebase','bodyClass'=>'knowledgebase-page']);
        ?><main id="main-content" class="knowledgebase-main"><section class="container knowledgebase-shell knowledgebase-not-found"><h1>Article not found</h1><a class="button" href="/knowledgebase/">View Knowledge Base</a></section></main><?php hudson_page_end();exit;
    }
    if (hudson_kb_record_view((int) $article['id'])) $article['views'] = (int) $article['views'] + 1;
    hudson_page_start(['title'=>(string)$article['title'].' | Knowledge Base | '.hudson_company(),'description'=>hudson_kb_excerpt((string)$article['body_html'],155),'canonical'=>hudson_site_url(hudson_kb_article_url($article)),'page'=>'knowledgebase','type'=>'article','bodyClass'=>'knowledgebase-page knowledgebase-article-page']);
    ?>
    <main id="main-content" class="knowledgebase-main"><article class="container knowledgebase-shell knowledgebase-article">
      <nav class="knowledgebase-breadcrumb" aria-label="Breadcrumb"><a href="/knowledgebase/">Knowledge Base</a><?php if(!empty($article['categories'][0])):?><i class="fa-solid fa-chevron-right" aria-hidden="true"></i><a href="<?=hudson_escape(hudson_kb_category_url($article['categories'][0]))?>"><?=hudson_escape($article['categories'][0]['name'])?></a><?php endif?></nav>
      <header><h1><?=hudson_escape($article['title'])?></h1><div class="knowledgebase-article-meta"><span><i class="fa-regular fa-eye" aria-hidden="true"></i> <?=number_format((int)$article['views'])?></span><?php if(!empty($article['private'])):?><span><i class="fa-solid fa-lock" aria-hidden="true"></i> Signed-in clients</span><?php endif?></div></header>
      <div class="knowledgebase-content"><?=hudson_announcement_html((string)$article['body_html'])?></div>
      <?php if(!empty($article['tag_names'])):?><div class="knowledgebase-article-tags"><?php foreach(explode(',',(string)$article['tag_names']) as $tag):?><a href="/knowledgebase/tag/<?=rawurlencode(hudson_kb_slug($tag))?>/"><?=hudson_escape($tag)?></a><?php endforeach?></div><?php endif?>
      <footer class="knowledgebase-vote"><div><strong>Was this article helpful?</strong><?php if(isset($_GET['voted'])):?><span>Thank you for your feedback.</span><?php endif?></div><div><form method="post"><?=hudson_csrf_field()?><input type="hidden" name="action" value="vote_kb"><input type="hidden" name="article_id" value="<?=(int)$article['id']?>"><input type="hidden" name="helpful" value="1"><button type="submit"><i class="fa-regular fa-thumbs-up" aria-hidden="true"></i> Yes</button></form><form method="post"><?=hudson_csrf_field()?><input type="hidden" name="action" value="vote_kb"><input type="hidden" name="article_id" value="<?=(int)$article['id']?>"><input type="hidden" name="helpful" value="0"><button type="submit"><i class="fa-regular fa-thumbs-down" aria-hidden="true"></i> No</button></form></div></footer>
    </article></main>
    <?php hudson_page_end();exit;
}

$category = null;
$categoryMissing = false;
if ($categoryId > 0) {
    $category = hudson_kb_admin_category($categoryId);
    if (!$category || !empty($category['hidden'])) $category = null;
    if (!$category) {$categoryMissing=true;http_response_code(404);}
}
$searchTerm = trim((string) ($_GET['q'] ?? ''));
$articles = $category ? hudson_kb_category_articles((int)$category['id'],$user) : ($tagSlug!=='' ? hudson_kb_tag_articles($tagSlug,$user) : ($searchTerm!=='' ? hudson_kb_search($searchTerm,$user) : []));
$tagName = $articles[0]['tag_name'] ?? '';
if ($tagSlug!=='' && $tagName==='') http_response_code(404);
$categories = $category ? hudson_kb_public_categories((int)$category['id'],$user) : (($tagSlug!==''||$searchTerm!==''||$categoryMissing)?[]:hudson_kb_public_categories(null,$user));
$popular = !$category && $tagSlug==='' && $searchTerm==='' ? hudson_kb_popular_articles($user) : [];
$tags = !$category && $tagSlug==='' && $searchTerm==='' ? hudson_kb_popular_tags($user) : [];
$pageTitle = $categoryMissing ? 'Category not found' : ($category ? (string)$category['name'] : ($tagSlug!=='' ? ($tagName!==''?'Tag: '.$tagName:'Tag not found') : ($searchTerm!==''?'Search results':'Knowledge Base')));
$canonical = $category ? hudson_site_url(hudson_kb_category_url($category)) : ($tagSlug!==''?hudson_site_url('knowledgebase/tag/').rawurlencode($tagSlug).'/':hudson_site_url('knowledgebase/'));
hudson_page_start(['title'=>$pageTitle.' | '.hudson_company(),'description'=>$category&&$category['description']?(string)$category['description']:'Search answers and browse Knowledge Base categories.','canonical'=>$canonical,'robots'=>($searchTerm!==''||$categoryMissing||($tagSlug!==''&&$tagName===''))?'noindex, follow':'index, follow, max-image-preview:large','page'=>'knowledgebase','bodyClass'=>'knowledgebase-page knowledgebase-index-page']);
?>
<main id="main-content" class="knowledgebase-main"><section class="container knowledgebase-shell">
  <nav class="knowledgebase-breadcrumb" aria-label="Breadcrumb"><?php if($category||$tagSlug!==''||$searchTerm!==''):?><a href="/knowledgebase/">Knowledge Base</a><i class="fa-solid fa-chevron-right" aria-hidden="true"></i><span><?=hudson_escape($pageTitle)?></span><?php endif?></nav>
  <div class="knowledgebase-page-heading"><h1><?=hudson_escape($pageTitle)?></h1></div>
  <form class="knowledgebase-search" method="post" action="/knowledgebase/"><input type="hidden" name="action" value="search_kb"><label class="sr-only" for="knowledgebase-search">Search Knowledge Base</label><input id="knowledgebase-search" type="search" name="search" value="<?=hudson_escape($searchTerm)?>" placeholder="How can we help today?" maxlength="180" required><button class="button" type="submit">Search</button></form>
  <?php if($category&&$category['description']):?><p class="knowledgebase-category-description"><?=hudson_escape($category['description'])?></p><?php endif?>
  <?php if($categories):?><section class="knowledgebase-section"><div class="knowledgebase-section-heading"><h2>Categories</h2></div><div class="knowledgebase-category-grid"><?php foreach($categories as $item):?><a href="<?=hudson_escape(hudson_kb_category_url($item))?>"><span><i class="fa-regular fa-folder" aria-hidden="true"></i></span><div><h3><?=hudson_escape($item['name'])?></h3><?php if($item['description']):?><p><?=hudson_escape($item['description'])?></p><?php endif?><small><?=number_format((int)$item['article_count'])?> article<?=((int)$item['article_count']===1?'':'s')?></small></div><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></a><?php endforeach?></div></section><?php endif?>
  <?php if($category||$tagSlug!==''||$searchTerm!==''):?><section class="knowledgebase-section"><div class="knowledgebase-section-heading"><h2><?=hudson_escape($category?'Articles':($searchTerm!==''?'Results':'Articles'))?></h2><span><?=count($articles)?></span></div><div class="knowledgebase-article-list"><?php foreach($articles as $item):?><a href="<?=hudson_escape(hudson_kb_article_url($item))?>"><span><i class="fa-regular fa-file-lines" aria-hidden="true"></i></span><div><h3><?=hudson_escape($item['title'])?></h3><p><?=hudson_escape(hudson_kb_excerpt((string)$item['body_html']))?></p></div><?php if(!empty($item['private'])):?><i class="fa-solid fa-lock" aria-label="Signed-in clients only"></i><?php else:?><i class="fa-solid fa-chevron-right" aria-hidden="true"></i><?php endif?></a><?php endforeach?><?php if(!$articles):?><div class="knowledgebase-empty"><p>No matching articles were found.</p></div><?php endif?></div></section><?php endif?>
  <?php if($popular):?><section class="knowledgebase-section"><div class="knowledgebase-section-heading"><h2>Popular</h2></div><div class="knowledgebase-article-list knowledgebase-popular-list"><?php foreach($popular as $item):?><a href="<?=hudson_escape(hudson_kb_article_url($item))?>"><span><i class="fa-regular fa-file-lines" aria-hidden="true"></i></span><div><h3><?=hudson_escape($item['title'])?></h3></div><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></a><?php endforeach?></div></section><?php endif?>
  <?php if(!$categories&&!$popular&&!$category&&$tagSlug===''&&$searchTerm===''):?><div class="knowledgebase-empty"><p>No Knowledge Base articles have been published yet.</p></div><?php endif?>
  <?php if($tags):?><section class="knowledgebase-section knowledgebase-tag-section"><div class="knowledgebase-section-heading"><h2>Tags</h2></div><div><?php foreach($tags as $tag):?><a href="/knowledgebase/tag/<?=rawurlencode($tag['slug'])?>/">#<?=hudson_escape($tag['name'])?><span><?=number_format((int)$tag['article_count'])?></span></a><?php endforeach?></div></section><?php endif?>
</section></main>
<?php hudson_page_end(); ?>
