<div class="admin-heading">
  <h1>Help Center tickets</h1>
  <a class="button" href="<?=hudson_admin_url(['view'=>'open-support-ticket'])?>">Open ticket</a>
</div>
<form method="get" class="portal-form support-ticket-filters">
  <input type="hidden" name="view" value="tickets">
  <div class="support-filter-grid">
    <div class="form-field"><label for="ticket_filter_search">Search</label><input id="ticket_filter_search" type="search" name="q" value="<?=hudson_escape($ticketSearch)?>" placeholder="Number, subject, customer, or email"></div>
    <div class="form-field"><label for="ticket_filter_status">Status</label><select id="ticket_filter_status" name="status"><option value="awaiting" <?=$ticketStatus==='awaiting'?'selected':''?>>Awaiting staff reply</option><option value="all" <?=$ticketStatus==='all'?'selected':''?>>All statuses</option><?php foreach(hudson_support_statuses() as$value=>$label):?><option value="<?=$value?>" <?=$ticketStatus===$value?'selected':''?>><?=$label?></option><?php endforeach?></select></div>
    <div class="form-field"><label for="ticket_filter_department">Department</label><select id="ticket_filter_department" name="department_id"><option value="0">All departments</option><?php foreach($supportDepartments as$department):?><option value="<?=(int)$department['id']?>" <?=$ticketDepartment===(int)$department['id']?'selected':''?>><?=hudson_escape($department['name'])?></option><?php endforeach?></select></div>
    <div class="form-field"><label for="ticket_filter_priority">Priority</label><select id="ticket_filter_priority" name="priority"><option value="">All priorities</option><?php foreach(hudson_support_priorities() as$value=>$label):?><option value="<?=$value?>" <?=$ticketPriority===$value?'selected':''?>><?=$label?></option><?php endforeach?></select></div>
    <div class="form-field"><label for="ticket_filter_assignee">Assigned to</label><select id="ticket_filter_assignee" name="assigned_admin_id"><option value="0">Anyone</option><?php foreach($supportAdmins as$staff):?><option value="<?=(int)$staff['id']?>" <?=$ticketAssignee===(int)$staff['id']?'selected':''?>><?=hudson_escape(trim($staff['first_name'].' '.$staff['last_name']))?></option><?php endforeach?></select></div>
    <button class="button" type="submit">Show tickets</button>
  </div>
</form>
<?php if(!$tickets):?><div class="support-ticket-empty"><p>No tickets match these choices.</p></div><?php else:?><form method="post" class="support-bulk-form" data-support-bulk-form><?=hudson_csrf_field()?><input type="hidden" name="action" value="bulk_ticket_action"><input type="hidden" name="return_status" value="<?=hudson_escape($ticketStatus)?>"><input type="hidden" name="return_q" value="<?=hudson_escape($ticketSearch)?>"><input type="hidden" name="return_department_id" value="<?=$ticketDepartment?>"><input type="hidden" name="return_priority" value="<?=hudson_escape($ticketPriority)?>"><input type="hidden" name="return_assigned_admin_id" value="<?=$ticketAssignee?>">
  <div class="support-bulk-toolbar">
    <label class="support-select-all"><input type="checkbox" data-select-all-tickets><span>Select all</span></label>
    <div class="support-bulk-controls"><label class="sr-only" for="support_bulk_action">Bulk action</label><select id="support_bulk_action" name="bulk_action" required><option value="">Choose action</option><optgroup label="Status"><?php foreach(hudson_support_statuses() as$value=>$label):?><option value="status:<?=$value?>"><?=hudson_escape($label)?></option><?php endforeach?></optgroup><optgroup label="Priority"><?php foreach(hudson_support_priorities() as$value=>$label):?><option value="priority:<?=$value?>"><?=hudson_escape($label)?></option><?php endforeach?></optgroup><optgroup label="Department"><?php foreach($supportDepartments as$department):?><option value="department:<?=(int)$department['id']?>"><?=hudson_escape($department['name'])?></option><?php endforeach?></optgroup><optgroup label="Assignment"><option value="assign:me">Assign to me</option><option value="assign:none">Remove assignment</option></optgroup><optgroup label="Pinned"><option value="pin:1">Pin tickets</option><option value="pin:0">Unpin tickets</option></optgroup></select><button class="button" type="submit">Apply</button></div>
  </div>
  <div class="ticket-list support-ticket-list">
    <?php foreach($tickets as$row):?>
      <div class="support-ticket-row priority-<?=hudson_escape($row['priority'])?>">
        <label class="support-ticket-check"><input type="checkbox" name="ticket_ids[]" value="<?=(int)$row['id']?>"><span class="sr-only">Select ticket #<?=(int)$row['id']?></span></label>
        <a class="ticket-list-card" href="<?=hudson_admin_url(['view'=>'ticket','id'=>(int)$row['id']])?>">
          <span class="ticket-id">#<?=(int)$row['id']?><?=$row['pinned']?' · Pinned':''?></span>
          <div><strong><?=hudson_escape($row['subject'])?></strong><small><?=hudson_escape(trim($row['first_name'].' '.$row['last_name']))?> · <?=hudson_escape($row['department_name']?:$row['category'])?> · <?=hudson_escape(hudson_support_priorities()[$row['priority']]??ucfirst($row['priority']))?><?php if($row['assigned_first_name']):?> · <?=hudson_escape(trim($row['assigned_first_name'].' '.$row['assigned_last_name']))?><?php endif?></small></div>
          <span class="ticket-status <?=hudson_escape($row['status'])?>"><?=hudson_escape(hudson_support_statuses()[$row['status']]??ucwords(str_replace('_',' ',$row['status'])))?></span>
        </a>
      </div>
    <?php endforeach?>
  </div>
</form><script>(()=>{const form=document.querySelector('[data-support-bulk-form]');if(!form)return;const all=form.querySelector('[data-select-all-tickets]'),tickets=[...form.querySelectorAll('input[name="ticket_ids[]"]')];const sync=()=>{const checked=tickets.filter(ticket=>ticket.checked).length;all.checked=checked===tickets.length;all.indeterminate=checked>0&&checked<tickets.length};all.addEventListener('change',()=>{tickets.forEach(ticket=>ticket.checked=all.checked);sync()});tickets.forEach(ticket=>ticket.addEventListener('change',sync));form.addEventListener('submit',event=>{if(!tickets.some(ticket=>ticket.checked)){event.preventDefault();all.focus();alert('Select at least one ticket.')}})})()</script><?php endif?>
