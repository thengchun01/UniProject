<?php
require_once __DIR__.'/../includes/config.php';
header('Content-Type: application/json; charset=utf-8');

function song_delete_response(int $status,array $body): void {
    http_response_code($status);
    echo json_encode($body);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') song_delete_response(405,['success'=>false,'message'=>'POST required.']);
$user=current_user();
if (!$user) song_delete_response(401,['success'=>false,'message'=>'Log in first.']);
$data=json_decode(file_get_contents('php://input'),true);
if (!is_array($data) || !is_string($data['csrf']??null) || empty($_SESSION['song_delete_csrf']) ||
    !hash_equals($_SESSION['song_delete_csrf'],$data['csrf'])) {
    song_delete_response(403,['success'=>false,'message'=>'Invalid request. Refresh the page and try again.']);
}
$scope=$data['scope']??null;
$id=filter_var($data['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
if (!in_array($scope,['personal','song','version'],true) || $id===false) song_delete_response(400,['success'=>false,'message'=>'Invalid song selection.']);
if ($scope!=='personal' && normalize_role($user['role']??'')!=='ADMIN') song_delete_response(403,['success'=>false,'message'=>'Only administrators can delete public songs.']);
$db=null;
try {
    $db=db();$db->beginTransaction();
    $songId=null;$files=[];
    if ($scope==='personal') {
        // Serialize slot usage with personal uploads. Only the owner may delete.
        $q=$db->prepare('SELECT user_id FROM users WHERE user_id=? FOR UPDATE');$q->execute([$user['user_id']]);$q->fetchColumn();
        $q=$db->prepare("SELECT midi_id,file_path FROM midi_file WHERE midi_id=? AND user_id=? AND song_id IS NULL AND JSON_EXISTS(notes,'$.personal_midi') FOR UPDATE");
        $q->execute([$id,$user['user_id']]);$files=$q->fetchAll(PDO::FETCH_ASSOC);
    } else {
        if ($scope==='version') {
            $q=$db->prepare('SELECT song_id FROM midi_file WHERE midi_id=? AND song_id IS NOT NULL');$q->execute([$id]);$songId=(int)$q->fetchColumn();
        } else $songId=$id;
        $q=$db->prepare('SELECT song_id FROM song WHERE song_id=? FOR UPDATE');$q->execute([$songId]);
        if ($songId>0 && $q->fetchColumn()) {
            $q=$db->prepare('SELECT midi_id,file_path FROM midi_file WHERE song_id=?'.($scope==='version'?' AND midi_id=?':'').' FOR UPDATE');
            $q->execute($scope==='version'?[$songId,$id]:[$songId]);$files=$q->fetchAll(PDO::FETCH_ASSOC);
        }
    }
    if (!$files) {
        $db->rollBack();song_delete_response(404,['success'=>false,'message'=>'Song not found or unavailable.']);
    }
    $delete=$db->prepare('DELETE FROM midi_file WHERE midi_id=?');
    foreach ($files as $file) {
        // Explicitly preserve session rows even on older schemas.
        $q=$db->prepare('UPDATE performance_session SET midi_id=NULL WHERE midi_id=?');$q->execute([$file['midi_id']]);
        $delete->execute([$file['midi_id']]);
    }
    if ($songId!==null) {
        $q=$db->prepare('SELECT midi_id FROM midi_file WHERE song_id=? LIMIT 1 FOR UPDATE');$q->execute([$songId]);
        if ($q->fetchColumn()===false) {
            $q=$db->prepare('DELETE FROM song WHERE song_id=?');$q->execute([$songId]);
        }
    }
    $db->commit();
} catch (Throwable $e) {
    if ($db && $db->inTransaction()) $db->rollBack();
    error_log('Song deletion failed: '.$e->getMessage());
    song_delete_response(500,['success'=>false,'message'=>'Unable to delete the song. No database changes were committed.']);
}
// Remove only application-generated files under the upload directory, never
// arbitrary paths or files still referenced by another MIDI record.
$warning=null;
foreach (array_unique(array_column($files,'file_path')) as $path) {
    if (!is_string($path) || !preg_match('~^uploads/midi/midi_[0-9]+_[a-f0-9]{12}\.(mid|midi)$~D',$path)) continue;
    try {
        $q=$db->prepare('SELECT COUNT(*) FROM midi_file WHERE file_path=?');$q->execute([$path]);
        if ((int)$q->fetchColumn()) continue;
        $root=realpath(__DIR__.'/../uploads/midi');$file=__DIR__.'/../'.$path;$real=realpath($file);
        if ($real!==false && $root!==false && dirname($real)===$root && !is_link($file) && is_file($real) && !@unlink($real)) {
            $warning='Song removed from the library, but its stored MIDI file could not be removed. Contact the administrator.';
        }
    } catch (Throwable $e) {
        error_log('MIDI cleanup failed: '.$e->getMessage());
        $warning='Song removed from the library, but file cleanup could not be verified.';
    }
}
song_delete_response(200,['success'=>true,'warning'=>$warning]);
