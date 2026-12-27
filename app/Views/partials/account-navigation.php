<?php
$accountNavigationView = (string) ($accountNavigationView ?? $view ?? 'overview');
$accountNavigationCancelled = (bool) ($cancelledAccount ?? false);
$servicesNavigationOpen = in_array($accountNavigationView, ['services', 'service'], true);
$billingNavigationOpen = in_array($accountNavigationView, ['billing'], true);
$domainsNavigationOpen = $accountNavigationView === 'domains';
$helpNavigationOpen = in_array($accountNavigationView, ['tickets', 'ticket', 'downloads'], true);
?>
<nav class="account-navigation" aria-label="Account navigation">
  <?php if (!$accountNavigationCancelled): ?>
    <a class="account-nav-link overview-link <?= $accountNavigationView === 'overview' ? 'active' : '' ?>" href="/account/">Overview</a>
    <details class="account-nav-group" <?= $servicesNavigationOpen ? 'open' : '' ?>>
      <summary class="<?= $servicesNavigationOpen ? 'active' : '' ?>"><span>Services</span><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
      <div class="account-nav-subitems"><a class="<?= in_array($accountNavigationView, ['services', 'service'], true) ? 'active' : '' ?>" href="/account/?view=services">Your services</a><a href="/cart/">Add another service</a></div>
    </details>
    <details class="account-nav-group" <?= $billingNavigationOpen ? 'open' : '' ?>>
      <summary class="<?= $billingNavigationOpen ? 'active' : '' ?>"><span>Billing</span><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
      <div class="account-nav-subitems"><a class="<?= $accountNavigationView === 'billing' ? 'active' : '' ?>" href="/account/?view=billing">Upcoming and due</a><a href="/account/?view=billing#billing-history">Billing history</a></div>
    </details>
    <details class="account-nav-group" <?= $domainsNavigationOpen ? 'open' : '' ?>>
      <summary class="<?= $domainsNavigationOpen ? 'active' : '' ?>"><span>Domains</span><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
      <div class="account-nav-subitems"><a class="<?= $domainsNavigationOpen ? 'active' : '' ?>" href="/account/domains.php">Your domains</a><?php if (hudson_domains_enabled()): ?><a href="/domains/">Register a domain</a><?php endif ?></div>
    </details>
  <?php endif; ?>
  <details class="account-nav-group" <?= $helpNavigationOpen ? 'open' : '' ?>>
    <summary class="<?= $helpNavigationOpen ? 'active' : '' ?>"><span>Help Center</span><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
    <div class="account-nav-subitems"><a class="<?= in_array($accountNavigationView, ['tickets', 'ticket'], true) ? 'active' : '' ?>" href="/account/?view=tickets">Your tickets</a><a href="/help-center/?ticket=1">Open a ticket</a><a href="/knowledgebase/">Knowledge Base</a><?php if (!$accountNavigationCancelled): ?><a class="<?= $accountNavigationView === 'downloads' ? 'active' : '' ?>" href="/account/?view=downloads">Downloads</a><?php endif; ?></div>
  </details>
  <?php if (($user['role'] ?? '') === 'admin'): ?><a class="account-sidebar-admin" href="<?= hudson_escape(hudson_admin_url()) ?>">Admin</a><?php endif; ?>
  <form method="post" action="/account/" class="nav-signout"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="logout"><button type="submit">Sign out</button></form>
</nav>
