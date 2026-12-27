<?php
declare(strict_types=1);
require dirname(__DIR__,3).'/app/bootstrap.php';header('Content-Type: application/json; charset=UTF-8');header('Cache-Control: no-store');
$user=hudson_current_user();if(!$user){http_response_code(401);echo json_encode(['error'=>'Authentication required.']);exit;}
try{if($_SERVER['REQUEST_METHOD']!=='GET'){http_response_code(405);throw new RuntimeException('Method not allowed.');}$domains=($user['role']==='admin')?hudson_database()->query('SELECT * FROM domains ORDER BY domain_name')->fetchAll():hudson_domains_for_user((int)$user['id']);echo json_encode(['data'=>$domains],JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);}catch(Throwable$e){if(http_response_code()<400)http_response_code(500);echo json_encode(['error'=>'The domain service is unavailable.']);}
