<?php
$registeredDomains = count(array_filter($adminDomains, static fn(array $domain): bool => in_array((string) ($domain['registration_status'] ?? ''), ['active', 'registered', 'complete'], true)));
$activeDns = count(array_filter($adminDomains, static fn(array $domain): bool => in_array((string) ($domain['dns_status'] ?? ''), ['active', 'verified', 'managed'], true)));
?>
<div class="admin-heading domain-admin-heading">
  <div><h1>Domains</h1></div>
</div>
<?php if (!empty($_SESSION['domain_note'])): ?><div class="form-status error"><?= hudson_escape((string) $_SESSION['domain_note']) ?></div><?php unset($_SESSION['domain_note']); endif; ?>

<div class="metric-grid domain-admin-metrics">
  <article><span>Managed domains</span><strong><?= count($adminDomains) ?></strong></article>
  <article><span>Pending approvals</span><strong><?= count($pendingOrders) ?></strong></article>
  <article><span>Registered</span><strong><?= $registeredDomains ?></strong></article>
  <article><span>DNS active</span><strong><?= $activeDns ?></strong></article>
</div>

<div class="table-wrap domain-records-table">
  <table class="admin-table">
    <thead><tr><th>Domain</th><th>Customer</th><th>Registration</th><th>DNS</th><th>Expiration / Due</th><th>Privacy</th></tr></thead>
    <tbody>
      <?php if (!$adminDomains): ?><tr><td colspan="6">No domain records yet.</td></tr><?php endif; ?>
      <?php foreach ($adminDomains as $domain): ?>
        <tr>
          <td><strong><?= hudson_escape($domain['domain_name']) ?></strong><span><?= hudson_escape($domain['registration_relationship']) ?><?= $domain['registration_relationship'] !== 'external' && $domain['registrar_provider'] ? ' · ' . hudson_escape(hudson_registrar_label((string) $domain['registrar_provider'])) : '' ?></span></td>
          <td><?= hudson_escape($domain['first_name'] . ' ' . $domain['last_name']) ?><span><?= hudson_escape($domain['email']) ?></span></td>
          <td><?= hudson_escape(str_replace('_', ' ', $domain['registration_status'])) ?><span><?= hudson_escape($domain['payment_status']) ?></span></td>
          <td><?= hudson_escape(str_replace('_', ' ', $domain['dns_status'])) ?></td>
          <td><?= hudson_escape($domain['actual_expiration_date'] ?: 'Unknown') ?><span>Due <?= hudson_escape($domain['renewal_due_date'] ?: 'Unknown') ?></span></td>
          <td><?= hudson_escape($domain['privacy_verified_status']) ?></td>
        </tr>
      <?php endforeach; ?>
    </tbody>
  </table>
</div>

<details class="admin-card domain-admin-accordion">
  <summary><span>Paid domain approvals</span><strong><?= count($pendingOrders) ?></strong><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
  <div class="domain-admin-accordion-body">
    <?php if (!$pendingOrders): ?><p>No paid domain approvals are waiting.</p><?php else: ?><div class="domain-request-list"><?php foreach ($pendingOrders as $order): ?><div class="domain-request-row"><div><strong><?= hudson_escape($order['domain_name']) ?></strong><span><?= hudson_escape(ucfirst($order['order_type']) . ' · ' . $order['first_name'] . ' ' . $order['last_name'] . ' · ' . $order['email']) ?></span></div><form method="post" onsubmit="return confirm('Send this paid order to the registrar? It will be charged to your registrar account.')"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="approve_domain_order"><input type="hidden" name="domain_order_id" value="<?= (int) $order['id'] ?>"><button class="button" type="submit">Approve and submit</button></form></div><?php endforeach; ?></div><?php endif; ?>
  </div>
</details>

<details class="admin-card domain-admin-accordion">
  <summary><span>Transfer-key approvals</span><strong><?= count($transferRequests) ?></strong><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
  <div class="domain-admin-accordion-body">
    <?php if (!$transferRequests): ?><p>No transfer-key approvals are waiting.</p><?php else: ?><div class="domain-request-list"><?php foreach ($transferRequests as $request): ?><div class="domain-request-row"><div><strong><?= hudson_escape($request['domain_name']) ?></strong><span><?= hudson_escape($request['first_name'] . ' ' . $request['last_name'] . ' · ' . $request['email']) ?></span></div><form method="post"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="approve_transfer_code"><input type="hidden" name="request_id" value="<?= (int) $request['id'] ?>"><button class="button secondary" type="submit">Approve and retrieve</button></form></div><?php endforeach; ?></div><?php endif; ?>
  </div>
</details>
