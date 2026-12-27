<?php
declare(strict_types=1);

function hudson_support_email_headers(string $raw): array
{
    [$headerText] = preg_split("/\r?\n\r?\n/", $raw, 2) + [''];
    $headerText = preg_replace("/\r?\n[\t ]+/", ' ', $headerText) ?? $headerText;
    $headers = [];
    foreach (preg_split("/\r?\n/", $headerText) ?: [] as $line) {
        if (!str_contains($line, ':')) continue;
        [$name,$value] = explode(':',$line,2);
        $headers[strtolower(trim($name))] = trim($value);
    }
    return $headers;
}

function hudson_support_email_address(string $header): string
{
    if (preg_match('/<([^>]+)>/', $header, $match)) $header = $match[1];
    $header = strtolower(trim($header," \t\n\r\0\x0B\"'"));
    return filter_var($header,FILTER_VALIDATE_EMAIL) ? $header : '';
}

function hudson_support_email_body(string $raw, array $headers): string
{
    $parts = preg_split("/\r?\n\r?\n/", $raw, 2);
    $body = (string)($parts[1]??'');
    $contentType = strtolower((string)($headers['content-type']??'text/plain'));
    if (str_contains($contentType,'multipart/') && preg_match('/boundary=(?:"([^"]+)"|([^;\s]+))/i',$contentType,$boundaryMatch)) {
        $boundary=$boundaryMatch[1]?:$boundaryMatch[2];
        foreach(explode('--'.$boundary,$body)as$part){$partHeaders=hudson_support_email_headers($part);if(str_contains(strtolower((string)($partHeaders['content-type']??'')),'text/plain')){$body=(string)(preg_split("/\r?\n\r?\n/",$part,2)[1]??'');$headers=$partHeaders;break;}}
    }
    $encoding=strtolower((string)($headers['content-transfer-encoding']??''));
    if($encoding==='base64')$body=(string)base64_decode(preg_replace('/\s+/','',$body)??'',true);
    elseif($encoding==='quoted-printable')$body=quoted_printable_decode($body);
    $body=preg_replace('/\r?\nOn .+ wrote:\r?\n.*$/s','',$body)??$body;
    $body=preg_replace('/\r?\n>.*$/m','',$body)??$body;
    return trim(hudson_text_slice(strip_tags($body),0,10000));
}

function hudson_support_email_header_parameter(string $header, string $name): string
{
    if (!preg_match('/(?:^|;)\s*'.preg_quote($name,'/').'=(?:"([^"]*)"|([^;\s]+))/i',$header,$match)) return '';
    $value = trim((string)($match[1] !== '' ? $match[1] : $match[2]));
    if (function_exists('iconv_mime_decode')) $value = (string)(iconv_mime_decode($value,ICONV_MIME_DECODE_CONTINUE_ON_ERROR,'UTF-8') ?: $value);
    return $value;
}

function hudson_support_email_decode_content(string $body, array $headers): string
{
    $encoding = strtolower((string)($headers['content-transfer-encoding']??''));
    if ($encoding === 'base64') return (string)(base64_decode(preg_replace('/\s+/','',$body)??'',true) ?: '');
    if ($encoding === 'quoted-printable') return quoted_printable_decode($body);
    return $body;
}

function hudson_support_email_attachments(string $raw): array
{
    $attachments = [];
    $walk = static function(string $part) use (&$walk,&$attachments): void {
        $pieces = preg_split("/\r?\n\r?\n/",$part,2);
        $headers = hudson_support_email_headers($part);
        $body = (string)($pieces[1]??'');
        $contentType = (string)($headers['content-type']??'text/plain');
        $boundary = hudson_support_email_header_parameter($contentType,'boundary');
        if ($boundary !== '') {
            foreach (explode('--'.$boundary,$body) as $child) {
                $child = ltrim($child,"\r\n");
                if ($child === '' || str_starts_with($child,'--')) continue;
                $walk($child);
            }
            return;
        }
        $disposition = (string)($headers['content-disposition']??'');
        $filename = hudson_support_email_header_parameter($disposition,'filename');
        if ($filename === '') $filename = hudson_support_email_header_parameter($contentType,'name');
        if ($filename === '' && !str_contains(strtolower($disposition),'attachment')) return;
        $content = hudson_support_email_decode_content($body,$headers);
        if ($content === '') return;
        $attachments[] = ['name'=>$filename?:'attachment','content'=>$content];
    };
    $walk($raw);
    return array_slice($attachments,0,3);
}

