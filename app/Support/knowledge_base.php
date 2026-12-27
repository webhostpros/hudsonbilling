<?php
declare(strict_types=1);

function hudson_kb_slug(string $value): string
{
    return hudson_announcement_slug($value);
}

function hudson_kb_article_url(array $article): string
{
    return hudson_url('knowledgebase/' . (int) $article['id'] . '/' . hudson_kb_slug((string) ($article['slug'] ?: $article['title'])) . '.html');
}

function hudson_kb_category_url(array $category): string
{
    return hudson_url('knowledgebase/' . (int) $category['id'] . '/' . hudson_kb_slug((string) ($category['slug'] ?: $category['name'])));
}

function hudson_kb_is_signed_in(?array $user): bool
{
    return is_array($user) && in_array((string) ($user['role'] ?? ''), ['customer','admin'], true);
}

function hudson_kb_admin_categories(): array
{
    return hudson_database()->query("SELECT c.*,(SELECT COUNT(*) FROM knowledgebase_article_categories ac WHERE ac.category_id=c.id) AS article_count FROM knowledgebase_categories c ORDER BY CAST(c.display_order AS SIGNED),c.display_order,c.name")->fetchAll();
}

function hudson_kb_category_options(array $categories, ?int $excludeId = null): array
{
    $children = [];
    foreach ($categories as $category) $children[(int) ($category['parent_id'] ?? 0)][] = $category;
    $output = [];
    $walk = function (int $parentId, int $depth) use (&$walk, &$output, $children, $excludeId): void {
        foreach ($children[$parentId] ?? [] as $category) {
            if ($excludeId !== null && (int) $category['id'] === $excludeId) continue;
            $category['_depth'] = $depth;
            $output[] = $category;
            $walk((int) $category['id'], $depth + 1);
        }
    };
    $walk(0, 0);
    return $output;
}

function hudson_kb_public_categories(?int $parentId = null, ?array $user = null): array
{
    $privateSql = hudson_kb_is_signed_in($user) ? '' : ' AND a.private=0';
    $query = hudson_database()->prepare("SELECT c.*,(SELECT COUNT(DISTINCT a.id) FROM knowledgebase_article_categories ac INNER JOIN knowledgebase_articles a ON a.id=ac.article_id WHERE ac.category_id=c.id{$privateSql}) AS article_count FROM knowledgebase_categories c WHERE c.hidden=0 AND " . ($parentId === null ? 'c.parent_id IS NULL' : 'c.parent_id=?') . " ORDER BY CAST(c.display_order AS SIGNED),c.display_order,c.name");
    $query->execute($parentId === null ? [] : [$parentId]);
    return $query->fetchAll();
}

function hudson_kb_admin_articles(): array
{
    return hudson_database()->query("SELECT a.*,GROUP_CONCAT(DISTINCT c.name ORDER BY c.name SEPARATOR ', ') AS category_names,GROUP_CONCAT(DISTINCT t.name ORDER BY t.name SEPARATOR ',') AS tag_names FROM knowledgebase_articles a LEFT JOIN knowledgebase_article_categories ac ON ac.article_id=a.id LEFT JOIN knowledgebase_categories c ON c.id=ac.category_id LEFT JOIN knowledgebase_article_tags atg ON atg.article_id=a.id LEFT JOIN knowledgebase_tags t ON t.id=atg.tag_id GROUP BY a.id ORDER BY CAST(a.display_order AS SIGNED),a.display_order,a.title")->fetchAll();
}

function hudson_kb_admin_article(int $id): ?array
{
    $query = hudson_database()->prepare("SELECT a.*,GROUP_CONCAT(DISTINCT t.name ORDER BY t.name SEPARATOR ',') AS tag_names FROM knowledgebase_articles a LEFT JOIN knowledgebase_article_tags atg ON atg.article_id=a.id LEFT JOIN knowledgebase_tags t ON t.id=atg.tag_id WHERE a.id=? GROUP BY a.id LIMIT 1");
    $query->execute([$id]);
    $article = $query->fetch();
    if (!$article) return null;
    $query = hudson_database()->prepare('SELECT category_id FROM knowledgebase_article_categories WHERE article_id=?');
    $query->execute([$id]);
    $article['category_ids'] = array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN));
    return $article;
}

