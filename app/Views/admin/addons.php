<?php
declare(strict_types=1);
$addons = [];
$addonPlans = [];
try {
    $addons = hudson_service_addons();
    $addonPlans = hudson_database()->query("SELECT id,slug,name,service_type FROM service_plans WHERE active=1 ORDER BY sort_order,name")->fetchAll();
} catch (Throwable $exception) {
    $errors[] = 'Addons could not be loaded. Open Updates and finish the database update.';
}
$priceFields = ['monthly_price'=>'Monthly','annual_price'=>'Yearly','two_year_price'=>'2 years','three_year_price'=>'3 years','four_year_price'=>'4 years','five_year_price'=>'5 years'];
$openAddonId = max(0, (int) ($_GET['open_addon'] ?? 0));
?>
<div class="admin-heading"><div><p class="eyebrow">Services</p><h1>Addons</h1><p>Create optional services, set term pricing, and choose which Element plans can use each addon.</p></div></div>

<details class="admin-card addon-create-card addon-accordion">
  <summary><span><i class="fa-solid fa-plus" aria-hidden="true"></i> Add an addon service</span><i class="fa-solid fa-chevron-down addon-accordion-chevron" aria-hidden="true"></i></summary>
  <form method="post" class="portal-form addon-editor"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="save_addon">
    <div class="form-grid"><div class="form-field"><label for="new_addon_name">Addon name</label><input id="new_addon_name" name="name" required></div><div class="form-field"><label for="new_addon_description">Description</label><input id="new_addon_description" name="description" required></div></div>
    <div class="form-field"><label>Billing type<select name="billing_mode"><option value="recurring">Recurring</option><option value="one_time">One-time payment (no renewals)</option></select></label></div>
    <label class="addon-active"><input type="checkbox" name="active" value="1" checked> Active</label>
    <div class="addon-plan-options"><strong>Connect to services</strong><div><?php foreach ($addonPlans as $plan): ?><label><input type="checkbox" name="plan_ids[]" value="<?= (int) $plan['id'] ?>"><span><?= hudson_escape($plan['name']) ?></span></label><?php endforeach; ?></div></div>
    <div class="billing-price-grid"><?php foreach ($priceFields as $key => $label): ?><div class="form-field" data-addon-price-term="<?=hudson_escape($key)?>"><label><?= $label ?></label><div class="money-input term-money-input"><span><?=hudson_escape(hudson_currency_symbol())?></span><input type="number" min="0" max="100000" step="0.01" name="<?= $key ?>" value="0.00" required><input type="checkbox" name="term_enabled[<?= $key ?>]" value="1" checked aria-label="Enable <?= $label ?> billing"></div></div><?php endforeach; ?></div>
    <button class="button" type="submit"><i class="fa-solid fa-plus" aria-hidden="true"></i> Create addon</button>
  </form>
</details>

<div class="addon-admin-list">
  <?php foreach ($addons as $addon): ?>
    <details class="admin-card addon-admin-card addon-accordion" <?= $openAddonId === (int) $addon['id'] ? 'open' : '' ?>>
      <summary>
        <strong><?= hudson_escape($addon['name']) ?></strong>
        <span class="addon-accordion-status"><?= $addon['active'] ? 'Active' : 'Inactive' ?><i class="fa-solid fa-chevron-down addon-accordion-chevron" aria-hidden="true"></i></span>
      </summary>
      <form method="post" class="portal-form addon-editor"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="save_addon"><input type="hidden" name="id" value="<?= (int) $addon['id'] ?>"><div class="form-field"><label>Billing type<select name="billing_mode"><option value="recurring" <?=($addon['billing_mode']??'recurring')==='recurring'?'selected':''?>>Recurring</option><option value="one_time" <?=($addon['billing_mode']??'recurring')==='one_time'?'selected':''?>>One-time payment (no renewals)</option></select></label></div>
        <div class="form-grid"><div class="form-field"><label>Name</label><input name="name" value="<?= hudson_escape($addon['name']) ?>" required></div><div class="form-field"><label>Description</label><input name="description" value="<?= hudson_escape($addon['description']) ?>" required></div></div>
        <div class="addon-plan-options"><strong>Connected services</strong><div><?php foreach ($addonPlans as $plan): ?><label><input type="checkbox" name="plan_ids[]" value="<?= (int) $plan['id'] ?>" <?= in_array((int) $plan['id'], $addon['plan_ids'], true) ? 'checked' : '' ?>><span><?= hudson_escape($plan['name']) ?></span></label><?php endforeach; ?></div></div>
        <div class="billing-price-grid"><?php foreach ($priceFields as $key => $label): $enabledKey=str_replace('_price','_enabled',$key); ?><div class="form-field" data-addon-price-term="<?=hudson_escape($key)?>"><label><?= $label ?></label><div class="money-input term-money-input"><span><?=hudson_escape(hudson_currency_symbol())?></span><input type="number" min="0" max="100000" step="0.01" name="<?= $key ?>" value="<?= number_format((float) $addon[$key], 2, '.', '') ?>" required><input type="checkbox" name="term_enabled[<?= $key ?>]" value="1" <?= !empty($addon[$enabledKey])?'checked':'' ?> aria-label="Enable <?= $label ?> billing"></div></div><?php endforeach; ?></div>
        <div class="addon-actions"><button class="button" type="submit"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i> Save addon</button><label class="addon-active"><input type="checkbox" name="active" value="1" <?= $addon['active'] ? 'checked' : '' ?>> Active</label></div>
      </form>
      <form method="post" class="addon-delete-form" onsubmit="return confirm('Remove this addon from the catalog?')"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="delete_addon"><input type="hidden" name="id" value="<?= (int) $addon['id'] ?>"><button type="submit"><i class="fa-solid fa-trash-can" aria-hidden="true"></i> Remove</button></form>
    </details>
  <?php endforeach; ?>
</div>

<script>(()=>{document.querySelectorAll('.addon-editor').forEach(form=>{const mode=form.querySelector('[name="billing_mode"]');const sync=()=>{const once=mode.value==='one_time';form.querySelectorAll('[data-addon-price-term]').forEach(field=>{const first=field.dataset.addonPriceTerm==='monthly_price';field.style.display=once&&!first?'none':'';if(first){field.querySelector('label').textContent=once?'One-time price':'Monthly';const flag=field.querySelector('input[type="checkbox"]');flag.style.display=once?'none':'';if(once)flag.checked=true;}});};mode.addEventListener('change',sync);sync();});})()</script>
