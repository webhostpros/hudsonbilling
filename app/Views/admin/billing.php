<?php
declare(strict_types=1);
$billingPlans = $hostingMappings = $vpsMappings = $hudsonServers = $virtualizorServers = $vpsCatalogs = $hudsonPlanCatalogs = $hudsonPlanErrors = [];
try {
    $billingPlans = hudson_database()->query('SELECT sp.*,(SELECT COUNT(*) FROM service_orders so WHERE so.service_plan_id=sp.id) AS order_count FROM service_plans sp ORDER BY sp.sort_order,sp.name')->fetchAll();
    $hostingMappings = hudson_hosting_plan_mappings();
    foreach (hudson_vps_plan_mappings() as $row) $vpsMappings[(int) $row['id']] = $row;
    foreach (hudson_external_servers() as $server) {
        if (empty($server['active']) || $server['connection_status'] !== 'connected') continue;
        $serverId = (int) $server['id'];
        $full = hudson_external_server($serverId, true);
        if (!$full) continue;
        if ($server['server_type'] === 'hudsonpanel') {
            $hudsonServers[$serverId] = $server;
            try { $hudsonPlanCatalogs[$serverId] = hudson_hudsonpanel_plans($full); }
            catch (Throwable $exception) { $hudsonPlanErrors[] = $server['name'] . ' did not return its plans. Check its connection on the Servers page.'; }
        } elseif ($server['server_type'] === 'virtualizor') {
            $virtualizorServers[$serverId] = $server;
            try { $vpsCatalogs[$serverId] = hudson_vps_catalog($full); }
            catch (Throwable $exception) { $hudsonPlanErrors[] = $server['name'] . ' did not return its plans. Check its connection on the Servers page.'; }
        }
    }
} catch (Throwable $exception) {
    $hudsonPlanErrors[] = 'Plans could not be fully loaded. ' . $exception->getMessage();
}
$openPlanId = max(0, (int) ($_GET['open_plan'] ?? 0));
$typeLabels = ['hosting' => 'Hosting', 'vps' => 'VPS', 'other' => 'Other product or service'];
$limitFields = ['website_limit' => 'Websites', 'storage_gb' => 'Storage (GB)', 'cpu_cores' => 'CPU cores', 'memory_gb' => 'Memory (GB)', 'bandwidth_gb' => 'Transfer (GB)'];
$newPlan = ['id' => 0, 'name' => '', 'description' => '', 'service_type' => 'hosting', 'billing_mode' => 'recurring', 'features' => '', 'active' => 1, 'hidden' => 0, 'order_count' => 0, 'monthly_enabled' => 1];
?>
<div class="admin-heading"><div><h1>Plans and pricing</h1></div></div>
<?php foreach ($hudsonPlanErrors as $error): ?><div class="form-status error"><?= hudson_escape($error) ?></div><?php endforeach ?>
<div class="billing-plan-editor">
<?php foreach ([$newPlan, ...$billingPlans] as $plan):
    $id = (int) $plan['id'];
    $field = 'plan_' . $id . '_';
    $locked = (int) $plan['order_count'] > 0;
    $hostingMap = $hostingMappings[$id] ?? [];
    $vpsMap = $vpsMappings[$id] ?? [];
    $state = $id === 0 ? '' : (!empty($plan['hidden']) ? 'Hidden' : (!empty($plan['active']) ? 'Available' : 'Not available')); ?>
