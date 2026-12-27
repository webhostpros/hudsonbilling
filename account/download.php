<?php
declare(strict_types=1);
require dirname(__DIR__) . '/app/bootstrap.php';

$id=(int)($_GET['id']??0);$user=hudson_current_user();
if(!$user)hudson_redirect('/account/?view=login&next='.rawurlencode('/account/download.php?id='.$id));
if(($user['role']??'')==='customer'&&($user['status']??'')==='cancelled'&&!hudson_is_impersonating()){http_response_code(404);exit('Download not found.');}
$item=hudson_download_for_user($id,$user);if(!$item){http_response_code(404);exit('Download not found.');}
$path=hudson_download_directory().'/'.basename((string)$item['storage_name']);if(!is_file($path)||!is_readable($path)){http_response_code(404);exit('Download not found.');}
$size=filesize($path);if($size===false||$size<0){http_response_code(404);exit('Download not found.');}
$name=str_replace(["\r","\n",'"'],'',basename((string)$item['original_name']));if($name==='')$name='download.'.(string)$item['file_extension'];
hudson_database()->prepare('UPDATE downloads SET download_count=download_count+1 WHERE id=?')->execute([$id]);
header('Content-Type: '.(string)$item['mime_type']);header('Content-Length: '.$size);header('Content-Disposition: attachment; filename="'.$name.'"; filename*=UTF-8\'\''.rawurlencode($name));header('X-Content-Type-Options: nosniff');header('Content-Security-Policy: sandbox');header('Cache-Control: private, no-store');readfile($path);
