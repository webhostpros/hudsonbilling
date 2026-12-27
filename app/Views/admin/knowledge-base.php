<?php
$categoryOptions=hudson_kb_category_options($knowledgebaseCategories);
$editingCategory=$knowledgebaseEditingCategory??null;
$editingArticle=$knowledgebaseEditingArticle??null;
?>
<div class="admin-heading knowledgebase-admin-heading"><h1>Knowledge Base</h1><div><a class="button secondary" href="<?=hudson_admin_url(['view'=>'knowledge-base','new_category'=>1])?>">New category</a><a class="button" href="<?=hudson_admin_url(['view'=>'knowledge-base','new_article'=>1])?>">New article</a></div></div>

<?php if(isset($_GET['new_category'])||$editingCategory): $category=$editingCategory?:['id'=>0,'parent_id'=>null,'name'=>'','description'=>'','hidden'=>0,'display_order'=>'0']; ?>
<section class="admin-card knowledgebase-editor-card">
  <h2><?=$editingCategory?'Edit category':'New category'?></h2>
  <form method="post" class="portal-form">
    <?=hudson_csrf_field()?><input type="hidden" name="action" value="save_kb_category"><input type="hidden" name="category_id" value="<?=(int)$category['id']?>">
    <div class="form-grid knowledgebase-category-fields">
      <div class="form-field"><label for="kb_category_name">Name</label><input id="kb_category_name" name="name" maxlength="160" value="<?=hudson_escape((string)$category['name'])?>" required></div>
      <div class="form-field"><label for="kb_category_parent">Parent category</label><select id="kb_category_parent" name="parent_id"><option value="0">Top level</option><?php foreach(hudson_kb_category_options($knowledgebaseCategories,(int)$category['id']?:null) as $option):?><option value="<?=(int)$option['id']?>" <?=(int)($category['parent_id']??0)===(int)$option['id']?'selected':''?>><?=str_repeat('— ',(int)$option['_depth'])?><?=hudson_escape($option['name'])?></option><?php endforeach?></select></div>
    </div>
    <div class="form-field"><label for="kb_category_description">Description</label><input id="kb_category_description" name="description" maxlength="500" value="<?=hudson_escape((string)($category['description']??''))?>"></div>
    <div class="form-grid knowledgebase-category-settings">
      <div class="form-field"><label for="kb_category_order">Display order</label><input id="kb_category_order" name="display_order" maxlength="32" value="<?=hudson_escape((string)$category['display_order'])?>"></div>
      <label class="knowledgebase-check"><input type="checkbox" name="hidden" value="1" <?=!empty($category['hidden'])?'checked':''?>><span>Hidden from clients</span></label>
    </div>
    <div class="knowledgebase-form-actions"><button class="button" type="submit">Save category</button><a class="button secondary" href="<?=hudson_admin_url(['view'=>'knowledge-base'])?>">Cancel</a></div>
  </form>
  <?php if($editingCategory):?><form method="post" class="knowledgebase-delete-form" onsubmit="return confirm('Delete this category?')"><?=hudson_csrf_field()?><input type="hidden" name="action" value="delete_kb_category"><input type="hidden" name="category_id" value="<?=(int)$category['id']?>"><button type="submit">Delete category</button></form><?php endif?>
</section>
<?php endif?>

