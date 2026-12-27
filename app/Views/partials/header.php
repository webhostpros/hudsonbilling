<?php $cartCount = hudson_cart_count(); ?>
<a class="skip-link" href="#main-content">Skip to main content</a>
<header class="site-header">
  <div class="container nav-wrap">
    <a class="brand brand-text" href="<?= hudson_url() ?>"><?php if (hudson_setting('logo_url') !== ''): ?><img src="<?= hudson_escape(hudson_setting('logo_url')) ?>" alt="<?= hudson_escape(hudson_company()) ?>"><?php else: ?><?= hudson_escape(hudson_company()) ?><?php endif ?></a>
    <nav class="nav" id="primary-nav" aria-label="Primary navigation">
      <a class="nav-link" href="<?= hudson_url('cart/') ?>#cart-products-heading">Plans</a>
      <?php if (hudson_domains_enabled()): ?><a class="nav-link" href="<?= hudson_url('domains/') ?>"<?= $page['page'] === 'domains' ? ' aria-current="page"' : '' ?>>Domains</a><?php endif ?>
      <a class="nav-link" href="<?= hudson_url('help-center/') ?>"<?= in_array($page['page'], ['help-center', 'knowledgebase'], true) ? ' aria-current="page"' : '' ?>>Help Center</a>
      <?php foreach (hudson_menu_links() as [$label, $url]): ?><a class="nav-link" href="<?= hudson_escape($url) ?>"><?= hudson_escape($label) ?></a><?php endforeach ?>
      <a class="nav-icon-link cart-link" href="<?= hudson_url('cart/') ?>" aria-label="Cart, <?= $cartCount ?> <?= $cartCount === 1 ? 'item' : 'items' ?>"><i class="fa-solid fa-cart-shopping" aria-hidden="true"></i><?php if ($cartCount > 0): ?><span class="cart-count" aria-hidden="true"><?= $cartCount ?></span><?php endif ?></a>
      <a class="nav-account" href="<?= hudson_url('account/') ?>"<?= $page['page'] === 'account' ? ' aria-current="page"' : '' ?>>Account</a>
    </nav>
    <button class="menu-toggle" type="button" aria-label="Open navigation" aria-expanded="false" aria-controls="primary-nav"><i class="fa-solid fa-bars" aria-hidden="true"></i></button>
    <button class="theme-toggle" type="button" aria-label="Switch to light theme" aria-pressed="true"><span class="theme-icon" aria-hidden="true"></span></button>
  </div>
</header>
