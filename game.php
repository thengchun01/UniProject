<?php
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/studio-lock.php';
$currentUserObj = null;
if (is_logged_in() && isset($userManager)) {
    $currentUserObj = $userManager->getUser($_SESSION['user_id']);
}

$studio=StudioProgress::snapshot();
$gameGate=$studio['gates']['game'];$gameBlocked=!$studio['ready']||!$gameGate['allowed'];
$allowed=[];$messages=[];$hardLocked=[];$teacherLocked=[];
foreach(StudioProgress::GAMES as $key){
 $allowed[$key]=$studio['ready']&&StudioProgress::gameAllowed(db(),StudioProgress::uid(),$key);
 $messages[$key]=$gameBlocked?'Complete Lesson '.$gameGate['number']:'Unlock · 40 Music Tokens';
 $teacherLocked[$key]=$currentUserObj&&isset($classroomManager)&&$classroomManager->isGameDisabledForStudent($currentUserObj,$key);
 $hardLocked[$key]=$teacherLocked[$key]||$gameBlocked;
 if($teacherLocked[$key])$messages[$key]='Disabled by Teacher';
}
$canPlayRecog=$allowed['recognition'];$recogMsg=$messages['recognition'];
$canPlayIdentify=$allowed['identify'];$identifyMsg=$messages['identify'];
$canPlayCarRace=$allowed['car_race'];$carRaceMsg=$messages['car_race'];
$routes=['recognition'=>'note-recognition.php','identify'=>'key-and-note.php'];
$mode=defined('PSM_GAME_MODE')?PSM_GAME_MODE:'';
$legacyMode=is_string($_GET['mode']??null)?$_GET['mode']:'';
if (!$mode && isset($routes[$legacyMode])) redirect_to($routes[$legacyMode]);
if ($mode && (empty($allowed[$mode]) || !empty($hardLocked[$mode]))) { flash_set('error', !empty($teacherLocked[$mode])?'Your teacher has disabled this game.':'Unlock this game first.'); redirect_to('game.php'); }
include __DIR__.'/includes/header.php';
?>