<?php if(isset($_GET['new_article'])||$editingArticle): $article=$editingArticle?:['id'=>0,'title'=>'','body_html'=>'','display_order'=>'0','private'=>0,'views'=>0,'votes_for'=>0,'votes_total'=>0,'tag_names'=>'','category_ids'=>[]]; ?>
<section class="admin-card knowledgebase-editor-card knowledgebase-article-editor">
  <h2><?=$editingArticle?'Edit article':'New article'?></h2>
  <?php if(!$categoryOptions):?><div class="form-status error">Create a category before adding an article.</div><?php else:?><form method="post" class="portal-form kb-article-form">
    <?=hudson_csrf_field()?><input type="hidden" name="action" value="save_kb_article"><input type="hidden" name="article_id" value="<?=(int)$article['id']?>">
    <div class="form-field"><label for="kb_article_title">Title</label><input id="kb_article_title" name="title" maxlength="220" value="<?=hudson_escape((string)$article['title'])?>" required></div>
    <fieldset class="knowledgebase-category-picker"><legend>Categories</legend><div><?php foreach($categoryOptions as $option):?><label><input type="checkbox" name="category_ids[]" value="<?=(int)$option['id']?>" <?=in_array((int)$option['id'],array_map('intval',(array)$article['category_ids']),true)?'checked':''?>><span><?=str_repeat('— ',(int)$option['_depth'])?><?=hudson_escape($option['name'])?><?=!empty($option['hidden'])?' · Hidden':''?></span></label><?php endforeach?></div></fieldset>
    <div class="form-field"><label for="kb_article_content">Content</label><div class="kb-editor" data-kb-editor><div class="kb-editor-toolbar" role="toolbar" aria-label="Article formatting"><button type="button" data-command="bold" aria-label="Bold"><i class="fa-solid fa-bold" aria-hidden="true"></i></button><button type="button" data-command="italic" aria-label="Italic"><i class="fa-solid fa-italic" aria-hidden="true"></i></button><button type="button" data-command="formatBlock" data-value="h2">Heading</button><button type="button" data-command="insertUnorderedList" aria-label="Bulleted list"><i class="fa-solid fa-list-ul" aria-hidden="true"></i></button><button type="button" data-command="createLink" aria-label="Add link"><i class="fa-solid fa-link" aria-hidden="true"></i></button><button type="button" data-source-toggle>HTML</button></div><div id="kb_article_content" class="kb-rich-editor" contenteditable="true" role="textbox" aria-multiline="true"><?=hudson_announcement_html((string)$article['body_html'])?></div><textarea class="kb-source-editor" aria-label="Article HTML" hidden><?=hudson_escape((string)$article['body_html'])?></textarea><textarea name="body_html" hidden><?=hudson_escape((string)$article['body_html'])?></textarea></div></div>
    <div class="form-grid knowledgebase-article-settings">
      <div class="form-field"><label for="kb_article_order">Display order</label><input id="kb_article_order" name="display_order" maxlength="32" value="<?=hudson_escape((string)$article['display_order'])?>"></div>
      <div class="form-field"><label for="kb_article_views">Views</label><input id="kb_article_views" type="number" name="views" min="0" value="<?=(int)$article['views']?>"></div>
      <div class="form-field"><label for="kb_article_votes_for">Helpful votes</label><input id="kb_article_votes_for" type="number" name="votes_for" min="0" value="<?=(int)$article['votes_for']?>"></div>
      <div class="form-field"><label for="kb_article_votes_total">Total votes</label><input id="kb_article_votes_total" type="number" name="votes_total" min="0" value="<?=(int)$article['votes_total']?>"></div>
    </div>
    <div class="form-grid knowledgebase-article-meta"><div class="form-field"><label for="kb_article_tags">Tags</label><input id="kb_article_tags" name="tags" maxlength="1000" value="<?=hudson_escape((string)$article['tag_names'])?>" placeholder="domains dns email"></div><label class="knowledgebase-check"><input type="checkbox" name="private" value="1" <?=!empty($article['private'])?'checked':''?>><span>Signed-in clients only</span></label></div>
    <div class="knowledgebase-form-actions"><button class="button" type="submit">Save article</button><a class="button secondary" href="<?=hudson_admin_url(['view'=>'knowledge-base'])?>">Cancel</a><?php if($editingArticle&&hudson_kb_article_visible($article,['role'=>'admin'])):?><a class="button secondary" href="<?=hudson_escape(hudson_kb_article_url($article))?>" target="_blank" rel="noopener">View</a><?php endif?></div>
  </form><?php endif?>
  <?php if($editingArticle):?><form method="post" class="knowledgebase-delete-form" onsubmit="return confirm('Delete this article?')"><?=hudson_csrf_field()?><input type="hidden" name="action" value="delete_kb_article"><input type="hidden" name="article_id" value="<?=(int)$article['id']?>"><button type="submit">Delete article</button></form><?php endif?>
</section>
<?php endif?>

<?php if(!isset($_GET['new_category'])&&!isset($_GET['new_article'])&&!$editingCategory&&!$editingArticle):?>
<section class="knowledgebase-admin-section"><div class="knowledgebase-admin-section-heading"><h2>Categories</h2><span><?=count($knowledgebaseCategories)?></span></div><div class="knowledgebase-admin-list">
  <?php foreach(hudson_kb_category_options($knowledgebaseCategories) as $category):?><a class="knowledgebase-admin-row" href="<?=hudson_admin_url(['view'=>'knowledge-base','category'=>(int)$category['id']])?>"><span class="knowledgebase-row-icon"><i class="fa-solid fa-folder" aria-hidden="true"></i></span><span><strong><?=str_repeat('— ',(int)$category['_depth'])?><?=hudson_escape($category['name'])?></strong><small><?=hudson_escape((string)($category['description']??''))?></small></span><span><?=!empty($category['hidden'])?'Hidden':(int)$category['article_count'].' articles'?></span><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></a><?php endforeach?>
  <?php if(!$knowledgebaseCategories):?><div class="knowledgebase-admin-empty">No categories yet.</div><?php endif?>
</div></section>
<section class="knowledgebase-admin-section"><div class="knowledgebase-admin-section-heading"><h2>Articles</h2><span><?=count($knowledgebaseArticles)?></span></div><div class="knowledgebase-admin-list">
  <?php foreach($knowledgebaseArticles as $item):?><a class="knowledgebase-admin-row" href="<?=hudson_admin_url(['view'=>'knowledge-base','article'=>(int)$item['id']])?>"><span class="knowledgebase-row-icon"><i class="fa-solid fa-file-lines" aria-hidden="true"></i></span><span><strong><?=hudson_escape($item['title'])?></strong><small><?=hudson_escape((string)($item['category_names']?:'No category'))?></small></span><span><?=!empty($item['private'])?'Private':number_format((int)$item['views']).' views'?></span><i class="fa-solid fa-chevron-right" aria-hidden="true"></i></a><?php endforeach?>
  <?php if(!$knowledgebaseArticles):?><div class="knowledgebase-admin-empty">No articles yet.</div><?php endif?>
</div></section>
<?php endif?>
<script src="<?=hudson_asset('js/admin-knowledge-base.js')?>"></script>
