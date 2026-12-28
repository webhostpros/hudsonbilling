<?php
declare(strict_types=1);
$servers=[];$serverPageError='';
try{$servers=hudson_external_servers();}catch(Throwable $e){$serverPageError='The server registry is unavailable. Open Updates and finish the database update.';}
$serverGroups=['hudsonpanel'=>array_values(array_filter($servers,static fn($server)=>$server['server_type']==='hudsonpanel')),'virtualizor'=>array_values(array_filter($servers,static fn($server)=>$server['server_type']==='virtualizor'))];
$hudsonCount=count($serverGroups['hudsonpanel']);$virtualizorCount=count($serverGroups['virtualizor']);
$connectedCount=count(array_filter($servers,static fn($server)=>$server['connection_status']==='connected'));
$availableCount=count(array_filter($servers,static fn($server)=>!empty($server['active'])&&$server['connection_status']==='connected'));
?>
<div class="admin-heading"><div><p class="eyebrow">External infrastructure</p><h1>Servers</h1><p>Manage HudsonPanel hosting and Virtualizor VPS connections.</p></div></div>
<?php if($serverPageError):?><div class="form-status error"><?=hudson_escape($serverPageError)?></div><?php endif?>
<div class="metric-grid domain-admin-metrics"><article><span>HudsonPanel</span><strong><?=$hudsonCount?></strong></article><article><span>Virtualizor</span><strong><?=$virtualizorCount?></strong></article><article><span>Connected</span><strong><?=$connectedCount?></strong></article><article><span>Available</span><strong><?=$availableCount?></strong></article></div>

<div class="server-provider-create-grid">
  <details class="admin-card server-create-card">
    <summary><i class="fa-solid fa-plus" aria-hidden="true"></i> Add HudsonPanel server</summary>
    <form method="post" class="portal-form server-editor"><?=hudson_csrf_field()?><input type="hidden" name="action" value="save_server"><input type="hidden" name="server_type" value="hudsonpanel">
      <div class="form-field"><label for="hudson_name_new">Connection name</label><input id="hudson_name_new" name="name" placeholder="Primary HudsonPanel" required></div>
      <div class="form-field"><label for="hudson_api_url_new">API base URL</label><input id="hudson_api_url_new" type="url" name="api_url" placeholder="https://panel.example.com" required></div><div class="form-field"><label for="hudson_panel_url_new">Panel login URL</label><input id="hudson_panel_url_new" type="url" name="panel_url" placeholder="https://panel.example.com"></div>
      <div class="form-field"><label for="hudson_api_key_new">API key</label><input id="hudson_api_key_new" type="password" name="api_key" autocomplete="new-password" required><small>Create this key on the API page in HudsonPanel. Choose Full Access, or Choose API Access with the WHMCS preset.</small></div>
      <div class="form-field"><label for="hudson_priority_new">Provisioning priority</label><input id="hudson_priority_new" type="number" name="priority" min="1" max="9999" value="100" required></div>
      <div class="server-create-actions"><button class="button" type="submit"><i class="fa-solid fa-plus" aria-hidden="true"></i><span>Add HudsonPanel</span></button><label class="server-active-option"><input type="checkbox" name="active" value="1" checked><span>Available after connection test</span></label></div>
    </form>
  </details>
  <details class="admin-card server-create-card">
    <summary><i class="fa-solid fa-plus" aria-hidden="true"></i> Add Virtualizor master</summary>
    <form method="post" class="portal-form server-editor"><?=hudson_csrf_field()?><input type="hidden" name="action" value="save_server"><input type="hidden" name="server_type" value="virtualizor">
      <div class="form-field"><label for="virtualizor_name_new">Connection name</label><input id="virtualizor_name_new" name="name" placeholder="Primary Virtualizor master" required></div>
      <div class="form-field"><label for="virtualizor_api_url_new">Master API URL</label><input id="virtualizor_api_url_new" type="url" name="api_url" placeholder="https://master.example.com:4085" required></div><div class="form-field"><label for="virtualizor_panel_url_new">Panel login URL</label><input id="virtualizor_panel_url_new" type="url" name="panel_url" placeholder="https://master.example.com:4085"></div>
      <div class="form-field"><label for="virtualizor_api_key_new">API key</label><input id="virtualizor_api_key_new" type="password" name="api_key" autocomplete="new-password" required></div><div class="form-field"><label for="virtualizor_api_secret_new">API password</label><input id="virtualizor_api_secret_new" type="password" name="api_secret" autocomplete="new-password" required></div>
      <div class="form-field"><label for="virtualizor_priority_new">Provisioning priority</label><input id="virtualizor_priority_new" type="number" name="priority" min="1" max="9999" value="100" required></div>
      <div class="server-create-actions"><button class="button" type="submit"><i class="fa-solid fa-plus" aria-hidden="true"></i><span>Add Virtualizor</span></button><label class="server-active-option"><input type="checkbox" name="active" value="1" checked><span>Available after connection test</span></label></div>
    </form>
  </details>
</div>

