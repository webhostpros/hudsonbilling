<?php
$vpsServices=[];$vpsMappings=[];$virtualizorServers=[];$vpsPageError='';
try{
    $vpsServices=hudson_vps_services_for_admin();
    $vpsMappings=hudson_vps_plan_mappings();
    foreach(hudson_external_servers() as $server)if($server['server_type']==='virtualizor'&&!empty($server['active'])&&$server['connection_status']==='connected')$virtualizorServers[(int)$server['id']]=$server;
}catch(Throwable $e){$vpsPageError=$e->getMessage();}
$activeCount=count(array_filter($vpsServices,static fn($row)=>$row['status']==='active'));
$waitingCount=count(array_filter($vpsServices,static fn($row)=>empty($row['virtualizor_vps_id'])));
?>
<div class="admin-heading domain-admin-heading"><div><h1>VPS</h1></div></div>
<?php if($vpsPageError):?><div class="form-status error"><?=hudson_escape($vpsPageError)?></div><?php endif?>
<div class="metric-grid domain-admin-metrics"><article><span>Total VPS</span><strong><?=count($vpsServices)?></strong></article><article><span>Active</span><strong><?=$activeCount?></strong></article><article><span>Awaiting deployment</span><strong><?=$waitingCount?></strong></article></div>

<div class="table-wrap"><table class="admin-table"><thead><tr><th>VPS</th><th>Customer</th><th>Plan</th><th>Updated</th><th>Actions</th></tr></thead><tbody>
<?php if(!$vpsServices):?><tr><td colspan="5">No VPS services yet.</td></tr><?php endif?>
<?php foreach($vpsServices as$vps):$paid=in_array($vps['order_status'],['paid','pending_fulfillment'],true);$mapped=false;foreach($vpsMappings as$mapping)if((int)$mapping['id']===(int)$vps['service_plan_id']){$mapped=!empty($mapping['virtualizor_plan_id'])&&!empty($mapping['virtualizor_os_id']);break;}?>
<tr><td><strong><?=hudson_escape($vps['hostname']?:$vps['requested_hostname'])?></strong><span><?=hudson_escape($vps['main_ip']?:($vps['virtualizor_vps_id']?'Virtualizor #'.$vps['virtualizor_vps_id']:'Not deployed'))?></span><?php if($vps['deployment_error']):?><span class="vps-deployment-error"><?=hudson_escape($vps['deployment_error'])?></span><?php endif?></td><td><?=hudson_escape(trim($vps['first_name'].' '.$vps['last_name']))?><span><?=hudson_escape($vps['email'])?></span></td><td><?=hudson_escape($vps['plan_name'])?><span><?=hudson_escape(ucwords(str_replace('_',' ',$vps['status'])))?></span></td><td><?=hudson_escape(date('M j, Y g:i a',strtotime($vps['updated_at'])))?></td><td class="vps-actions"><?php if(empty($vps['virtualizor_vps_id'])):?><form method="post" onsubmit="return confirm('Create this new VPS in Virtualizor? This is a create-only action and cannot modify an existing VPS.')"><?=hudson_csrf_field()?><input type="hidden" name="action" value="deploy_vps"><input type="hidden" name="vps_id" value="<?=(int)$vps['id']?>"><button class="button" type="submit" <?=!$paid||!$mapped?'disabled':''?>>Deploy</button></form><?php if(!$paid):?><span>Awaiting payment approval</span><?php elseif(!$mapped):?><span>Map plan first</span><?php endif?><?php else:$server=$virtualizorServers[(int)$vps['external_server_id']]??null;if($server&&!empty($server['panel_url'])):?><a href="<?=hudson_escape($server['panel_url'])?>" target="_blank" rel="noopener noreferrer">Open Virtualizor</a> · <?php endif?><a href="<?=hudson_escape(hudson_admin_url(['view'=>'client','id'=>(int)$vps['user_id']]))?>">Customer</a><?php endif?></td></tr>
<?php endforeach?></tbody></table></div>
<p class="vps-safety-note">Existing Virtualizor VPS instances are read-only here. Removal, rebuilds, resizing, suspension, and other changes remain hands-on in Virtualizor.</p>
