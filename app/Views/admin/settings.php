<?php
declare(strict_types=1);
$submittedGroup = $errors ? (string) ($_POST['group'] ?? '') : '';
?>
<div class="admin-heading"><div><h1>Settings</h1></div></div>
<?php foreach (hudson_setting_groups() as $groupKey => $group): ?>
<details class="admin-card settings-group" id="<?= $groupKey ?>" <?= $submittedGroup === $groupKey || ($submittedGroup === '' && $groupKey === 'company') ? 'open' : '' ?>>
  <summary><?= hudson_escape($group['label']) ?></summary>
  <form method="post" class="portal-form"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="save_settings"><input type="hidden" name="group" value="<?= $groupKey ?>">
    <?php foreach ($group['fields'] as $key => $field):
        [$label, $type] = $field;
        $help = (string) ($field[3] ?? '');
        $saved = hudson_setting($key);
        $value = $submittedGroup === $groupKey && $type !== 'secret' ? (string) ($_POST[$key] ?? '') : $saved;
        $id = 'setting_' . $key; ?>
      <div class="form-field">
        <?php if ($type === 'toggle'): ?>
          <label class="settings-toggle" for="<?= $id ?>"><input id="<?= $id ?>" type="checkbox" name="<?= $key ?>" value="1" <?= $value === '1' ? 'checked' : '' ?>><span><?= hudson_escape($label) ?></span></label>
        <?php else: ?>
          <label for="<?= $id ?>"><?= hudson_escape($label) ?></label>
          <?php if ($type === 'textarea'): ?><textarea id="<?= $id ?>" name="<?= $key ?>" rows="<?= str_ends_with($key, '_text') ? 10 : 3 ?>"><?= hudson_escape($value) ?></textarea>
          <?php elseif ($type === 'select' || $type === 'timezone'): ?><select id="<?= $id ?>" name="<?= $key ?>"><?php foreach ($type === 'timezone' ? array_combine(DateTimeZone::listIdentifiers(), DateTimeZone::listIdentifiers()) : $field[4] as $option => $optionLabel): ?><option value="<?= hudson_escape((string) $option) ?>" <?= $value === (string) $option ? 'selected' : '' ?>><?= hudson_escape($optionLabel) ?></option><?php endforeach ?></select>
          <?php elseif ($type === 'secret'): ?><input id="<?= $id ?>" name="<?= $key ?>" type="password" autocomplete="new-password" placeholder="<?= $saved !== '' ? 'Saved. Type here to replace it.' : '' ?>"><?php if ($saved !== ''): ?><label class="settings-toggle"><input type="checkbox" name="clear_<?= $key ?>" value="1"><span>Remove the saved value</span></label><?php endif ?>
          <?php else: ?><input id="<?= $id ?>" name="<?= $key ?>" type="<?= in_array($type, ['url', 'email', 'number', 'color'], true) ? $type : 'text' ?>" value="<?= hudson_escape($value) ?>" <?= $type === 'number' ? 'min="0" max="9999"' : '' ?>><?php endif ?>
        <?php endif ?>
        <?php if ($help !== ''): ?><small><?= hudson_escape($help) ?></small><?php endif ?>
      </div>
    <?php endforeach ?>
    <button class="button" type="submit">Save</button>
  </form>
</details>
<?php endforeach ?>
<script>if(location.hash){const group=document.getElementById(location.hash.slice(1));if(group&&group.tagName==='DETAILS')group.open=true}</script>