function hudson_store_ticket_email_attachments(int $ticketId, int $replyId, array $attachments, string $messageId = ''): array
{
    if (!$attachments) return [];
    $allowed = ['application/pdf'=>'pdf','image/png'=>'png','image/jpeg'=>'jpg','image/gif'=>'gif','image/webp'=>'webp','text/plain'=>'txt','text/csv'=>'csv','application/zip'=>'zip'];
    $directory = hudson_support_attachment_directory();
    if (!is_dir($directory) && !mkdir($directory,0700,true) && !is_dir($directory)) throw new RuntimeException('The attachment storage directory is unavailable.');
    $database = hudson_database();$stored=[];$finfo=new finfo(FILEINFO_MIME_TYPE);
    try {
        foreach ($attachments as $index=>$attachment) {
            $content=(string)($attachment['content']??'');$size=strlen($content);
            if ($size<1||$size>8*1024*1024) throw new InvalidArgumentException('Each email attachment must be 8 MB or smaller.');
            $mime=(string)($finfo->buffer($content)?:'');if(!isset($allowed[$mime]))throw new InvalidArgumentException('An email attachment type is not allowed.');
            $original=trim(basename((string)($attachment['name']??'')));if($original==='')$original='attachment.'.$allowed[$mime];
            $storage=bin2hex(random_bytes(24)).'.'.$allowed[$mime];$path=$directory.'/'.$storage;
            if(file_put_contents($path,$content,LOCK_EX)!==$size)throw new RuntimeException('An email attachment could not be stored.');chmod($path,0600);$stored[]=$path;
            $sourceId=$messageId!==''?$messageId.':'.($index+1):null;
            $database->prepare('INSERT INTO support_ticket_attachments(ticket_id,reply_id,original_name,storage_name,mime_type,file_size,source_system,source_id)VALUES(?,?,?,?,?,?,\'email\',?)')->execute([$ticketId,$replyId,hudson_text_slice($original,0,255),$storage,$mime,$size,$sourceId]);
        }
    } catch(Throwable $exception) {foreach($stored as$path)@unlink($path);$database->prepare('DELETE FROM support_ticket_attachments WHERE reply_id=?')->execute([$replyId]);throw$exception;}
    return $stored;
}

