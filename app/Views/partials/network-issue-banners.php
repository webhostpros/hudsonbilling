<?php if(!empty($activeNetworkIssues)): ?>
  <div class="network-issue-stack" role="region" aria-label="Active network issues">
    <?php foreach($activeNetworkIssues as $networkIssue): ?>
      <article class="network-issue-banner<?= !empty($networkIssueAdmin) ? ' has-admin-action' : '' ?>">
        <span class="network-issue-icon"><i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i></span>
        <div class="network-issue-message">
          <strong>Network issue</strong>
          <p><?= nl2br(hudson_escape((string)$networkIssue['issue_text'])) ?></p>
        </div>
        <div class="network-issue-meta">
          <span><b>Estimated recovery:</b> <?= hudson_escape((string)$networkIssue['estimated_time']) ?></span>
          <time datetime="<?= hudson_escape(date(DATE_ATOM,strtotime((string)$networkIssue['created_at']))) ?>"><b>Reported:</b> <?= hudson_escape(date('M j, Y g:i a T',strtotime((string)$networkIssue['created_at']))) ?></time>
        </div>
        <?php if(!empty($networkIssueAdmin)): ?>
          <form method="post" onsubmit="return confirm('Close this network issue? Clients will no longer see it.')">
            <?= hudson_csrf_field() ?>
            <input type="hidden" name="action" value="close_network_issue">
            <input type="hidden" name="network_issue_id" value="<?= (int)$networkIssue['id'] ?>">
            <button type="submit">Close</button>
          </form>
        <?php endif; ?>
      </article>
    <?php endforeach; ?>
  </div>
<?php endif; ?>
