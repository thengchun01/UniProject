<?php
require_once __DIR__.'/../includes/activity-record.php';
set_error_handler(static function($severity,$message,$file,$line){throw new ErrorException($message,0,$severity,$file,$line);});
$modern=activity_record(['activity_type'=>'PIANO_PLAY','activity_title'=>'Test','attribute'=>json_encode(['score'=>95,'accuracy'=>90,'duration_seconds'=>45,'summary_json'=>['raw_score'=>1234,'rank'=>'A'],'detail_json'=>['analysis'=>[]]])]);
if($modern['title']!=='Test'||$modern['score']!==1234||$modern['accuracy']!==90||$modern['duration_seconds']!==45||$modern['summary_json']['rank']!=='A')throw new RuntimeException('Modern record failed');
$old=activity_record(['activity_type'=>'GAME','activity_title'=>'Old','attribute'=>'invalid']);
if($old['score']!==null||$old['summary_json']!==[]||$old['shortcut_url']!=='game.php')throw new RuntimeException('Invalid legacy record failed');
$zero=activity_record(['attribute'=>'{"score":0,"accuracy":0,"duration_seconds":0}']);
if($zero['score']!==0||$zero['accuracy']!==0||$zero['duration_seconds']!==0)throw new RuntimeException('Zero metric lost');
$game=activity_record(['activity_type'=>'GAME','attribute'=>'{"game_key":"recognition","shortcut_url":"https://example.com"}']);
if($game['shortcut_url']!=='note-recognition.php')throw new RuntimeException('Route failed');
echo "4 activity normalization checks passed.\n";
