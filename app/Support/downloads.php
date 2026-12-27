<?php
declare(strict_types=1);

function hudson_download_directory(): string
{
    return hudson_storage_path('downloads');
}

function hudson_download_allowed_types(): array
{
    return [
        'pdf'=>['application/pdf'],
        'mp4'=>['video/mp4','application/mp4'],
        'webm'=>['video/webm'],
        'mov'=>['video/quicktime'],
        'zip'=>['application/zip','application/x-zip-compressed'],
        'txt'=>['text/plain'],
        'csv'=>['text/csv','text/plain','application/csv'],
        'json'=>['application/json','text/plain'],
        'html'=>['text/html','text/plain'],
        'css'=>['text/css','text/plain'],
        'docx'=>['application/vnd.openxmlformats-officedocument.wordprocessingml.document','application/zip'],
        'xlsx'=>['application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','application/zip'],
        'pptx'=>['application/vnd.openxmlformats-officedocument.presentationml.presentation','application/zip'],
    ];
}

function hudson_download_max_bytes(): int { return 60 * 1024 * 1024; }

function hudson_download_category_options(array $categories, ?int $excludeId = null): array
{
    $children=[];foreach($categories as$category)$children[(int)($category['parent_id']??0)][]=$category;$output=[];
    $walk=function(int$parent,int$depth)use(&$walk,&$output,$children,$excludeId):void{foreach($children[$parent]??[]as$category){if($excludeId!==null&&(int)$category['id']===$excludeId)continue;$category['_depth']=$depth;$output[]=$category;$walk((int)$category['id'],$depth+1);}};
    $walk(0,0);return$output;
}

function hudson_download_admin_categories(): array
{
    return hudson_database()->query('SELECT c.*,(SELECT COUNT(*) FROM downloads d WHERE d.category_id=c.id) AS download_count FROM download_categories c ORDER BY CAST(c.display_order AS SIGNED),c.display_order,c.name')->fetchAll();
}

function hudson_download_admin_category(int$id): ?array
{
    $q=hudson_database()->prepare('SELECT * FROM download_categories WHERE id=? LIMIT 1');$q->execute([$id]);return$q->fetch()?:null;
}

function hudson_download_admin_items(): array
{
    return hudson_database()->query("SELECT d.*,c.name AS category_name,GROUP_CONCAT(DISTINCT sp.name ORDER BY sp.name SEPARATOR ', ') AS plan_names FROM downloads d INNER JOIN download_categories c ON c.id=d.category_id LEFT JOIN download_service_plans dp ON dp.download_id=d.id LEFT JOIN service_plans sp ON sp.id=dp.service_plan_id GROUP BY d.id ORDER BY CAST(d.display_order AS SIGNED),d.display_order,d.title")->fetchAll();
}

function hudson_download_admin_item(int$id): ?array
{
    $q=hudson_database()->prepare('SELECT * FROM downloads WHERE id=? LIMIT 1');$q->execute([$id]);$item=$q->fetch();if(!$item)return null;
    $q=hudson_database()->prepare('SELECT service_plan_id FROM download_service_plans WHERE download_id=?');$q->execute([$id]);$item['plan_ids']=array_map('intval',$q->fetchAll(PDO::FETCH_COLUMN));return$item;
}

function hudson_download_plans(): array
{
    return hudson_database()->query("SELECT id,name,service_type,active FROM service_plans ORDER BY active DESC,sort_order,name")->fetchAll();
}

function hudson_download_validate_category_parent(int$categoryId,int$parentId): void
{
    if($categoryId>0&&$categoryId===$parentId)throw new InvalidArgumentException('A category cannot be its own parent.');
    $seen=[];while($parentId>0){if(isset($seen[$parentId])||$parentId===$categoryId)throw new InvalidArgumentException('Choose a parent outside this category.');$seen[$parentId]=true;$q=hudson_database()->prepare('SELECT parent_id FROM download_categories WHERE id=?');$q->execute([$parentId]);$value=$q->fetchColumn();if($value===false)throw new InvalidArgumentException('Choose an existing parent category.');$parentId=(int)$value;}
}

function hudson_download_save_category(array$input): int
{
    $id=(int)($input['category_id']??0);$name=trim((string)($input['name']??''));$description=trim((string)($input['description']??''));$parentId=(int)($input['parent_id']??0);$order=trim((string)($input['display_order']??'0'));
    if($name===''||hudson_text_length($name)>160)throw new InvalidArgumentException('Enter a category name of 160 characters or fewer.');if(hudson_text_length($description)>500)throw new InvalidArgumentException('Keep the description to 500 characters or fewer.');if($order===''||hudson_text_length($order)>32)throw new InvalidArgumentException('Enter a display order of 32 characters or fewer.');hudson_download_validate_category_parent($id,$parentId);
    $values=[$parentId?:null,$name,$description?:null,isset($input['hidden'])?1:0,$order];if($id>0){$q=hudson_database()->prepare('UPDATE download_categories SET parent_id=?,name=?,description=?,hidden=?,display_order=? WHERE id=?');$q->execute([...$values,$id]);if(!$q->rowCount()&&!hudson_download_admin_category($id))throw new RuntimeException('That category was not found.');}else{$q=hudson_database()->prepare('INSERT INTO download_categories(parent_id,name,description,hidden,display_order)VALUES(?,?,?,?,?)');$q->execute($values);$id=(int)hudson_database()->lastInsertId();}return$id;
}

