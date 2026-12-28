<?php
declare(strict_types=1);

require __DIR__ . '/app/bootstrap.php';

$requestPath = trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH), '/');
if ($requestPath !== hudson_admin_path()) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=UTF-8');
    echo 'Not found.';
    exit;
}

$errors = [];
$notice = isset($_GET['sms_saved']) ? 'SMS and authorization settings saved.' : (isset($_GET['sms_tested']) ? 'Test SMS accepted by the selected provider.' : (isset($_GET['settings_saved']) && ($_GET['view'] ?? '') === 'settings' ? 'Settings saved.' : ''));
$view = (string) ($_GET['view'] ?? 'dashboard');
$admin = hudson_current_user();
if ($admin && $admin['role'] !== 'admin') $admin = null;
if ($admin && $_SERVER['REQUEST_METHOD'] === 'GET' && in_array($view,['client-add-service','new-customer-service'],true)) {
    hudson_redirect(hudson_admin_url(['view'=>'add-new-order','id'=>(int)($_GET['id']??0)]));
}
if (!$admin && $_SERVER['REQUEST_METHOD'] === 'GET' && $view === 'ticket' && (int) ($_GET['id'] ?? 0) > 0) {
    $_SESSION['admin_login_return'] = hudson_admin_url(['view' => 'ticket', 'id' => (int) $_GET['id']]);
}

try {
    hudson_database();
} catch (Throwable $exception) {
    $errors[] = hudson_database_error($exception);
}