function hudson_import_support_email(string $departmentSlug, string $raw): array
{
    if(strlen($raw)>12*1024*1024)throw new InvalidArgumentException('Email is larger than 12 MB.');
    $headers=hudson_support_email_headers($raw);$sender=hudson_support_email_address((string)($headers['from']??''));$subject=trim((string)($headers['subject']??'No subject'));if(function_exists('iconv_mime_decode'))$subject=(string)(iconv_mime_decode($subject,ICONV_MIME_DECODE_CONTINUE_ON_ERROR,'UTF-8')?:$subject);$messageId=trim((string)($headers['message-id']??'')," <>\t\r\n");$body=hudson_support_email_body($raw,$headers);$attachments=hudson_support_email_attachments($raw);$database=hudson_database();
    $departmentStatement=$database->prepare('SELECT * FROM support_departments WHERE slug=? OR LOWER(email)=LOWER(?) LIMIT 1');$departmentStatement->execute([$departmentSlug,$departmentSlug]);$department=$departmentStatement->fetch();if(!$department)throw new RuntimeException('Support department was not found.');
    $log=static function(string$status,string$message,?int$ticketId=null)use($database,$department,$messageId,$sender,$subject):void{$database->prepare('INSERT INTO support_mail_imports(department_id,ticket_id,message_id,sender_email,subject,import_status,status_message)VALUES(?,?,?,?,?,?,?)')->execute([(int)$department['id'],$ticketId,$messageId?:null,$sender?:null,hudson_text_slice($subject,0,255),$status,hudson_text_slice($message,0,255)]);};
    try{
        if($messageId!==''){$q=$database->prepare('SELECT id FROM support_mail_imports WHERE message_id=? LIMIT 1');$q->execute([$messageId]);if($q->fetchColumn())return['status'=>'duplicate','message'=>'Message was already imported.'];}
        if(empty($department['active'])){$log('blocked','This support department is inactive.');return['status'=>'blocked','message'=>'This support department is inactive.'];}
        if($sender===''||$body===''){$log('blocked','Sender or message body is missing.');return['status'=>'blocked','message'=>'Sender or message body is missing.'];}
        if(isset($headers['auto-submitted'])&&strtolower((string)$headers['auto-submitted'])!=='no'){$log('blocked','Automatic email was rejected.');return['status'=>'blocked','message'=>'Automatic email was rejected.'];}
        $ticketId=preg_match('/\[Ticket#(\d+)\]/i',$subject,$match)?(int)$match[1]:0;$ticket=null;$customer=null;
        if($ticketId>0){$ticket=hudson_ticket_for_admin($ticketId);if(!$ticket){$log('blocked','Ticket number was not found.');return['status'=>'blocked','message'=>'Ticket number was not found.'];}$allowedSenders=array_filter([strtolower((string)$ticket['email']),strtolower((string)($ticket['alternate_email']??''))]);if(!in_array($sender,$allowedSenders,true)){$log('blocked','Sender is not the ticket owner.',$ticketId);return['status'=>'blocked','message'=>'Sender is not the ticket owner.'];}}
        else{if(empty($department['allow_email_open'])){$log('blocked','This department accepts email replies only.');return['status'=>'blocked','message'=>'This department accepts email replies only.'];}$q=$database->prepare("SELECT * FROM users WHERE role='customer' AND (LOWER(email)=? OR LOWER(alternate_email)=?) LIMIT 1");$q->execute([$sender,$sender]);$customer=$q->fetch();if(!$customer){$log('blocked','Sender is not a registered customer.');return['status'=>'blocked','message'=>'Sender is not a registered customer.'];}}
        $database->beginTransaction();
        if($ticket){$database->prepare("INSERT INTO help_ticket_replies(ticket_id,user_id,author_role,sender_name,sender_email,message,source_system,source_id)VALUES(?,?,'email',?,?,?,'email',?)")->execute([$ticketId,(int)$ticket['user_id'],trim((string)($headers['from']??$sender)),$sender,$body,$messageId?:null]);$replyId=(int)$database->lastInsertId();$database->prepare("UPDATE help_tickets SET status='customer_reply',last_reply_by='customer',closed_at=NULL,updated_at=NOW() WHERE id=?")->execute([$ticketId]);}
        else{$cleanSubject=trim(preg_replace('/^(re|fw|fwd):\s*/i','',$subject)??$subject);$database->prepare("INSERT INTO help_tickets(user_id,subject,category,department_id,priority,status,last_reply_by,prevent_client_closure)VALUES(?,?,?,?,?,'open','customer',?)")->execute([(int)$customer['id'],hudson_text_slice($cleanSubject,0,180),(string)$department['name'],(int)$department['id'],(string)$department['default_priority'],(int)$department['prevent_client_closure']]);$ticketId=(int)$database->lastInsertId();$database->prepare("INSERT INTO help_ticket_replies(ticket_id,user_id,author_role,sender_name,sender_email,message,source_system,source_id)VALUES(?,?,'email',?,?,?,'email',?)")->execute([$ticketId,(int)$customer['id'],trim((string)($headers['from']??$sender)),$sender,$body,$messageId?:null]);$replyId=(int)$database->lastInsertId();}
        hudson_store_ticket_email_attachments($ticketId,$replyId,$attachments,$messageId);$log('accepted','Email was imported.',$ticketId);$database->commit();$adminEmail=hudson_support_admin_email();if($adminEmail!=='')hudson_send_ticket_email($adminEmail,'Email reply to help ticket #'.$ticketId,'A customer email was added to a Help Center ticket.',$ticketId,true);if(!$ticket&&empty($department['no_autoresponder']))hudson_send_ticket_email($sender,'New help ticket #'.$ticketId,'Your email opened a Help Center ticket.',$ticketId,false);return['status'=>'accepted','ticket_id'=>$ticketId];
    }catch(Throwable$exception){if($database->inTransaction())$database->rollBack();try{$log('failed',$exception->getMessage());}catch(Throwable$ignored){}throw$exception;}
}