function hudson_download_delete_category(int$id): void
{
    $q=hudson_database()->prepare('SELECT (SELECT COUNT(*) FROM download_categories WHERE parent_id=?) children,(SELECT COUNT(*) FROM downloads WHERE category_id=?) files');$q->execute([$id,$id]);$use=$q->fetch();if((int)($use['children']??0)>0)throw new RuntimeException('Move or delete this category’s subcategories first.');if((int)($use['files']??0)>0)throw new RuntimeException('Move or delete this category’s files first.');$q=hudson_database()->prepare('DELETE FROM download_categories WHERE id=?');$q->execute([$id]);if(!$q->rowCount())throw new RuntimeException('That category was not found.');
}

function hudson_download_prepare_upload(array$file): ?array
{
    $error=(int)($file['error']??UPLOAD_ERR_NO_FILE);if($error===UPLOAD_ERR_NO_FILE)return null;if($error!==UPLOAD_ERR_OK)throw new InvalidArgumentException($error===UPLOAD_ERR_INI_SIZE||$error===UPLOAD_ERR_FORM_SIZE?'The file is larger than the server upload limit.':'The file could not be uploaded.');
    $temporary=(string)($file['tmp_name']??'');$size=(int)($file['size']??0);$original=trim(basename(str_replace('\\','/',(string)($file['name']??''))));$extension=strtolower(pathinfo($original,PATHINFO_EXTENSION));$allowed=hudson_download_allowed_types();
    if($size<1||$size>hudson_download_max_bytes())throw new InvalidArgumentException('Choose a file no larger than 60 MB.');if(!isset($allowed[$extension]))throw new InvalidArgumentException('Upload a PDF, video, ZIP template, document, spreadsheet, presentation, text, CSV, JSON, HTML, or CSS file.');if(!is_uploaded_file($temporary))throw new InvalidArgumentException('The uploaded file could not be verified.');
    $mime=(string)((new finfo(FILEINFO_MIME_TYPE))->file($temporary)?:'application/octet-stream');if(!in_array($mime,$allowed[$extension],true))throw new InvalidArgumentException('The file contents do not match the selected file type.');
    return['temporary'=>$temporary,'original'=>hudson_text_slice($original?:('download.'.$extension),0,255),'extension'=>$extension,'mime'=>$mime,'size'=>$size];
}

function hudson_download_store_upload(array$upload): array
{
    $directory=hudson_download_directory();if(!is_dir($directory)&&!mkdir($directory,0700,true)&&!is_dir($directory))throw new RuntimeException('The private download directory is unavailable.');$storage=bin2hex(random_bytes(24)).'.'.$upload['extension'];$path=$directory.'/'.$storage;if(!move_uploaded_file($upload['temporary'],$path))throw new RuntimeException('The file could not be stored.');chmod($path,0600);return['storage_name'=>$storage,'file_hash'=>hash_file('sha256',$path)?:str_repeat('0',64)];
}

