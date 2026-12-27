<?php
declare(strict_types=1);
$automationSettings=hudson_automation_settings();$automationStatus=hudson_automation_status();$cronStatus=hudson_automation_cron_status();$nightly=$automationStatus['jobs']['nightly']??null;$monitor=$automationStatus['jobs']['monitor']??null;
$phpBinary=is_executable(PHP_BINDIR.'/php')?PHP_BINDIR.'/php':'php';
$nightlyCommand='15 2 * * * '.$phpBinary.' '.HUDSON_ROOT.'/cron/nightly.php >/dev/null 2>&1';
$monitorCommand='*/15 * * * * '.$phpBinary.' '.HUDSON_ROOT.'/cron/monitors.php >/dev/null 2>&1';
?>
<div class="admin-heading"><div><p class="eyebrow">Tools</p><h1>Automation</h1><p>Configure safe recurring maintenance and review the last completed jobs.</p></div></div>
<section class="automation-status-grid">
  <?php foreach(['nightly'=>['Nightly maintenance',$nightly],'monitor'=>['System monitors',$monitor]]as$type=>[$title,$run]):$details=$run?json_decode((string)$run['details_json'],true):[];$warningCount=(int)($details['monitors']['counts']['warning']??$details['monitors']['warning']??0);?>
  <article class="admin-card"><span class="eyebrow"><?=hudson_escape($title)?></span><h2><?=hudson_escape($run?($run['status']==='warning'?'Completed with '.$warningCount.' warning'.($warningCount===1?'':'s'):ucfirst($run['status'])):'Not run yet')?></h2><p><?=$run?'Last started '.hudson_escape(date('M j, Y g:i a',strtotime($run['started_at']))):'No '.$type.' run has been recorded.'?></p><span class="automation-cron-state <?=$cronStatus[$type]?'installed':'missing'?>"><i class="fa-solid <?=$cronStatus[$type]?'fa-circle-check':'fa-triangle-exclamation'?>" aria-hidden="true"></i> <?=$cronStatus[$type]?'Running on schedule':'Not running on schedule'?></span><form method="post"><?=hudson_csrf_field()?><input type="hidden" name="action" value="run_automation"><input type="hidden" name="job_type" value="<?=$type?>"><button class="button" type="submit">Run <?=$type?> job now</button></form></article>
  <?php endforeach?>
</section>
<form method="post" class="admin-card portal-form automation-options"><?=hudson_csrf_field()?>
  <h2>Nightly job options</h2>
  <div class="automation-option-list"><?php foreach(hudson_automation_options()as$key=>[$title,$description]):if($key==='test_provider_apis')continue;?><label><input type="checkbox" name="settings[<?=hudson_escape($key)?>]" value="1" <?=!empty($automationSettings[$key])?'checked':''?>><span><strong><?=hudson_escape($title)?></strong><small><?=hudson_escape($description)?></small></span></label><?php endforeach?><label><input type="checkbox" name="settings[test_provider_apis]" value="1" <?=!empty($automationSettings['test_provider_apis'])?'checked':''?>><span><strong>Run basic API connection checks</strong><small>Uses safe read-only requests during nightly automation to verify configured provider connections.</small></span></label></div>
  <button class="button" type="submit" name="action" value="save_automation">Save automation options</button>
</form>
<section class="admin-card automation-cron-card"><h2>Required cron jobs</h2><p>Add both lines to the cron jobs of the hosting account that runs this site.</p>
  <div class="automation-cron-row"><div><strong>Nightly maintenance</strong><span>Daily at 2:15 AM server time</span></div><code id="nightly-cron"><?=hudson_escape($nightlyCommand)?></code><button class="button secondary" type="button" data-copy-cron="nightly-cron">Copy</button></div>
  <div class="automation-cron-row"><div><strong>System and API monitors</strong><span>Every 15 minutes</span></div><code id="monitor-cron"><?=hudson_escape($monitorCommand)?></code><button class="button secondary" type="button" data-copy-cron="monitor-cron">Copy</button></div>
</section>
<script>document.querySelectorAll('[data-copy-cron]').forEach(button=>button.addEventListener('click',async()=>{const text=document.getElementById(button.dataset.copyCron)?.textContent||'';try{await navigator.clipboard.writeText(text);button.textContent='Copied'}catch(error){button.textContent='Select and copy'}}));</script>
