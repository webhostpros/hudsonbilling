<div class="admin-heading announcement-admin-heading"><h1>Announcements</h1><a class="button" href="<?=hudson_admin_url(['view'=>'announcements','new'=>1])?>">New announcement</a></div>

<?php if(isset($_GET['new'])): ?>
<section class="admin-card announcement-editor">
  <h2>New announcement</h2>
  <form method="post" class="portal-form">
    <?=hudson_csrf_field()?><input type="hidden" name="action" value="save_announcement">
    <div class="form-grid announcement-form-grid">
      <div class="form-field"><label for="announcement_title_new">Title</label><input id="announcement_title_new" name="title" maxlength="180" required></div>
      <div class="form-field"><label for="announcement_date_new">Date</label><input id="announcement_date_new" type="datetime-local" name="published_at" value="<?=hudson_escape(date('Y-m-d\TH:i'))?>" required></div>
    </div>
    <div class="form-field"><label for="announcement_body_new">Content</label><textarea id="announcement_body_new" name="body_html" rows="12" required></textarea></div>
    <label class="announcement-published"><input type="checkbox" name="published" value="1" checked><span>Published</span></label>
    <div class="announcement-form-actions"><button class="button" type="submit">Save announcement</button><a class="button secondary" href="<?=hudson_admin_url(['view'=>'announcements'])?>">Cancel</a></div>
  </form>
</section>
<?php endif; ?>

<div class="announcement-admin-list">
<?php foreach($announcements as $announcement): $editing=(int)($_GET['edit']??0)===(int)$announcement['id'];$announcementLive=!empty($announcement['published'])&&strtotime((string)$announcement['published_at'])<=time();$announcementState=empty($announcement['published'])?'Draft':($announcementLive?'Published':'Scheduled'); ?>
  <details class="admin-card announcement-admin-row" <?=$editing?'open':''?>>
    <summary>
      <span><strong><?=hudson_escape($announcement['title'])?></strong><small><?=hudson_escape(hudson_announcement_date((string)$announcement['published_at']))?></small></span>
      <span class="announcement-state <?=strtolower($announcementState)?>"><?=hudson_escape($announcementState)?></span>
      <i class="fa-solid fa-chevron-down" aria-hidden="true"></i>
    </summary>
    <form method="post" class="portal-form announcement-admin-body">
      <?=hudson_csrf_field()?><input type="hidden" name="action" value="save_announcement"><input type="hidden" name="announcement_id" value="<?=(int)$announcement['id']?>">
      <div class="form-grid announcement-form-grid">
        <div class="form-field"><label for="announcement_title_<?=(int)$announcement['id']?>">Title</label><input id="announcement_title_<?=(int)$announcement['id']?>" name="title" maxlength="180" value="<?=hudson_escape($announcement['title'])?>" required></div>
        <div class="form-field"><label for="announcement_date_<?=(int)$announcement['id']?>">Date</label><input id="announcement_date_<?=(int)$announcement['id']?>" type="datetime-local" name="published_at" value="<?=hudson_escape(date('Y-m-d\TH:i',strtotime((string)$announcement['published_at'])))?>" required></div>
      </div>
      <div class="form-field"><label for="announcement_body_<?=(int)$announcement['id']?>">Content</label><textarea id="announcement_body_<?=(int)$announcement['id']?>" name="body_html" rows="12" required><?=hudson_escape($announcement['body_html'])?></textarea></div>
      <label class="announcement-published"><input type="checkbox" name="published" value="1" <?=$announcement['published']?'checked':''?>><span>Published</span></label>
      <div class="announcement-form-actions"><button class="button" type="submit">Save announcement</button><?php if($announcementLive):?><a class="button secondary" href="<?=hudson_escape(hudson_announcement_url($announcement))?>" target="_blank" rel="noopener">View</a><?php endif?></div>
    </form>
    <form method="post" class="announcement-delete-form" onsubmit="return confirm('Delete this announcement?')"><?=hudson_csrf_field()?><input type="hidden" name="action" value="delete_announcement"><input type="hidden" name="announcement_id" value="<?=(int)$announcement['id']?>"><button type="submit">Delete announcement</button></form>
  </details>
<?php endforeach; ?>
<?php if(!$announcements): ?><div class="announcement-admin-empty"><p>No announcements yet.</p></div><?php endif; ?>
</div>