function hudson_download_save_item(array$input,array$file,int$adminId): int
{
    $id=(int)($input['download_id']??0);$categoryId=(int)($input['category_id']??0);$title=trim((string)($input['title']??''));$description=trim((string)($input['description']??''));$order=trim((string)($input['display_order']??'0'));$planIds=array_values(array_unique(array_filter(array_map('intval',(array)($input['plan_ids']??[])))));$existing=$id>0?hudson_download_admin_item($id):null;
    if($id>0&&!$existing)throw new RuntimeException('That download was not found.');if($title===''||hudson_text_length($title)>220)throw new InvalidArgumentException('Enter a title of 220 characters or fewer.');if(hudson_text_length($description)>5000)throw new InvalidArgumentException('Keep the description to 5,000 characters or fewer.');if($order===''||hudson_text_length($order)>32)throw new InvalidArgumentException('Enter a display order of 32 characters or fewer.');$q=hudson_database()->prepare('SELECT id FROM download_categories WHERE id=?');$q->execute([$categoryId]);if(!$q->fetchColumn())throw new InvalidArgumentException('Choose an existing category.');
    if($planIds){$marks=implode(',',array_fill(0,count($planIds),'?'));$q=hudson_database()->prepare("SELECT COUNT(*) FROM service_plans WHERE id IN ($marks)");$q->execute($planIds);if((int)$q->fetchColumn()!==count($planIds))throw new InvalidArgumentException('Choose existing plans.');}
    $upload=hudson_download_prepare_upload($file);if(!$existing&&!$upload)throw new InvalidArgumentException('Choose a file to upload.');$stored=$upload?hudson_download_store_upload($upload):null;$database=hudson_database();$database->beginTransaction();try{if($existing){$values=[$categoryId,$title,$description?:null,isset($input['hidden'])?1:0,$order];$sql='UPDATE downloads SET category_id=?,title=?,description=?,hidden=?,display_order=?';if($stored){$sql.=',original_name=?,storage_name=?,mime_type=?,file_extension=?,file_size=?,file_hash=?';array_push($values,$upload['original'],$stored['storage_name'],$upload['mime'],$upload['extension'],$upload['size'],$stored['file_hash']);}$sql.=' WHERE id=?';$values[]=$id;$database->prepare($sql)->execute($values);}else{$q=$database->prepare('INSERT INTO downloads(category_id,title,description,original_name,storage_name,mime_type,file_extension,file_size,file_hash,hidden,display_order,created_by_admin_id)VALUES(?,?,?,?,?,?,?,?,?,?,?,?)');$q->execute([$categoryId,$title,$description?:null,$upload['original'],$stored['storage_name'],$upload['mime'],$upload['extension'],$upload['size'],$stored['file_hash'],isset($input['hidden'])?1:0,$order,$adminId]);$id=(int)$database->lastInsertId();}$database->prepare('DELETE FROM download_service_plans WHERE download_id=?')->execute([$id]);$link=$database->prepare('INSERT INTO download_service_plans(download_id,service_plan_id)VALUES(?,?)');foreach($planIds as$planId)$link->execute([$id,$planId]);$database->commit();}catch(Throwable$e){if($database->inTransaction())$database->rollBack();if($stored)@unlink(hudson_download_directory().'/'.$stored['storage_name']);throw$e;}if($stored&&$existing){$old=hudson_download_directory().'/'.basename((string)$existing['storage_name']);if(is_file($old))@unlink($old);}return$id;
}

function hudson_download_delete_item(int$id): void
{
    $item=hudson_download_admin_item($id);if(!$item)throw new RuntimeException('That download was not found.');$db=hudson_database();$db->beginTransaction();try{$db->prepare('DELETE FROM download_service_plans WHERE download_id=?')->execute([$id]);$db->prepare('DELETE FROM downloads WHERE id=?')->execute([$id]);$db->commit();}catch(Throwable$e){if($db->inTransaction())$db->rollBack();throw$e;}$path=hudson_download_directory().'/'.basename((string)$item['storage_name']);if(is_file($path)&&!@unlink($path))error_log('HudsonBilling could not remove private download file '.$item['storage_name']);
}

function hudson_downloads_for_user(array$user): array
{
    $admin=($user['role']??'')==='admin';$sql="SELECT d.*,c.name AS category_name,c.description AS category_description,c.parent_id FROM downloads d INNER JOIN download_categories c ON c.id=d.category_id WHERE d.hidden=0 AND c.hidden=0";$params=[];
    if(!$admin){$sql.=" AND (NOT EXISTS(SELECT 1 FROM download_service_plans dp WHERE dp.download_id=d.id) OR EXISTS(SELECT 1 FROM download_service_plans dp INNER JOIN service_orders so ON so.service_plan_id=dp.service_plan_id AND so.user_id=? AND so.status='active' INNER JOIN orders o ON o.id=so.order_id AND o.status='fulfilled' WHERE dp.download_id=d.id))";$params[]=(int)$user['id'];}
    $sql.=' ORDER BY CAST(c.display_order AS SIGNED),c.display_order,c.name,CAST(d.display_order AS SIGNED),d.display_order,d.title';$q=hudson_database()->prepare($sql);$q->execute($params);return$q->fetchAll();
}

function hudson_download_for_user(int$id,array$user): ?array
{
    foreach(hudson_downloads_for_user($user)as$item)if((int)$item['id']===$id)return$item;return null;
}

function hudson_download_size(int$bytes): string
{
    if($bytes>=1073741824)return number_format($bytes/1073741824,1).' GB';if($bytes>=1048576)return number_format($bytes/1048576,1).' MB';if($bytes>=1024)return number_format($bytes/1024,1).' KB';return number_format($bytes).' B';
}

function hudson_download_icon(string$extension): string
{
    return match($extension){'pdf'=>'fa-file-pdf','mp4','webm','mov'=>'fa-file-video','zip'=>'fa-file-zipper','docx'=>'fa-file-word','xlsx','csv'=>'fa-file-excel','pptx'=>'fa-file-powerpoint','html','css','json'=>'fa-file-code',default=>'fa-file-lines'};
}
