<?php
require_once __DIR__ . '/../includes/config.php';

header('Content-Type: application/json');

function api_response(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    api_response(['success' => false, 'message' => 'POST request required.'], 405);
}

if (!is_logged_in()) {
    api_response(['success' => false, 'message' => 'Please log in before saving performance.'], 401);
}

$input = json_decode(file_get_contents('php://input'), true);

if (!is_array($input)) {
    api_response(['success' => false, 'message' => 'Invalid JSON payload.'], 400);
}

try {
    $events = is_array($input['events'] ?? null) ? $input['events'] : [];
    $analysis = is_array($input['analysis'] ?? null) ? $input['analysis'] : [];
    $summary = is_array($input['summary'] ?? null) ? $input['summary'] : [];

    $methodCounts = [];
    foreach ($events as $event) {
        $method = strtoupper((string) ($event['input_method'] ?? 'KEYBOARD'));
        if (!in_array($method, ['KEYBOARD', 'MOUSE', 'TOUCH', 'MIDI'], true)) {
            $method = 'KEYBOARD';
        }
        $methodCounts[$method] = ($methodCounts[$method] ?? 0) + 1;
    }
    arsort($methodCounts);
    $inputMode = array_key_first($methodCounts) ?: 'KEYBOARD';

    $timingValues = [];
    $bestStreak = 0;
    $currentStreak = 0;
    foreach ($analysis as $event) {
        if (isset($event['timingDeltaMs']) && is_numeric($event['timingDeltaMs'])) {
            $timingValues[] = abs((float) $event['timingDeltaMs']);
        }

        if (!empty($event['correct'])) {
            $currentStreak++;
            $bestStreak = max($bestStreak, $currentStreak);
        } else {
            $currentStreak = 0;
        }
    }

    $durationMs = (int) ($summary['duration_ms'] ?? $input['duration_ms'] ?? 0);
    $durationSeconds = max(0, (int) round($durationMs / 1000));
    $totalNotes = (int) ($summary['total_notes'] ?? count($events));
    $averageSpeed = $durationSeconds > 0 ? round($totalNotes / $durationSeconds, 2) : 0;
    $clientSessionId = substr((string) ($input['session_id'] ?? uniqid('session_', true)), 0, 100);
    $songTitle = substr((string) ($summary['song_name'] ?? $input['song_name'] ?? 'Imported MIDI'), 0, 150);
    $accuracy = (float) ($summary['accuracy'] ?? 0);
    $score = (int) ($summary['score'] ?? 0);
    $expectedNotes = (int) ($summary['expected_notes'] ?? $input['expected_notes'] ?? 0);
    // Incomplete attempts and free practice must not enter performance history.
    if(($input['completed_song']??false)!==true || ($input['mode']??'')!=='play' || $expectedNotes<=0 || count(array_filter($analysis,static fn($event)=>is_array($event)&&empty($event['extra'])))<$expectedNotes){
        api_response(['success'=>false,'message'=>'Only completed song sessions can be saved.'],400);
    }
    // Canonical track signature for comparable public leaderboards. Legacy
    // sessions without a known selection remain in personal history.
    $rankedTracks = $input['ranked_tracks'] ?? null;
    $trackSignature = null;
    if (is_array($rankedTracks) && count($rankedTracks)>0 && count($rankedTracks)<=128) {
        $valid = array_filter($rankedTracks, static fn($v)=>is_int($v) && $v>=0 && $v<128);
        if (count($valid)===count($rankedTracks)) {
            $valid=array_values(array_unique($valid)); sort($valid,SORT_NUMERIC);
            $trackSignature=implode(',', $valid);
        }
    }
    $avgTimingMs = $timingValues ? (int) round(array_sum($timingValues) / count($timingValues)) : 0;

    $db = db();
    $db->beginTransaction();
    $lock = $db->prepare('SELECT user_id FROM users WHERE user_id=? FOR UPDATE');
    $lock->execute([(int)$_SESSION['user_id']]);
    if (!$lock->fetchColumn()) throw new RuntimeException('User not found.');
    if (!empty($input['session_id'])) {
        $q = $db->prepare("SELECT attribute FROM user_activity_log WHERE user_id=? AND activity_type='PIANO_PLAY' AND JSON_VALID(attribute) AND JSON_UNQUOTE(JSON_EXTRACT(attribute,'$.client_session_id'))=? LIMIT 1");
        $q->execute([(int)$_SESSION['user_id'],$clientSessionId]);
        $previous = $q->fetchColumn();
        if ($previous !== false) {
            $saved = json_decode($previous,true);
            $db->commit();
            api_response(['success'=>true,'session_id'=>(int)$saved['related_session_id'],'message'=>'Performance session already saved.']);
        }
    }
    $midiId = (int)($input['midi_id'] ?? 0);
    if ($midiId > 0) {
        $q = $db->prepare('SELECT midi_id,user_id,song_id FROM midi_file WHERE midi_id=?');
        $q->execute([$midiId]);
        $piece = $q->fetch(PDO::FETCH_ASSOC);
        if (!$piece) throw new RuntimeException('Song unavailable.');
        if ($piece['song_id'] === null && (int)$piece['user_id'] !== StudioProgress::uid()) throw new RuntimeException('Song unavailable.');
    } else $midiId = null;
    if(!StudioProgress::gateAllowed($db,StudioProgress::uid(),'game')) throw new RuntimeException('Play is locked.');
    if($midiId && $piece['song_id'] !== null && !StudioProgress::songAllowed($db,StudioProgress::uid(),StudioProgress::pieceSong($db,$midiId)))throw new RuntimeException('Song locked.');
    $stmt = db()->prepare(
        'INSERT INTO performance_session (
            user_id,
            midi_id,
            datetime,
            accuracy,
            averageSpeed
        ) VALUES (
            :user_id,
            :midi_id,
            CURRENT_TIMESTAMP,
            :accuracy,
            :average_speed
        )'
    );

    $stmt->execute([
        'user_id' => (int) $_SESSION['user_id'],
        'midi_id' => $midiId,
        'accuracy' => $accuracy,
        'average_speed' => $averageSpeed
    ]);
    
    $sessionId = (int) db()->lastInsertId();

    if ($sessionId > 0) {
        $attribute = [
            'mode_key' => 'piano:play',
            'shortcut_url' => 'piano.php?mode=play',
            'related_session_id' => $sessionId,
            'client_session_id' => $clientSessionId,
            'score' => $score,
            'accuracy' => $accuracy,
            'duration_seconds' => $durationSeconds,
            'summary_json' => [
                'song' => $songTitle,
                'duration_ms' => $durationMs,
                'input_mode' => $inputMode,
                'score' => $score,
                'scoring_version' => $summary['scoring_version'] ?? null,
                'ranked_tracks' => $trackSignature,
                'raw_score' => $summary['raw_score'] ?? null,
                'max_score' => $summary['max_score'] ?? null,
                'earned_points' => $summary['earned_points'] ?? null,
                'extra_penalty' => $summary['extra_penalty'] ?? null,
                'grade_counts' => $summary['grade_counts'] ?? null,
                'rank' => $summary['rank'] ?? null,
                'max_combo' => $summary['max_combo'] ?? null,
                'accuracy' => $accuracy,
                'time_score' => $summary['timeScore'] ?? null,
                'hold_score' => $summary['holdScore'] ?? null,
                'best_streak' => $bestStreak,
                'avg_timing_ms' => $avgTimingMs,
                'expected_notes' => $expectedNotes,
                'total_notes' => $totalNotes,
            ],
            'detail_json' => [
                'events' => $events,
                'analysis' => $analysis,
            ]
        ];

        $stmt = db()->prepare(
            'INSERT INTO user_activity_log (
                user_id,
                activity_type,
                activity_title,
                attribute,
                created_at
            ) VALUES (
                :user_id,
                :activity_type,
                :title,
                :attribute,
                CURRENT_TIMESTAMP
            )'
        );

        $stmt->execute([
            'user_id' => (int) $_SESSION['user_id'],
            'activity_type' => 'PIANO_PLAY',
            'title' => 'Piano Play: ' . $songTitle,
            'attribute' => json_encode($attribute)
        ]);
    }

    $tokensGained=0;
    if($midiId && !empty($input['completed_song']) && $expectedNotes>0 && $totalNotes>0 && $accuracy>=60 && $durationSeconds>0 && !empty($input['session_id']))$tokensGained=StudioProgress::reward($db,StudioProgress::uid(),'song:'.$midiId.':'.$clientSessionId,StudioProgress::RHYTHM_REWARD);
    $db->commit();
    api_response([
        'success' => true,
        'session_id' => $sessionId,
        'tokens_gained'=>$tokensGained,
        'message' => 'Performance session saved to PSM.',
    ]);
} catch (Throwable $exception) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    api_response(['success' => false, 'message' => 'Unable to save performance session.'], 500);
}
?>
