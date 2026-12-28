<?php
declare(strict_types=1);
$activeRegistrars = hudson_registrars_active();
$ownNameservers = implode(' and ', hudson_nameservers());
?>
<div class="admin-heading domain-admin-heading"><div><h1>Domain settings</h1></div></div>

<?php if (count($activeRegistrars) > 1): ?>
<section class="admin-card"><form method="post" class="portal-form"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="save_new_registrar">
  <div class="form-field"><label for="new_registrar">Buy new domains from</label><select id="new_registrar" name="provider" onchange="this.form.submit()"><?php foreach ($activeRegistrars as $provider): ?><option value="<?= $provider ?>" <?= $provider === hudson_registrar_for_new() ? 'selected' : '' ?>><?= hudson_escape(hudson_registrar_label($provider)) ?></option><?php endforeach ?></select><small>Domains you already have stay with the registrar that holds them.</small></div>
  <noscript><button class="button" type="submit">Save</button></noscript></form></section>
<?php endif ?>

<?php foreach (hudson_registrars() as $provider => $needs): $row = hudson_registrar_rows()[$provider] ?? []; $on = in_array($provider, $activeRegistrars, true); ?>
<details class="admin-card domain-admin-accordion" <?= $on || (string) ($_POST['provider'] ?? '') === $provider ? 'open' : '' ?>>
  <summary><span><?= hudson_escape($needs['label']) ?><?= $on ? ' · On' : '' ?></span><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
  <div class="domain-admin-accordion-body">
    <form method="post" class="portal-form admin-enom-form"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="save_registrar"><input type="hidden" name="provider" value="<?= $provider ?>">
      <p><?= hudson_escape($needs['help']) ?></p>
      <div class="form-grid">
        <?php if ($needs['username'] !== ''): ?><div class="form-field"><label for="<?= $provider ?>_username"><?= hudson_escape($needs['username']) ?></label><input id="<?= $provider ?>_username" name="username" autocomplete="off" value="<?= hudson_escape((string) ($row['username'] ?? '')) ?>"></div><?php endif ?>
        <div class="form-field"><label for="<?= $provider ?>_token"><?= hudson_escape($needs['token']) ?></label><input id="<?= $provider ?>_token" type="password" name="api_token" autocomplete="new-password" placeholder="<?= !empty($row['encrypted_token']) ? 'Saved ••••••••' : '' ?>"></div>
        <?php if ($needs['secret'] !== ''): ?><div class="form-field"><label for="<?= $provider ?>_secret"><?= hudson_escape($needs['secret']) ?></label><input id="<?= $provider ?>_secret" type="password" name="api_secret" autocomplete="new-password" placeholder="<?= !empty($row['encrypted_secret']) ? 'Saved ••••••••' : '' ?>"></div><?php endif ?>
      </div>
      <div class="enom-option-list">
        <label><input type="checkbox" name="active" <?= !empty($row['active']) ? 'checked' : '' ?>><span><strong>Sell domains through <?= hudson_escape($needs['label']) ?></strong></span></label>
        <?php if ($needs['sandbox']): ?><label><input type="checkbox" name="test_mode" <?= !empty($row['test_mode']) ? 'checked' : '' ?>><span><strong>Practice mode</strong><small>Uses the <?= hudson_escape($needs['label']) ?> sandbox, which has its own key and secret. No real domains are bought.</small></span></label><?php endif ?>
        <label><input type="checkbox" name="use_default_nameservers" <?= !empty($row['use_default_nameservers']) ? 'checked' : '' ?>><span><strong>Use <?= hudson_escape($needs['label']) ?> nameservers for new domains</strong><small><?= $ownNameservers !== '' ? 'When off, new domains use ' . hudson_escape($ownNameservers) . '.' : 'Add your own nameservers in Settings to use them instead.' ?></small></span></label>
      </div>
      <div class="registrar-actions"><button class="button" type="submit">Save <?= hudson_escape($needs['label']) ?></button><?php if (hudson_registrar_connected($provider)): ?><button class="button registrar-test" type="submit" form="test_<?= $provider ?>">Test connection</button><small><?= !empty($row['last_test_at']) ? hudson_escape($row['last_test_message'] . ' ' . date('M j, g:i a', strtotime((string) $row['last_test_at']))) : 'A test only reads. It never buys or changes anything.' ?></small><?php endif ?></div>
    </form>
    <?php if (hudson_registrar_connected($provider)): ?><form method="post" id="test_<?= $provider ?>" hidden><?= hudson_csrf_field() ?><input type="hidden" name="action" value="test_registrar"><input type="hidden" name="provider" value="<?= $provider ?>"></form><?php endif ?>
  </div>
</details>
<?php endforeach ?>

<details class="admin-card domain-admin-accordion domain-settings-pricing">
  <summary><span>Domain pricing</span><i class="fa-solid fa-chevron-down" aria-hidden="true"></i></summary>
  <div class="domain-admin-accordion-body domain-pricing-admin">
    <div class="admin-card-heading"><p>Set what customers pay, or fill in prices from <?=hudson_escape(hudson_registrar_label(hudson_registrar_for_new()))?>’s costs plus 20%.</p><form method="post"><?=hudson_csrf_field()?><input type="hidden" name="action" value="sync_domain_prices"><button class="button secondary" type="submit">Sync prices</button></form></div>
    <?php if(isset($_GET['price_synced'])):?><div class="form-status success"><?=(int)$_GET['price_synced']?> prices synchronized. <?=(int)($_GET['price_failed']??0)?> failed.</div><?php endif?>
    <form method="post" class="portal-form domain-price-form"><?=hudson_csrf_field()?><input type="hidden" name="action" value="save_domain_prices">
      <div class="domain-billing-grid"><?php foreach($domainPrices as$price):?><div class="domain-billing-row"><strong>.<?=hudson_escape($price['tld'])?></strong><?php foreach(['registration_price'=>'Register','transfer_price'=>'Transfer','renewal_price'=>'Renew','privacy_price'=>'Privacy']as$key=>$label):?><div class="form-field"><label><?=$label?></label><div class="money-input"><span><?=hudson_escape(hudson_currency_symbol())?></span><input type="number" min="0" max="100000" step="0.01" name="domain_prices[<?=hudson_escape($price['tld'])?>][<?=$key?>]" value="<?=number_format((float)$price[$key],2,'.','')?>" required></div></div><?php endforeach?></div><?php endforeach?></div>
      <button class="button" type="submit">Save domain prices</button>
    </form>
  </div>
</details>