if($admin&&$_SERVER['REQUEST_METHOD']==='GET'&&$view==='client-search'){
    header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');
    try{$results=hudson_admin_find_clients((string)($_GET['q']??''));foreach($results as&$result)$result['url']=hudson_admin_url(['view'=>'client','id'=>(int)$result['id']]);unset($result);echo json_encode(['results'=>$results],JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);}catch(Throwable$e){error_log('HudsonBilling admin customer search failed: '.$e->getMessage());http_response_code(500);echo json_encode(['error'=>'Customer search is temporarily unavailable.']);}exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$errors) {
    $action = (string) ($_POST['action'] ?? '');
    if (!hudson_verify_csrf()) {
        $errors[] = 'Your session expired. Please try again.';
    } else {
        try {
            if ($action === 'admin_login') {
                if (hudson_login((string) ($_POST['email'] ?? ''), (string) ($_POST['password'] ?? ''), true)) {
                    $returnTo = (string) ($_SESSION['admin_login_return'] ?? hudson_admin_url());
                    unset($_SESSION['admin_login_return']);
                    hudson_redirect($returnTo);
                }
                $errors[] = 'Administrator email or password is incorrect.';
            } elseif ($action === 'prepare_client_delete' && $admin) {
                $selectedIds = hudson_admin_client_ids((array) ($_POST['client_ids'] ?? []));
                if (!$selectedIds) {
                    $errors[] = 'Select at least one customer account to delete.';
                    $view = 'clients';
                } else {
                    $_SESSION['admin_client_delete_ids'] = $selectedIds;
                    hudson_redirect(hudson_admin_url(['view' => 'clients-delete-confirm']));
                }
            } elseif ($action === 'delete_clients_confirmed' && $admin) {
                $selectedIds = hudson_admin_client_ids((array) ($_SESSION['admin_client_delete_ids'] ?? []));
                $deleted = hudson_admin_delete_clients($selectedIds, (int) $admin['id']);
                unset($_SESSION['admin_client_delete_ids']);
                hudson_redirect(hudson_admin_url(['view' => 'clients', 'deleted' => $deleted]));
            } elseif ($action === 'cancel_client_delete' && $admin) {
                unset($_SESSION['admin_client_delete_ids']);
                hudson_redirect(hudson_admin_url(['view' => 'clients']));
            } elseif ($action === 'create_client' && $admin) {
                $errors = hudson_validate_user($_POST);
                if (!$errors) {
                    $id = hudson_create_user($_POST);
                    hudson_send_email_verification($id);
                    hudson_redirect(hudson_admin_url(['view' => 'client', 'id' => $id, 'created' => 1]));
                }
                $view = 'add-client';
            } elseif ($action === 'update_client' && $admin) {
                $id = (int) ($_POST['id'] ?? 0);
                $errors = hudson_validate_user($_POST, false);
                $alternateEmail = strtolower(trim((string) ($_POST['alternate_email'] ?? '')));
                if ($alternateEmail !== '' && !filter_var($alternateEmail, FILTER_VALIDATE_EMAIL)) $errors[] = 'Enter a valid alternate email address.';
                if ((string) ($_POST['password'] ?? '') !== '' && strlen((string) $_POST['password']) < 10) {
                    $errors[] = 'New password must be at least 10 characters.';
                }
                if (!$errors) {
                    $statement = hudson_database()->prepare("UPDATE users SET first_name = ?, last_name = ?, company = ?, email = ?, alternate_email = ?, phone = ?, support_pin = ?, referral_source = ?, experience_level = ?, status = ?, admin_notes = ? WHERE id = ? AND role = 'customer'");
                    $statement->execute([
                        trim((string) $_POST['first_name']), trim((string) $_POST['last_name']), trim((string) ($_POST['company'] ?? '')) ?: null,
                        strtolower(trim((string) $_POST['email'])), $alternateEmail ?: null, hudson_phone_for_storage((string) ($_POST['phone'] ?? ''), (string) ($_POST['country_code'] ?? 'US')),
                        hudson_valid_support_pin((string) ($_POST['support_pin'] ?? '')),
                        hudson_valid_referral_source((string) ($_POST['referral_source'] ?? '')),
                        hudson_valid_experience_level((string) ($_POST['experience_level'] ?? '')),
                        in_array($_POST['status'] ?? '', ['active', 'pending', 'cancelled', 'fraud'], true) ? $_POST['status'] : 'active',
                        trim((string) ($_POST['admin_notes'] ?? '')) ?: null, $id,
                    ]);
                    if ((string) ($_POST['password'] ?? '') !== '') {
                        hudson_database()->prepare("UPDATE users SET password_hash = ? WHERE id = ? AND role = 'customer'")->execute([password_hash((string) $_POST['password'], PASSWORD_DEFAULT), $id]);
                    }
                    if (!$errors) hudson_redirect(hudson_admin_url(['view' => 'client', 'id' => $id, 'section' => 'profile', 'saved' => 1]));
                }
                $view = 'client';
            } elseif ($action === 'unverify_client' && $admin) {
                $id = (int) ($_POST['id'] ?? 0);
                $q = hudson_database()->prepare("UPDATE users SET email_verified_at=NULL,status='pending' WHERE id=? AND role='customer'");
                $q->execute([$id]);
                if (!$q->rowCount()) throw new RuntimeException('That customer account was not found.');
                try {hudson_database()->prepare('UPDATE sms_signup_verifications SET verified_at=NULL,code_hash=NULL,expires_at=NULL,attempts=0,revoked_at=NULL WHERE user_id=?')->execute([$id]);} catch(Throwable $e) {}
                hudson_redirect(hudson_admin_url(['view'=>'client','id'=>$id,'section'=>'profile','unverified'=>1]));
            } elseif ($action === 'save_client_addresses' && $admin) {
                $id=(int)($_POST['id']??0);$fields=['account_address1','account_address2','account_city','account_state_province','account_postal_code','account_country_code','billing_address1','billing_address2','billing_city','billing_state_province','billing_postal_code','billing_country_code'];$values=[];foreach($fields as$field)$values[$field]=trim((string)($_POST[$field]??''));foreach(['account_address1','account_city','account_state_province','account_postal_code','account_country_code','billing_address1','billing_city','billing_state_province','billing_postal_code','billing_country_code']as$field)if($values[$field]==='')throw new InvalidArgumentException('Complete both account and billing addresses.');$values['account_country_code']=strtoupper($values['account_country_code']);$values['billing_country_code']=strtoupper($values['billing_country_code']);if(!preg_match('/^[A-Z]{2}$/',$values['account_country_code'])||!preg_match('/^[A-Z]{2}$/',$values['billing_country_code']))throw new InvalidArgumentException('Use two-letter country codes.');$db=hudson_database();$db->beginTransaction();try{$q=$db->prepare("UPDATE users SET account_address1=?,account_address2=?,account_city=?,account_state_province=?,account_postal_code=?,account_country_code=? WHERE id=? AND role='customer'");$q->execute([$values['account_address1'],$values['account_address2']?:null,$values['account_city'],$values['account_state_province'],$values['account_postal_code'],$values['account_country_code'],$id]);if(!$q->rowCount()&&!$db->query('SELECT id FROM users WHERE id='.(int)$id)->fetchColumn())throw new RuntimeException('That customer account was not found.');$q=$db->prepare("INSERT INTO billing_profiles(user_id,company,phone,address1,address2,city,state_province,postal_code,country_code)SELECT id,company,COALESCE(phone,''),?,?,?,?,?,? FROM users WHERE id=? ON DUPLICATE KEY UPDATE address1=VALUES(address1),address2=VALUES(address2),city=VALUES(city),state_province=VALUES(state_province),postal_code=VALUES(postal_code),country_code=VALUES(country_code)");$q->execute([$values['billing_address1'],$values['billing_address2']?:null,$values['billing_city'],$values['billing_state_province'],$values['billing_postal_code'],$values['billing_country_code'],$id]);$db->commit();}catch(Throwable$e){if($db->inTransaction())$db->rollBack();throw$e;}hudson_redirect(hudson_admin_url(['view'=>'client','id'=>$id,'section'=>'profile','addresses_saved'=>1]));
            } elseif ($action === 'change_client_status' && $admin) {
                $id=(int)($_POST['id']??0);$status=(string)($_POST['status']??'');if(!in_array($status,['active','pending','cancelled','fraud'],true))throw new InvalidArgumentException('Choose a valid client status.');
                $q=hudson_database()->prepare("UPDATE users SET status=? WHERE id=? AND role='customer'");$q->execute([$status,$id]);if(!$q->rowCount())throw new RuntimeException('That customer account was not found or already has this status.');
                hudson_redirect(hudson_admin_url(['view'=>'client','id'=>$id,'section'=>'summary','status_saved'=>1]));
            } elseif ($action === 'admin_add_client_service' && $admin) {
                $id=(int)($_POST['id']??0);$orderId=hudson_admin_add_client_service($id,$_POST);
                hudson_redirect(hudson_admin_url(['view'=>'client','id'=>$id,'section'=>'invoices','client_service_added'=>1,'order'=>$orderId]));
            } elseif ($action === 'remove_client_service' && $admin) {
                $id=(int)($_POST['id']??0);hudson_admin_remove_client_service($id,(int)($_POST['service_order_id']??0),(int)$admin['id']);
                hudson_redirect(hudson_admin_url(['view'=>'client','id'=>$id,'section'=>'services','service_removed'=>1]));
            } elseif ($action === 'update_client_service_status' && $admin) {
                $id=(int)($_POST['id']??0);hudson_admin_update_client_service_status($id,(int)($_POST['service_order_id']??0),(string)($_POST['status']??''),(int)$admin['id']);
                hudson_redirect(hudson_admin_url(['view'=>'client','id'=>$id,'section'=>'services','service_status_saved'=>1]));
            } elseif ($action === 'admin_create_service_bundle' && $admin) {
                $id=(int)($_POST['user_id']??0);$orderId=hudson_admin_create_customer_service_bundle($id,$_POST);
                hudson_redirect(hudson_admin_url(['view'=>'new-customer-service','id'=>$id,'service_bundle_added'=>1,'order'=>$orderId]));
            } elseif ($action === 'admin_create_customer_domain' && $admin) {
                $id=(int)($_POST['user_id']??0);$orderId=hudson_admin_create_customer_domain_order($id,$_POST);
                hudson_redirect(hudson_admin_url(['view'=>'new-customer-service','id'=>$id,'customer_domain_added'=>1,'order'=>$orderId]));
            } elseif ($action === 'admin_create_cart_order' && $admin) {
                $id=(int)($_POST['user_id']??0);$orderId=hudson_admin_create_cart_order($id,(string)($_POST['cart_json']??''));
                hudson_redirect(hudson_admin_url(['view'=>'client','id'=>$id,'section'=>'invoices','order_added'=>1,'order'=>$orderId]));
            } elseif ($action === 'admin_create_client_invoice' && $admin) {
                $id=(int)($_POST['id']??0);$amountText=str_replace([',','$',' '],'',(string)($_POST['amount']??''));$amount=filter_var($amountText,FILTER_VALIDATE_FLOAT);if($amount===false)throw new InvalidArgumentException('Enter a valid invoice amount.');
                $orderId=hudson_admin_create_invoice($id,(string)($_POST['description']??''),(float)$amount,(string)($_POST['invoice_date']??''),(string)($_POST['due_date']??''),(string)($_POST['product_reference']??''));
                hudson_redirect(hudson_admin_url(['view'=>'client-create-invoice','id'=>$id,'invoice_created'=>1,'order'=>$orderId]));
            } elseif ($action === 'update_client_invoice' && $admin) {
                $id=(int)($_POST['id']??0);$invoiceId=(int)($_POST['invoice_id']??0);hudson_admin_invoice_update_items($id,$invoiceId,$_POST,(int)$admin['id']);
                hudson_redirect(hudson_admin_url(['view'=>'client','id'=>$id,'section'=>'invoices','invoice'=>$invoiceId,'invoice_saved'=>1]));
            } elseif ($action === 'remove_client_invoice' && $admin) {
                $id=(int)($_POST['id']??0);hudson_admin_invoice_remove($id,(int)($_POST['invoice_id']??0),(int)$admin['id']);
                hudson_redirect(hudson_admin_url(['view'=>'client','id'=>$id,'section'=>'invoices','invoice_removed'=>1]));
            } elseif ($action === 'sync_hosting_status' && $admin) {
                $hostingId=(int)($_POST['hosting_id']??0);hudson_hosting_sync($hostingId);
                hudson_redirect(hudson_admin_url(['view'=>'hosting','hosting_synced'=>1]));
            } elseif ($action === 'retry_hosting_provision' && $admin) {
                $hostingId=(int)($_POST['hosting_id']??0);$q=hudson_database()->prepare("SELECT service_order_id,primary_domain FROM hosting_accounts WHERE id=? AND status='pending' AND provider_account_id IS NULL LIMIT 1");$q->execute([$hostingId]);$pending=$q->fetch();if(!$pending)throw new RuntimeException('That hosting account is not available for provisioning retry.');
                hudson_hosting_provision((int)$pending['service_order_id'],(string)$pending['primary_domain']);
                hudson_database()->prepare("UPDATE orders o INNER JOIN service_orders so ON so.order_id=o.id SET o.status='fulfilled',o.fulfilled_at=NOW() WHERE so.id=?")->execute([(int)$pending['service_order_id']]);
                hudson_redirect(hudson_admin_url(['view'=>'hosting','service_added'=>1]));
            } elseif ($action === 'hosting_account_action' && $admin) {
                $userId=(int)($_POST['id']??0);$serviceOrderId=(int)($_POST['service_order_id']??0);hudson_hosting_admin_action($userId,$serviceOrderId,(string)($_POST['hosting_action']??''),(int)$admin['id'],$_POST);hudson_redirect(hudson_admin_url(['view'=>'client','id'=>$userId,'section'=>'services','service'=>$serviceOrderId,'service_saved'=>1]));
            } elseif ($action === 'save_service_admin_settings' && $admin) {
                $userId=(int)($_POST['id']??0);$serviceOrderId=(int)($_POST['service_order_id']??0);hudson_service_admin_settings_save($userId,$serviceOrderId,$_POST,(int)$admin['id']);hudson_redirect(hudson_admin_url(['view'=>'client','id'=>$userId,'section'=>'services','service'=>$serviceOrderId,'service_saved'=>1]));
            } elseif ($action === 'save_hosting_draft' && $admin) {
                $userId=(int)($_POST['id']??0);$serviceOrderId=(int)($_POST['service_order_id']??0);hudson_hosting_draft_save($userId,$serviceOrderId,$_POST);hudson_redirect(hudson_admin_url(['view'=>'client','id'=>$userId,'section'=>'services','service'=>$serviceOrderId,'service_saved'=>1]));
            } elseif ($action === 'deploy_vps' && $admin) {
                $remoteId=hudson_vps_deploy((int)($_POST['vps_id']??0),(int)$admin['id']);
                hudson_redirect(hudson_admin_url(['view'=>'vps','vps_deployed'=>1,'remote_id'=>$remoteId]));
            } elseif ($action === 'admin_open_support_ticket' && $admin) {
                $userId=(int)($_POST['user_id']??0);$q=hudson_database()->prepare("SELECT * FROM users WHERE id=? AND role='customer' LIMIT 1");$q->execute([$userId]);$customer=$q->fetch();if(!$customer)throw new RuntimeException('Choose an existing customer.');$validation=hudson_validate_ticket($_POST);if($validation)throw new InvalidArgumentException($validation[0]);$department=hudson_support_department((int)($_POST['department_id']??0));if(!$department)throw new InvalidArgumentException('Choose a support department.');$priority=(string)($_POST['priority']??$department['default_priority']);if(!isset(hudson_support_priorities()[$priority]))throw new InvalidArgumentException('Choose a valid priority.');$db=hudson_database();$db->beginTransaction();try{$q=$db->prepare("INSERT INTO help_tickets(user_id,subject,category,department_id,priority,assigned_admin_id,status,last_reply_by,prevent_client_closure,first_staff_reply_at)VALUES(?,?,?,?,?,?,'answered','admin',?,NOW())");$q->execute([$userId,trim((string)$_POST['subject']),(string)$department['name'],(int)$department['id'],$priority,(int)$admin['id'],(int)$department['prevent_client_closure']]);$ticketId=(int)$db->lastInsertId();$db->prepare("INSERT INTO help_ticket_replies(ticket_id,user_id,author_role,message)VALUES(?,?,'admin',?)")->execute([$ticketId,(int)$admin['id'],trim((string)$_POST['message'])]);$replyId=(int)$db->lastInsertId();hudson_store_ticket_attachments($ticketId,$replyId,(array)($_FILES['attachments']??[]));$db->commit();}catch(Throwable$e){if($db->inTransaction())$db->rollBack();throw$e;}hudson_send_ticket_email((string)$customer['email'],'New help ticket #'.$ticketId,hudson_company().' opened a new Help Center ticket for your account.',$ticketId,false);hudson_redirect(hudson_admin_url(['view'=>'ticket','id'=>$ticketId,'created'=>1]));
            } elseif ($action === 'save_support_department' && $admin) {
                $departmentId=(int)($_POST['department_id']??0);$name=trim((string)($_POST['name']??''));$email=strtolower(trim((string)($_POST['email']??'')));$visibility=(string)($_POST['visibility']??'clients');$priority=(string)($_POST['default_priority']??'medium');if($name===''||hudson_text_length($name)>80)throw new InvalidArgumentException('Enter a department name.');if(!filter_var($email,FILTER_VALIDATE_EMAIL))throw new InvalidArgumentException('Enter a valid department email address.');if(!in_array($visibility,['public','clients','hidden'],true))throw new InvalidArgumentException('Choose who can open tickets.');if(!isset(hudson_support_priorities()[$priority]))throw new InvalidArgumentException('Choose a valid default priority.');$values=[$name,$email,$visibility,$priority,isset($_POST['active'])?1:0,isset($_POST['allow_email_open'])?1:0,isset($_POST['no_autoresponder'])?1:0,isset($_POST['prevent_client_closure'])?1:0];if($departmentId>0){$q=hudson_database()->prepare('UPDATE support_departments SET name=?,email=?,visibility=?,default_priority=?,active=?,allow_email_open=?,no_autoresponder=?,prevent_client_closure=? WHERE id=?');$q->execute([...$values,$departmentId]);if(!$q->rowCount()&&!hudson_support_department($departmentId,false))throw new RuntimeException('That department was not found.');}else{$slug=trim(preg_replace('/[^a-z0-9]+/','-',strtolower($name))??'','-');if($slug==='')throw new InvalidArgumentException('Enter a department name using letters or numbers.');$q=hudson_database()->prepare('INSERT INTO support_departments(name,slug,email,visibility,default_priority,active,allow_email_open,no_autoresponder,prevent_client_closure,sort_order)VALUES(?,?,?,?,?,?,?,?,?,(SELECT COALESCE(MAX(d.sort_order),0)+10 FROM support_departments d))');$q->execute([$name,$slug,$email,$visibility,$priority,...array_slice($values,4)]);}hudson_redirect(hudson_admin_url(['view'=>'support-departments','saved'=>1]));
            } elseif ($action === 'save_support_settings' && $admin) {
                $days=filter_var($_POST['close_answered_after_days']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>365]]);if($days===false)throw new InvalidArgumentException('Choose from 1 to 365 days.');hudson_database()->prepare('UPDATE support_settings SET close_answered_after_days=? WHERE id=1')->execute([(int)$days]);hudson_redirect(hudson_admin_url(['view'=>'support-departments','settings_saved'=>1]));
            } elseif ($action === 'save_predefined_reply' && $admin) {
                $title=trim((string)($_POST['title']??''));$message=trim((string)($_POST['message']??''));if($title===''||hudson_text_length($title)>80)throw new InvalidArgumentException('Enter a short title of 80 characters or fewer.');if($message===''||hudson_text_length($message)>10000)throw new InvalidArgumentException('Enter a reply of 10,000 characters or fewer.');hudson_database()->prepare('INSERT INTO support_predefined_replies(title,message)VALUES(?,?) ON DUPLICATE KEY UPDATE message=VALUES(message)')->execute([$title,$message]);hudson_redirect(hudson_admin_url(['view'=>'predefined-replies','saved'=>1]));
            } elseif ($action === 'delete_predefined_reply' && $admin) {
                hudson_database()->prepare('DELETE FROM support_predefined_replies WHERE id=?')->execute([(int)($_POST['id']??0)]);hudson_redirect(hudson_admin_url(['view'=>'predefined-replies','deleted'=>1]));
            } elseif ($action === 'save_announcement' && $admin) {
                $fields=hudson_announcement_fields($_POST);$announcementId=(int)($_POST['announcement_id']??0);
                if($announcementId>0){$q=hudson_database()->prepare('UPDATE announcements SET title=?,slug=?,body_html=?,published=?,published_at=? WHERE id=?');$q->execute([$fields['title'],$fields['slug'],$fields['body_html'],$fields['published'],$fields['published_at'],$announcementId]);if(!$q->rowCount()&&!hudson_announcement_admin($announcementId))throw new RuntimeException('That announcement was not found.');}
                else{$q=hudson_database()->prepare('INSERT INTO announcements(title,slug,body_html,published,published_at,created_by_admin_id)VALUES(?,?,?,?,?,?)');$q->execute([$fields['title'],$fields['slug'],$fields['body_html'],$fields['published'],$fields['published_at'],(int)$admin['id']]);$announcementId=(int)hudson_database()->lastInsertId();}
                hudson_redirect(hudson_admin_url(['view'=>'announcements','announcement_saved'=>1,'edit'=>$announcementId]));
            } elseif ($action === 'delete_announcement' && $admin) {
                $announcementId=(int)($_POST['announcement_id']??0);$q=hudson_database()->prepare('DELETE FROM announcements WHERE id=?');$q->execute([$announcementId]);if(!$q->rowCount())throw new RuntimeException('That announcement was not found.');hudson_redirect(hudson_admin_url(['view'=>'announcements','announcement_deleted'=>1]));
            } elseif ($action === 'save_kb_category' && $admin) {
                $categoryId=(int)($_POST['category_id']??0);$name=trim((string)($_POST['name']??''));$description=trim((string)($_POST['description']??''));$parentId=(int)($_POST['parent_id']??0);$displayOrder=trim((string)($_POST['display_order']??'0'));
                if($name===''||hudson_text_length($name)>160)throw new InvalidArgumentException('Enter a category name of 160 characters or fewer.');if(hudson_text_length($description)>500)throw new InvalidArgumentException('Keep the category description to 500 characters or fewer.');if($displayOrder===''||hudson_text_length($displayOrder)>32)throw new InvalidArgumentException('Enter a display order of 32 characters or fewer.');if($categoryId>0&&$parentId===$categoryId)throw new InvalidArgumentException('A category cannot be its own parent.');
                if($parentId>0){$seen=[];$checkId=$parentId;while($checkId>0){if(isset($seen[$checkId])||$checkId===$categoryId)throw new InvalidArgumentException('Choose a parent outside this category.');$seen[$checkId]=true;$q=hudson_database()->prepare('SELECT parent_id FROM knowledgebase_categories WHERE id=?');$q->execute([$checkId]);$parent=$q->fetchColumn();if($parent===false)throw new InvalidArgumentException('Choose an existing parent category.');$checkId=(int)$parent;}}
                $values=[$parentId?:null,$name,hudson_kb_slug($name),$description?:null,isset($_POST['hidden'])?1:0,$displayOrder];if($categoryId>0){$q=hudson_database()->prepare('UPDATE knowledgebase_categories SET parent_id=?,name=?,slug=?,description=?,hidden=?,display_order=? WHERE id=?');$q->execute([...$values,$categoryId]);if(!$q->rowCount()&&!hudson_kb_admin_category($categoryId))throw new RuntimeException('That category was not found.');}else{$q=hudson_database()->prepare('INSERT INTO knowledgebase_categories(parent_id,name,slug,description,hidden,display_order)VALUES(?,?,?,?,?,?)');$q->execute($values);$categoryId=(int)hudson_database()->lastInsertId();}hudson_redirect(hudson_admin_url(['view'=>'knowledge-base','kb_category_saved'=>1,'category'=>$categoryId]));
            } elseif ($action === 'delete_kb_category' && $admin) {
                $categoryId=(int)($_POST['category_id']??0);$q=hudson_database()->prepare('SELECT (SELECT COUNT(*) FROM knowledgebase_categories WHERE parent_id=?) children,(SELECT COUNT(*) FROM knowledgebase_article_categories WHERE category_id=?) articles');$q->execute([$categoryId,$categoryId]);$usage=$q->fetch();if((int)($usage['children']??0)>0)throw new RuntimeException('Move or delete this category’s subcategories first.');if((int)($usage['articles']??0)>0)throw new RuntimeException('Move or delete this category’s articles first.');$q=hudson_database()->prepare('DELETE FROM knowledgebase_categories WHERE id=?');$q->execute([$categoryId]);if(!$q->rowCount())throw new RuntimeException('That category was not found.');hudson_redirect(hudson_admin_url(['view'=>'knowledge-base','kb_category_deleted'=>1]));
            } elseif ($action === 'save_kb_article' && $admin) {
                $articleId=(int)($_POST['article_id']??0);$title=trim((string)($_POST['title']??''));$body=trim((string)($_POST['body_html']??''));$displayOrder=trim((string)($_POST['display_order']??'0'));$views=filter_var($_POST['views']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);$votesFor=filter_var($_POST['votes_for']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);$votesTotal=filter_var($_POST['votes_total']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);$categoryIds=array_values(array_unique(array_filter(array_map('intval',(array)($_POST['category_ids']??[])))));
                if($title===''||hudson_text_length($title)>220)throw new InvalidArgumentException('Enter an article title of 220 characters or fewer.');if($body===''||hudson_text_length($body)>2000000)throw new InvalidArgumentException('Enter article content.');if($displayOrder===''||hudson_text_length($displayOrder)>32)throw new InvalidArgumentException('Enter a display order of 32 characters or fewer.');if($views===false||$votesFor===false||$votesTotal===false||(int)$votesFor>(int)$votesTotal)throw new InvalidArgumentException('Enter valid view and vote totals. Helpful votes cannot exceed total votes.');if(!$categoryIds)throw new InvalidArgumentException('Choose at least one category.');$placeholders=implode(',',array_fill(0,count($categoryIds),'?'));$q=hudson_database()->prepare("SELECT COUNT(*) FROM knowledgebase_categories WHERE id IN ($placeholders)");$q->execute($categoryIds);if((int)$q->fetchColumn()!==count($categoryIds))throw new InvalidArgumentException('Choose existing categories.');
                $db=hudson_database();$db->beginTransaction();try{$values=[$title,hudson_kb_slug($title),$body,$displayOrder,isset($_POST['private'])?1:0,(int)$views,(int)$votesFor,(int)$votesTotal];if($articleId>0){$q=$db->prepare('UPDATE knowledgebase_articles SET title=?,slug=?,body_html=?,display_order=?,private=?,views=?,votes_for=?,votes_total=? WHERE id=?');$q->execute([...$values,$articleId]);if(!$q->rowCount()&&!hudson_kb_admin_article($articleId))throw new RuntimeException('That article was not found.');}else{$q=$db->prepare('INSERT INTO knowledgebase_articles(title,slug,body_html,display_order,private,views,votes_for,votes_total,created_by_admin_id)VALUES(?,?,?,?,?,?,?,?,?)');$q->execute([...$values,(int)$admin['id']]);$articleId=(int)$db->lastInsertId();}$db->prepare('DELETE FROM knowledgebase_article_categories WHERE article_id=?')->execute([$articleId]);$link=$db->prepare('INSERT INTO knowledgebase_article_categories(article_id,category_id)VALUES(?,?)');foreach($categoryIds as$categoryId)$link->execute([$articleId,$categoryId]);hudson_kb_sync_tags($articleId,(string)($_POST['tags']??''));$db->commit();}catch(Throwable$e){if($db->inTransaction())$db->rollBack();throw$e;}hudson_redirect(hudson_admin_url(['view'=>'knowledge-base','kb_article_saved'=>1,'article'=>$articleId]));
            } elseif ($action === 'delete_kb_article' && $admin) {
                $articleId=(int)($_POST['article_id']??0);$db=hudson_database();$db->beginTransaction();try{foreach(['knowledgebase_votes','knowledgebase_article_tags','knowledgebase_article_categories']as$table)$db->prepare("DELETE FROM {$table} WHERE article_id=?")->execute([$articleId]);$q=$db->prepare('DELETE FROM knowledgebase_articles WHERE id=?');$q->execute([$articleId]);if(!$q->rowCount())throw new RuntimeException('That article was not found.');$db->commit();}catch(Throwable$e){if($db->inTransaction())$db->rollBack();throw$e;}hudson_redirect(hudson_admin_url(['view'=>'knowledge-base','kb_article_deleted'=>1]));
            } elseif ($action === 'save_download_category' && $admin) {
                hudson_download_save_category($_POST);hudson_redirect(hudson_admin_url(['view'=>'downloads','category_saved'=>1]));
            } elseif ($action === 'delete_download_category' && $admin) {
                hudson_download_delete_category((int)($_POST['category_id']??0));hudson_redirect(hudson_admin_url(['view'=>'downloads','category_deleted'=>1]));
            } elseif ($action === 'save_download' && $admin) {
                hudson_download_save_item($_POST,(array)($_FILES['download_file']??[]),(int)$admin['id']);hudson_redirect(hudson_admin_url(['view'=>'downloads','download_saved'=>1]));
            } elseif ($action === 'delete_download' && $admin) {
                hudson_download_delete_item((int)($_POST['download_id']??0));hudson_redirect(hudson_admin_url(['view'=>'downloads','download_deleted'=>1]));
            } elseif ($action === 'create_network_issue' && $admin) {
                hudson_network_issue_create($_POST,(int)$admin['id']);hudson_redirect(hudson_admin_url(['view'=>'network-issues','network_issue_created'=>1]));
            } elseif ($action === 'close_network_issue' && $admin) {
                hudson_network_issue_close((int)($_POST['network_issue_id']??0),(int)$admin['id']);hudson_redirect(hudson_admin_url(['view'=>'network-issues','network_issue_closed'=>1]));
            } elseif ($action === 'bulk_ticket_action' && $admin) {
                $updated=hudson_support_bulk_update((array)($_POST['ticket_ids']??[]),(string)($_POST['bulk_action']??''),(int)$admin['id']);
                $return=['view'=>'tickets','bulk_updated'=>$updated];
                $returnStatus=(string)($_POST['return_status']??'awaiting');if(isset(hudson_support_statuses()[$returnStatus])||in_array($returnStatus,['all','awaiting'],true))$return['status']=$returnStatus;
                $returnSearch=trim((string)($_POST['return_q']??''));if($returnSearch!=='')$return['q']=hudson_text_slice($returnSearch,0,180);
                foreach(['department_id'=>'return_department_id','assigned_admin_id'=>'return_assigned_admin_id']as$key=>$postKey){$value=(int)($_POST[$postKey]??0);if($value>0)$return[$key]=$value;}
                $returnPriority=(string)($_POST['return_priority']??'');if(isset(hudson_support_priorities()[$returnPriority]))$return['priority']=$returnPriority;
                hudson_redirect(hudson_admin_url($return));
            } elseif ($action === 'ticket_reply' && $admin) {
                $ticket = hudson_ticket_for_admin((int) ($_POST['ticket_id'] ?? 0));
                $reply = trim((string) ($_POST['message'] ?? ''));
                if (!$ticket) {
                    $errors[] = 'That help ticket was not found.';
                } elseif ($reply === '' || hudson_text_length($reply) > 10000) {
                    $errors[] = 'Enter a reply of 10,000 characters or fewer.';
                } else {
                    hudson_validate_ticket_attachments((array)($_FILES['attachments']??[]));
                    $replyId=hudson_add_ticket_reply($ticket, $admin, $reply, true);
                    hudson_store_ticket_attachments((int)$ticket['id'],$replyId,(array)($_FILES['attachments']??[]));
                    hudson_redirect(hudson_admin_url(['view' => 'ticket', 'id' => $ticket['id'], 'replied' => 1]));
                }
                $view = 'ticket';
            } elseif ($action === 'ticket_note' && $admin) {
                $ticket=hudson_ticket_for_admin((int)($_POST['ticket_id']??0));if(!$ticket)throw new RuntimeException('That help ticket was not found.');hudson_add_ticket_reply($ticket,$admin,(string)($_POST['message']??''),true,true);hudson_redirect(hudson_admin_url(['view'=>'ticket','id'=>(int)$ticket['id'],'note_added'=>1]));
            } elseif (in_array($action,['ticket_status','ticket_options'],true) && $admin) {
                $ticket=hudson_ticket_for_admin((int)($_POST['ticket_id']??0));if(!$ticket)throw new RuntimeException('That help ticket was not found.');hudson_support_update_ticket($ticket,$_POST,(int)$admin['id']);hudson_redirect(hudson_admin_url(['view'=>'ticket','id'=>(int)$ticket['id'],'status_saved'=>1]));
            } elseif ($action === 'use_client_account' && $admin) {
                $customerId = (int) ($_POST['id'] ?? 0);
                if (!hudson_start_impersonation($admin, $customerId)) {
                    $errors[] = 'That customer account is not available.';
                    $view = 'client';
                } else {
                    hudson_redirect('/account/');
                }
            } elseif ($action === 'add_blocked_domain' && $admin) {
                hudson_blocked_domain_add((string)($_POST['domain']??''),(int)$admin['id']);
                hudson_redirect(hudson_admin_url(['view'=>'blocked-domains','blocked_domain_added'=>1]));
            } elseif ($action === 'remove_blocked_domain' && $admin) {
                hudson_blocked_domain_remove((int)($_POST['blocked_domain_id']??0));
                hudson_redirect(hudson_admin_url(['view'=>'blocked-domains','blocked_domain_removed'=>1]));
            } elseif ($action === 'save_sms_settings' && $admin) {
                $provider=(string)($_POST['provider']??'telnyx');if(!in_array($provider,['telnyx','twilio'],true))throw new InvalidArgumentException('Choose Telnyx or Twilio.');
                $settings=hudson_sms_settings();$telnyxKey=trim((string)($_POST['telnyx_api_key']??''));$twilioToken=trim((string)($_POST['twilio_auth_token']??''));
                $telnyxEncrypted=$telnyxKey!==''?hudson_domain_secret_encrypt($telnyxKey):$settings['telnyx_api_key_encrypted'];$twilioEncrypted=$twilioToken!==''?hudson_domain_secret_encrypt($twilioToken):$settings['twilio_auth_token_encrypted'];
                $values=[isset($_POST['enabled'])?1:0,$provider,isset($_POST['authorization_enabled'])?1:0,$telnyxEncrypted,trim((string)($_POST['telnyx_messaging_profile_id']??''))?:null,hudson_sms_phone((string)($_POST['telnyx_from_number']??''))?:null,trim((string)($_POST['twilio_account_sid']??''))?:null,$twilioEncrypted,trim((string)($_POST['twilio_messaging_service_sid']??''))?:null,hudson_sms_phone((string)($_POST['twilio_from_number']??''))?:null,(int)$admin['id']];
                hudson_database()->prepare('UPDATE sms_settings SET enabled=?,provider=?,authorization_enabled=?,telnyx_api_key_encrypted=?,telnyx_messaging_profile_id=?,telnyx_from_number=?,twilio_account_sid=?,twilio_auth_token_encrypted=?,twilio_messaging_service_sid=?,twilio_from_number=?,updated_by=?,updated_at=NOW() WHERE id=1')->execute($values);
                if(isset($_POST['enabled'])&&!hudson_sms_configured($provider)){hudson_database()->exec('UPDATE sms_settings SET enabled=0 WHERE id=1');throw new RuntimeException(ucfirst($provider).' is selected but its required credentials are incomplete. Settings were saved with messaging disabled; complete the provider fields and enable it again.');}
                hudson_redirect(hudson_admin_url(['view'=>'sms','sms_saved'=>1]));
            } elseif($action==='test_sms'&&$admin){
                $phone=hudson_sms_phone((string)($_POST['test_phone']??''));if($phone==='')throw new InvalidArgumentException('Enter a valid +1 destination for the test.');
                try{$messageId=hudson_sms_send($phone,hudson_company().' text message test. Your messaging provider is working.');hudson_database()->prepare("UPDATE sms_settings SET last_test_status='success',last_test_message='Provider accepted the test SMS.',last_test_at=NOW(),updated_by=? WHERE id=1")->execute([(int)$admin['id']]);}catch(Throwable $providerError){hudson_database()->prepare("UPDATE sms_settings SET last_test_status='failed',last_test_message='Provider rejected the test SMS. Check configuration and provider logs.',last_test_at=NOW(),updated_by=? WHERE id=1")->execute([(int)$admin['id']]);throw new RuntimeException('The selected provider could not send the test SMS. Check its credentials, sender, account status, and provider logs.');}
                hudson_redirect(hudson_admin_url(['view'=>'sms','sms_tested'=>1]));
            } elseif ($action === 'save_enom_settings' && $admin) {
                $existing=hudson_database()->query('SELECT encrypted_token FROM domain_provider_settings WHERE id=1')->fetchColumn();
                $token=trim((string)($_POST['enom_token']??''));$encrypted=$token!==''?hudson_domain_secret_encrypt($token):$existing;
                hudson_database()->prepare("UPDATE domain_provider_settings SET active=?,username=?,encrypted_token=?,test_mode=0,disable_irtp=?,use_default_nameservers=?,never_send_privacy=0,require_admin_approval=1 WHERE id=1")->execute([isset($_POST['active'])?1:0,trim((string)($_POST['enom_username']??''))?:null,$encrypted,isset($_POST['disable_irtp'])?1:0,isset($_POST['use_default_nameservers'])?1:0]);
                hudson_redirect(hudson_admin_url(['view'=>'domain-settings','saved'=>1]));
            } elseif ($action === 'test_enom' && $admin) {
                $settings=hudson_database()->query('SELECT * FROM domain_provider_settings WHERE id=1')->fetch();if(!$settings||empty($settings['encrypted_token']))throw new RuntimeException('Save the eNom username and API token first.');
                require_once HUDSON_ROOT.'/app/Services/Contracts/DomainRegistrar.php';require_once HUDSON_ROOT.'/app/Services/Enom/EnomRegistrar.php';$registrar=new HudsonBilling\Services\Enom\EnomRegistrar((string)$settings['username'],hudson_domain_secret_decrypt((string)$settings['encrypted_token']),false);
                try{$registrar->testConnection();$diagnostic=$registrar->diagnostic();$message='Connected successfully. eNom accepted the API credentials and source IP. HTTP '.(int)($diagnostic['http_status']??0).', '.(int)($diagnostic['elapsed_ms']??0).' ms.';hudson_database()->prepare("UPDATE domain_provider_settings SET last_test_status='success',last_test_message=?,last_test_at=NOW() WHERE id=1")->execute([$message]);}catch(Throwable$providerError){$diagnostic=$registrar->diagnostic();$providerMessage=(string)$providerError->getMessage();if(stripos($providerMessage,'party ID')!==false){$environment=!empty($diagnostic['test_mode'])?'test':'live';$reason='eNom could not associate these credentials with a '.$environment.' API account. Confirm the Test Mode setting matches the token environment. If it does, regenerate the API token after eNom finishes enabling API access.';}else{$reason=str_ireplace([(string)$settings['username'],hudson_domain_secret_decrypt((string)$settings['encrypted_token'])],'[REDACTED]',$providerMessage);$reason=preg_replace('/[^a-zA-Z0-9 .,:;_\[\]\/\-]/','',$reason);}$message='eNom rejected the read-only request'.($reason!==''?': '.$reason:'.').' HTTP '.(int)($diagnostic['http_status']??0).', '.(int)($diagnostic['elapsed_ms']??0).' ms.';hudson_database()->prepare("UPDATE domain_provider_settings SET last_test_status='failed',last_test_message=?,last_test_at=NOW() WHERE id=1")->execute([$message]);throw new RuntimeException($message);}
                hudson_redirect(hudson_admin_url(['view'=>'domain-settings','tested'=>1]));
            } elseif ($action === 'order_status' && $admin) {
                $orderId=(int)($_POST['order_id']??0);$targetStatus=(string)($_POST['status']??'');hudson_order_update_status($orderId,$targetStatus,(int)$admin['id'],(string)($_POST['payment_reference']??''));
                if($targetStatus==='pending_fulfillment')hudson_hosting_provision_order($orderId);
                hudson_redirect(hudson_admin_url(['view'=>'orders','order_saved'=>1]));
            } elseif ($action === 'approve_order' && $admin) {
                $orderId=(int)($_POST['order_id']??0);hudson_order_activate($orderId,(int)$admin['id']);hudson_redirect(hudson_admin_url(['view'=>'orders','order_approved'=>1]));
            } elseif ($action === 'remove_order' && $admin) {
                $orderId=(int)($_POST['order_id']??0);$q=hudson_database()->prepare("SELECT status FROM orders WHERE id=? LIMIT 1");$q->execute([$orderId]);$status=(string)$q->fetchColumn();if(!in_array($status,['draft','pending_payment','pending_admin_approval','failed'],true))throw new RuntimeException('Only an uncompleted order can be removed from this queue.');hudson_order_update_status($orderId,'cancelled',(int)$admin['id']);hudson_redirect(hudson_admin_url(['view'=>'orders','order_removed'=>1]));
            } elseif ($action === 'paypal_refund' && $admin) {
                $amount=filter_var($_POST['refund_amount']??null,FILTER_VALIDATE_FLOAT);hudson_paypal_refund((int)($_POST['order_id']??0),$amount===false?null:(float)$amount);hudson_redirect(hudson_admin_url(['view'=>'orders','refund_saved'=>1]));
            } elseif ($action === 'save_addon' && $admin) {
                $savedAddonId = hudson_addon_save($_POST);
                hudson_redirect(hudson_admin_url(['view' => 'addons', 'addon_saved' => 1, 'open_addon' => $savedAddonId]));
            } elseif ($action === 'delete_addon' && $admin) {
                hudson_addon_delete((int) ($_POST['id'] ?? 0));
                hudson_redirect(hudson_admin_url(['view' => 'addons', 'addon_deleted' => 1]));
            } elseif ($action === 'save_automation' && $admin) {
                hudson_automation_settings_save((array)($_POST['settings']??[]));
                hudson_redirect(hudson_admin_url(['view'=>'automation','automation_saved'=>1]));
            } elseif ($action === 'run_automation' && $admin) {
                $jobType=(string)($_POST['job_type']??'');hudson_automation_run($jobType);
                hudson_redirect(hudson_admin_url(['view'=>'automation','automation_ran'=>$jobType]));
            } elseif ($action === 'test_all_apis' && $admin) {
                $_SESSION['automation_api_tests']=hudson_automation_api_connection_tests();
                hudson_redirect(hudson_admin_url(['view'=>'monitors','apis_tested'=>1]));
            } elseif ($action === 'save_billing_plan' && $admin) {
                $id = (int) ($_POST['id'] ?? 0);
                $savedPlanId = hudson_plan_save($_POST, $id);
                hudson_redirect(hudson_admin_url(['view' => 'billing', $id > 0 ? 'billing_saved' : 'billing_plan_added' => 1, 'open_plan' => $savedPlanId]));
            } elseif ($action === 'save_settings' && $admin) {
                $settingsGroup = (string) ($_POST['group'] ?? '');
                $errors = hudson_settings_save_group($settingsGroup, $_POST);
                if (!$errors) hudson_redirect(hudson_admin_url(['view' => 'settings', 'settings_saved' => 1]) . '#' . rawurlencode($settingsGroup));
                $view = 'settings';
            } elseif ($action === 'check_updates' && $admin) {
                hudson_update_check(true);
                hudson_redirect(hudson_admin_url(['view' => 'updates', 'checked' => 1]));
            } elseif ($action === 'install_update' && $admin) {
                $installed = hudson_update_install((string) ($_POST['version'] ?? ''));
                hudson_redirect(hudson_admin_url(['view' => 'updates', 'updated' => $installed]));
            } elseif ($action === 'finish_update' && $admin) {
                hudson_update_migrate();
                hudson_redirect(hudson_admin_url(['view' => 'updates', 'finished' => 1]));
            } elseif ($action === 'restore_update' && $admin) {
                $restored = hudson_update_restore((string) ($_POST['backup'] ?? ''));
                hudson_redirect(hudson_admin_url(['view' => 'updates', 'restored' => $restored]));
            } elseif ($action === 'delete_billing_plan' && $admin) {
                $id=(int)($_POST['id']??0);$db=hudson_database();$q=$db->prepare('SELECT COUNT(*) FROM service_orders WHERE service_plan_id=?');$q->execute([$id]);if((int)$q->fetchColumn()>0)throw new RuntimeException('This plan is already in use and cannot be removed.');$q=$db->prepare('DELETE FROM service_plans WHERE id=?');$q->execute([$id]);if(!$q->rowCount())throw new RuntimeException('That plan was not found.');hudson_redirect(hudson_admin_url(['view'=>'billing','plan_deleted'=>1]));
            } elseif ($action === 'save_domain_prices' && $admin) {
                $db=hudson_database();$db->beginTransaction();$q=$db->prepare('UPDATE domain_prices SET registration_price=?,transfer_price=?,renewal_price=?,privacy_price=? WHERE tld=?');foreach((array)($_POST['domain_prices']??[])as$tld=>$price){$values=[];foreach(['registration_price','transfer_price','renewal_price','privacy_price']as$key){$value=filter_var($price[$key]??null,FILTER_VALIDATE_FLOAT);if($value===false||$value<0||$value>100000)throw new InvalidArgumentException('Enter valid non-negative domain prices.');$values[]=round((float)$value,2);}$q->execute([...$values,(string)$tld]);}$db->commit();hudson_redirect(hudson_admin_url(['view'=>'domain-settings','domain_prices_saved'=>1]));
            } elseif ($action === 'save_server' && $admin) {
                hudson_external_server_save($_POST);
                hudson_redirect(hudson_admin_url(['view' => 'servers', 'server_saved' => 1]));
            } elseif ($action === 'test_server' && $admin) {
                hudson_external_server_test((int) ($_POST['id'] ?? 0));
                hudson_redirect(hudson_admin_url(['view' => 'servers', 'server_tested' => 1]));
            } elseif (in_array($action,['dns_admin_record','dns_admin_delete'],true) && $admin) {
                $domainId=(int)($_POST['domain_id']??0);$q=hudson_database()->prepare('SELECT domain_name FROM domains WHERE id=? LIMIT 1');$q->execute([$domainId]);$domain=(string)$q->fetchColumn();if($domain==='')throw new RuntimeException('That DNS zone was not found.');$dns=hudson_dns_provider();$before=$dns->zone($domain);
                if($action==='dns_admin_record'){$record=hudson_domain_record_validate($_POST,$domain);if(!$before)$dns->createZone($domain,hudson_domain_default_records($domain));$dns->replaceRecordSet($domain,$record['name'],$record['type'],[$record]);$auditAction='dns_record_replaced';$after=$record;}
                else{$name=rtrim(strtolower(trim((string)($_POST['name']??''))),'.').'.';$type=strtoupper(trim((string)($_POST['type']??'')));if(!preg_match('/^(?:[a-z0-9_*_-]+\.)+[a-z]{2,63}\.$/i',$name)||!str_ends_with($name,rtrim($domain,'.').'.')||!in_array($type,['A','AAAA','CNAME','MX','TXT','CAA','SRV','NS'],true))throw new RuntimeException('That DNS record set is invalid.');$dns->deleteRecordSet($domain,$name,$type);$auditAction='dns_record_set_deleted';$after=['name'=>$name,'type'=>$type];}
                if(!$dns->validateZone($domain)['valid'])throw new RuntimeException('PowerDNS could not validate the zone after the change.');hudson_database()->prepare("UPDATE dns_zones SET status='active',last_validated_at=NOW() WHERE domain_id=?")->execute([$domainId]);hudson_domain_audit($domainId,(int)$admin['id'],'admin',$auditAction,$before,$after,'powerdns');hudson_domain_notify_admin('dns_record_changed','Administrator changed DNS records',$domain.' DNS records were changed in DNS Manager.',$domainId,null);hudson_redirect(hudson_admin_url(['view'=>'dns-zone','id'=>$domainId,'dns_saved'=>1]));
            } elseif ($action==='dns_admin_create' && $admin) {
                $domain=hudson_domain_normalize((string)($_POST['domain']??''));$userId=(int)($_POST['user_id']??0);$q=hudson_database()->prepare("SELECT id FROM users WHERE id=? AND role='customer' LIMIT 1");$q->execute([$userId]);if(!$q->fetchColumn())throw new RuntimeException('Choose a customer account.');$db=hudson_database();$db->beginTransaction();$q=$db->prepare("INSERT INTO domains(user_id,domain_name,registration_relationship,registration_status,dns_status)VALUES(?,?,'external','none','active') ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)");$q->execute([$userId,$domain]);$domainId=(int)$db->lastInsertId();$q=$db->prepare('SELECT user_id FROM domains WHERE id=?');$q->execute([$domainId]);if((int)$q->fetchColumn()!==$userId)throw new RuntimeException('That domain already belongs to another account.');$db->prepare("INSERT IGNORE INTO dns_zones(domain_id,provider,provider_zone_id,status)VALUES(?,'powerdns',?,'pending')")->execute([$domainId,$domain.'.']);$db->commit();hudson_dns_reset_defaults($domainId,$domain);hudson_domain_audit($domainId,(int)$admin['id'],'admin','dns_zone_created',null,['domain'=>$domain],'powerdns');hudson_domain_notify_admin('dns_zone_created','DNS zone created',$domain.' was added to DNS Manager.',$domainId,$userId);hudson_redirect(hudson_admin_url(['view'=>'dns-zone','id'=>$domainId,'dns_saved'=>1]));
            } elseif ($action==='dns_admin_reset' && $admin) {
                $domainId=(int)($_POST['domain_id']??0);$q=hudson_database()->prepare('SELECT domain_name,user_id FROM domains WHERE id=? LIMIT 1');$q->execute([$domainId]);$row=$q->fetch();if(!$row)throw new RuntimeException('That DNS zone was not found.');hudson_dns_reset_defaults($domainId,(string)$row['domain_name']);hudson_domain_audit($domainId,(int)$admin['id'],'admin','dns_zone_reset',null,['defaults_restored'=>true],'powerdns');hudson_domain_notify_admin('dns_zone_reset','DNS zone reset',$row['domain_name'].' was reset to default records.',$domainId,(int)$row['user_id']);hudson_redirect(hudson_admin_url(['view'=>'dns-zone','id'=>$domainId,'dns_saved'=>1]));
            } elseif ($action==='sync_domain_prices' && $admin) {
                $sync=hudson_domain_sync_prices((int)$admin['id']);hudson_redirect(hudson_admin_url(['view'=>'domain-settings','price_synced'=>count($sync['synced']),'price_failed'=>count($sync['failed'])]));
            } elseif ($action==='approve_transfer_code' && $admin) {
                $requestId=(int)($_POST['request_id']??0);$q=hudson_database()->prepare("SELECT r.*,d.domain_name,d.registration_status FROM domain_service_requests r INNER JOIN domains d ON d.id=r.domain_id WHERE r.id=? AND r.request_type='transfer_code' AND r.status='pending' LIMIT 1");$q->execute([$requestId]);$request=$q->fetch();if(!$request||$request['registration_status']!=='active')throw new RuntimeException('That transfer-key request is no longer valid.');$reply=hudson_domain_registrar()->getAuthorizationCode((string)$request['domain_name']);$code=trim((string)($reply['AuthInfo']??$reply['authinfo']??$reply['authorizationkey']??''));if($code==='')throw new RuntimeException('eNom did not return a transfer key.');hudson_database()->prepare("UPDATE domain_service_requests SET status='completed',encrypted_result=?,valid_at=NOW(),expires_at=DATE_ADD(NOW(),INTERVAL 7 DAY),admin_user_id=? WHERE id=?")->execute([hudson_domain_secret_encrypt($code),(int)$admin['id'],$requestId]);hudson_domain_audit((int)$request['domain_id'],(int)$admin['id'],'admin','transfer_code_approved',null,['request_id'=>$requestId],'enom');hudson_domain_send_notice((string)hudson_database()->query('SELECT email FROM users WHERE id='.(int)$request['user_id'])->fetchColumn(),'transfer_code_approved','Transfer key approved','Your transfer key is ready in Account Manager.',(int)$request['domain_id'],(int)$request['user_id']);hudson_redirect(hudson_admin_url(['view'=>'domains','request_saved'=>1]));
            } elseif ($action==='approve_domain_order' && $admin) {
                $domainOrderId=(int)($_POST['domain_order_id']??0);$q=hudson_database()->prepare("SELECT o.*,d.domain_name,d.auto_renew,u.email,c.first_name,c.last_name,c.organization,c.email AS contact_email,c.phone,c.address1,c.address2,c.city,c.state_province,c.postal_code,c.country_code,ord.status AS payment_order_status FROM domain_orders o INNER JOIN domains d ON d.id=o.domain_id INNER JOIN users u ON u.id=o.user_id INNER JOIN orders ord ON ord.id=o.order_id LEFT JOIN domain_contacts c ON c.domain_id=d.id WHERE o.id=? AND o.status='pending_admin_approval' LIMIT 1");$q->execute([$domainOrderId]);$domainOrder=$q->fetch();if(!$domainOrder||$domainOrder['payment_order_status']!=='paid')throw new RuntimeException('This domain order is not paid and ready for approval.');if(in_array($domainOrder['order_type'],['registration','transfer'],true)&&(empty($domainOrder['first_name'])||empty($domainOrder['address1'])))throw new RuntimeException('The customer must complete WHOIS contact details before approval.');$domain=(string)$domainOrder['domain_name'];$parts=explode('.',$domain,2);$registrar=hudson_domain_registrar();$contact=['first_name'=>$domainOrder['first_name'],'last_name'=>$domainOrder['last_name'],'organization'=>$domainOrder['organization'],'email'=>$domainOrder['contact_email'],'phone'=>$domainOrder['phone'],'address1'=>$domainOrder['address1'],'address2'=>$domainOrder['address2'],'city'=>$domainOrder['city'],'state_province'=>$domainOrder['state_province'],'postal_code'=>$domainOrder['postal_code'],'country_code'=>$domainOrder['country_code']];if($domainOrder['order_type']==='registration'){$payload=['SLD'=>$parts[0],'TLD'=>$parts[1],'NumYears'=>(int)$domainOrder['years'],'EndUserIP'=>$domainOrder['end_user_ip']?:($_SERVER['REMOTE_ADDR']??''),'RenewName'=>!empty($domainOrder['auto_renew'])?'1':'0','IDProtect'=>!empty($domainOrder['privacy_selected'])?'on':'off']+hudson_domain_nameserver_payload()+hudson_domain_contact_enom_payload($contact);$reply=$registrar->register($payload);$providerId=(string)($reply['OrderID']??'');if($providerId===''||!in_array((int)($reply['RRPCode']??0),[200,1300],true))throw new RuntimeException('eNom did not confirm the registration.');hudson_database()->prepare("UPDATE domain_orders SET status='complete',provider_request_id=? WHERE id=?")->execute([$providerId,$domainOrderId]);hudson_database()->prepare("UPDATE domains SET registration_status='active',payment_status='paid',registrar_domain_id=?,privacy_billing_status=IF(privacy_selected=1,'paid','not_selected'),privacy_verified_status=IF(privacy_selected=1,'active','inactive'),actual_expiration_date=DATE_ADD(CURDATE(),INTERVAL ? YEAR),renewal_due_date=DATE_SUB(DATE_ADD(CURDATE(),INTERVAL ? YEAR),INTERVAL 14 DAY),last_registrar_sync_at=NOW() WHERE id=?")->execute([$providerId,(int)$domainOrder['years'],(int)$domainOrder['years'],(int)$domainOrder['domain_id']]);hudson_dns_reset_defaults((int)$domainOrder['domain_id'],$domain);}elseif($domainOrder['order_type']==='transfer'){$auth=hudson_domain_secret_decrypt((string)$domainOrder['encrypted_auth_code']);$reply=$registrar->transfer(['OrderType'=>'AutoVerification','DomainCount'=>1,'SLD1'=>$parts[0],'TLD1'=>$parts[1],'AuthInfo1'=>$auth,'UseContacts'=>1]);$providerId=(string)($reply['transferorder']['transferorderid']??$reply['TransferOrderID']??'');if($providerId==='')throw new RuntimeException('eNom did not confirm the transfer order.');hudson_database()->prepare("UPDATE domain_orders SET status='processing',provider_request_id=?,encrypted_auth_code=NULL WHERE id=?")->execute([$providerId,$domainOrderId]);hudson_database()->prepare("UPDATE domains SET registration_status='transferring',payment_status='paid',registrar_domain_id=?,last_registrar_sync_at=NOW() WHERE id=?")->execute([$providerId,(int)$domainOrder['domain_id']]);}elseif($domainOrder['order_type']==='privacy'){$reply=$registrar->addPrivacy($domain,(int)$domainOrder['years'],(string)$domainOrder['idempotency_key']);$providerId=(string)($reply['OrderID']??'');if($providerId==='')throw new RuntimeException('eNom did not confirm the privacy purchase.');hudson_database()->prepare("UPDATE domain_orders SET status='complete',provider_request_id=? WHERE id=?")->execute([$providerId,$domainOrderId]);hudson_database()->prepare("UPDATE domains SET privacy_selected=1,privacy_billing_status='paid',privacy_verified_status='active',last_registrar_sync_at=NOW() WHERE id=?")->execute([(int)$domainOrder['domain_id']]);}elseif($domainOrder['order_type']==='renewal'){$reply=$registrar->renew($domain,(int)$domainOrder['years'],(string)$domainOrder['idempotency_key']);$providerId=(string)($reply['OrderID']??$reply['RRPCode']??'');if($providerId===''||!in_array((int)($reply['RRPCode']??200),[200,1300],true))throw new RuntimeException('eNom did not confirm the renewal.');hudson_database()->prepare("UPDATE domain_orders SET status='complete',provider_request_id=? WHERE id=?")->execute([$providerId,$domainOrderId]);hudson_database()->prepare("UPDATE domains SET actual_expiration_date=DATE_ADD(COALESCE(actual_expiration_date,CURDATE()),INTERVAL ? YEAR),renewal_due_date=DATE_SUB(DATE_ADD(COALESCE(actual_expiration_date,CURDATE()),INTERVAL ? YEAR),INTERVAL 14 DAY),last_registrar_sync_at=NOW() WHERE id=?")->execute([(int)$domainOrder['years'],(int)$domainOrder['years'],(int)$domainOrder['domain_id']]);}else throw new RuntimeException('That domain order type cannot be approved here.');hudson_domain_audit((int)$domainOrder['domain_id'],(int)$admin['id'],'admin','domain_order_approved',null,['domain_order_id'=>$domainOrderId,'provider_request_id'=>$providerId,'order_type'=>$domainOrder['order_type']],'enom');hudson_domain_send_notice((string)$domainOrder['email'],'domain_order_approved','Domain order approved',$domain.' was submitted to eNom.',(int)$domainOrder['domain_id'],(int)$domainOrder['user_id']);hudson_domain_notify_admin('domain_order_approved','Domain order submitted',$domain.' was approved and submitted to eNom.',(int)$domainOrder['domain_id'],(int)$domainOrder['user_id']);hudson_redirect(hudson_admin_url(['view'=>'domains','domain_approved'=>1]));
            } elseif ($action === 'admin_logout' && $admin) {
                hudson_logout();
                hudson_redirect(hudson_admin_url());
            }
        } catch (PDOException $exception) {
            if(isset($db)&&$db instanceof PDO&&$db->inTransaction())$db->rollBack();
            if((string)$exception->getCode()==='42S02'&&in_array($action,['save_enom_settings','test_enom'],true))$errors[]='The domain tables are missing. Open Updates and finish the database update.';
            elseif((string)$exception->getCode()==='23000'&&str_contains(strtolower($exception->getMessage()),'users_email_unique'))$errors[]='That email address is already assigned to an account.';
            else{$errors[]=hudson_database_error($exception);error_log('HudsonBilling admin database action failed: '.$action.' · SQLSTATE '.$exception->getCode());}
        } catch (Throwable $exception) {
            if(isset($db)&&$db instanceof PDO&&$db->inTransaction())$db->rollBack();
            if(in_array($action,['save_enom_settings','save_sms_settings','test_sms','save_settings','check_updates','install_update','finish_update','restore_update'],true))$errors[]=$exception->getMessage();
            elseif($action==='test_enom'){$errors[]=$exception->getMessage();error_log('HudsonBilling eNom connection test failed without credential output.');}
            elseif(in_array($action,['order_status','approve_order','remove_order','remove_client_service','update_client_service_status','save_billing_plan','delete_billing_plan','save_domain_prices','save_addon','delete_addon','save_automation','run_automation','test_all_apis','save_server','test_server','admin_add_client_service','admin_create_service_bundle','admin_create_customer_domain','admin_create_cart_order','admin_create_client_invoice','update_client_invoice','remove_client_invoice','save_client_addresses','change_client_status','dns_admin_record','dns_admin_delete','dns_admin_create','dns_admin_reset','sync_domain_prices','approve_transfer_code','approve_domain_order','paypal_refund','hosting_account_action','save_service_admin_settings','save_hosting_draft','save_support_department','save_support_settings','use_client_account','update_client','create_client','sync_hosting_status','retry_hosting_provision','deploy_vps','delete_clients_confirmed','admin_open_support_ticket','save_predefined_reply','delete_predefined_reply','save_announcement','delete_announcement','save_kb_category','delete_kb_category','save_kb_article','delete_kb_article','save_download_category','delete_download_category','save_download','delete_download','create_network_issue','close_network_issue','bulk_ticket_action','add_blocked_domain','remove_blocked_domain'],true))$errors[]=$exception->getMessage();
            else $errors[] = hudson_database_error($exception);
        }
    }
}

