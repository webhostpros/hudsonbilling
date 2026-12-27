<?php
// Catalog product card. Selected cart/checkout items use commerce-item-row.php.
$cycleId = $product['id'] . '-cycle';
?>
<article id="<?= hudson_escape($product['id']) ?>" class="admin-card cart-product" data-product-type="<?= hudson_escape($product['type']) ?>" data-product-context="<?= hudson_escape($product['context']) ?>">
  <header class="cart-product-heading"><i class="fa-solid <?= hudson_escape($product['icon']) ?>" aria-hidden="true"></i><h2><?= hudson_escape($product['name']) ?></h2></header>
  <p class="cart-product-details" <?= $product['details'] === '' ? 'aria-hidden="true"' : '' ?>><?= hudson_escape($product['details']) ?></p>
  <strong class="cart-product-price" <?= $product['price'] === '' ? 'aria-hidden="true"' : '' ?>><?= hudson_escape($product['price']) ?></strong>
  <form method="post" action="/cart/" class="cart-product-form">
    <?= hudson_csrf_field() ?>
    <?php foreach ($product['fields'] as $name => $value): ?><input type="hidden" name="<?= hudson_escape($name) ?>" value="<?= hudson_escape((string) $value) ?>"><?php endforeach; ?>
    <?php if (!$product['cycle_editable']): ?><input type="hidden" name="term" value="<?= (int) $product['cycle_value'] ?>"><?php endif; ?>
    <label class="sr-only" for="<?= hudson_escape($cycleId) ?>">Billing cycle for <?= hudson_escape($product['name']) ?></label>
    <div class="cart-product-control">
      <select id="<?= hudson_escape($cycleId) ?>" name="term" <?= $product['cycle_editable'] ? '' : 'disabled' ?> <?= $product['auto_submit'] ? 'onchange="this.form.requestSubmit()"' : '' ?>>
        <?php foreach ($product['cycle_options'] as $value => $label): ?><option data-price="<?= hudson_escape($product['cycle_prices'][$value] ?? $product['price']) ?>" value="<?= (int) $value ?>" <?= (int) $value === (int) $product['cycle_value'] ? 'selected' : '' ?>><?= hudson_escape($label) ?></option><?php endforeach; ?>
      </select>
      <?php if ($product['cycle_editable']): ?><i class="fa-solid fa-chevron-down" aria-hidden="true"></i><?php endif; ?>
    </div>
    <?php if ($product['auto_submit']): ?><noscript><button class="button cart-product-action" type="submit">Update</button></noscript><?php endif; ?>
    <?php if ($product['button_href'] !== null): ?><a class="button cart-product-action" href="<?= hudson_escape($product['button_href']) ?>"><?= hudson_escape($product['button_label']) ?></a>
    <?php else: ?><button class="button cart-product-action" type="submit" <?= $product['button_action'] !== null ? 'name="action" value="' . hudson_escape($product['button_action']) . '"' : '' ?> <?= $product['available'] ? '' : 'disabled' ?>><?= hudson_escape($product['button_label']) ?></button><?php endif; ?>
  </form>
</article>
