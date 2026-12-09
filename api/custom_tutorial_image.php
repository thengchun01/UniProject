<?php
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/classes/CustomTutorials.php';
header('Cache-Control: private, no-store');
header('X-Content-Type-Options: nosniff');
header('Cross-Origin-Resource-Policy: same-origin');
$deny=static function(): void {http_response_code(404);exit;};
$user=current_user();$id=(int)($_GET['id']??0);
if(!$user||$id<=0)$deny();
try{
    $db=db();
    $q=$db->prepare('SELECT custom_tutorial_id,mime_type FROM custom_tutorial_images WHERE image_id=?');$q->execute([$id]);$image=$q->fetch(PDO::FETCH_ASSOC);
    if(!$image)$deny();
    $lesson=CustomTutorials::find($db,(int)$image['custom_tutorial_id']);
    if(!$lesson||!CustomTutorials::canView($db,$user,$lesson))$deny();
    $linked=false;
    foreach(CustomTutorials::blocks($lesson) as $b)if(($b['type']??'')==='image'&&(int)($b['image_id']??0)===$id){$linked=true;break;}
    if(!$linked||!in_array($image['mime_type'],['image/jpeg','image/png','image/webp'],true))$deny();
    $q=$db->prepare('SELECT image_data FROM custom_tutorial_images WHERE image_id=? AND custom_tutorial_id=?');$q->execute([$id,(int)$image['custom_tutorial_id']]);$bytes=$q->fetchColumn();
    if(!is_string($bytes)||$bytes==='')$deny();
    header('Content-Type: '.$image['mime_type']);
    header('Content-Length: '.strlen($bytes));
    header('Content-Disposition: inline');
    session_write_close();echo $bytes;
}catch(Throwable $e){$deny();}
