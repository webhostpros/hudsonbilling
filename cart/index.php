<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';
require_once HUDSON_ROOT . '/app/Support/cart_products.php';

$errors = [];
$user = hudson_current_user();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!hudson_verify_csrf()) throw new RuntimeException('Your session expired. Please try again.');
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'update_term') {
            hudson_cart_update_term((string) ($_POST['item_key'] ?? ''), (int) ($_POST['term'] ?? 0));
            hudson_redirect('/cart/');
        }
        if ($action === 'remove') {
            hudson_cart_remove((string) ($_POST['item_key'] ?? ''));
            hudson_redirect('/cart/?removed=1');
        }
        if ($action === 'add_plan') {
            $selectedPlan = hudson_service_plan((string) ($_POST['plan'] ?? ''));
            if (!$selectedPlan || !empty($selectedPlan['hidden'])) throw new InvalidArgumentException('Choose an available plan and billing cycle.');
            hudson_cart_add_plan((string) $selectedPlan['slug'], (int) ($_POST['term'] ?? 1), $_POST);
            hudson_redirect('/cart/?added=1');
        }
        throw new RuntimeException('That cart action is not available.');
    } catch (Throwable $e) {
        $errors[] = $e instanceof InvalidArgumentException || $e instanceof RuntimeException ? $e->getMessage() : 'The cart could not be updated safely.';
    }
}
try {
    $quote = hudson_cart_quote($user ? (int) $user['id'] : null);
} catch (Throwable $e) {
    $quote = ['items' => [], 'subtotal' => 0.0, 'total' => 0.0, 'currency' => hudson_currency()];
    $errors[] = $e instanceof RuntimeException ? $e->getMessage() : 'The cart is temporarily unavailable.';
}
hudson_report_cart(hudson_cart_items());
$mainPlans = [];
$plansBySlug = [];
$cartItemsByKey = [];
$selectedPlanMonths = [];
foreach (hudson_cart_items() as $cartItem) {
    $cartItemsByKey[hudson_cart_item_key($cartItem)] = $cartItem;
    if (!empty($cartItem['plan_slug']) && ($cartItem['type'] ?? '') !== 'addon') $selectedPlanMonths[$cartItem['plan_slug']] = (int) ($cartItem['months'] ?? 1);
}
try {
    $mainPlans = hudson_catalog_plans();
    $plansBySlug = array_column($mainPlans, null, 'slug');
    foreach ($cartItemsByKey as $cartItem) {
        $slug = (string) ($cartItem['plan_slug'] ?? '');
        if ($slug !== '' && !isset($plansBySlug[$slug])) {
            $selectedPlan = hudson_service_plan($slug);
            if ($selectedPlan) $plansBySlug[$slug] = $selectedPlan;
        }
    }
} catch (Throwable $e) {}

hudson_page_start([
    'title' => 'Cart | ' . hudson_company(),
    'description' => 'Review your order.',
    'canonical' => hudson_site_url('cart/'),
    'page' => 'cart',
    'styles' => ['cart-products.css'],
    'robots' => 'noindex, nofollow',
]);
?>
<main id="main-content" class="cart-main"><section class="account-stage grid-surface"><div class="container cart-shell">
  <div class="admin-heading"><div><h1>Your cart</h1><p>Choose a plan, review your products, and complete checkout.</p></div></div>
  <?php if (isset($_GET['added'])): ?><div class="form-status success">Added to your cart.</div><?php endif; ?>
  <?php if (isset($_GET['removed'])): ?><div class="form-status success">Removed from your cart.</div><?php endif; ?>
  <?php foreach ($errors as $error): ?><div class="form-status error"><?= hudson_escape($error) ?></div><?php endforeach; ?>
  <?php if (!$quote['items']): ?>
    <article class="admin-card cart-empty"><i class="fa-solid fa-cart-shopping" aria-hidden="true"></i><h2>Your cart is empty.</h2><p>Choose a plan below to get started.</p></article>
  <?php else: ?>
    <div class="cart-grid"><div class="admin-card commerce-item-list" aria-label="Cart items">
      <?php foreach ($quote['items'] as $line):
          $product = hudson_cart_product_from_item($line, $cartItemsByKey[$line['key']] ?? [], $plansBySlug);
          require HUDSON_ROOT . '/app/Views/partials/commerce-item-row.php';
      endforeach; ?>
    </div><aside class="admin-card cart-summary"><h2>Total</h2><div><span>Subtotal</span><strong><?=hudson_escape(hudson_money($quote['subtotal']))?></strong></div><div class="cart-total"><span>Order total</span><strong><?=hudson_escape(hudson_money($quote['total']))?></strong></div><a class="button" href="/account/checkout.php">Continue to checkout</a><?php if((float)$quote['total']>0):?><p>You choose how to pay at checkout.</p><?php endif?></aside></div>
  <?php endif; ?>
  <section class="cart-more-plans" aria-labelledby="cart-products-heading"><div class="cart-more-heading"><span></span><h2 id="cart-products-heading">All products</h2><span></span></div><div class="cart-more-grid cart-products">
    <?php foreach ($mainPlans as $plan):
        $selectedMonths = $selectedPlanMonths[$plan['slug']] ?? null;
        $product = hudson_cart_product_from_plan($plan, $selectedMonths, isset($selectedPlanMonths[$plan['slug']]));
        require HUDSON_ROOT . '/app/Views/partials/cart-product.php';
    endforeach;
    if (hudson_domains_enabled()) {
        $product = hudson_cart_product_domain_search();
        require HUDSON_ROOT . '/app/Views/partials/cart-product.php';
    } ?>
  </div></section>
</div></section></main>
<?php if(!$quote['items']&&!$errors): ?>
<script>(()=>{if(location.hash)return;const start=()=>requestAnimationFrame(()=>{const heading=document.getElementById('cart-products-heading');if(!heading)return;const root=document.documentElement,previous=root.style.scrollBehavior,offset=parseFloat(getComputedStyle(root).getPropertyValue('--header'))||78;root.style.scrollBehavior='auto';window.scrollTo(0,Math.max(0,heading.getBoundingClientRect().top+window.scrollY-offset-20));root.style.scrollBehavior=previous;});const ready=()=>{if(document.fonts)document.fonts.ready.then(start);else start();};if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',ready,{once:true});else ready();})()</script>
<?php endif?>
<script>(()=>{document.querySelectorAll('.cart-product[data-product-context="catalog"] select:not(:disabled)').forEach(select=>{select.addEventListener('change',()=>{select.closest('.cart-product').querySelector('.cart-product-price').textContent=select.selectedOptions[0].dataset.price;});});})();</script>
<?php hudson_page_end(); ?>
