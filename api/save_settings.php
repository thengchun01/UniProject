<?php
require_once __DIR__ . '/../includes/config.php';
require_once __DIR__ . '/../includes/classes/TeacherEligibility.php';

header('Content-Type: application/json');

function api_response(array $payload, int $status = 200): void
{
    if($status>=400 && is_database_connected() && db()->inTransaction()) db()->rollBack();
    http_response_code($status);
    echo json_encode($payload);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    api_response(['success' => false, 'message' => 'POST request required.'], 405);
}

if (!is_logged_in()) {
    api_response(['success' => false, 'message' => 'Please log in before saving settings.'], 401);
}
if (!is_database_connected()) api_response(['success'=>false,'message'=>'Database unavailable.'],503);

$rawBody = file_get_contents('php://input');

if (!is_string($rawBody) || strlen($rawBody) > 8192) {
    api_response(['success' => false, 'message' => 'Settings payload too large.'], 400);
}

$input = json_decode($rawBody, true);

if (!is_array($input)) {
    api_response(['success' => false, 'message' => 'Invalid JSON payload.'], 400);
}

$settings = $input['settings'] ?? null;

if (!is_array($settings)) {
    api_response(['success' => false, 'message' => 'Missing settings object.'], 400);
}

// Serialize with teacher availability edits and retain unrelated settings.
$storedDoc = [];
try {
    db()->beginTransaction();
    $lock=db()->prepare('SELECT user_id FROM users WHERE user_id=? FOR UPDATE');
    $lock->execute([(int)$_SESSION['user_id']]);
    if(!$lock->fetchColumn()) throw new RuntimeException('Account unavailable.');
    $lock->closeCursor();
} catch(Throwable $e){if(db()->inTransaction())db()->rollBack();api_response(['success'=>false,'message'=>'Unable to lock settings.'],500);}
try {
    $storedStmt = db()->prepare('SELECT settings_json FROM user_settings WHERE user_id = :id');
    $storedStmt->execute(['id' => (int) $_SESSION['user_id']]);
    $storedRaw = $storedStmt->fetchColumn();
    $decoded = json_decode((string) $storedRaw, true);
    if (is_array($decoded)) {
        $storedDoc = $decoded;
    }
} catch (Throwable $e) {
    if(db()->inTransaction())db()->rollBack();
    api_response(['success'=>false,'message'=>'Unable to load settings.'],500);
}

// Piano keybind map { computerKey: midiNote }. Optional on availability-only saves.
$cleanKeybinds = null;
if (array_key_exists('keybinds', $settings)) {
    $keybinds = $settings['keybinds'];

    if (!is_array($keybinds) || count($keybinds) > 88) {
        api_response(['success' => false, 'message' => 'Invalid keybind map.'], 400);
    }

    $cleanKeybinds = [];

    foreach ($keybinds as $key => $midi) {
        if (!is_string($key) || $key === '' || strlen($key) > 12) {
            api_response(['success' => false, 'message' => 'Invalid keybind key.'], 400);
        }

        $midi = is_int($midi) ? $midi : (is_numeric($midi) ? (int) $midi : -1);

        if ($midi < 21 || $midi > 108) {
            api_response(['success' => false, 'message' => 'Keybind note out of range (21-108).'], 400);
        }

        $cleanKeybinds[$key] = $midi;
    }
} elseif (isset($storedDoc['keybinds']) && is_array($storedDoc['keybinds'])) {
    $cleanKeybinds = $storedDoc['keybinds'];
} else {
    $cleanKeybinds = [];
}

$keybindPreset = null;

if (array_key_exists('keybindPreset', $settings) && $settings['keybindPreset'] !== null) {
    if (!is_string($settings['keybindPreset']) || !in_array($settings['keybindPreset'], ['single', 'double', 'custom'], true)) {
        api_response(['success' => false, 'message' => 'Invalid keybind preset.'], 400);
    }

    $keybindPreset = $settings['keybindPreset'];
} elseif (isset($storedDoc['keybindPreset'])) {
    $keybindPreset = $storedDoc['keybindPreset'];
}

// Teacher availability: [{dow: 1-6, start: "HH:MM", end: "HH:MM"}]. Optional.
$availability = null;
if (array_key_exists('availability', $settings)) {
    if(normalize_role(current_user()['role']??'')!=='TEACHER'||!$lessonsManager)api_response(['success'=>false,'message'=>'Teacher access required.'],403);
    try{
        if(!is_array($settings['availability']))throw new RuntimeException('Invalid availability list.');
        $availability=TeacherEligibility::normalizeAvailability($settings['availability'],$lessonsManager);
    }catch(Throwable $e){api_response(['success'=>false,'message'=>$e->getMessage()],400);}
} elseif (isset($storedDoc['availability']) && is_array($storedDoc['availability'])) {
    $availability = $storedDoc['availability'];
}

$doc = $storedDoc;
$doc['keybinds'] = $cleanKeybinds;

if ($keybindPreset !== null) {
    $doc['keybindPreset'] = $keybindPreset;
}
if ($availability !== null) {
    $doc['availability'] = $availability;
}

try {
    $stmt = db()->prepare(
        'INSERT INTO user_settings (user_id, settings_json)
         VALUES (:user_id, :settings_json)
         ON DUPLICATE KEY UPDATE settings_json = VALUES(settings_json)'
    );

    $stmt->execute([
        'user_id' => (int) $_SESSION['user_id'],
        'settings_json' => json_encode($doc),
    ]);

    db()->commit();
    api_response([
        'success' => true,
        'message' => 'Settings saved to PSM.',
    ]);
} catch (Throwable $exception) {
    if(db()->inTransaction())db()->rollBack();
    api_response(['success' => false, 'message' => 'Unable to save settings.'], 500);
}
?>
