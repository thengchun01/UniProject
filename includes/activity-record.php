<?php
// Read the current activity schema, including old or incomplete JSON records.
function activity_array($value): array
{
    if (is_string($value)) $value = json_decode($value, true);
    return is_array($value) ? $value : [];
}
function activity_number($value)
{
    return is_numeric($value) && is_finite((float)$value) && (float)$value >= 0 ? $value : null;
}
function activity_record(array $row): array
{
    $attr = activity_array($row['attribute'] ?? null);
    $summary = activity_array($attr['summary_json'] ?? $row['summary_json'] ?? null);
    $details = activity_array($attr['detail_json'] ?? $row['detail_json'] ?? null);
    $type = (string)($row['activity_type'] ?? 'ACTIVITY');
    $score = activity_number($attr['score'] ?? $row['score'] ?? $summary['score'] ?? null);
    if ($type === 'PIANO_PLAY') $score = activity_number($summary['raw_score'] ?? null) ?? $score;
    $title = $row['activity_title'] ?? $row['title'] ?? $summary['song'] ?? '';
    $title = is_string($title) && trim($title) !== '' ? $title : ucwords(strtolower(str_replace('_',' ',$type)));
    // Routes are selected from a fixed list instead of trusting saved client URLs.
    $key = $attr['game_key'] ?? '';
    $mode = $attr['mode_key'] ?? '';
    $routes = ['recognition'=>'note-recognition.php','identify'=>'key-and-note.php','car_race'=>'car_race.php'];
    if (!is_string($key) || !isset($routes[$key])) {
        $key = is_string($mode) ? (explode(':',$mode)[1] ?? '') : '';
        $key = ['note_recognition'=>'recognition','car-race'=>'car_race'][$key] ?? $key;
    }
    if (!isset($routes[$key])) {
        $legacy = strtolower(trim((string)$title));
        $key = [
            'note recognition'=>'recognition','game: note recognition'=>'recognition','recognition'=>'recognition',
            'key and note'=>'identify','game: key and note'=>'identify','identify'=>'identify','identify note'=>'identify','game: identify note'=>'identify',
            'car race'=>'car_race','game: car race'=>'car_race','piano race'=>'car_race','game: piano race'=>'car_race'
        ][$legacy] ?? '';
    }
    $route = $type === 'PIANO_PLAY' ? 'pre-play.php?from=game' : ($type === 'GAME' ? ($routes[$key] ?? 'game.php') : null);
    return array_merge($row, [
        'title'=>$title,'activity_type'=>$type,'score'=>$score,
        'accuracy'=>activity_number($attr['accuracy'] ?? $row['accuracy'] ?? $summary['accuracy'] ?? null),
        'duration_seconds'=>activity_number($attr['duration_seconds'] ?? $row['duration_seconds'] ?? null),
        'summary_json'=>$summary,'detail_json'=>$details,'shortcut_url'=>$route,
        'game_key'=>$type === 'PIANO_PLAY' ? 'song_rhythm' : ($type === 'GAME' && isset($routes[$key]) ? $key : ''),
        'normalized_score'=>activity_number($attr['score'] ?? $row['score'] ?? $summary['score'] ?? null),
        'created_at'=>$row['created_at'] ?? '',
    ]);
}
function activity_display_value($value): string
{
    if ($value === null) return '—';
    if (is_bool($value)) return $value ? 'Yes' : 'No';
    if (is_array($value) || is_object($value)) return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: '—';
    return (string)$value;
}