<?php foreach(['hudsonpanel'=>'HudsonPanel servers','virtualizor'=>'Virtualizor masters']as$type=>$groupTitle):?>
<section class="server-provider-section">
  <div class="server-provider-heading"><h2><?=$groupTitle?></h2><span><?=count($serverGroups[$type])?> configured</span></div>
  <div class="server-list">
  <?php if(!$serverGroups[$type]):?><div class="admin-card server-provider-empty">No <?=$type==='hudsonpanel'?'HudsonPanel servers':'Virtualizor masters'?> configured yet.</div><?php endif?>
  <?php foreach($serverGroups[$type]as$server):$id=(int)$server['id'];$connected=$server['connection_status']==='connected';?>
    <details class="admin-card server-card">
      <summary class="server-card-heading"><div><span class="eyebrow"><?=$type==='hudsonpanel'?'HudsonPanel':'Virtualizor master'?></span><div class="server-title-line"><h2><?=hudson_escape($server['name'])?></h2><?php if($server['panel_url']):?><button class="button secondary server-open-panel" type="button" data-panel-url="<?=hudson_escape($server['panel_url'])?>" onclick="event.stopPropagation();window.open(this.dataset.panelUrl,'_blank','noopener,noreferrer')"><i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i><span>Open panel</span></button><?php endif?></div></div><div class="server-summary-state"><span class="server-connection-state <?=hudson_escape($server['connection_status'])?>"><i class="fa-solid fa-circle" aria-hidden="true"></i> <?=hudson_escape(ucfirst($server['connection_status']))?></span><i class="fa-solid fa-chevron-down server-disclosure-icon" aria-hidden="true"></i></div></summary>
      <div class="server-card-body">
        <div class="server-counts"><div><span>Local accounts</span><strong><?=(int)$server['local_account_count']?></strong></div><div><span>Remote accounts</span><strong><?=$server['remote_account_count']===null?'—':(int)$server['remote_account_count']?></strong></div><div><span>Priority</span><strong><?=(int)$server['priority']?></strong></div><div><span>Provisioning</span><strong><?=!empty($server['active'])&&$connected?'Ready':'Off'?></strong></div></div>
        <form method="post" class="portal-form server-editor"><?=hudson_csrf_field()?><input type="hidden" name="id" value="<?=$id?>"><input type="hidden" name="server_type" value="<?=$type?>">
          <div class="form-field"><label for="server_name_<?=$id?>">Connection name</label><input id="server_name_<?=$id?>" name="name" value="<?=hudson_escape($server['name'])?>" required></div>
          <div class="form-grid"><div class="form-field"><label for="api_url_<?=$id?>"><?=$type==='hudsonpanel'?'API base URL':'Master API URL'?></label><input id="api_url_<?=$id?>" type="url" name="api_url" value="<?=hudson_escape($server['api_url'])?>" required></div><div class="form-field"><label for="panel_url_<?=$id?>">Panel login URL</label><input id="panel_url_<?=$id?>" type="url" name="panel_url" value="<?=hudson_escape($server['panel_url'])?>"></div></div>
          <?php if($type==='hudsonpanel'):?><div class="form-field"><label for="api_key_<?=$id?>">API key</label><input id="api_key_<?=$id?>" type="password" name="api_key" autocomplete="new-password" placeholder="Saved — leave blank to keep"></div><?php else:?><div class="form-grid"><div class="form-field"><label for="api_key_<?=$id?>">API key</label><input id="api_key_<?=$id?>" type="password" name="api_key" autocomplete="new-password" placeholder="Saved — leave blank to keep"></div><div class="form-field"><label for="api_secret_<?=$id?>">API password</label><input id="api_secret_<?=$id?>" type="password" name="api_secret" autocomplete="new-password" placeholder="Saved — leave blank to keep"></div></div><?php endif?>
          <div class="server-provisioning-controls"><label class="server-active-option"><input type="checkbox" name="active" value="1" <?=$server['active']?'checked':''?>><span>Available for provisioning</span></label><label class="server-priority-option" for="priority_<?=$id?>"><span>Provisioning priority</span><input id="priority_<?=$id?>" type="number" name="priority" min="1" max="9999" value="<?=(int)$server['priority']?>" required></label></div>
          <div class="server-actions"><button class="button server-save-button" type="submit" name="action" value="save_server"><i class="fa-solid fa-floppy-disk" aria-hidden="true"></i> Save <?=$type==='hudsonpanel'?'HudsonPanel server':'Virtualizor master'?></button><div class="server-action-divider" aria-hidden="true"></div><button class="server-test-option" type="submit" name="action" value="test_server" formnovalidate><i class="fa-solid fa-plug-circle-check" aria-hidden="true"></i> Test and refresh count</button></div>
        </form>
        <p class="server-check-note">Last checked: <?=hudson_escape($server['last_checked_at']?:'Not yet')?><?php if($server['last_error']):?> · <?=hudson_escape($server['last_error'])?><?php endif?></p>
      </div>
    </details>
  <?php endforeach?>
  </div>
</section>
<?php endforeach?>
