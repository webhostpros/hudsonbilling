<aside class="admin-sidebar">
  <nav aria-label="Administration">
    <a class="admin-overview-link<?= $view === 'dashboard' ? ' active' : '' ?>" href="<?= hudson_admin_url() ?>">Welcome</a>

    <details class="admin-nav-group" <?= in_array($view, ['clients','client','clients-delete-confirm','add-client','checkins'], true) ? 'open' : '' ?>>
      <summary>Clients <i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
      <div class="admin-nav-links">
        <a class="<?= in_array($view, ['clients', 'client', 'clients-delete-confirm'], true) ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'clients']) ?>">Clients</a>
        <a class="<?= $view === 'add-client' ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'add-client']) ?>">Add client</a>
        <a class="<?= $view === 'checkins' ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'checkins']) ?>">Check-ins</a>
      </div>
    </details>

    <details class="admin-nav-group" <?= in_array($view, ['tickets','ticket','open-support-ticket','predefined-replies','announcements','knowledge-base','downloads','network-issues','support-departments'], true) ? 'open' : '' ?>>
      <summary>Support <i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
      <div class="admin-nav-links">
        <a class="<?= in_array($view, ['tickets', 'ticket'], true) ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'tickets']) ?>">Help center</a>
        <a class="<?= $view === 'open-support-ticket' ? 'active' : '' ?>" href="<?=hudson_admin_url(['view'=>'open-support-ticket'])?>">Open support ticket</a>
        <a class="<?= $view === 'predefined-replies' ? 'active' : '' ?>" href="<?=hudson_admin_url(['view'=>'predefined-replies'])?>">Predefined replies</a>
        <a class="<?= $view === 'announcements' ? 'active' : '' ?>" href="<?=hudson_admin_url(['view'=>'announcements'])?>">Announcements</a>
        <a class="<?= $view === 'knowledge-base' ? 'active' : '' ?>" href="<?=hudson_admin_url(['view'=>'knowledge-base'])?>">Knowledge Base</a>
        <a class="<?= $view === 'downloads' ? 'active' : '' ?>" href="<?=hudson_admin_url(['view'=>'downloads'])?>">Downloads</a>
        <a class="<?= $view === 'network-issues' ? 'active' : '' ?>" href="<?=hudson_admin_url(['view'=>'network-issues'])?>">Network Issues</a>
        <a class="<?= $view === 'support-departments' ? 'active' : '' ?>" href="<?=hudson_admin_url(['view'=>'support-departments'])?>">Departments</a>
      </div>
    </details>

    <details class="admin-nav-group" <?= in_array($view, ['orders','billing','add-new-order','new-customer-service','client-add-service'], true) ? 'open' : '' ?>>
      <summary>Billing <i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
      <div class="admin-nav-links">
        <a class="<?= $view === 'orders' ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'orders']) ?>">Orders</a>
        <a class="<?= $view === 'billing' ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'billing']) ?>">Plans and pricing</a>
        <a class="<?= in_array($view,['add-new-order','new-customer-service','client-add-service'],true) ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'add-new-order']) ?>">Add new order</a>
      </div>
    </details>

    <details class="admin-nav-group" <?= in_array($view, ['hosting','vps','domains','addons'], true) ? 'open' : '' ?>>
      <summary>Services <i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
      <div class="admin-nav-links">
        <a class="<?= $view === 'hosting' ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'hosting']) ?>">Hosting</a>
        <a class="<?= $view === 'vps' ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'vps']) ?>">VPS</a>
        <a class="<?= $view === 'domains' ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'domains']) ?>">Domains</a>
        <a class="<?= $view === 'addons' ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'addons']) ?>">Addons</a>
      </div>
    </details>

    <details class="admin-nav-group" <?= $view === 'blocked-domains' ? 'open' : '' ?>>
      <summary>Security <i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
      <div class="admin-nav-links">
        <a class="<?= $view === 'blocked-domains' ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'blocked-domains']) ?>">Blocked domains</a>
      </div>
    </details>

    <details class="admin-nav-group" <?= in_array($view, ['servers','domain-settings','settings','updates','dns-zones','dns-zone','monitors','automation','sms'], true) ? 'open' : '' ?>>
      <summary>Tools <i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
      <div class="admin-nav-links">
        <a class="<?= $view === 'settings' ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'settings']) ?>">Settings</a>
        <a class="<?= $view === 'updates' ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'updates']) ?>">Updates</a>
        <a class="<?= $view === 'servers' ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'servers']) ?>">Servers</a>
        <a class="<?= $view === 'domain-settings' ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'domain-settings']) ?>">Domain settings</a>
        <a class="<?= in_array($view, ['dns-zones', 'dns-zone'], true) ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'dns-zones']) ?>">DNS manager</a>
        <a class="<?= $view === 'monitors' ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'monitors']) ?>">Monitors</a>
        <a class="<?= $view === 'automation' ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'automation']) ?>">Automation</a>
        <a class="<?= $view === 'sms' ? 'active' : '' ?>" href="<?= hudson_admin_url(['view' => 'sms']) ?>">Text messaging</a>
      </div>
    </details>
  </nav>
  <form method="post" class="admin-signout"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="admin_logout"><button type="submit">Sign out</button></form>
</aside>