$admin = hudson_current_user();
if ($admin && $admin['role'] !== 'admin') $admin = null;
if (isset($_GET['created'])) $notice = $view === 'ticket' ? 'Help ticket opened.' : 'Customer account created.';
if (isset($_GET['deleted']) && $view === 'predefined-replies') $notice = 'Reply deleted.';
elseif (isset($_GET['deleted'])) $notice = (int) $_GET['deleted'] . ' customer account' . ((int) $_GET['deleted'] === 1 ? '' : 's') . ' deleted.';
if (isset($_GET['saved']) && $view==='domain-settings') $notice = 'eNom settings saved.';
if (isset($_GET['tested'])) $notice = 'The read-only eNom connection test succeeded.';
if (isset($_GET['saved']) && $view === 'client') $notice = 'Customer account updated.';
if (isset($_GET['saved']) && $view === 'predefined-replies') $notice = 'Reply saved.';
if (isset($_GET['saved']) && $view === 'support-departments') $notice = 'Department saved.';
if (isset($_GET['settings_saved']) && $view === 'support-departments') $notice = 'Waiting period saved.';
if (isset($_GET['unverified'])) $notice = 'Account verification reset.';
foreach (['service_saved' => 'Service updated.', 'service_status_saved' => 'Service status updated.', 'service_removed' => 'Service removed.', 'order_approved' => 'Order activated.', 'order_removed' => 'Order removed.', 'domain_approved' => 'Domain order approved.', 'refund_saved' => 'Refund sent.', 'request_saved' => 'Request updated.', 'note_added' => 'Private note added.', 'category_saved' => 'Category saved.', 'category_deleted' => 'Category deleted.', 'download_saved' => 'Download saved.', 'download_deleted' => 'Download deleted.'] as $key => $text) if (isset($_GET[$key])) $notice = $text;
if (isset($_GET['order_saved'])) $notice = 'Order status updated.';
if (isset($_GET['billing_saved'])) $notice = 'Plan saved.';
if (isset($_GET['domain_prices_saved'])) $notice = 'Domain prices updated.';
if (isset($_GET['billing_plan_added'])) $notice = 'The new plan was added.';
if (isset($_GET['plan_deleted'])) $notice = 'Plan removed.';
if (isset($_GET['addon_saved'])) $notice = 'Addon saved.';
if (isset($_GET['addon_deleted'])) $notice = 'Addon removed.';
if (isset($_GET['server_saved'])) $notice = 'Server connection saved.';
if (isset($_GET['server_tested'])) $notice = 'Connection test completed and remote account count refreshed.';
if (isset($_GET['automation_saved'])) $notice = 'Automation options saved.';
if (isset($_GET['automation_ran'])) $notice = ucfirst((string)$_GET['automation_ran']) . ' automation completed.';
if (isset($_GET['apis_tested'])) $notice = 'API connection tests completed.';
if (isset($_GET['replied'])) $notice = 'Reply sent and customer notified.';
if (isset($_GET['status_saved'])) $notice = 'Help ticket status updated.';
if (isset($_GET['bulk_updated'])) $notice = (int)$_GET['bulk_updated'].' help ticket'.((int)$_GET['bulk_updated']===1?' was':'s were').' updated.';
if (isset($_GET['service_added'])) $notice = 'The hosting account was set up and added to the customer account.';
if (isset($_GET['hosting_synced'])) $notice = 'Hosting status synchronized with HudsonPanel.';
if (isset($_GET['vps_deployed'])) $notice = 'The VPS was created in Virtualizor and linked to this service.';
if (isset($_GET['client_service_added'])) $notice = 'The service invoice was created and added to the client account.';
if (isset($_GET['service_bundle_added'])) $notice = 'The customer service and selected addons were added to a pending invoice.';
if (isset($_GET['customer_domain_added'])) $notice = 'The customer domain order was created.';
if (isset($_GET['order_added'])) $notice = 'The new customer order was created.';
if (isset($_GET['invoice_created'])) $notice = 'The pending customer invoice was created.';
if (isset($_GET['status_saved']) && in_array($view, ['client', 'clients'], true)) $notice = 'The client status was updated.';
if (isset($_GET['blocked_domain_added'])) $notice = 'Domain added to the blocked list.';
if (isset($_GET['blocked_domain_removed'])) $notice = 'Domain removed from the blocked list.';
if (isset($_GET['announcement_saved'])) $notice = 'Announcement saved.';
if (isset($_GET['announcement_deleted'])) $notice = 'Announcement deleted.';
if (isset($_GET['kb_category_saved'])) $notice = 'Knowledge Base category saved.';
if (isset($_GET['kb_category_deleted'])) $notice = 'Knowledge Base category deleted.';
if (isset($_GET['kb_article_saved'])) $notice = 'Knowledge Base article saved.';
if (isset($_GET['kb_article_deleted'])) $notice = 'Knowledge Base article deleted.';
if (isset($_GET['network_issue_created'])) $notice = 'Network issue posted.';
if (isset($_GET['network_issue_closed'])) $notice = 'Network issue closed and removed from Account Manager.';
if (isset($_GET['invoice_saved'])) $notice = 'Invoice details saved.';
if (isset($_GET['invoice_removed'])) $notice = 'Invoice and its attached services removed.';
if (isset($_GET['addresses_saved'])) $notice = 'Account and billing addresses saved.';

