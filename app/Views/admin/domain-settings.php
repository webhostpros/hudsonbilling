<?php declare(strict_types=1); ?>
<div class="admin-heading domain-admin-heading"><div><h1>Domain settings</h1></div></div>

<details class="admin-card domain-admin-accordion">
  <summary><span>eNom connection</span><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
  <form method="post" class="portal-form admin-enom-form domain-admin-accordion-body">
    <?=hudson_csrf_field()?><input type="hidden" name="action" value="save_enom_settings">
    <div class="form-grid"><div class="form-field"><label>Reseller username</label><input name="enom_username" value="<?=hudson_escape((string)($domainSettings['username']??''))?>"></div><div class="form-field"><label>API token</label><input type="password" name="enom_token" autocomplete="new-password" placeholder="<?=!empty($domainSettings['token_saved'])?'Saved token ••••••••':'Enter API token'?>"></div></div>
    <div class="enom-option-list">
      <label><input type="checkbox" name="active" <?=!empty($domainSettings['active'])?'checked':''?>><span><strong>Activate eNom integration</strong></span></label>
      <label><input type="checkbox" name="disable_irtp" <?=!empty($domainSettings['disable_irtp'])?'checked':''?>><span><strong>Disable IRTP</strong><small>Enabling this removes contact-verification notices. Leave off unless intentionally required.</small></span></label>
      <label><input type="checkbox" name="use_default_nameservers" <?=!empty($domainSettings['use_default_nameservers'])?'checked':''?>><span><strong>Use Default eNom Nameservers</strong></span></label>
      <label><input type="checkbox" checked disabled><span><strong>Require administrator approval for every new registration</strong></span></label>
    </div>
    <p>New domains use <?=hudson_escape(implode(' and ',hudson_nameservers())?:'the eNom nameservers')?>. Change this in <a href="<?=hudson_escape(hudson_admin_url(['view'=>'settings']))?>#services">Settings</a>.</p>
    <button class="button" type="submit">Save eNom settings</button>
  </form>
</details>

<details class="admin-card domain-admin-accordion">
  <summary><span>Connection test</span><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
  <form method="post" class="domain-admin-accordion-body">
    <?=hudson_csrf_field()?><input type="hidden" name="action" value="test_enom">
    <p>This performs a harmless read-only domain availability check. It cannot register, transfer, renew, modify, or charge a domain.</p>
    <button class="button secondary" type="submit">Test connection</button>
    <?php if(!empty($domainSettings['last_test_at'])):?><p><?=hudson_escape((string)$domainSettings['last_test_message'])?> · <?=hudson_escape((string)$domainSettings['last_test_at'])?></p><?php endif?>
  </form>
</details>

<details class="admin-card domain-admin-accordion domain-settings-pricing">
  <summary><span>Domain pricing</span><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
  <div class="domain-admin-accordion-body domain-pricing-admin">
    <div class="admin-card-heading"><p>Manage customer domain prices or synchronize eNom wholesale costs with the configured markup.</p><form method="post"><?=hudson_csrf_field()?><input type="hidden" name="action" value="sync_domain_prices"><button class="button secondary" type="submit">Sync eNom prices</button></form></div>
    <?php if(isset($_GET['price_synced'])):?><div class="form-status success"><?=(int)$_GET['price_synced']?> prices synchronized. <?=(int)($_GET['price_failed']??0)?> failed.</div><?php endif?>
    <form method="post" class="portal-form domain-price-form"><?=hudson_csrf_field()?><input type="hidden" name="action" value="save_domain_prices">
      <div class="domain-billing-grid"><?php foreach($domainPrices as$price):?><div class="domain-billing-row"><strong>.<?=hudson_escape($price['tld'])?></strong><?php foreach(['registration_price'=>'Register','transfer_price'=>'Transfer','renewal_price'=>'Renew','privacy_price'=>'Privacy']as$key=>$label):?><div class="form-field"><label><?=$label?></label><div class="money-input"><span><?=hudson_escape(hudson_currency_symbol())?></span><input type="number" min="0" max="100000" step="0.01" name="domain_prices[<?=hudson_escape($price['tld'])?>][<?=$key?>]" value="<?=number_format((float)$price[$key],2,'.','')?>" required></div></div><?php endforeach?></div><?php endforeach?></div>
      <button class="button" type="submit">Save domain prices</button>
    </form>
  </div>
</details>
