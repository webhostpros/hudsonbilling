<?php
declare(strict_types=1);

if ($view === 'clients-delete-confirm'):
    $hasBlockedClients = (bool) array_filter($deleteClients, static fn (array $row): bool => !empty($row['blocked']));
?>
  <div class="admin-heading"><div><p class="eyebrow">Delete customers</p><h1>Confirm account deletion</h1><p>Review every selected customer and plan. This confirmation applies to the entire selection.</p></div></div>
  <?php if (!$deleteClients): ?>
    <div class="admin-card"><h2>No accounts selected</h2><p>Return to Clients and choose the accounts you want to remove.</p><a class="button secondary" href="<?= hudson_admin_url(['view' => 'clients']) ?>">Back to clients</a></div>
  <?php else: ?>
    <section class="admin-card client-delete-confirmation">
      <div class="client-delete-warning"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i><div><h2>Delete <?= count($deleteClients) ?> customer account<?= count($deleteClients) === 1 ? '' : 's' ?>?</h2><p>Account profiles, unpaid local orders, saved free websites, tickets, and related local records will be permanently removed.</p></div></div>
      <div class="client-delete-review">
        <?php foreach ($deleteClients as $row): ?>
          <article>
            <div><strong><?= hudson_escape(trim($row['first_name'] . ' ' . $row['last_name'])) ?></strong><span><?= hudson_escape($row['email']) ?></span></div>
            <span class="account-status <?= hudson_escape($row['status']) ?>"><?= hudson_escape(ucfirst($row['status'])) ?></span>
            <div class="client-plan-list"><?php foreach ($row['plans'] as $plan): ?><span><?= hudson_escape($plan) ?></span><?php endforeach; ?></div>
            <?php if ($row['blocked']): ?><p class="client-delete-blocked"><i class="fa-solid fa-lock" aria-hidden="true"></i> Protected: <?= hudson_escape(implode(', ', $row['blocked'])) ?></p><?php else: ?><p class="client-delete-ready"><i class="fa-solid fa-check" aria-hidden="true"></i> Ready to delete</p><?php endif; ?>
          </article>
        <?php endforeach; ?>
      </div>
      <?php if ($hasBlockedClients): ?><div class="form-status error">This selection contains protected services or payment records. Nothing can be deleted until those customers are removed from the selection or their connected services are cancelled safely.</div><?php endif; ?>
      <div class="client-delete-actions">
        <form method="post"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="cancel_client_delete"><button class="button secondary" type="submit">Go back</button></form>
        <form method="post"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="delete_clients_confirmed"><button class="button client-delete-button" type="submit" <?= $hasBlockedClients ? 'disabled aria-disabled="true"' : '' ?>><i class="fa-solid fa-trash-can" aria-hidden="true"></i> Permanently delete selected accounts</button></form>
      </div>
    </section>
  <?php endif; ?>
<?php else: ?>
  <div class="admin-heading"><div><p class="eyebrow">Account management</p><h1>Clients</h1></div><a class="button" href="<?= hudson_admin_url(['view' => 'add-client']) ?>">Add client</a></div>
  <div class="client-admin-filters" aria-label="Filter clients by status">
    <?php foreach (['all' => 'All', 'active' => 'Active', 'pending' => 'Pending', 'cancelled' => 'Cancelled', 'fraud' => 'Fraud'] as $value => $label): ?>
      <a class="<?= $clientStatus === $value ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'clients', 'status' => $value]) ?>"><?= $label ?></a>
    <?php endforeach; ?>
  </div>
  <form method="get" class="admin-search"><input type="hidden" name="view" value="clients"><input type="hidden" name="status" value="<?= hudson_escape($clientStatus) ?>"><label class="sr-only" for="search">Search clients</label><input id="search" name="search" placeholder="Search name, email, or company" value="<?= hudson_escape((string) ($_GET['search'] ?? '')) ?>"><button class="button secondary" type="submit">Search</button></form>
  <form method="post" class="client-bulk-delete" data-client-delete-form>
    <?= hudson_csrf_field() ?><input type="hidden" name="action" value="prepare_client_delete">
    <div class="client-bulk-toolbar"><label><input type="checkbox" data-select-all> <span>Select all <?= count($clients) ?> in this view</span></label><button class="button client-delete-button" type="submit" disabled data-delete-selected><i class="fa-solid fa-trash-can" aria-hidden="true"></i> Delete selected</button></div>
    <div class="table-wrap"><table class="admin-table client-table"><thead><tr><th class="client-delete-column">Delete</th><th>Client</th><th>Status</th><th>Verification</th><th>Payment</th><th>Created</th><th></th></tr></thead><tbody>
      <?php if (!$clients): ?><tr><td colspan="7">No <?= $clientStatus === 'all' ? '' : hudson_escape($clientStatus) . ' ' ?>customer accounts found.</td></tr><?php endif; ?>
      <?php foreach ($clients as $row): ?><tr><td class="client-delete-column"><label><input type="checkbox" name="client_ids[]" value="<?= (int) $row['id'] ?>" data-client-select><span class="sr-only">Select <?= hudson_escape(trim($row['first_name'] . ' ' . $row['last_name'])) ?></span></label></td><td><strong><?= hudson_escape($row['first_name'] . ' ' . $row['last_name']) ?></strong><span><?= hudson_escape($row['email']) ?><?= $row['company'] ? ' · ' . hudson_escape($row['company']) : '' ?></span></td><td><span class="account-status <?= hudson_escape($row['status']) ?>"><?= hudson_escape(ucfirst($row['status'])) ?></span></td><td class="client-verification-cell"><span class="account-status <?=$row['_verification']==='Pending'?'pending':'active'?> client-verification-status"><?=hudson_escape($row['_verification'])?></span></td><td><?=$row['_payment_confirmed']?'Confirmed':'Pending'?></td><td><?= hudson_escape(date('M j, Y', strtotime($row['created_at']))) ?></td><td><a class="button client-manage-button" href="<?= hudson_admin_url(['view' => 'client', 'id' => $row['id']]) ?>">Manage</a></td></tr><?php endforeach; ?>
    </tbody></table></div>
  </form>
  <script>(()=>{const form=document.querySelector('[data-client-delete-form]');if(!form)return;const all=form.querySelector('[data-select-all]'),boxes=[...form.querySelectorAll('[data-client-select]')],button=form.querySelector('[data-delete-selected]');const update=()=>{const selected=boxes.filter(box=>box.checked).length;button.disabled=selected===0;button.textContent=selected?`Delete selected (${selected})`:'Delete selected';all.checked=boxes.length>0&&selected===boxes.length;all.indeterminate=selected>0&&selected<boxes.length};all.addEventListener('change',()=>{boxes.forEach(box=>box.checked=all.checked);update()});boxes.forEach(box=>box.addEventListener('change',update));update()})()</script>
<?php endif; ?>