$metrics = ['pending_orders' => 0, 'active' => 0, 'pending' => 0, 'new' => 0, 'open_tickets' => 0];
$clients = [];
$clientStatus = 'all';
$deleteClients = [];
$client = null;
$checkins = [];
$tickets = [];
$ticket = null;
$ticketReplies = [];
$announcements = [];
$knowledgebaseCategories = [];$knowledgebaseArticles = [];$knowledgebaseEditingCategory = null;$knowledgebaseEditingArticle = null;
$monitorReport = null;
$automationStatus = ['installed'=>false,'jobs'=>[],'overall'=>'inactive'];
if ($admin) {
    try {
        $metrics['pending_orders'] = hudson_pending_order_count();
    } catch (Throwable $exception) {
        $metrics['pending_orders'] = 0;
    }
    $metrics['active'] = (int) hudson_database()->query("SELECT COUNT(*) FROM users WHERE role = 'customer' AND status = 'active'")->fetchColumn();
    $metrics['pending'] = (int) hudson_database()->query("SELECT COUNT(*) FROM users WHERE role = 'customer' AND status = 'pending'")->fetchColumn();
    $metrics['new'] = (int) hudson_database()->query("SELECT COUNT(*) FROM users WHERE role = 'customer' AND created_at >= DATE_SUB(NOW(), INTERVAL 30 DAY)")->fetchColumn();
    try {
        $metrics['open_tickets'] = (int) hudson_database()->query("SELECT COUNT(*) FROM help_tickets WHERE status IN ('open','customer_reply')")->fetchColumn();
    } catch (Throwable $exception) {
        $metrics['open_tickets'] = 0;
    }
    if ($view === 'clients') {
        $search = trim((string) ($_GET['search'] ?? ''));
        $clientStatus = (string) ($_GET['status'] ?? 'all');
        if (!in_array($clientStatus, ['all', 'active', 'pending', 'cancelled', 'fraud'], true)) $clientStatus = 'all';
        $statusSql = $clientStatus === 'all' ? '' : ' AND status = ?';
        if ($search !== '') {
            $statement = hudson_database()->prepare("SELECT * FROM users WHERE role = 'customer'$statusSql AND (email LIKE ? OR first_name LIKE ? OR last_name LIKE ? OR company LIKE ? OR CAST(customer_number AS CHAR) LIKE ?) ORDER BY created_at DESC LIMIT 200");
            $like = '%' . $search . '%';
            $statement->execute($clientStatus === 'all' ? [$like, $like, $like, $like, $like] : [$clientStatus, $like, $like, $like, $like, $like]);
            $clients = $statement->fetchAll();
        } else {
            $statement = hudson_database()->prepare("SELECT * FROM users WHERE role = 'customer'$statusSql ORDER BY created_at DESC LIMIT 200");
            $statement->execute($clientStatus === 'all' ? [] : [$clientStatus]);
            $clients = $statement->fetchAll();
        }
        if ($clients) {
            $ids = array_map('intval', array_column($clients, 'id'));
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $payments = [];
            $q = hudson_database()->prepare("SELECT user_id,MAX(status IN ('paid','pending_fulfillment','fulfilled')) AS paid FROM orders WHERE user_id IN ($placeholders) GROUP BY user_id");
            $q->execute($ids); foreach ($q->fetchAll() as $row) $payments[(int)$row['user_id']] = !empty($row['paid']);
            $texts = [];
            try {$q = hudson_database()->prepare("SELECT user_id,verified_at FROM sms_signup_verifications WHERE user_id IN ($placeholders)");$q->execute($ids);foreach($q->fetchAll()as$row)$texts[(int)$row['user_id']]=!empty($row['verified_at']);} catch(Throwable $e) {}
            foreach ($clients as &$row) {$row['_payment_confirmed'] = !empty($payments[(int)$row['id']]);$row['_verification'] = !empty($row['email_verified_at']) ? 'Email' : (!empty($texts[(int)$row['id']]) ? 'Text' : 'Pending');} unset($row);
        }
    }
    if ($view === 'clients-delete-confirm') {
        $deleteClients = hudson_admin_client_delete_preview((array) ($_SESSION['admin_client_delete_ids'] ?? []));
    }
    if (in_array($view,['client','client-add-service','client-create-invoice'],true)) {
        $statement = hudson_database()->prepare("SELECT * FROM users WHERE id = ? AND role = 'customer' LIMIT 1");
        $statement->execute([(int) ($_GET['id'] ?? $_POST['id'] ?? 0)]);
        $client = $statement->fetch() ?: null;
        if($client){try{$q=hudson_database()->prepare('SELECT 1 FROM sms_signup_verifications WHERE user_id=? AND verified_at IS NOT NULL LIMIT 1');$q->execute([(int)$client['id']]);$client['_text_verified']=(bool)$q->fetchColumn();}catch(Throwable $e){$client['_text_verified']=false;}}
        $clientBilling=$client?hudson_billing_profile((int)$client['id']):[];
    }
    if ($view === 'checkins') {
        $checkins = hudson_database()->query("SELECT c.*, u.first_name, u.last_name, u.email FROM account_checkins c INNER JOIN users u ON u.id = c.user_id ORDER BY c.created_at DESC LIMIT 250")->fetchAll();
    }
    if ($view === 'tickets') {
        $ticketStatus = (string) ($_GET['status'] ?? 'awaiting');
        if (!isset(hudson_support_statuses()[$ticketStatus]) && !in_array($ticketStatus,['all','awaiting'],true)) $ticketStatus = 'awaiting';
        $ticketSearch=trim((string)($_GET['q']??''));$ticketDepartment=(int)($_GET['department_id']??0);$ticketPriority=(string)($_GET['priority']??'');$ticketAssignee=(int)($_GET['assigned_admin_id']??0);$where=[];$params=[];
        if($ticketStatus==='awaiting')$where[]="t.status IN('open','customer_reply')";elseif($ticketStatus!=='all'){$where[]='t.status=?';$params[]=$ticketStatus;}if($ticketDepartment>0){$where[]='t.department_id=?';$params[]=$ticketDepartment;}if(isset(hudson_support_priorities()[$ticketPriority])){$where[]='t.priority=?';$params[]=$ticketPriority;}if($ticketAssignee>0){$where[]='t.assigned_admin_id=?';$params[]=$ticketAssignee;}if($ticketSearch!==''){$where[]='(t.subject LIKE ? OR u.email LIKE ? OR CONCAT(u.first_name,\' \',u.last_name) LIKE ? OR CAST(t.id AS CHAR)=?)';$like='%'.$ticketSearch.'%';array_push($params,$like,$like,$like,$ticketSearch);}
        $statement=hudson_database()->prepare('SELECT t.*,u.first_name,u.last_name,u.email,d.name AS department_name,a.first_name AS assigned_first_name,a.last_name AS assigned_last_name FROM help_tickets t INNER JOIN users u ON u.id=t.user_id LEFT JOIN support_departments d ON d.id=t.department_id LEFT JOIN users a ON a.id=t.assigned_admin_id'.($where?' WHERE '.implode(' AND ',$where):'').' ORDER BY t.pinned DESC,FIELD(t.priority,\'high\',\'medium\',\'low\'),t.updated_at DESC LIMIT 300');$statement->execute($params);$tickets=$statement->fetchAll();
    }
    if ($view === 'ticket') {
        $ticket = hudson_ticket_for_admin((int) ($_GET['id'] ?? $_POST['ticket_id'] ?? 0));
        if ($ticket) {$ticketReplies=hudson_ticket_replies((int)$ticket['id']);$ticketAttachments=hudson_ticket_attachments((int)$ticket['id']);$ticketServices=hudson_support_services_for_user((int)$ticket['user_id']);}
    }
    if(in_array($view,['ticket','predefined-replies'],true))$predefinedReplies=hudson_database()->query('SELECT * FROM support_predefined_replies ORDER BY title')->fetchAll();
    if($view==='open-support-ticket')$supportCustomers=hudson_database()->query("SELECT id,first_name,last_name,email,status FROM users WHERE role='customer' ORDER BY first_name,last_name,email")->fetchAll();
    if(in_array($view,['tickets','ticket','open-support-ticket','support-departments'],true)){$supportDepartments=hudson_support_departments(false);$supportAdmins=hudson_support_admins();}
    if($view==='support-departments')$supportSettings=hudson_database()->query('SELECT * FROM support_settings WHERE id=1')->fetch();
    if($view==='announcements')$announcements=hudson_announcements_admin();
    if($view==='knowledge-base'){$knowledgebaseCategories=hudson_kb_admin_categories();$knowledgebaseArticles=hudson_kb_admin_articles();$knowledgebaseEditingCategory=hudson_kb_admin_category((int)($_GET['category']??0));$knowledgebaseEditingArticle=hudson_kb_admin_article((int)($_GET['article']??0));}
    if($view==='downloads'){$downloadCategories=hudson_download_admin_categories();$downloadItems=hudson_download_admin_items();$downloadPlans=hudson_download_plans();$downloadEditingCategory=hudson_download_admin_category((int)($_GET['category']??0));$downloadEditingItem=hudson_download_admin_item((int)($_GET['download']??0));}
    if($view==='network-issues')$closedNetworkIssues=hudson_network_issues_closed();
}
$activeNetworkIssues=$admin?hudson_network_issues_active():[];
if($admin&&in_array($view,['dashboard','monitors'],true))try{$monitorReport=hudson_run_monitors();}catch(Throwable$exception){$monitorReport=['overall'=>'down','items'=>[],'checked_at'=>date('M j, Y g:i:s a T'),'duration_ms'=>0,'counts'=>['up'=>0,'warning'=>0,'down'=>1,'inactive'=>0]];error_log('HudsonBilling monitor error: '.$exception->getMessage());}
if($admin&&in_array($view,['dashboard','automation'],true))$automationStatus=hudson_automation_status();

