<?php
// Serve only a proof linked to a transaction this account may view.
// Buffer bootstrap output: even one stray byte corrupts a binary PNG response.
ob_start();
require_once __DIR__.'/../includes/config.php';
$bootstrapOutput = ob_get_clean();
if ($bootstrapOutput !== '') error_log('[PSM proof] Discarded unexpected bootstrap output.');
$user=current_user();$role=normalize_role($user['role']??'');
$deny=static function(int $status=404,string $message='Proof not found or unavailable.'): void {
    http_response_code($status);
    header('Cache-Control: no-store');
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo $message;
    exit;
};
if(!$user||!in_array($role,['ADMIN','STUDENT','TEACHER'],true))$deny(403,'Sign in with an authorized account to open this proof.');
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
    if(!$dir||!$file||!str_starts_with($file,$dir.DIRECTORY_SEPARATOR)||!is_file($file)||!is_readable($file)){
        error_log('[PSM proof] Authorized proof file missing or unreadable: '.$name);
        $deny(404,'The proof record exists, but its uploaded file is missing or unreadable. Contact the administrator.');
    }
    // Read the file before sending headers; the uploader limits files to 5 MB.
    $bytes=@file_get_contents($file);
    if($bytes===false||$bytes==='')$deny(404,'The stored proof could not be read.');
    $mime=(new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    if(!in_array($mime,['image/jpeg','image/png','image/webp','application/pdf'],true))$deny(415,'The stored proof is not a supported image or PDF.');
    if (str_starts_with($mime,'image/') && !@getimagesizefromstring($bytes)) $deny(415,'The stored proof image is invalid.');
    header('Content-Type: '.$mime);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, no-store');
    header('Referrer-Policy: no-referrer');
    header('Content-Disposition: '.($mime==='application/pdf'?'attachment':'inline').'; filename="'.$name.'"');
    header('Content-Length: '.strlen($bytes));
    session_write_close();
    echo $bytes;
    exit;
}catch(Throwable $e){
    error_log('[PSM proof] Viewer error: '.$e->getMessage());
    $deny(500,'Unable to open the proof. Contact the administrator.');
}
