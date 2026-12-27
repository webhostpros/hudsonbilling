<?php
declare(strict_types=1);

function hudson_announcement_slug(string $title): string
{
    $value = html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (function_exists('iconv')) {
        $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);
        if (is_string($ascii)) $value = $ascii;
    }
    $value = strtolower($value);
    $value = trim((string) preg_replace('/[^a-z0-9]+/', '-', $value), '-');
    return hudson_text_slice($value !== '' ? $value : 'announcement', 0, 190);
}

function hudson_announcement_url(array $announcement): string
{
    return hudson_url('announcements/' . (int) $announcement['id'] . '/' . hudson_announcement_slug((string) ($announcement['slug'] ?: $announcement['title'])) . '.html');
}

function hudson_announcement_excerpt(string $html, int $length = 220): string
{
    $html = (string) preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', '', $html);
    $html = (string) preg_replace('#</?(?:p|div|h[1-6]|li|blockquote|pre|br|hr|tr|td|th|figcaption)\b[^>]*>#i', ' ', $html);
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim((string) preg_replace('/\s+/u', ' ', $text));
    if (hudson_text_length($text) <= $length) return $text;
    return rtrim(hudson_text_slice($text, 0, $length - 1), " \t\n\r\0\x0B.,;:-") . '…';
}

function hudson_announcement_date(string $date, string $format = 'F j, Y'): string
{
    $time = strtotime($date);
    return $time === false ? '' : date($format, $time);
}

function hudson_announcements_public(int $limit = 100): array
{
    $limit = max(1, min(500, $limit));
    return hudson_database()->query("SELECT * FROM announcements WHERE published=1 AND published_at IS NOT NULL AND published_at<=NOW() ORDER BY published_at DESC,id DESC LIMIT {$limit}")->fetchAll();
}

function hudson_announcement_public(int $id): ?array
{
    $query = hudson_database()->prepare('SELECT * FROM announcements WHERE id=? AND published=1 AND published_at IS NOT NULL AND published_at<=NOW() LIMIT 1');
    $query->execute([$id]);
    return $query->fetch() ?: null;
}

function hudson_announcements_admin(): array
{
    return hudson_database()->query('SELECT * FROM announcements ORDER BY published_at DESC,id DESC')->fetchAll();
}

function hudson_announcement_admin(int $id): ?array
{
    $query = hudson_database()->prepare('SELECT * FROM announcements WHERE id=? LIMIT 1');
    $query->execute([$id]);
    return $query->fetch() ?: null;
}

function hudson_announcement_fields(array $input): array
{
    $title = trim((string) ($input['title'] ?? ''));
    $body = trim((string) ($input['body_html'] ?? ''));
    if ($title === '' || hudson_text_length($title) > 180) throw new InvalidArgumentException('Enter a title of 180 characters or fewer.');
    if ($body === '' || hudson_text_length($body) > 1000000) throw new InvalidArgumentException('Enter announcement content.');

    $publishedAtInput = trim((string) ($input['published_at'] ?? ''));
    $publishedAt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $publishedAtInput);
    if (!$publishedAt || $publishedAt->format('Y-m-d\TH:i') !== $publishedAtInput) throw new InvalidArgumentException('Choose a valid announcement date and time.');

    return [
        'title' => $title,
        'slug' => hudson_announcement_slug($title),
        'body_html' => $body,
        'published' => isset($input['published']) ? 1 : 0,
        'published_at' => $publishedAt->format('Y-m-d H:i:s'),
    ];
}

function hudson_announcement_safe_url(string $value, bool $image = false): string
{
    $value = trim(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($value === '' || preg_match('/[\x00-\x1F\x7F]/', $value)) return '';
    if (str_starts_with($value, '/') && !str_starts_with($value, '//')) return $value;
    $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));
    $allowed = $image ? ['http', 'https'] : ['http', 'https', 'mailto'];
    return in_array($scheme, $allowed, true) ? $value : '';
}

function hudson_announcement_html(string $html): string
{
    $html = trim($html);
    if ($html === '') return '';
    if (!preg_match('/<\/?[a-z][^>]*>/i', $html)) return '<p>' . nl2br(hudson_escape($html)) . '</p>';
    if (!class_exists('DOMDocument')) return nl2br(hudson_escape(strip_tags($html)));

    $document = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8" ?><div id="hudson-announcement-body">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $root = $document->getElementById('hudson-announcement-body');
    if (!$root) return nl2br(hudson_escape(strip_tags($html)));

    $allowedTags = ['p','br','strong','b','em','i','u','s','h2','h3','h4','ul','ol','li','blockquote','pre','code','a','img','figure','figcaption','hr','table','thead','tbody','tr','th','td'];
    $removeEntirely = ['script','style','iframe','object','embed','form','input','button','textarea','select','option','link','meta','base','svg','math'];
    $nodes = [];
    $xpath = new DOMXPath($document);
    $nodeList = $xpath->query('.//*', $root);
    if ($nodeList) foreach ($nodeList as $node) $nodes[] = $node;

    foreach (array_reverse($nodes) as $node) {
        if (!$node->parentNode) continue;
        $tag = strtolower($node->nodeName);
        if (in_array($tag, $removeEntirely, true)) {
            $node->parentNode->removeChild($node);
            continue;
        }
        if (!in_array($tag, $allowedTags, true)) {
            while ($node->firstChild) $node->parentNode->insertBefore($node->firstChild, $node);
            $node->parentNode->removeChild($node);
            continue;
        }

        $allowedAttributes = $tag === 'a' ? ['href','title'] : ($tag === 'img' ? ['src','alt','title','width','height'] : []);
        for ($index = $node->attributes->length - 1; $index >= 0; $index--) {
            $attribute = $node->attributes->item($index);
            if ($attribute && !in_array(strtolower($attribute->name), $allowedAttributes, true)) $node->removeAttribute($attribute->name);
        }
        if ($tag === 'a') {
            $href = hudson_announcement_safe_url($node->getAttribute('href'));
            if ($href === '') $node->removeAttribute('href');
            else {
                $node->setAttribute('href', $href);
                if (str_starts_with($href, 'http')) $node->setAttribute('rel', 'noopener noreferrer');
            }
        }
        if ($tag === 'img') {
            $src = hudson_announcement_safe_url($node->getAttribute('src'), true);
            if ($src === '') {
                $node->parentNode?->removeChild($node);
                continue;
            }
            $node->setAttribute('src', $src);
            $node->setAttribute('loading', 'lazy');
            $node->setAttribute('decoding', 'async');
        }
    }

    $output = '';
    foreach ($root->childNodes as $child) $output .= $document->saveHTML($child);
    return $output;
}