function hudson_kb_admin_category(int $id): ?array
{
    $query = hudson_database()->prepare('SELECT * FROM knowledgebase_categories WHERE id=? LIMIT 1');
    $query->execute([$id]);
    return $query->fetch() ?: null;
}

function hudson_kb_article_visible(array $article, ?array $user): bool
{
    if (!empty($article['private']) && !hudson_kb_is_signed_in($user)) return false;
    $query = hudson_database()->prepare('SELECT COUNT(*) FROM knowledgebase_article_categories ac INNER JOIN knowledgebase_categories c ON c.id=ac.category_id WHERE ac.article_id=? AND c.hidden=0');
    $query->execute([(int) $article['id']]);
    return (int) $query->fetchColumn() > 0;
}

function hudson_kb_public_article(int $id, ?array $user): ?array
{
    $query = hudson_database()->prepare("SELECT a.*,GROUP_CONCAT(DISTINCT t.name ORDER BY t.name SEPARATOR ',') AS tag_names FROM knowledgebase_articles a LEFT JOIN knowledgebase_article_tags atg ON atg.article_id=a.id LEFT JOIN knowledgebase_tags t ON t.id=atg.tag_id WHERE a.id=? GROUP BY a.id LIMIT 1");
    $query->execute([$id]);
    $article = $query->fetch();
    if (!$article || !hudson_kb_article_visible($article, $user)) return null;
    $query = hudson_database()->prepare('SELECT c.* FROM knowledgebase_categories c INNER JOIN knowledgebase_article_categories ac ON ac.category_id=c.id WHERE ac.article_id=? AND c.hidden=0 ORDER BY CAST(c.display_order AS SIGNED),c.display_order,c.name');
    $query->execute([$id]);
    $article['categories'] = $query->fetchAll();
    return $article;
}

function hudson_kb_articles_sql(?array $user): string
{
    return hudson_kb_is_signed_in($user) ? '' : ' AND a.private=0';
}

function hudson_kb_category_articles(int $categoryId, ?array $user): array
{
    $query = hudson_database()->prepare("SELECT DISTINCT a.* FROM knowledgebase_articles a INNER JOIN knowledgebase_article_categories ac ON ac.article_id=a.id WHERE ac.category_id=?" . hudson_kb_articles_sql($user) . " ORDER BY CAST(a.display_order AS SIGNED),a.display_order,a.title");
    $query->execute([$categoryId]);
    return $query->fetchAll();
}

function hudson_kb_popular_articles(?array $user, int $limit = 5): array
{
    $limit = max(1, min(20, $limit));
    return hudson_database()->query("SELECT DISTINCT a.* FROM knowledgebase_articles a INNER JOIN knowledgebase_article_categories ac ON ac.article_id=a.id INNER JOIN knowledgebase_categories c ON c.id=ac.category_id AND c.hidden=0 WHERE 1=1" . hudson_kb_articles_sql($user) . " ORDER BY a.views DESC,a.votes_for DESC,a.title LIMIT {$limit}")->fetchAll();
}

function hudson_kb_search(string $term, ?array $user, int $limit = 50): array
{
    $term = trim((string) preg_replace('/\s+/u', ' ', $term));
    if ($term === '') return [];
    $limit = max(1, min(100, $limit));
    $where = "c.hidden=0" . hudson_kb_articles_sql($user);
    $query = hudson_database()->prepare("SELECT DISTINCT a.* FROM knowledgebase_articles a INNER JOIN knowledgebase_article_categories ac ON ac.article_id=a.id INNER JOIN knowledgebase_categories c ON c.id=ac.category_id LEFT JOIN knowledgebase_article_tags atg ON atg.article_id=a.id LEFT JOIN knowledgebase_tags t ON t.id=atg.tag_id WHERE {$where} AND (a.title LIKE ? OR a.body_html LIKE ? OR t.name LIKE ?) ORDER BY (a.title LIKE ?) DESC,a.views DESC,a.title LIMIT {$limit}");
    $like = '%' . $term . '%';
    $prefix = $term . '%';
    $query->execute([$like,$like,$like,$prefix]);
    return $query->fetchAll();
}

