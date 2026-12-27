<!doctype html>
<html lang="en" data-theme="dark">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <script>document.documentElement.dataset.theme=localStorage.getItem('hudsonbilling-theme')||'dark';</script>
  <title><?= hudson_escape($page['title']) ?></title>
  <meta name="description" content="<?= hudson_escape($page['description']) ?>">
  <meta name="robots" content="<?= hudson_escape($page['robots']) ?>">
  <link rel="canonical" href="<?= hudson_escape($page['canonical']) ?>">
  <meta property="og:site_name" content="<?= hudson_escape(hudson_company()) ?>">
  <meta property="og:type" content="<?= hudson_escape($page['type']) ?>">
  <meta property="og:title" content="<?= hudson_escape($page['title']) ?>">
  <meta property="og:description" content="<?= hudson_escape($page['description']) ?>">
  <meta property="og:url" content="<?= hudson_escape($page['canonical']) ?>">
  <?php if ($page['image'] !== ''): ?><meta property="og:image" content="<?= hudson_escape($page['image']) ?>"><?php endif ?>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Space+Grotesk:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.7.2/css/all.min.css">
  <link rel="icon" type="image/svg+xml" href="<?= hudson_asset('img/icon.svg') ?>">
  <link rel="stylesheet" href="<?= hudson_asset('css/site.css') ?>">
  <link rel="stylesheet" href="<?= hudson_asset('css/admin-forms.css') ?>">
  <link rel="stylesheet" href="<?= hudson_asset('css/checkbox/checkbox.css') ?>">
  <?php foreach ((array) ($page['styles'] ?? []) as $stylesheet): ?>
  <link rel="stylesheet" href="<?= hudson_asset('css/' . ltrim((string) $stylesheet, '/')) ?>">
  <?php endforeach; ?>
  <?php $publicStorefront = !in_array($page['page'], ['account', 'admin'], true) || !hudson_current_user(); ?>
  <?php if ($publicStorefront): ?><link rel="stylesheet" href="<?= hudson_asset('css/public-storefront.css') ?>"><?php endif; ?>
  <link rel="stylesheet" href="<?= hudson_asset('css/billing.css') ?>">
  <?php $accent = hudson_setting('accent_color'); if (preg_match('/^#[0-9a-f]{6}$/i', $accent)): ?><style>:root,html[data-theme="dark"],html[data-theme="light"],body{--accent:<?= $accent ?>}</style><?php endif ?>
</head>
<body data-page="<?= hudson_escape($page['page']) ?>" class="<?= hudson_escape($page['bodyClass']) ?><?= $publicStorefront ? ' public-storefront' : '' ?>">
