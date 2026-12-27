<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

$user = hudson_current_user();
$ticketErrors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'create_ticket') {
    if (!$user) {
        $ticketErrors[] = 'Sign in to open a Help Center ticket.';
    } elseif (!hudson_verify_csrf()) {
        $ticketErrors[] = 'Your session expired. Please try again.';
    } else {
        $ticketErrors = hudson_validate_ticket($_POST);
        if (!$ticketErrors) {
            try {
                $ticketId = hudson_create_ticket($user, $_POST);
                hudson_redirect('/account/?view=ticket&id=' . $ticketId . '&created=1');
            } catch (Throwable $exception) {
                $ticketErrors[] = hudson_database_error($exception);
            }
        }
    }
}

$ticketMode = isset($_GET['ticket']) || $ticketErrors;
$signupTicket=$ticketMode&&((string)($_GET['subject']??$_POST['subject']??'')==='Signup verification help');
$supportDepartments = $user ? hudson_support_departments(true) : [];
$supportServices = $user ? hudson_support_services_for_user((int)$user['id']) : [];

hudson_page_start([
    'title' => 'Help Center | ' . hudson_company(),
    'description' => 'Get help from ' . hudson_company() . '.',
    'canonical' => hudson_site_url('help-center/'),
    'page' => 'help-center',
    'bodyClass' => 'help-center-page',
]);
?>
<main id="main-content">
  <section class="section help-chat-section help-center-chat-hero" id="help-chat" aria-labelledby="help-chat-title">
    <div class="container help-center-shell">
      <div class="help-chat-heading">
        <div>
          <h1 id="help-chat-title"><?= $ticketMode ? 'Open support ticket' : 'Help Center' ?></h1>

        </div>
      </div>

      <?php if (!$ticketMode): ?><form class="knowledgebase-search" method="post" action="/knowledgebase/"><input type="hidden" name="action" value="search_kb"><label class="sr-only" for="help-search">Search answers</label><input id="help-search" type="search" name="search" placeholder="Search answers" required><button class="button" type="submit">Search</button></form>
      <div class="help-links"><a href="/help-center/?ticket=1"><strong>Open a ticket</strong>Get private help from our team.</a><a href="/knowledgebase/"><strong>Knowledge Base</strong>Read answers to common questions.</a><a href="/announcements/"><strong>Announcements</strong>See what is new.</a><a href="/contact.php"><strong>Contact us</strong>No account needed.</a></div>
      <?php else: ?><div class="help-chat-workspace<?= $ticketMode ? ' ticket-workspace' : '' ?>">
      <div class="help-chat-panel<?= $ticketMode ? ' ticket-mode' : '' ?>" id="help-chat-panel">
        <div class="help-ticket-view" id="help-ticket-view">
          <div class="ticket-form-heading"><div><h3><?=$signupTicket?'Get help with signup':'Need a hand?'?></h3><?php if($signupTicket):?><p>Send a private Help Center ticket directly to our support team about email verification, text codes, or plan activation.</p><?php endif?></div></div>
          <?php foreach ($ticketErrors as $error): ?><div class="form-status error"><?= hudson_escape($error) ?></div><?php endforeach; ?>
          <?php if ($user): ?>
            <form method="post" enctype="multipart/form-data" class="portal-form help-ticket-form">
              <?= hudson_csrf_field() ?><input type="hidden" name="action" value="create_ticket">
              <div class="form-grid"><div class="form-field"><label for="ticket-department">Department</label><select id="ticket-department" name="department_id" required><?php foreach($supportDepartments as$department):?><option value="<?=(int)$department['id']?>" <?=(int)($_POST['department_id']??0)===(int)$department['id']?'selected':''?>><?=hudson_escape($department['name'])?></option><?php endforeach?></select></div><div class="form-field"><label for="ticket-subject">Subject</label><input id="ticket-subject" name="subject" maxlength="180" required value="<?= hudson_escape((string) ($_POST['subject'] ?? $_GET['subject'] ?? '')) ?>"></div></div>
              <div class="form-grid"><div class="form-field"><div class="profile-field-label"><label for="ticket-priority">Priority</label><button class="profile-help-tip" type="button" aria-label="Choose High only when you cannot use an active service." data-tooltip="Choose High only when you cannot use an active service."><i class="fa-solid fa-question" aria-hidden="true"></i></button></div><select id="ticket-priority" name="priority"><?php foreach(hudson_support_priorities()as$value=>$label):?><option value="<?=$value?>" <?=($_POST['priority']??'medium')===$value?'selected':''?>><?=$label?></option><?php endforeach?></select></div><div class="form-field"><label for="ticket-service">Related service</label><select id="ticket-service" name="service_order_id"><option value="0">No service selected</option><?php foreach($supportServices as$service):?><option value="<?=(int)$service['id']?>" <?=(int)($_POST['service_order_id']??0)===(int)$service['id']?'selected':''?>><?=hudson_escape($service['name'].(!empty($service['requested_domain'])?' · '.$service['requested_domain']:''))?></option><?php endforeach?></select></div></div>
              <div class="form-field"><label for="ticket-message">What can we help with?</label><textarea id="ticket-message" name="message" rows="6" maxlength="10000" required placeholder="Include what happened, what you expected, and any error message."><?= hudson_escape((string) ($_POST['message'] ?? $_GET['message'] ?? '')) ?></textarea></div>
              <div class="ticket-kb-suggestions" id="ticket-kb-suggestions" hidden><strong>Knowledge Base answers</strong><div></div></div>
              <div class="form-field"><div class="profile-field-label"><label for="ticket-attachments">Attachments</label><button class="profile-help-tip" type="button" aria-label="Up to three PDF, image, text, CSV, or ZIP files. Eight MB each." data-tooltip="Up to three PDF, image, text, CSV, or ZIP files. Eight MB each."><i class="fa-solid fa-question" aria-hidden="true"></i></button></div><input id="ticket-attachments" type="file" name="attachments[]" multiple accept=".pdf,.png,.jpg,.jpeg,.gif,.webp,.txt,.log,.csv,.zip"></div>
              <div class="help-form-actions help-ticket-actions"><button class="button" type="submit">Open Help Center ticket</button><a class="button secondary" href="/contact.php">Contact us</a></div>
            </form>
          <?php else: ?>
            <div class="ticket-login-gate"><p>If you have an account, sign in to open a Help Center ticket and we'll be happy to help.</p><p>Don't have an account? You can contact us directly.</p><div class="help-ticket-actions"><a class="button" href="/account/?view=login&amp;next=%2Fhelp-center%2F%3Fticket%3D1">Sign in to open a ticket</a><a class="button secondary" href="/contact.php">Contact us</a></div></div>
          <?php endif; ?>
        </div>
      </div>

      </div>
      <?php endif ?>
    </div>
  </section>
</main>
<script src="<?=hudson_asset('js/ticket-knowledge-suggestions.js')?>"></script>
<?php hudson_page_end(); ?>