<details class="admin-card billing-plan-card billing-plan-accordion<?= $id === 0 ? ' billing-plan-add' : '' ?>" <?= ($id > 0 && $openPlanId === $id) || ($id === 0 && !$billingPlans) ? 'open' : '' ?>>
  <summary><strong><?= $id === 0 ? 'Add new plan' : hudson_escape($plan['name']) ?></strong><span><?= $state ?> <i class="fa-solid fa-chevron-down" aria-hidden="true"></i></span></summary>
  <form method="post" class="portal-form billing-plan-form" data-plan-form><?= hudson_csrf_field() ?><input type="hidden" name="action" value="save_billing_plan"><input type="hidden" name="id" value="<?= $id ?>">
    <div class="form-grid">
      <div class="form-field"><label for="<?= $field ?>name">Plan name</label><input id="<?= $field ?>name" name="name" maxlength="120" value="<?= hudson_escape($plan['name']) ?>" required></div>
      <div class="form-field"><label for="<?= $field ?>description">Description</label><input id="<?= $field ?>description" name="description" maxlength="255" value="<?= hudson_escape($plan['description']) ?>" required></div>
    </div>
    <div class="form-grid">
      <div class="form-field"><label for="<?= $field ?>type">Service</label><select id="<?= $field ?>type" name="service_type" data-plan-type <?= $locked ? 'disabled title="Locked because customers have ordered this plan."' : '' ?>><?php foreach ($typeLabels as $value => $label): ?><option value="<?= $value ?>" <?= $plan['service_type'] === $value ? 'selected' : '' ?>><?= $label ?></option><?php endforeach ?></select><?php if ($locked): ?><input type="hidden" name="service_type" value="<?= hudson_escape($plan['service_type']) ?>"><?php endif ?></div>
      <div class="form-field"><label for="<?= $field ?>mode">Billing mode</label><select id="<?= $field ?>mode" name="billing_mode"><option value="recurring">Recurring</option><option value="one_time" <?= $plan['billing_mode'] === 'one_time' ? 'selected' : '' ?>>One-time purchase</option></select></div>
    </div>
    <div class="form-grid"><?php foreach ($limitFields as $key => $label): ?><div class="form-field"><label for="<?= $field . $key ?>"><?= $label ?></label><input id="<?= $field . $key ?>" type="number" min="1" name="<?= $key ?>" value="<?= !empty($plan[$key]) ? (int) $plan[$key] : '' ?>" placeholder="Optional"></div><?php endforeach ?></div>
    <div class="form-field"><label for="<?= $field ?>features">Features, one per line</label><textarea id="<?= $field ?>features" name="features" rows="3" placeholder="Free SSL certificates"><?= hudson_escape((string) $plan['features']) ?></textarea></div>
    <section class="billing-api-options" data-plan-section="hosting" hidden><h3>Set up accounts in HudsonPanel</h3>
      <?php if (!$hudsonServers): ?><p>Optional. Connect a server on the <a href="<?= hudson_escape(hudson_admin_url(['view' => 'servers'])) ?>">Servers page</a> to create hosting accounts automatically. Until then, you set up each order by hand.</p>
      <?php else: ?><div class="form-grid" data-server-plans>
        <div class="form-field"><label for="<?= $field ?>hserver">Server</label><select id="<?= $field ?>hserver" name="hosting_external_server_id" data-server><option value="">Set up by hand</option><?php foreach ($hudsonServers as $serverId => $server): ?><option value="<?= $serverId ?>" <?= (int) ($hostingMap['external_server_id'] ?? 0) === $serverId ? 'selected' : '' ?>><?= hudson_escape($server['name']) ?></option><?php endforeach ?></select></div>
        <div class="form-field"><label for="<?= $field ?>hplan">HudsonPanel plan</label><select id="<?= $field ?>hplan" name="hosting_provider_plan_id" data-server-plan><option value="">Choose a plan</option><?php foreach ($hudsonPlanCatalogs as $serverId => $remotePlans) foreach ($remotePlans as $remote): ?><option value="<?= (int) $remote['id'] ?>" data-server-id="<?= $serverId ?>" <?= (int) ($hostingMap['external_server_id'] ?? 0) === $serverId && (int) ($hostingMap['provider_plan_id'] ?? 0) === (int) $remote['id'] ? 'selected' : '' ?>><?= hudson_escape($remote['name']) ?></option><?php endforeach ?></select></div>
      </div><?php endif ?>
    </section>
    <section class="billing-api-options" data-plan-section="vps" hidden><h3>Create servers in Virtualizor</h3>
      <?php if (!$virtualizorServers): ?><p>Optional. Connect Virtualizor on the <a href="<?= hudson_escape(hudson_admin_url(['view' => 'servers'])) ?>">Servers page</a> to create VPS servers from here. Until then, you set up each order by hand.</p>
      <?php else: ?><div class="form-grid" data-server-plans>
        <div class="form-field"><label for="<?= $field ?>vserver">Virtualizor server</label><select id="<?= $field ?>vserver" name="external_server_id" data-server><option value="">Set up by hand</option><?php foreach ($virtualizorServers as $serverId => $server): ?><option value="<?= $serverId ?>" <?= (int) ($vpsMap['external_server_id'] ?? 0) === $serverId ? 'selected' : '' ?>><?= hudson_escape($server['name']) ?></option><?php endforeach ?></select></div>
        <div class="form-field"><label for="<?= $field ?>vplan">Virtualizor plan</label><select id="<?= $field ?>vplan" name="virtualizor_plan_id" data-server-plan><option value="">Choose a KVM plan</option><?php foreach ($vpsCatalogs as $serverId => $catalog) foreach ($catalog['plans'] as $remote): ?><option value="<?= (int) $remote['id'] ?>" data-server-id="<?= $serverId ?>" <?= (int) ($vpsMap['external_server_id'] ?? 0) === $serverId && (int) ($vpsMap['virtualizor_plan_id'] ?? 0) === (int) $remote['id'] ? 'selected' : '' ?>><?= hudson_escape($remote['name']) ?> · <?= (int) $remote['ram'] ?> MB / <?= (int) $remote['space'] ?> GB</option><?php endforeach ?></select></div>
        <div class="form-field"><label for="<?= $field ?>vos">System template</label><select id="<?= $field ?>vos" name="virtualizor_os_id" data-server-plan><option value="">Choose a KVM template</option><?php foreach ($vpsCatalogs as $serverId => $catalog) foreach ($catalog['templates'] as $template): ?><option value="<?= (int) $template['id'] ?>" data-server-id="<?= $serverId ?>" <?= (int) ($vpsMap['external_server_id'] ?? 0) === $serverId && (int) ($vpsMap['virtualizor_os_id'] ?? 0) === (int) $template['id'] ? 'selected' : '' ?>><?= hudson_escape($template['name']) ?></option><?php endforeach ?></select></div>
      </div><?php endif ?>
    </section>
    <div class="billing-price-grid"><?php foreach (hudson_billing_terms() as $months => $label): $key = hudson_billing_price_column($months); ?><div class="form-field"><label for="<?= $field . $key ?>"><?= $label ?></label><div class="money-input term-money-input"><span><?= hudson_escape(hudson_currency_symbol()) ?></span><input id="<?= $field . $key ?>" type="number" min="0" max="100000" step="0.01" name="<?= $key ?>" value="<?= number_format((float) ($plan[$key] ?? 0), 2, '.', '') ?>" required><input type="checkbox" name="term_enabled[<?= $key ?>]" value="1" <?= !empty($plan[hudson_billing_enabled_column($months)]) ? 'checked' : '' ?> aria-label="Offer <?= $label ?> billing"></div></div><?php endforeach ?></div>
    <div class="billing-plan-actions"><button class="button" type="submit"><?= $id === 0 ? 'Add plan' : 'Save plan' ?></button><label class="addon-active"><input type="checkbox" name="active" value="1" <?= !empty($plan['active']) ? 'checked' : '' ?>> Available</label><label class="addon-active"><input type="checkbox" name="hidden" value="1" <?= !empty($plan['hidden']) ? 'checked' : '' ?>> Hide from catalog</label></div>
  </form>
  <?php if ($id > 0): ?><form method="post" class="billing-plan-delete" onsubmit="return confirm('Remove this plan? Plans customers have ordered cannot be removed.')"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="delete_billing_plan"><input type="hidden" name="id" value="<?= $id ?>"><button type="submit"><i class="fa-solid fa-trash-can" aria-hidden="true"></i> Remove</button></form><?php endif ?>
</details>
<?php endforeach ?>
</div>
<script>(()=>{document.querySelectorAll('[data-plan-form]').forEach(form=>{const type=form.querySelector('[data-plan-type]'),show=()=>form.querySelectorAll('[data-plan-section]').forEach(section=>section.hidden=section.dataset.planSection!==type.value);type.addEventListener('change',show);show();form.querySelectorAll('[data-server-plans]').forEach(group=>{const server=group.querySelector('[data-server]'),filter=()=>group.querySelectorAll('[data-server-plan]').forEach(select=>{for(const option of select.options)option.hidden=Boolean(option.dataset.serverId)&&option.dataset.serverId!==server.value;if(select.selectedOptions[0]?.hidden)select.value=''});server.addEventListener('change',filter);filter()})})})()</script>
