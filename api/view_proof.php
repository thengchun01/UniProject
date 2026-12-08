<?php
// Serve only a proof linked to a transaction this account may view.
require_once __DIR__.'/../includes/config.php';
$user=current_user();$role=normalize_role($user['role']??'');
$deny=static function(int $status=404): void {http_response_code($status);header('Cache-Control: no-store');exit;};
if(!$user||!in_array($role,['ADMIN','STUDENT','TEACHER'],true))$deny(403);
$name=is_string($_GET['file']??null)?$_GET['file']:'';
if(!preg_match('/^[A-Za-z0-9_-]+[.](?:jpe?g|png|webp|pdf)$/iD',$name))$deny();
$path='uploads/proofs/'.$name;
try{
    $db=db();$uid=(int)$user['user_id'];
    if($role==='TEACHER'){
        $q=$db->prepare('SELECT 1 FROM lessons WHERE teacher_id=? AND commission_proof_path=? LIMIT 1');
        $q->execute([$uid,$path]);$allowed=(bool)$q->fetchColumn();
    }elseif($role==='STUDENT'){
        $q=$db->prepare('SELECT 1 FROM monthly_fees WHERE student_id=? AND proof_path=? UNION ALL SELECT 1 FROM lesson_enrollments WHERE student_id=? AND proof_path=? LIMIT 1');
        $q->execute([$uid,$path,$uid,$path]);$allowed=(bool)$q->fetchColumn();
    }else{
        $q=$db->prepare('SELECT 1 FROM monthly_fees WHERE proof_path=? UNION ALL SELECT 1 FROM lesson_enrollments WHERE proof_path=? UNION ALL SELECT 1 FROM lessons WHERE commission_proof_path=? LIMIT 1');
        $q->execute([$path,$path,$path]);$allowed=(bool)$q->fetchColumn();
    }
    if(!$allowed)$deny();
    $dir=realpath(__DIR__.'/../uploads/proofs');$file=realpath(__DIR__.'/../'.$path);
    if(!$dir||!$file||!str_starts_with($file,$dir.DIRECTORY_SEPARATOR)||!is_file($file))$deny();
    $mime=(new finfo(FILEINFO_MIME_TYPE))->file($file);
    if(!in_array($mime,['image/jpeg','image/png','image/webp','application/pdf'],true))$deny();
    header('Content-Type: '.$mime);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    header('Content-Disposition: '.($mime==='application/pdf'?'attachment':'inline').'; filename="'.$name.'"');
    header('Content-Length: '.filesize($file));
    session_write_close();
    readfile($file);
}catch(Throwable $e){$deny();}
