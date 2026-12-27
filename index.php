<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';
require_once HUDSON_ROOT . '/app/Support/cart_products.php';

$plans = hudson_catalog_plans();
hudson_page_start([
    'title' => hudson_company() . ' | ' . hudson_setting('site_headline'),
    'description' => hudson_setting('site_intro'),
    'canonical' => hudson_site_url(),
    'page' => 'home',
    'styles' => ['cart-products.css'],
]);
?>
<main id="main-content">
  <section class="store-hero"><div class="container"><h1><?= hudson_escape(hudson_setting('site_headline')) ?></h1><p class="lead"><?= nl2br(hudson_escape(hudson_setting('site_intro'))) ?></p></div></section>
  <section class="store-plans" id="plans" aria-label="Plans"><div class="container">
    <?php if (!$plans): ?><p>Plans are coming soon. <a class="text-link" href="/contact.php">Contact us</a> with any questions.</p><?php endif ?>
    <div class="cart-main cart-more-grid cart-products">
      <?php foreach ($plans as $plan):
          $product = hudson_cart_product_from_plan($plan);
          require HUDSON_ROOT . '/app/Views/partials/cart-product.php';
      endforeach;
      if (hudson_domains_enabled()):
          $product = hudson_cart_product_domain_search();
          require HUDSON_ROOT . '/app/Views/partials/cart-product.php';
      endif ?>
    </div>
  </div></section>
</main>
<script>document.querySelectorAll('.cart-product select:not(:disabled)').forEach(select=>select.addEventListener('change',()=>{select.closest('.cart-product').querySelector('.cart-product-price').textContent=select.selectedOptions[0].dataset.price}))</script>
<?php hudson_page_end(); ?>