hudson_page_start([
    'title' => 'Administration | ' . hudson_company(), 'description' => 'Administration.',
    'canonical' => hudson_site_url(hudson_admin_url()), 'robots' => 'noindex, nofollow', 'bodyClass' => 'admin-page' . ($admin ? ' admin-authenticated' : ''), 'header' => !$admin,
]);
?>
<?php if($admin):?><a class="skip-link" href="#main-content">Skip to main content</a><?php endif?>
<main id="main-content" class="admin-main">
  <?php if (!$admin): ?>
    <section class="admin-auth grid-surface"><div class="auth-panel admin-login"><h1>Administrator<br>sign in.</h1><?php foreach ($errors as $error): ?><div class="form-status error"><?= hudson_escape($error) ?></div><?php endforeach; ?>
      <form method="post" class="portal-form"><?= hudson_csrf_field() ?><input type="hidden" name="action" value="admin_login"><div class="form-field"><label for="email">Administrator email</label><input id="email" type="email" name="email" autocomplete="username" required></div><div class="form-field"><label for="password">Password</label><input id="password" type="password" name="password" autocomplete="current-password" required></div><button class="button" type="submit">Sign in</button></form>
    </div></section>
  <?php else: ?>
    <header class="admin-bar"><div class="container"><strong><?= hudson_escape(hudson_company()) ?> Admin</strong><div class="admin-bar-actions"><span><?= hudson_escape($admin['email']) ?></span><div class="admin-client-finder"><label class="sr-only" for="admin-client-finder">Find a customer</label><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input id="admin-client-finder" type="search" autocomplete="off" placeholder="Find customer" aria-controls="admin-client-results" aria-expanded="false"><div id="admin-client-results" class="admin-client-results" role="listbox" hidden></div></div></div></div></header>
    <script src="<?=hudson_asset('js/admin-client-finder.js')?>"></script>
    <section class="admin-stage"><?php if($activeNetworkIssues):?><div class="container admin-network-issues"><?php $networkIssueAdmin=true;require HUDSON_ROOT.'/app/Views/partials/network-issue-banners.php';?></div><?php endif?><div class="container admin-shell"><?php require HUDSON_ROOT . "/app/Views/admin/sidebar.php"; ?><div class="admin-workspace">
      <?php if ($notice): ?><div class="form-status success"><?= hudson_escape($notice) ?></div><?php endif; ?><?php foreach ($errors as $error): ?><div class="form-status error"><?= hudson_escape($error) ?></div><?php endforeach; ?>
      <?php if ($view === 'settings'): ?>
        <?php require HUDSON_ROOT.'/app/Views/admin/settings.php'; ?>
      <?php elseif ($view === 'updates'): ?>
        <?php require HUDSON_ROOT.'/app/Views/admin/updates.php'; ?>
      <?php elseif ($view === 'blocked-domains'): ?>
        <?php require HUDSON_ROOT.'/app/Views/admin/blocked-domains.php'; ?>
      <?php elseif ($view === 'sms'): ?>
        <div class="admin-heading"><div><p class="eyebrow">Connected service</p><h1>Text messaging</h1><p>Choose a provider, manage private credentials, and optionally authorize new accounts and services by phone.</p></div></div>
        <?php $smsInstalled=false;$smsRow=hudson_sms_settings();try{$smsInstalled=(bool)hudson_database()->query('SELECT id FROM sms_settings WHERE id=1')->fetchColumn();}catch(Throwable $e){};$smsOn=!empty($smsRow['enabled']);$smsProvider=(string)$smsRow['provider']; ?>
        <?php if (!$smsInstalled): ?><p class="form-status error">Open Updates and finish the database update before changing this setting.</p><?php endif; ?>
        <form method="post" class="admin-card portal-form"><?=hudson_csrf_field()?><input type="hidden" name="action" value="save_sms_settings">
          <h2>Messaging provider</h2><div class="form-field"><label for="sms_provider">Active provider</label><select id="sms_provider" name="provider"><option value="telnyx" <?=$smsProvider==='telnyx'?'selected':''?>>Telnyx</option><option value="twilio" <?=$smsProvider==='twilio'?'selected':''?>>Twilio</option></select></div>
          <label class="checkout-consent"><input type="checkbox" name="enabled" value="1" <?=$smsOn?'checked':''?>><span>Enable SMS messaging</span></label>
          <label class="checkout-consent"><input type="checkbox" name="authorization_enabled" value="1" <?=!empty($smsRow['authorization_enabled'])?'checked':''?>><span>Enable text authorization for new accounts and services</span></label><p>This authorization option is disabled by default. When enabled, customers can request an authorization code beside their phone number without leaving checkout.</p>
          <div class="form-grid"><section><h3>Telnyx</h3><div class="form-field"><label>API key</label><input type="password" name="telnyx_api_key" autocomplete="new-password" placeholder="<?=!empty($smsRow['telnyx_api_key_encrypted'])||getenv('TELNYX_API_KEY')?'Saved — leave blank to keep':'Enter private API key'?>"></div><div class="form-field"><label>Messaging Profile ID <span>optional</span></label><input name="telnyx_messaging_profile_id" value="<?=hudson_escape((string)$smsRow['telnyx_messaging_profile_id'])?>"></div><div class="form-field"><label>From number</label><input type="tel" name="telnyx_from_number" value="<?=hudson_escape((string)$smsRow['telnyx_from_number'])?>" placeholder="+1 555 555 5555"></div><p>Configuration: <?=hudson_sms_configured('telnyx')?'Ready':'Incomplete'?></p></section><section><h3>Twilio</h3><div class="form-field"><label>Account SID</label><input name="twilio_account_sid" value="<?=hudson_escape((string)$smsRow['twilio_account_sid'])?>"></div><div class="form-field"><label>Auth token</label><input type="password" name="twilio_auth_token" autocomplete="new-password" placeholder="<?=!empty($smsRow['twilio_auth_token_encrypted'])||getenv('TWILIO_AUTH_TOKEN')?'Saved — leave blank to keep':'Enter private auth token'?>"></div><div class="form-field"><label>Messaging Service SID <span>optional with From number</span></label><input name="twilio_messaging_service_sid" value="<?=hudson_escape((string)$smsRow['twilio_messaging_service_sid'])?>"></div><div class="form-field"><label>From number <span>optional with service SID</span></label><input type="tel" name="twilio_from_number" value="<?=hudson_escape((string)$smsRow['twilio_from_number'])?>"></div><p>Configuration: <?=hudson_sms_configured('twilio')?'Ready':'Incomplete'?></p></section></div>
          <button class="button" type="submit" <?=$smsInstalled?'':'disabled'?>>Save settings</button>
        </form>
        <form method="post" class="admin-card portal-form"><?=hudson_csrf_field()?><input type="hidden" name="action" value="test_sms"><h2>Send a test SMS</h2><p>Only the selected provider is used. Credentials are never shown in the browser or included in errors.</p><div class="form-field"><label for="test_phone">Destination number</label><input id="test_phone" type="tel" name="test_phone" placeholder="+1 555 555 5555" required></div><button class="button secondary" type="submit" <?=!hudson_sms_enabled()?'disabled':''?>>Send test SMS</button><?php if($smsRow['last_test_at']):?><p>Last test: <?=hudson_escape((string)$smsRow['last_test_status'])?> · <?=hudson_escape((string)$smsRow['last_test_at'])?>. <?=hudson_escape((string)$smsRow['last_test_message'])?></p><?php endif?></form>
      <?php elseif($view==='hosting'): $hostingAccounts=[];$hostingError='';try{$hostingAccounts=hudson_hosting_accounts();}catch(Throwable$e){$hostingError=hudson_database_error($e);}$panelUrl=hudson_panel_url(); ?>
        <div class="admin-heading domain-admin-heading"><div><h1>Hosting</h1></div></div>
        <?php if($hostingError):?><div class="form-status error"><?=hudson_escape($hostingError)?></div><?php endif?>
        <div class="metric-grid domain-admin-metrics"><article><span>Connected accounts</span><strong><?=count($hostingAccounts)?></strong></article><article><span>Active</span><strong><?=count(array_filter($hostingAccounts,static fn($row)=>$row['status']==='active'))?></strong></article><article><span>Pending</span><strong><?=count(array_filter($hostingAccounts,static fn($row)=>$row['status']==='pending'))?></strong></article></div>
        <div class="table-wrap"><table class="admin-table"><thead><tr><th>Website</th><th>Customer</th><th>Plan</th><th>Updated</th><th>Actions</th></tr></thead><tbody><?php if(!$hostingAccounts):?><tr><td colspan="5">No hosting accounts yet.</td></tr><?php endif;foreach($hostingAccounts as$account):?><tr><td><strong><?=hudson_escape($account['primary_domain']?:$account['service_name'])?></strong><span><?=hudson_escape($account['system_username']?:'Pending username')?></span></td><td><?=hudson_escape(trim($account['first_name'].' '.$account['last_name']))?><span><?=hudson_escape($account['email'])?></span></td><td><?=hudson_escape($account['plan_name']?:$account['service_name'])?><span><?=hudson_escape(ucfirst($account['status']))?></span></td><td><?=hudson_escape(date('M j, Y g:i a',strtotime($account['updated_at'])))?></td><td><?php if($panelUrl!==''):?><a href="<?=hudson_escape($panelUrl)?>" target="_blank" rel="noopener noreferrer">Open HudsonPanel</a> · <?php endif?><a href="<?=hudson_escape(hudson_admin_url(['view'=>'client','id'=>(int)$account['user_id']]))?>">Customer</a></td></tr><?php endforeach?></tbody></table></div>
      <?php elseif($view==='vps'): require HUDSON_ROOT.'/app/Views/admin/vps.php'; ?>
      <?php elseif($view==='monitors'): $monitorGroups=[];foreach((array)($monitorReport['items']??[])as$item)$monitorGroups[$item['group']][]=$item;$overall=(string)($monitorReport['overall']??'down'); ?>
        <div data-monitor-view><div class="admin-heading monitor-heading"><div><p class="eyebrow">Server and platform health</p><h1>Monitors</h1><p>Quick checks of your store, connected services and server.</p></div><a class="button monitor-run-button" href="<?=hudson_admin_url(['view'=>'monitors','run'=>time()])?>" data-run-monitors><span aria-hidden="true">↻</span> Run all checks</a></div><section class="monitor-progress" data-monitor-progress aria-live="polite"><div class="monitor-progress-copy"><strong data-monitor-progress-title>Checks ready</strong><span data-monitor-progress-status>Last run completed in <?=(int)($monitorReport['duration_ms']??0)?> ms</span></div><div class="monitor-progress-track" role="progressbar" aria-label="Monitor check progress" aria-valuemin="0" aria-valuemax="100" aria-valuenow="100"><span data-monitor-progress-bar style="width:100%"></span></div></section><section class="monitor-summary <?=$overall?>"><span class="monitor-light" aria-hidden="true"></span><div><strong><?=$overall==='up'?'All monitored systems are active':($overall==='warning'?'Systems need attention':'One or more systems are unavailable')?></strong><span>Checked <?=hudson_escape((string)($monitorReport['checked_at']??''))?> in <?=(int)($monitorReport['duration_ms']??0)?> ms</span></div><div class="monitor-counts"><span><?=count((array)($monitorReport['items']??[]))?> checks</span><span><?=(int)($monitorReport['counts']['up']??0)?> active</span></div></section><?php foreach($monitorGroups as$group=>$items):?><section class="monitor-group"><div class="monitor-group-heading"><h2><?=hudson_escape($group)?></h2><span><?=count($items)?> <?=count($items)===1?'check':'checks'?></span></div><div class="monitor-list"><?php foreach($items as$item):?><article class="monitor-row <?=hudson_escape($item['status'])?>"><span class="monitor-light" aria-hidden="true"></span><div class="monitor-info"><div><h3><?=hudson_escape($item['name'])?></h3><?php if($item['metric']!==''):?><strong><?=hudson_escape($item['metric'])?></strong><?php endif?></div><p><?=hudson_escape($item['summary'])?></p><?php if($item['detail']!==''):?><small><?=hudson_escape($item['detail'])?></small><?php endif?></div><span class="monitor-status"><?=hudson_escape($item['status']==='up'?'Active':ucfirst($item['status']))?></span></article><?php endforeach?></div></section><?php endforeach?></div><script>(()=>{const steps=['Account Manager','database and billing','PHP and server capacity','connected services','public website','mail'];const bind=()=>{const view=document.querySelector('[data-monitor-view]'),button=view?.querySelector('[data-run-monitors]');if(!button)return;button.addEventListener('click',async event=>{event.preventDefault();if(button.dataset.running==='true')return;button.dataset.running='true';button.classList.add('is-running');button.setAttribute('aria-disabled','true');button.innerHTML='<span aria-hidden="true">↻</span> Running checks…';const panel=view.querySelector('[data-monitor-progress]'),title=panel.querySelector('[data-monitor-progress-title]'),status=panel.querySelector('[data-monitor-progress-status]'),track=panel.querySelector('[role=progressbar]'),bar=panel.querySelector('[data-monitor-progress-bar]');panel.classList.add('is-running');let progress=4,index=0;title.textContent='Running system checks';status.textContent='Checking '+steps[0]+'…';bar.style.width=progress+'%';track.setAttribute('aria-valuenow',String(progress));const timer=setInterval(()=>{progress=Math.min(92,progress+Math.max(3,Math.round((92-progress)/7)));index=Math.min(steps.length-1,Math.floor(progress/17));status.textContent='Checking '+steps[index]+'…';bar.style.width=progress+'%';track.setAttribute('aria-valuenow',String(progress))},180);try{const started=Date.now(),response=await fetch(button.href,{credentials:'same-origin',headers:{'X-Requested-With':'XMLHttpRequest'},cache:'no-store'}),html=await response.text(),wait=Math.max(0,850-(Date.now()-started));if(wait)await new Promise(resolve=>setTimeout(resolve,wait));if(!response.ok)throw new Error('The monitor request returned HTTP '+response.status+'.');const next=new DOMParser().parseFromString(html,'text/html').querySelector('[data-monitor-view]');if(!next)throw new Error('The refreshed monitor report could not be read.');clearInterval(timer);progress=100;bar.style.width='100%';track.setAttribute('aria-valuenow','100');status.textContent='All checks finished. Updating results…';setTimeout(()=>{view.replaceWith(next);bind()},220)}catch(error){clearInterval(timer);panel.classList.remove('is-running');panel.classList.add('has-error');title.textContent='Checks could not finish';status.textContent=error.message;button.dataset.running='false';button.classList.remove('is-running');button.removeAttribute('aria-disabled');button.innerHTML='<span aria-hidden="true">↻</span> Try checks again'}})};bind()})()</script>
        <?php $apiTests=(array)($_SESSION['automation_api_tests']??[]);require HUDSON_ROOT.'/app/Views/admin/api-test-results.php'; ?><section class="admin-card monitor-api-test-card"><div><span class="eyebrow">Connected services</span><h2>Test all API connections</h2><p>Runs safe read-only checks for eNom, HudsonPanel, Virtualizor, PowerDNS and PayPal. It does not provision, charge, or change external services.</p></div><form method="post"><?=hudson_csrf_field()?><input type="hidden" name="action" value="test_all_apis"><button class="button" type="submit">Test APIs now</button></form></section>
      <?php elseif ($view === 'addons'): ?>
        <?php require HUDSON_ROOT . '/app/Views/admin/addons.php'; ?>
      <?php elseif ($view === 'servers'): ?>
        <?php require HUDSON_ROOT . '/app/Views/admin/servers.php'; ?>
      <?php elseif ($view === 'automation'): ?>
        <?php require HUDSON_ROOT . '/app/Views/admin/automation.php'; ?>
      <?php elseif (in_array($view,['add-new-order','new-customer-service'],true)): ?>
        <?php require HUDSON_ROOT . '/app/Views/admin/new-customer-service.php'; ?>
      <?php elseif ($view === 'billing'): ?>
        <?php require HUDSON_ROOT . '/app/Views/admin/billing.php'; ?>
      <?php elseif ($view === 'orders'): $adminOrders=[];$orderLoadError='';try{$adminOrders=hudson_orders_for_admin(true);}catch(Throwable$e){$orderLoadError=hudson_database_error($e);} ?>
        <?php if($orderLoadError):?><div class="form-status error"><?=hudson_escape($orderLoadError)?></div><?php endif?>
        <div class="admin-heading"><div><p class="eyebrow">Pending orders</p><h1>Orders</h1><p>Review each order, then activate it. Unpaid orders need a payment first.</p></div></div>
        <div class="table-wrap pending-orders-wrap"><table class="admin-table pending-orders-table"><thead><tr><th>Order</th><th>Customer</th><th>Items</th><th>Payment</th><th>Verification</th><th>Actions</th></tr></thead><tbody><?php if(!$adminOrders):?><tr><td colspan="6"><?=$orderLoadError?'Orders could not be loaded.':'No pending orders.'?></td></tr><?php endif;foreach($adminOrders as$order):$emailVerified=!empty($order['email_verified_at']);$textVerified=!empty($order['text_verified']);$paid=hudson_order_payment_is_satisfied($order);$itemParts=array_values(array_filter(array_map('trim',preg_split('/\\s*·\\s*/',(string)($order['item_descriptions']?:'No items')))));?><tr><td><a class="order-record-link" href="<?=hudson_escape(hudson_admin_url(['view'=>'client','id'=>(int)$order['user_id'],'section'=>'invoices']).'#invoice-'.(int)$order['id'])?>" title="<?=hudson_escape($order['order_number'])?>"><?=hudson_escape(substr($order['order_number'],0,11))?></a><span><?=hudson_escape(date('M j, Y',strtotime($order['created_at'])))?></span></td><td><a class="order-record-link" href="<?=hudson_escape(hudson_admin_url(['view'=>'client','id'=>(int)$order['user_id']]))?>"><?=hudson_escape($order['first_name'].' '.$order['last_name'])?></a><span>Customer #<?=(int)$order['customer_number']?></span><span class="order-customer-services">Active: <?=(int)$order['active_service_count']?> &middot; Inactive: <?=(int)$order['inactive_service_count']?></span></td><td><div class="pending-order-items"><?php foreach($itemParts as$itemPart):?><span><?=hudson_escape($itemPart)?></span><?php endforeach?></div></td><td><span class="order-verification-status order-payment-card <?=$paid?'verified':'unverified'?>"><?=$paid?'Paid':'Not paid'?></span><span class="order-verification-status order-payment-card order-payment-method verified" title="Payment method"><?=hudson_escape(hudson_order_payment_method_label($order))?></span></td><td><div class="order-verification-checks"><span class="order-verification-status <?=$emailVerified?'verified':'unverified'?>">Email: <?=$emailVerified?'verified':'not verified'?></span><?php if(hudson_setting_on('require_phone_verification')):?><span class="order-verification-status <?=$textVerified?'verified':'unverified'?>">Text: <?=$textVerified?'verified':'required'?></span><?php endif?></div></td><td><div class="order-admin-actions"><form method="post"><?=hudson_csrf_field()?><input type="hidden" name="action" value="approve_order"><input type="hidden" name="order_id" value="<?=(int)$order['id']?>"><button class="order-activate-button" type="submit">Activate</button></form><form method="post" onsubmit="return confirm('Remove this order and its attached services from the customer account?')"><?=hudson_csrf_field()?><input type="hidden" name="action" value="remove_order"><input type="hidden" name="order_id" value="<?=(int)$order['id']?>"><button type="submit" class="order-remove-button">Remove</button></form></div></td></tr><?php endforeach?></tbody></table></div>

      <?php elseif ($view === 'dns-zones'): $dnsSearch=trim((string)($_GET['search']??''));$dnsZones=[];$dnsCustomers=[];$dnsPageError='';try{$sql="SELECT d.id,d.domain_name,d.dns_status,u.first_name,u.last_name,u.email,z.status AS zone_status,z.last_validated_at FROM domains d INNER JOIN users u ON u.id=d.user_id LEFT JOIN dns_zones z ON z.domain_id=d.id";$params=[];if($dnsSearch!==''){$sql.=" WHERE d.domain_name LIKE ? OR u.email LIKE ? OR CONCAT(u.first_name,' ',u.last_name) LIKE ?";$like='%'.$dnsSearch.'%';$params=[$like,$like,$like];}$sql.=' ORDER BY d.domain_name LIMIT 500';$q=hudson_database()->prepare($sql);$q->execute($params);$dnsZones=$q->fetchAll();$dnsCustomers=hudson_database()->query("SELECT id,first_name,last_name,email FROM users WHERE role='customer' AND status='active' ORDER BY first_name,last_name LIMIT 500")->fetchAll();}catch(Throwable$e){$dnsPageError='DNS zones could not be loaded. Try again shortly.';} ?>
        <div class="admin-heading"><div><p class="eyebrow">Local DNS</p><h1>DNS manager</h1><p>Search every customer domain, add zones, review status, and manage supported DNS record sets.</p></div></div>
        <details class="admin-card dns-create-card"><summary>Add DNS zone</summary><form method="post" class="portal-form"><?=hudson_csrf_field()?><input type="hidden" name="action" value="dns_admin_create"><div class="form-grid"><div class="form-field"><label>Domain</label><input name="domain" placeholder="example.com" required></div><div class="form-field"><label>Customer account</label><select name="user_id" required><option value="">Choose customer</option><?php foreach($dnsCustomers as$customer):?><option value="<?=(int)$customer['id']?>"><?=hudson_escape($customer['first_name'].' '.$customer['last_name'].' · '.$customer['email'])?></option><?php endforeach?></select></div></div><button class="button" type="submit">Create DNS zone</button></form></details>
        <?php if($dnsPageError):?><div class="form-status error"><?=hudson_escape($dnsPageError)?></div><?php endif?><form method="get" class="admin-search dns-zone-search"><input type="hidden" name="view" value="dns-zones"><label class="sr-only" for="dns-search">Search DNS zones</label><input id="dns-search" name="search" placeholder="Search domain, customer, or email" value="<?=hudson_escape($dnsSearch)?>"><button class="button secondary" type="submit">Search</button></form>
        <div class="table-wrap"><table class="admin-table dns-zone-table"><thead><tr><th>Domain</th><th>Customer</th><th>Zone status</th><th>Last validated</th><th>Actions</th></tr></thead><tbody><?php if(!$dnsZones):?><tr><td colspan="5">No matching DNS zones.</td></tr><?php endif;foreach($dnsZones as$zone):?><tr><td><strong><?=hudson_escape($zone['domain_name'])?></strong><span><?=hudson_escape(str_replace('_',' ',$zone['dns_status']))?></span></td><td><?=hudson_escape($zone['first_name'].' '.$zone['last_name'])?><span><?=hudson_escape($zone['email'])?></span></td><td><span class="account-status <?=hudson_escape($zone['zone_status']?:'pending')?>"><?=hudson_escape($zone['zone_status']?:'Not created')?></span></td><td><?=hudson_escape($zone['last_validated_at']?:'Not yet')?></td><td><a href="<?=hudson_escape(hudson_admin_url(['view'=>'dns-zone','id'=>(int)$zone['id']]))?>">Manage</a></td></tr><?php endforeach?></tbody></table></div>
      <?php elseif ($view === 'dns-zone'): $dnsDomain=null;$dnsRecords=[];$dnsPageError='';$dnsDomainId=(int)($_GET['id']??0);try{$q=hudson_database()->prepare('SELECT d.*,u.first_name,u.last_name,u.email,z.status AS zone_status,z.last_validated_at FROM domains d INNER JOIN users u ON u.id=d.user_id LEFT JOIN dns_zones z ON z.domain_id=d.id WHERE d.id=? LIMIT 1');$q->execute([$dnsDomainId]);$dnsDomain=$q->fetch();if(!$dnsDomain)throw new RuntimeException('That domain was not found.');$dnsRecords=hudson_dns_supported_rrsets(hudson_dns_provider()->zone((string)$dnsDomain['domain_name']));}catch(Throwable$e){$dnsPageError=$dnsDomain?'DNS records are temporarily unavailable. Check the PowerDNS API connection.':'That DNS zone was not found.';} ?>
        <div class="admin-heading"><div><p class="eyebrow">DNS Zone</p><h1><?=hudson_escape($dnsDomain['domain_name']??'Zone unavailable')?></h1><?php if($dnsDomain):?><p><?=hudson_escape($dnsDomain['first_name'].' '.$dnsDomain['last_name'])?> · <?=hudson_escape($dnsDomain['email'])?></p><?php endif?></div><div class="admin-heading-actions"><a class="button secondary" href="<?=hudson_escape(hudson_admin_url(['view'=>'dns-zones']))?>">All DNS zones</a><?php if($dnsDomain):?><form method="post" onsubmit="return confirm('Reset this DNS zone to the default records? Existing editable records will be removed.')"><?=hudson_csrf_field()?><input type="hidden" name="action" value="dns_admin_reset"><input type="hidden" name="domain_id" value="<?=$dnsDomainId?>"><button class="button secondary" type="submit">Reset defaults</button></form><?php endif?></div></div>
        <?php if(isset($_GET['dns_saved'])):?><div class="form-status success">DNS record changes saved.</div><?php endif;if($dnsPageError):?><div class="form-status error"><?=hudson_escape($dnsPageError)?></div><?php endif;if($dnsDomain&&!$dnsPageError):?><section class="admin-card dns-editor"><div class="dns-zone-meta"><span>Zone <?=hudson_escape($dnsDomain['zone_status']?:'not created')?></span><span>Validated <?=hudson_escape($dnsDomain['last_validated_at']?:'not yet')?></span></div><div class="dns-record-list"><?php if(!$dnsRecords):?><p>No editable records are in this zone yet.</p><?php endif;foreach($dnsRecords as$record):?><div class="dns-record-row"><div><strong><?=hudson_escape(rtrim($record['name'],'.'))?></strong><span><?=hudson_escape($record['type'])?> · TTL <?=(int)$record['ttl']?></span></div><code><?=hudson_escape($record['content'])?></code><form method="post" onsubmit="return confirm('Delete this entire record set?')"><?=hudson_csrf_field()?><input type="hidden" name="action" value="dns_admin_delete"><input type="hidden" name="domain_id" value="<?=$dnsDomainId?>"><input type="hidden" name="name" value="<?=hudson_escape($record['name'])?>"><input type="hidden" name="type" value="<?=hudson_escape($record['type'])?>"><button class="dns-delete" type="submit">Delete set</button></form></div><?php endforeach?></div><h2>Add or replace a record set</h2><p class="form-intro">Saving a matching name and type replaces that complete record set.</p><form method="post" class="portal-form domain-record-form"><?=hudson_csrf_field()?><input type="hidden" name="action" value="dns_admin_record"><input type="hidden" name="domain_id" value="<?=$dnsDomainId?>"><div class="form-grid"><div class="form-field"><label>Name</label><input name="name" value="@" required></div><div class="form-field"><label>Type</label><select name="type"><?php foreach(['A','AAAA','CNAME','MX','TXT','CAA','SRV','NS']as$t):?><option><?=$t?></option><?php endforeach?></select></div></div><div class="form-field"><label>Value</label><input name="value" required></div><div class="form-grid"><div class="form-field"><label>Priority</label><input name="priority" type="number" min="0" max="65535"></div><div class="form-field"><label>TTL</label><input name="ttl" type="number" min="60" max="604800" value="3600"></div></div><button class="button" type="submit">Save record set</button></form></section><?php endif?>
      <?php elseif ($view === 'domain-settings'): $domainSettings=hudson_domain_settings_defaults();$domainPrices=[];try{$savedSettings=hudson_database()->query('SELECT * FROM domain_provider_settings WHERE id=1')->fetch();if($savedSettings)$domainSettings=array_merge($domainSettings,$savedSettings,['token_saved'=>!empty($savedSettings['encrypted_token'])]);$domainPrices=hudson_domain_prices();}catch(Throwable$e){$errors[]=hudson_database_error($e);} require HUDSON_ROOT . '/app/Views/admin/domain-settings.php'; ?>
      <?php elseif ($view === 'domains'): $adminDomains=[];$pendingOrders=[];$transferRequests=[];try{$adminDomains=hudson_database()->query('SELECT d.*,u.first_name,u.last_name,u.email FROM domains d INNER JOIN users u ON u.id=d.user_id ORDER BY d.updated_at DESC LIMIT 300')->fetchAll();$pendingOrders=hudson_database()->query("SELECT o.*,d.domain_name,u.first_name,u.last_name,u.email FROM domain_orders o LEFT JOIN domains d ON d.id=o.domain_id INNER JOIN users u ON u.id=o.user_id INNER JOIN orders ord ON ord.id=o.order_id AND ord.status='paid' WHERE o.status='pending_admin_approval' ORDER BY o.created_at")->fetchAll();$transferRequests=hudson_database()->query("SELECT r.*,d.domain_name,u.first_name,u.last_name,u.email FROM domain_service_requests r INNER JOIN domains d ON d.id=r.domain_id INNER JOIN users u ON u.id=r.user_id WHERE r.request_type='transfer_code' AND r.status='pending' ORDER BY r.created_at")->fetchAll();}catch(PDOException$e){$errors[]=(string)$e->getCode()==='42S02'?'The domain tables are missing. Open Updates and finish the database update.':hudson_database_error($e);}catch(Throwable$e){$errors[]=hudson_database_error($e);} require HUDSON_ROOT . '/app/Views/admin/domains.php'; ?>
      <?php elseif (in_array($view, ['clients', 'clients-delete-confirm'], true)): ?>
        <?php require HUDSON_ROOT . '/app/Views/admin/clients.php'; ?>
      <?php elseif ($view === 'open-support-ticket'): ?>
        <?php require HUDSON_ROOT.'/app/Views/admin/open-support-ticket.php'; ?>
      <?php elseif ($view === 'predefined-replies'): ?>
        <?php require HUDSON_ROOT.'/app/Views/admin/predefined-replies.php'; ?>
      <?php elseif ($view === 'announcements'): ?>
        <?php require HUDSON_ROOT.'/app/Views/admin/announcements.php'; ?>
      <?php elseif ($view === 'knowledge-base'): ?>
        <?php require HUDSON_ROOT.'/app/Views/admin/knowledge-base.php'; ?>
      <?php elseif ($view === 'downloads'): ?>
        <?php require HUDSON_ROOT.'/app/Views/admin/downloads.php'; ?>
      <?php elseif ($view === 'network-issues'): ?>
        <?php require HUDSON_ROOT.'/app/Views/admin/network-issues.php'; ?>
      <?php elseif ($view === 'support-departments'): ?>
        <?php require HUDSON_ROOT.'/app/Views/admin/support-departments.php'; ?>
      <?php elseif ($view === 'tickets'): ?>
        <?php require HUDSON_ROOT.'/app/Views/admin/support-tickets.php'; ?>
      <?php elseif ($view === 'ticket' && $ticket): ?>
        <?php require HUDSON_ROOT.'/app/Views/admin/support-ticket.php'; ?>
      <?php elseif ($view === 'ticket'): ?>
        <div class="admin-card"><h1>Help ticket not found.</h1><p>The ticket may have been removed.</p><a class="text-link" href="<?= hudson_admin_url(['view' => 'tickets']) ?>">Back to help tickets</a></div>
      <?php elseif ($view === 'checkins'): ?>
        <div class="admin-heading"><div><p class="eyebrow">Private customer feedback</p><h1>Check-ins</h1><p>Customer moods and optional notes, newest first.</p></div></div>
        <div class="checkin-admin-list">
          <?php if (!$checkins): ?><div class="admin-card checkin-admin-empty"><p>No customer check-ins yet.</p></div><?php endif; ?>
          <?php foreach ($checkins as $checkin): ?>
            <article class="admin-card checkin-admin-card">
              <div><span class="mood-badge mood-<?= hudson_escape($checkin['mood']) ?>"><?= hudson_escape(ucfirst($checkin['mood'])) ?></span><time><?= hudson_escape(date('M j, Y g:i a', strtotime($checkin['created_at']))) ?></time></div>
              <h2><?= hudson_escape($checkin['first_name'] . ' ' . $checkin['last_name']) ?></h2>
              <a href="mailto:<?= hudson_escape($checkin['email']) ?>"><?= hudson_escape($checkin['email']) ?></a>
              <?php if ($checkin['note']): ?><p><?= nl2br(hudson_escape($checkin['note'])) ?></p><?php else: ?><p class="checkin-no-note">No note included.</p><?php endif; ?>
            </article>
          <?php endforeach; ?>
        </div>
      <?php elseif ($view === 'client' && $client): ?>
        <?php require HUDSON_ROOT.'/app/Views/admin/client-account.php'; ?>
      <?php elseif ($view === 'client-add-service' && $client): ?>
        <?php require HUDSON_ROOT.'/app/Views/admin/new-customer-service.php'; ?>
      <?php elseif ($view === 'client-create-invoice' && $client): ?>
        <?php require HUDSON_ROOT.'/app/Views/admin/client-create-invoice.php'; ?>
      <?php elseif ($view === 'add-client'): $editing = false; $values = $_POST; ?>
        <?php require HUDSON_ROOT.'/app/Views/admin/add-client.php'; ?>
      <?php elseif ($view === 'client'): ?><div class="form-status error">Customer account not found.</div>
      <?php else: ?>
        <?php $overviewStatus=(string)($monitorReport['overall']??'down'); ?>
        <div class="admin-heading"><div><p class="eyebrow">Administration</p><h1>Welcome</h1></div><div class="admin-dashboard-actions"><div class="admin-client-finder"><label class="sr-only" for="admin-client-finder">Find a customer</label><i class="fa-solid fa-magnifying-glass" aria-hidden="true"></i><input id="admin-client-finder" type="search" autocomplete="off" placeholder="Find customer" aria-controls="admin-client-results" aria-expanded="false"><div id="admin-client-results" class="admin-client-results" role="listbox" hidden></div></div><a class="button" href="<?= hudson_admin_url(['view' => 'add-client']) ?>">Add client</a></div></div><div class="metric-grid dashboard-metric-grid"><a href="<?=hudson_admin_url(['view'=>'orders'])?>"><span>Pending Orders</span><strong><?=$metrics['pending_orders']?></strong></a><a href="<?=hudson_admin_url(['view'=>'clients','status'=>'active'])?>"><span>Active Clients</span><strong><?=$metrics['active']?></strong></a><a href="<?=hudson_admin_url(['view'=>'tickets','status'=>'open'])?>"><span>Open tickets</span><strong><?=$metrics['open_tickets']?></strong></a><a href="<?=hudson_admin_url(['view'=>'clients'])?>"><span>New in 30 days</span><strong><?=$metrics['new']?></strong></a></div><div class="module-grid"><article><span>Ready now</span><h2>Client management</h2><p>Create, search, update, suspend, and close customer accounts.</p><a href="<?= hudson_admin_url(['view' => 'clients']) ?>">Manage clients</a></article><article><span>Ready now</span><h2>Help Center</h2><p>Reply to open tickets or move work into the pending and closed queues.</p><a href="<?= hudson_admin_url(['view' => 'tickets']) ?>">Manage help tickets</a></article><article><span>Live now</span><h2>Orders</h2><p>Use one order queue for PayPal payments and Pay Later orders.</p><a href="<?=hudson_admin_url(['view'=>'orders'])?>">Manage orders</a></article><article><span>Live now</span><h2>Billing</h2><p>Edit every service plan and price from monthly through five-year terms.</p><a href="<?=hudson_admin_url(['view'=>'billing'])?>">Manage billing</a></article><article><span>Live now</span><h2>Domains</h2><p>Manage registrar settings, domain status, approvals, and local DNS.</p><a href="<?=hudson_escape(hudson_admin_url(['view'=>'domains']))?>">Manage domains</a></article><article><span>Live now</span><h2>VPS</h2><p>Review VPS orders and create new servers in Virtualizor.</p><a href="<?=hudson_escape(hudson_admin_url(['view'=>'vps']))?>">Manage VPS</a></article><article class="monitor-module-card <?=$overviewStatus?>"><span class="monitor-module-state"><i class="monitor-light" aria-hidden="true"></i><?=$overviewStatus==='up'?'All systems active':($overviewStatus==='warning'?'Systems need attention':'System issue detected')?></span><h2>System monitors</h2><p>View server, platform, and connected-service health checks.</p><a href="<?=hudson_admin_url(['view'=>'monitors'])?>">View monitors</a></article></div>
        <?php $automationOverall=(string)($automationStatus['overall']??'inactive');$lastNightly=$automationStatus['jobs']['nightly']??null; ?>
        <script src="<?=hudson_asset('js/admin-client-finder.js')?>"></script><template id="automation-dashboard-card"><article class="monitor-module-card automation-module-card <?=$automationOverall?>"><span class="monitor-module-state"><i class="monitor-light" aria-hidden="true"></i><?=$automationOverall==='up'?'Nightly automation active':($lastNightly?'Automation needs attention':'Cron job not running')?></span><h2>Automation</h2><p><?=$lastNightly?'Last run '.hudson_escape(date('M j, Y g:i a',strtotime($lastNightly['started_at']))):'No nightly automation run has been recorded.'?></p><a href="<?=hudson_admin_url(['view'=>'automation'])?>">Manage automation</a></article></template><script>(()=>{const card=document.getElementById('automation-dashboard-card'),monitor=document.querySelector('.monitor-module-card');if(card&&monitor)monitor.after(card.content.cloneNode(true))})()</script>
      <?php endif; ?>
    </div></div></section>
  <?php endif; ?>
<?php if($client):?><script>(()=>{const email=document.querySelector('#email'),field=email?.closest('.form-field');if(field&&!field.parentElement?.classList.contains('experience-email-grid')){const wrap=document.createElement('div');wrap.className='form-grid experience-email-grid';field.before(wrap);wrap.append(field);const experience=document.createElement('div');experience.className='form-field';const label=document.createElement('label');label.htmlFor='experience_level';label.textContent='Experience level';const select=document.createElement('select');select.id='experience_level';select.name='experience_level';const current=<?=json_encode((string)($client['experience_level']??''))?>;[['','None'],['new_to_hosting','New to hosting'],['some_experience','Some experience'],['experienced','Experienced'],['dev_level','Dev level']].forEach(([value,text])=>select.add(new Option(text,value,false,value===current)));experience.append(label,select);wrap.append(experience)}})()</script><?php endif?>
</main>
<?php hudson_page_end(); ?>