<section class="game-page" id="game-app" data-game-mode="<?= e($mode) ?>" data-menu-url="<?= e(url_path('game.php')) ?>" data-allowed-games="<?= e(json_encode(array_keys(array_filter($allowed,static fn($value,$key)=>$value&&empty($hardLocked[$key]),ARRAY_FILTER_USE_BOTH)))) ?>">
    <header class="piano-hero game-hero studio-page-hero<?= $gameBlocked?' studio-hero-gated':'' ?>">
        <?php if($gameBlocked): ?><div class="studio-hero-cover"><?= studio_gate_overlay($gameGate,'Games locked') ?></div><?php endif; ?>
        <div class="studio-hero-main">
            <div class="studio-hero-copy">
                <p class="eyebrow">Piano Games</p>
                <h1 class="section-title"><?= $mode==='recognition'?psm_icon('staff').' Note Recognition':($mode==='identify'?psm_icon('keyboard').' Key and Note':'Training Games') ?></h1>
                <p class="studio-hero-meta"><?= $studio['tokens'] ?> Music Tokens · <?= $gameBlocked?'Unlock after '.e(StudioProgress::gateLabel($gameGate)):'Training games available' ?><?php if($currentUserObj): ?> · Level <?= e($currentUserObj['level']) ?><?php endif; ?></p>
            </div>
            <div class="studio-hero-actions">
                <?php if($mode): ?><a class="btn secondary" id="gm-menu-back" href="<?= e(url_path('game.php')) ?>">Game Menu</a><?php endif; ?>
                <a href="<?= e(url_path('game-history.php')) ?>" class="btn secondary"><?= psm_icon('history') ?> History</a>
                <a href="<?= e(url_path('rankings.php'.($mode?'?game='.rawurlencode($mode):''))) ?>" class="btn primary">View Rankings</a>
            </div>
        </div>


    </header>

    <?php if(!$mode): ?>
    <div class="studio-gated-region<?= $gameBlocked?' is-gated':'' ?>">
    <?php if($gameBlocked): ?><?= studio_gate_overlay($gameGate,'Training games locked') ?><?php endif; ?>
    <section class="game-menu" id="game-menu" <?= $gameBlocked?'inert':'' ?>>
        <a class="game-menu-card" href="<?= e(url_path('songs.php?mode=rhythm')) ?>">
            <span><?= psm_icon('piano') ?> Song Rhythm</span>
            <small>Play unlocked songs in real time. Match pitch, timing and note duration to earn a performance score.</small>
        </a>
        <button class="game-menu-card <?= $hardLocked['recognition']?'studio-locked':(!$canPlayRecog?'studio-token-locked':'') ?>" type="button" <?= $hardLocked['recognition']?studio_lock_attrs('Game locked',$teacherLocked['recognition']?'Your teacher has disabled this game. Ask your teacher about access.':studio_gate_message($gameGate),$teacherLocked['recognition']):($canPlayRecog?'onclick="window.location.href=\'note-recognition.php\'"':'data-studio-game="recognition"') ?>>
            <span><?= psm_icon('staff') ?> Note Recognition</span>
            <small>Read one staff note at a time and play its matching piano key.</small>
            <?php if (!$canPlayRecog || $hardLocked['recognition']): ?>
                <div class="studio-lock-label"><?= $hardLocked['recognition']?psm_icon('lock'):'' ?> <?= e($recogMsg) ?></div>
            <?php endif; ?>
        </button>

        <button class="game-menu-card <?= $hardLocked['identify']?'studio-locked':(!$canPlayIdentify?'studio-token-locked':'') ?>" type="button" <?= $hardLocked['identify']?studio_lock_attrs('Game locked',$teacherLocked['identify']?'Your teacher has disabled this game. Ask your teacher about access.':studio_gate_message($gameGate),$teacherLocked['identify']):($canPlayIdentify?'onclick="window.location.href=\'key-and-note.php\'"':'data-studio-game="identify"') ?>>
            <span><?= psm_icon('keyboard') ?> Key and Note</span>
            <small>Find the piano key that matches the note name on each card.</small>
            <?php if (!$canPlayIdentify || $hardLocked['identify']): ?>
                <div class="studio-lock-label"><?= $hardLocked['identify']?psm_icon('lock'):'' ?> <?= e($identifyMsg) ?></div>
            <?php endif; ?>
        </button>

        <button class="game-menu-card <?= $hardLocked['car_race']?'studio-locked':(!$canPlayCarRace?'studio-token-locked':'') ?>" type="button" <?= $hardLocked['car_race']?studio_lock_attrs('Game locked',$teacherLocked['car_race']?'Your teacher has disabled this game. Ask your teacher about access.':studio_gate_message($gameGate),$teacherLocked['car_race']):($canPlayCarRace?'onclick="window.location.href=\'car_race.php\'"':'data-studio-game="car_race"') ?>>
            <span><?= psm_icon('car') ?> Car Race</span>
            <small>Speed up your car by playing the correct notes on the piano before time runs out!</small>
            <?php if (!$canPlayCarRace || $hardLocked['car_race']): ?>
                <div class="studio-lock-label"><?= $hardLocked['car_race']?psm_icon('lock'):'' ?> <?= e($carRaceMsg) ?></div>
            <?php endif; ?>
        </button>
    </section>
    </div>

    <?php elseif($mode==='recognition'): ?>
        <?php include 'includes/games/note-recognition.php'; ?>
    <?php elseif($mode==='identify'): ?>
        <?php include 'includes/games/identify-note.php'; ?>
    <?php endif; ?>
</section>


<script src="<?= e(url_path('assets/js/studio-round.js').'?v='.filemtime(__DIR__.'/assets/js/studio-round.js')) ?>"></script>
<script>
document.querySelectorAll('[data-studio-game]').forEach(b=>b.addEventListener('click',async ()=>{
 if(<?= $gameBlocked?'true':'false' ?>){PSMModal.alert({title:'Games locked',message:<?= json_encode(studio_gate_message($gameGate),JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>});return;}
 if(!await PSMModal.confirm({title:'Unlock game?',message:'Spend 40 Music Tokens to unlock this game permanently. Current balance: <?= (int)$studio['tokens'] ?> tokens.',confirmText:'Unlock'}))return;
 try{const r=await fetch('api/studio_unlock.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({type:'game',key:b.dataset.studioGame})});const d=await r.json();if(!d.success)throw Error(d.message);location.reload();}catch(e){PSMModal.toast(e.message,'error');}
}));
</script>
<?php include 'includes/footer.php'; ?>
