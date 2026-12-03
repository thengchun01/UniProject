<?php include 'includes/header.php'; ?>
<?php
require_once __DIR__.'/includes/studio-lock.php';
$currentUserObj = null;
if (is_logged_in() && isset($userManager)) {
    $currentUserObj = $userManager->getUser($_SESSION['user_id']);
}

$studio=StudioProgress::snapshot();
$allowed=[];$messages=[];$hardLocked=[];$teacherLocked=[];
foreach(StudioProgress::GAMES as $key){
 $allowed[$key]=$studio['ready']&&StudioProgress::gameAllowed(db(),StudioProgress::uid(),$key);
 $messages[$key]=$studio['percent']<70?'Requires 70% tutorial completion':'Unlock · 40 Music Tokens';
 $teacherLocked[$key]=$currentUserObj&&isset($classroomManager)&&$classroomManager->isGameDisabledForStudent($currentUserObj,$key);
 $hardLocked[$key]=$teacherLocked[$key]||!$studio['ready']||$studio['percent']<70;
 if($teacherLocked[$key])$messages[$key]='Disabled by Teacher';
}
$canPlayRecog=$allowed['recognition'];$recogMsg=$messages['recognition'];
$canPlayIdentify=$allowed['identify'];$identifyMsg=$messages['identify'];
$canPlayCarRace=$allowed['car_race'];$carRaceMsg=$messages['car_race'];
?>

<section class="game-page" id="game-app" data-allowed-games="<?= e(json_encode(array_keys(array_filter($allowed)))) ?>">
    <header class="piano-hero game-hero">
        <div>
            <p class="eyebrow">Piano Games</p>
            <h1 class="section-title">Training Games</h1><p><?= $studio['tokens'] ?> Music Tokens · <?= $studio['percent'] ?>% tutorials · Games open at 70%</p>
            <?php if ($currentUserObj): ?>
                <div style="color: var(--primary-color); font-weight: bold;">Your Level: <?= e($currentUserObj['level']) ?></div>
            <?php endif; ?>
        </div>

        <div class="gm-tab-group" id="gm-tab-group" aria-label="Game mode" hidden>
            <?php if($allowed['recognition']): ?><button class="gm-tab active" type="button" data-gm="recognition">Note Recognition</button><?php endif; ?>
            <?php if($allowed['identify']): ?><button class="gm-tab" type="button" data-gm="identify">Key and Note</button><?php endif; ?>
        </div>

        <button class="btn secondary" id="gm-menu-back" type="button" hidden>Game Menu</button>
        <a href="rankings.php" class="btn primary-btn" style="margin-left: auto;">View Rankings</a>
    </header>

    <section class="game-menu" id="game-menu">
        <button class="game-menu-card <?= $hardLocked['recognition']?'studio-locked':(!$canPlayRecog?'studio-token-locked':'') ?>" type="button" <?= $hardLocked['recognition']?studio_lock_attrs('Game locked',$teacherLocked['recognition']?'Your teacher has disabled this game. Ask your teacher about access.':studio_milestone_message(70,$studio['percent']),$teacherLocked['recognition']):($canPlayRecog?'data-gm="recognition"':'data-studio-game="recognition"') ?>>
            <span>Note Recognition</span>
            <small>Read notes from the staff and play the matching piano keys.</small>
            <?php if (!$canPlayRecog): ?>
                <div class="studio-lock-label"><?= psm_icon('lock') ?> <?= e($recogMsg) ?></div>
            <?php endif; ?>
        </button>

        <button class="game-menu-card <?= $hardLocked['identify']?'studio-locked':(!$canPlayIdentify?'studio-token-locked':'') ?>" type="button" <?= $hardLocked['identify']?studio_lock_attrs('Game locked',$teacherLocked['identify']?'Your teacher has disabled this game. Ask your teacher about access.':studio_milestone_message(70,$studio['percent']),$teacherLocked['identify']):($canPlayIdentify?'data-gm="identify"':'data-studio-game="identify"') ?>>
            <span>Key and Note</span>
            <small>Identify highlighted keys or staff notes using the note wheel.</small>
            <?php if (!$canPlayIdentify): ?>
                <div class="studio-lock-label"><?= psm_icon('lock') ?> <?= e($identifyMsg) ?></div>
            <?php endif; ?>
        </button>

        <button class="game-menu-card <?= $hardLocked['car_race']?'studio-locked':(!$canPlayCarRace?'studio-token-locked':'') ?>" type="button" <?= $hardLocked['car_race']?studio_lock_attrs('Game locked',$teacherLocked['car_race']?'Your teacher has disabled this game. Ask your teacher about access.':studio_milestone_message(70,$studio['percent']),$teacherLocked['car_race']):($canPlayCarRace?'onclick="window.location.href=\'car_race.php\'"':'data-studio-game="car_race"') ?>>
            <span><?= psm_icon('car') ?> Car Race</span>
            <small>Speed up your car by playing the correct notes on the piano before time runs out!</small>
            <?php if (!$canPlayCarRace): ?>
                <div class="studio-lock-label"><?= psm_icon('lock') ?> <?= e($carRaceMsg) ?></div>
            <?php endif; ?>
        </button>
    </section>

    <?php include 'includes/games/note-recognition.php'; ?>
    <?php include 'includes/games/identify-note.php'; ?>
</section>

<script>
document.querySelectorAll('[data-studio-game]').forEach(b=>b.addEventListener('click',async ()=>{
 const progress=<?= (int)$studio['percent'] ?>;
 if(progress<70){PSMModal.alert({title:'Games locked',message:'Complete 70% of tutorials first.'});return;}
 if(!await PSMModal.confirm({title:'Unlock game?',message:'Spend 40 Music Tokens to unlock this game permanently. Current balance: <?= (int)$studio['tokens'] ?> tokens.',confirmText:'Unlock'}))return;
 try{const r=await fetch('api/studio_unlock.php',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({type:'game',key:b.dataset.studioGame})});const d=await r.json();if(!d.success)throw Error(d.message);location.reload();}catch(e){PSMModal.toast(e.message,'error');}
}));
</script>
<?php include 'includes/footer.php'; ?>
