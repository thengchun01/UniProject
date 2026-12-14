<?php
require_once __DIR__.'/../includes/config.php';
header('Content-Type: application/json');
try {
 if($_SERVER['REQUEST_METHOD']!=='POST'||!StudioProgress::uid())throw new RuntimeException('Log in to unlock content.');
 $data=json_decode(file_get_contents('php://input'),true);
 $type=(string)($data['type']??'');$key=(string)($data['key']??'');$uid=StudioProgress::uid();$db=db();
 $db->beginTransaction();$q=$db->prepare('SELECT user_id FROM users WHERE user_id=? FOR UPDATE');$q->execute([$uid]);
 if(!$q->fetchColumn())throw new RuntimeException('Account not found.');
 $gates=StudioProgress::milestones($db,$uid);
 if($type==='song'){
  if(!$gates['song']['allowed'])throw new RuntimeException('Complete '.StudioProgress::gateLabel($gates['song']).' and previous lessons first.');
  $lockSong=$db->prepare('SELECT song_id FROM song WHERE song_id=? FOR UPDATE');$lockSong->execute([(int)$key]);
  if(!$lockSong->fetchColumn())throw new RuntimeException('Song not found.');
  $q=$db->prepare("SELECT s.song_name FROM song s WHERE s.song_id=? AND EXISTS (SELECT 1 FROM midi_file m WHERE m.song_id=s.song_id AND (COALESCE(m.file_path,'')<>'' OR COALESCE(m.notes,'')<>''))");$q->execute([(int)$key]);$name=$q->fetchColumn();
  if(!$name)throw new RuntimeException('Song not found.');
  $key=(string)(int)$key;$cost=StudioProgress::SONG_COST;
  if(StudioProgress::songAllowed($db,$uid,(int)$key))$cost=0;
 }elseif(in_array($type,['midi_slot','project_slot'],true)){
  if(!$gates['song']['allowed'])throw new RuntimeException('Complete the song-library milestone to open the shop.');
  if(!ctype_digit($key))throw new RuntimeException('Invalid slot.');
  if(!StudioProgress::unlocked($db,$uid,$type,$key) && (int)$key!==StudioProgress::slots($db,$uid,$type)+1)throw new RuntimeException('Refresh the shop for the next slot.');
  $cost=StudioProgress::SLOT_COST;
 }elseif($type==='game'){
  if(!$gates['game']['allowed'])throw new RuntimeException('Complete '.StudioProgress::gateLabel($gates['game']).' and previous lessons first.');
  if(!in_array($key,StudioProgress::GAMES,true))throw new RuntimeException('Game not found.');
  if(isset($classroomManager,$userManager)&&$classroomManager->isGameDisabledForStudent($userManager->getUser($uid),$key))throw new RuntimeException('Disabled by teacher.');
  $cost=StudioProgress::gameAllowed($db,$uid,$key)?0:StudioProgress::GAME_COST;
 }else throw new RuntimeException('Unknown item.');
 if(!StudioProgress::unlocked($db,$uid,$type,$key)&&$cost>0){
  if(StudioProgress::balance($db,$uid)<$cost)throw new RuntimeException('Not enough Music Tokens.');
  StudioProgress::reward($db,$uid,'unlock:'.$type.':'.$key,-$cost);
  $q=$db->prepare('INSERT INTO studio_unlocks(user_id,item_type,item_key) VALUES(?,?,?)');$q->execute([$uid,$type,$key]);
 }
 $balance=StudioProgress::balance($db,$uid);$db->commit();echo json_encode(['success'=>true,'tokens'=>$balance]);
}catch(Throwable $e){if(isset($db)&&$db->inTransaction())$db->rollBack();http_response_code(400);echo json_encode(['success'=>false,'message'=>$e instanceof PDOException?'Run database/studio_progression.sql first.':$e->getMessage()]);}
