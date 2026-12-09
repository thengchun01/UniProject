<?php
/**
 * API: Save a game score, update highest score, and award XP.
 * POST JSON: { "game_key": "recognition", "score": 95, "accuracy": 87.5, "duration": 120 }
 */
require_once __DIR__ . '/../includes/config.php';

header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'POST required']);
    exit;
}

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['success' => false, 'message' => 'Login required']);
    exit;
}

$input = json_decode(file_get_contents('php://input'), true);
if(!is_array($input)){http_response_code(400);echo json_encode(['success'=>false,'message'=>'Invalid game data']);exit;}
$gameKey = is_string($input['game_key']??null)?trim($input['game_key']):'';
$sessionId = substr(trim((string)($input['session_id'] ?? '')),0,100);
$score = (int) ($input['score'] ?? 0);
$accuracy = (float) ($input['accuracy'] ?? 0);
$duration = (int) ($input['duration'] ?? 0);

if (!in_array($gameKey,StudioProgress::GAMES,true) || $score < 0 || !is_finite($accuracy) || $accuracy<0 || $accuracy>100 || $duration<0) {
    http_response_code(400);
    echo json_encode(['success' => false, 'message' => 'Invalid game data']);
    exit;
}

try {
    $userId = (int) $_SESSION['user_id'];
    $db = db();
    $db->beginTransaction();
    $lock = $db->prepare('SELECT user_id FROM users WHERE user_id=? FOR UPDATE');
    $lock->execute([$userId]);
    if (!$lock->fetchColumn()) throw new RuntimeException('User not found.');

    if(!StudioProgress::gameAllowed($db,$userId,$gameKey))throw new RuntimeException('Unlock this game first.');
    if ($sessionId !== '') {
        $q = $db->prepare("SELECT 1 FROM user_activity_log WHERE user_id=? AND activity_type='GAME' AND JSON_VALID(attribute) AND JSON_UNQUOTE(JSON_EXTRACT(attribute,'$.client_session_id'))=? LIMIT 1");
        $q->execute([$userId,$sessionId]);
        if ($q->fetchColumn()) {
            $db->commit();
            echo json_encode(['success'=>true,'duplicate'=>true,'xp_gained'=>0,'message'=>'Game already saved.']);
            exit;
        }
    }
    // Preserve detailed activity in the same transaction as rewards.
    $attribute = [
        'client_session_id'=>$sessionId,
        'game_key'=>$gameKey,
        'mode_key'=>(string)($input['mode_key'] ?? 'game:'.$gameKey),
        'shortcut_url'=>(string)($input['shortcut_url'] ?? 'game.php?mode='.$gameKey),
        'score'=>$score,'accuracy'=>$accuracy,'duration_seconds'=>$duration,
        'summary_json'=>is_array($input['summary'] ?? null) ? $input['summary'] : [],
        'detail_json'=>is_array($input['details'] ?? null) ? $input['details'] : [],
    ];
    $q = $db->prepare("INSERT INTO user_activity_log (user_id,activity_type,activity_title,attribute,created_at) VALUES (?,'GAME',?,?,CURRENT_TIMESTAMP)");
    $q->execute([$userId,substr((string)($input['title'] ?? ucwords(str_replace('_',' ',$gameKey))),0,200),json_encode($attribute,JSON_THROW_ON_ERROR)]);

    // Update high score
    $isNewHighScore = $userManager->updateRecord($userId, $gameKey, $score);

    // Award XP: 10 XP per game played + bonus for high score
    $xpGained = 10;
    if ($isNewHighScore) {
        $xpGained += 25; // Bonus for new high score
    }
    $result = $userManager->addExperience($userId, $xpGained);

    $tokensGained=($sessionId!=='' && $duration>=10 && $score>0) ? StudioProgress::reward($db,$userId,'game:'.$gameKey.':'.$sessionId,StudioProgress::MINI_GAME_REWARD):0;
    $db->commit();
    echo json_encode([
        'success' => true,
        'new_high_score' => $isNewHighScore,
        'tokens_gained'=>$tokensGained,
        'xp_gained' => $xpGained,
        'level_up' => $result['level_up'] ?? false,
        'level' => $result['level'] ?? null,
        'experience' => $result['experience'] ?? null,
        'message' => $isNewHighScore ? "New high score! +$xpGained XP" : "Game saved! +$xpGained XP"
    ]);

} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('Game score save failed: '.$e->getMessage());
    http_response_code($e instanceof RuntimeException && !($e instanceof PDOException)?409:500);
    echo json_encode(['success'=>false,'message'=>$e instanceof RuntimeException && !($e instanceof PDOException)?$e->getMessage():'Unable to save game score.']);
}
?>
