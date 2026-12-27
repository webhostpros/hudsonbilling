<?php
// One selected-item row for cart and checkout; product catalog cards are separate.
$cycleId = $product['id'] . '-cycle'; ?>
<article id="<?= hudson_escape($product['id']) ?>" class="commerce-item-row" data-product-type="<?= hudson_escape($product['type']) ?>" data-product-context="<?= hudson_escape($product['context']) ?>">
  <i class="fa-solid <?= hudson_escape($product['icon']) ?> commerce-item-icon" aria-hidden="true"></i>
  <h2 class="commerce-item-title"><?= hudson_escape($product['name']) ?></h2>
  <form method="post" action="<?= hudson_escape($product['form_action'] ?? '/cart/') ?>" class="commerce-item-form">
    <?= hudson_csrf_field() ?>
    <?php foreach ($product['fields'] as $name => $value): ?><input type="hidden" name="<?= hudson_escape($name) ?>" value="<?= hudson_escape((string) $value) ?>"><?php endforeach; ?>
    <?php if (!$product['cycle_editable']): ?><input type="hidden" name="term" value="<?= (int) $product['cycle_value'] ?>"><?php endif; ?>
    <label class="sr-only" for="<?= hudson_escape($cycleId) ?>">Billing cycle for <?= hudson_escape($product['name']) ?></label>
    <div class="cart-product-control commerce-item-control">
      <select id="<?= hudson_escape($cycleId) ?>" name="term" <?= $product['cycle_editable'] ? '' : 'disabled' ?> <?= $product['auto_submit'] ? 'onchange="this.form.requestSubmit()"' : '' ?>>
        <?php foreach ($product['cycle_options'] as $value => $label): ?><option value="<?= (int) $value ?>" <?= (int) $value === (int) $product['cycle_value'] ? 'selected' : '' ?>><?= hudson_escape($label) ?></option><?php endforeach; ?>
      </select>
      <?php if ($product['cycle_editable']): ?><i class="fa-solid fa-chevron-down" aria-hidden="true"></i><?php endif; ?>
    </div>
    <strong class="commerce-item-price"><?= hudson_escape($product['price']) ?></strong>
    <?php if ($product['auto_submit']): ?><noscript><button class="button" type="submit">Update</button></noscript><?php endif; ?>
    <button class="commerce-item-remove" type="submit" <?= $product['button_action'] !== null ? 'name="' . hudson_escape($product['button_action_name'] ?? 'action') . '" value="' . hudson_escape($product['button_action']) . '"' : '' ?>><i class="fa-solid fa-trash-can" aria-hidden="true"></i>Remove</button>
  </form>
</article>