function hudson_kb_tag_articles(string $slug, ?array $user): array
{
    $query = hudson_database()->prepare("SELECT DISTINCT a.*,t.name AS tag_name FROM knowledgebase_articles a INNER JOIN knowledgebase_article_tags atg ON atg.article_id=a.id INNER JOIN knowledgebase_tags t ON t.id=atg.tag_id INNER JOIN knowledgebase_article_categories ac ON ac.article_id=a.id INNER JOIN knowledgebase_categories c ON c.id=ac.category_id AND c.hidden=0 WHERE t.slug=?" . hudson_kb_articles_sql($user) . " ORDER BY CAST(a.display_order AS SIGNED),a.display_order,a.title");
    $query->execute([$slug]);
    return $query->fetchAll();
}

function hudson_kb_popular_tags(?array $user, int $limit = 20): array
{
    $limit = max(1, min(50, $limit));
    return hudson_database()->query("SELECT t.*,COUNT(DISTINCT a.id) AS article_count FROM knowledgebase_tags t INNER JOIN knowledgebase_article_tags atg ON atg.tag_id=t.id INNER JOIN knowledgebase_articles a ON a.id=atg.article_id INNER JOIN knowledgebase_article_categories ac ON ac.article_id=a.id INNER JOIN knowledgebase_categories c ON c.id=ac.category_id AND c.hidden=0 WHERE 1=1" . hudson_kb_articles_sql($user) . " GROUP BY t.id ORDER BY article_count DESC,t.name LIMIT {$limit}")->fetchAll();
}

function hudson_kb_excerpt(string $html, int $length = 190): string
{
    return hudson_announcement_excerpt($html, $length);
}

function hudson_kb_record_view(int $articleId): bool
{
    hudson_session_start();
    if (!empty($_SESSION['knowledgebase_views'][$articleId])) return false;
    hudson_database()->prepare('UPDATE knowledgebase_articles SET views=views+1 WHERE id=?')->execute([$articleId]);
    $_SESSION['knowledgebase_views'][$articleId] = time();
    return true;
}

function hudson_kb_vote(int $articleId, bool $helpful): void
{
    hudson_session_start();
    $voterHash = hash('sha256', session_id() . '|' . $articleId);
    $database = hudson_database();
    $database->beginTransaction();
    try {
        $query = $database->prepare('SELECT helpful FROM knowledgebase_votes WHERE article_id=? AND voter_hash=? FOR UPDATE');
        $query->execute([$articleId,$voterHash]);
        $previous = $query->fetchColumn();
        if ($previous === false) {
            $database->prepare('INSERT INTO knowledgebase_votes(article_id,voter_hash,helpful)VALUES(?,?,?)')->execute([$articleId,$voterHash,$helpful?1:0]);
            $database->prepare('UPDATE knowledgebase_articles SET votes_total=votes_total+1,votes_for=votes_for+? WHERE id=?')->execute([$helpful?1:0,$articleId]);
        } elseif ((bool) $previous !== $helpful) {
            $database->prepare('UPDATE knowledgebase_votes SET helpful=? WHERE article_id=? AND voter_hash=?')->execute([$helpful?1:0,$articleId,$voterHash]);
            $database->prepare('UPDATE knowledgebase_articles SET votes_for=GREATEST(0,votes_for+?) WHERE id=?')->execute([$helpful?1:-1,$articleId]);
        }
        $database->commit();
    } catch (Throwable $exception) {
        if ($database->inTransaction()) $database->rollBack();
        throw $exception;
    }
}

function hudson_kb_sync_tags(int $articleId, string $tagText): void
{
    $names = preg_split('/[\s,]+/u', strtolower(trim($tagText)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $names = array_slice(array_values(array_unique(array_filter($names, static fn($name): bool => preg_match('/^[a-z0-9][a-z0-9-]{0,79}$/', $name) === 1))), 0, 30);
    $database = hudson_database();
    $database->prepare('DELETE FROM knowledgebase_article_tags WHERE article_id=?')->execute([$articleId]);
    foreach ($names as $name) {
        $slug = hudson_kb_slug($name);
        $database->prepare('INSERT INTO knowledgebase_tags(name,slug)VALUES(?,?) ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id),name=VALUES(name)')->execute([$name,$slug]);
        $tagId = (int) $database->lastInsertId();
        $database->prepare('INSERT IGNORE INTO knowledgebase_article_tags(article_id,tag_id)VALUES(?,?)')->execute([$articleId,$tagId]);
    }
}
