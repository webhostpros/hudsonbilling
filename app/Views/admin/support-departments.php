<div class="admin-heading"><h1>Support departments</h1></div>
<div class="support-settings-row">
  <form method="post" class="admin-card portal-form support-settings-card"><?=hudson_csrf_field()?><input type="hidden" name="action" value="save_support_settings"><div class="form-field"><div class="profile-field-label"><label for="close_answered_after_days">Close answered tickets after</label><button class="profile-help-tip" type="button" aria-label="The nightly job closes answered tickets after this many quiet days." data-tooltip="The nightly job closes answered tickets after this many quiet days."><i class="fa-solid fa-question" aria-hidden="true"></i></button></div><input id="close_answered_after_days" type="number" name="close_answered_after_days" min="1" max="365" value="<?=(int)($supportSettings['close_answered_after_days']??7)?>" required></div><button class="button" type="submit">Save waiting period</button></form>
  <form method="post" class="admin-card portal-form support-settings-card"><?=hudson_csrf_field()?><input type="hidden" name="action" value="save_support_department"><input type="hidden" name="department_id" value="0"><div class="form-grid"><div class="form-field"><label for="new_department_name">New department</label><input id="new_department_name" name="name" maxlength="80" required></div><div class="form-field"><label for="new_department_email">Email address</label><input id="new_department_email" type="email" name="email" required></div></div><input type="hidden" name="visibility" value="clients"><input type="hidden" name="default_priority" value="medium"><input type="hidden" name="active" value="1"><input type="hidden" name="allow_email_open" value="1"><button class="button" type="submit">Add department</button></form>
</div>
<div class="support-department-grid">
  <?php foreach($supportDepartments as $department): ?>
    <form method="post" class="admin-card portal-form support-department-card">
      <?=hudson_csrf_field()?><input type="hidden" name="action" value="save_support_department"><input type="hidden" name="department_id" value="<?=(int)$department['id']?>">
      <div class="form-grid">
        <div class="form-field"><label for="department_name_<?=(int)$department['id']?>">Name</label><input id="department_name_<?=(int)$department['id']?>" name="name" maxlength="80" required value="<?=hudson_escape($department['name'])?>"></div>
        <div class="form-field"><div class="profile-field-label"><label for="department_email_<?=(int)$department['id']?>">Email address</label><button class="profile-help-tip" type="button" aria-label="Forward this address to the department email-pipe command." data-tooltip="Forward this address to the department email-pipe command."><i class="fa-solid fa-question" aria-hidden="true"></i></button></div><input id="department_email_<?=(int)$department['id']?>" type="email" name="email" required value="<?=hudson_escape($department['email'])?>"></div>
      </div>
      <div class="form-grid">
        <div class="form-field"><div class="profile-field-label"><label for="department_visibility_<?=(int)$department['id']?>">Who can open tickets</label><button class="profile-help-tip" type="button" aria-label="Hidden departments are available only to staff." data-tooltip="Hidden departments are available only to staff."><i class="fa-solid fa-question" aria-hidden="true"></i></button></div><select id="department_visibility_<?=(int)$department['id']?>" name="visibility"><option value="public" <?=$department['visibility']==='public'?'selected':''?>>Anyone</option><option value="clients" <?=$department['visibility']==='clients'?'selected':''?>>Signed-in customers</option><option value="hidden" <?=$department['visibility']==='hidden'?'selected':''?>>Staff only</option></select></div>
        <div class="form-field"><label for="department_priority_<?=(int)$department['id']?>">Default priority</label><select id="department_priority_<?=(int)$department['id']?>" name="default_priority"><?php foreach(hudson_support_priorities() as $value=>$label):?><option value="<?=$value?>" <?=$department['default_priority']===$value?'selected':''?>><?=$label?></option><?php endforeach?></select></div>
      </div>
      <div class="support-option-list">
        <label><input type="checkbox" name="active" value="1" <?=$department['active']?'checked':''?>> Active</label>
        <label><input type="checkbox" name="allow_email_open" value="1" <?=$department['allow_email_open']?'checked':''?>> Email can open tickets</label>
        <label><input type="checkbox" name="no_autoresponder" value="1" <?=$department['no_autoresponder']?'checked':''?>> No automatic receipt</label>
        <label><input type="checkbox" name="prevent_client_closure" value="1" <?=$department['prevent_client_closure']?'checked':''?>> Staff closes tickets</label>
      </div>
      <button class="button" type="submit">Save department</button>
    </form>
  <?php endforeach?>
</div>
