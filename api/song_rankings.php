<?php
require_once __DIR__.'/../includes/config.php';
require_once __DIR__.'/../includes/game-results.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
if (!current_user()) {http_response_code(401);echo json_encode(['success'=>false]);exit;}
$pieceId=(int)($_GET['piece_id']??0);
$tracks=is_string($_GET['tracks']??null)?$_GET['tracks']:'';
if(!$pieceId || strlen($tracks)>512 || !preg_match('/^[0-9]+(?:,[0-9]+)*$/D',$tracks)){echo json_encode(['success'=>true,'rows'=>[]]);exit;}
$indices=array_map('intval',explode(',',$tracks));$indices=array_values(array_unique($indices));sort($indices,SORT_NUMERIC);
$tracks=implode(',',$indices);
try {
    $q=db()->prepare("SELECT 1 FROM midi_file WHERE midi_id=? AND song_id IS NOT NULL");
    $q->execute([$pieceId]);
    if(!$q->fetchColumn()){echo json_encode(['success'=>true,'private'=>true,'rows'=>[]]);exit;}
    $q=db()->prepare("WITH attempts AS (
        SELECT a.activity_id,a.user_id,u.username,
          CAST(JSON_VALUE(a.attribute,'$.summary_json.raw_score') AS SIGNED) AS points,
          CAST(JSON_VALUE(a.attribute,'$.score') AS DECIMAL(6,2)) AS grade_score
        FROM user_activity_log a
        JOIN performance_session ps ON ps.user_id=a.user_id AND ps.session_id=JSON_VALUE(a.attribute,'$.related_session_id')
        JOIN users u ON u.user_id=a.user_id
        WHERE a.activity_type='PIANO_PLAY' AND JSON_VALID(a.attribute) AND ps.midi_id=?
          AND JSON_VALUE(a.attribute,'$.summary_json.scoring_version')='grades-v1'
          AND JSON_VALUE(a.attribute,'$.summary_json.ranked_tracks')=?
          AND JSON_VALUE(a.attribute,'$.summary_json.raw_score') IS NOT NULL AND JSON_VALUE(a.attribute,'$.score') IS NOT NULL
    ), personal AS (
        SELECT attempts.*,ROW_NUMBER() OVER(PARTITION BY user_id ORDER BY points DESC,grade_score DESC,activity_id ASC) AS personal_row FROM attempts
    ), ranked AS (
        SELECT personal.*,RANK() OVER(ORDER BY points DESC,grade_score DESC) AS place FROM personal WHERE personal_row=1
    ) SELECT * FROM ranked ORDER BY points DESC,grade_score DESC,user_id ASC LIMIT 5");
    $q->execute([$pieceId,$tracks]);$rows=[];
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r)$rows[]=['place'=>(int)$r['place'],'username'=>$r['username'],'points'=>(int)$r['points'],'grade'=>studio_game_grade($r['grade_score']),'mine'=>(int)$r['user_id']===StudioProgress::uid()];
    echo json_encode(['success'=>true,'rows'=>$rows],JSON_INVALID_UTF8_SUBSTITUTE);
} catch(Throwable $e){http_response_code(500);echo json_encode(['success'=>false]);}
