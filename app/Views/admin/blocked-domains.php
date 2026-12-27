<?php $blockedDomains=hudson_blocked_domains(); ?>
<div class="admin-heading"><div><h1>Blocked domains</h1></div></div>
<section class="admin-card blocked-domain-card">
  <form method="post" class="blocked-domain-add">
    <?=hudson_csrf_field()?><input type="hidden" name="action" value="add_blocked_domain">
    <label class="sr-only" for="blocked-domain-name">Domain name</label>
    <input id="blocked-domain-name" name="domain" placeholder="example.com" autocomplete="off" required>
    <button class="button" type="submit">Add domain</button>
  </form>
  <div class="blocked-domain-list">
    <?php if(!$blockedDomains):?><p>No domains are blocked.</p><?php endif?>
    <?php foreach($blockedDomains as$row):?><div class="blocked-domain-row"><strong><?=hudson_escape($row['domain_name'])?></strong><form method="post" onsubmit="return confirm('Remove this domain from the blocked list?')"><?=hudson_csrf_field()?><input type="hidden" name="action" value="remove_blocked_domain"><input type="hidden" name="blocked_domain_id" value="<?=(int)$row['id']?>"><button type="submit">Remove</button></form></div><?php endforeach?>
  </div>
</section>
