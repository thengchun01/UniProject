<?php
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/game-results.php';
$user=current_user();
if (!$user) redirect_to('account.php');
$uid=(int)$user['user_id'];
$studio=StudioProgress::snapshot();
$games=['song_rhythm'=>'Song Rhythm','recognition'=>'Note Recognition','identify'=>'Key and Note','car_race'=>'Car Race'];
$filter=is_string($_GET['game']??null)?$_GET['game']:'';
if(!isset($games[$filter]))$filter='';
$page=max(1,min(10000,(int)($_GET['page']??1)));
$limit=25;
$rows=[];$hasMore=false;$error=false;
try {
    // Older clients saved the mode or title rather than game_key. Recover only
    // known identifiers; unknown/malformed game rows are omitted, not deleted.
    $gameKeySql="CASE
        WHEN JSON_VALUE(a.attribute,'$.game_key') IN ('recognition','identify','car_race') THEN JSON_VALUE(a.attribute,'$.game_key')
        WHEN JSON_VALUE(a.attribute,'$.mode_key') IN ('game:recognition','game:note_recognition') THEN 'recognition'
        WHEN JSON_VALUE(a.attribute,'$.mode_key') IN ('game:identify','game:identify:key','game:identify:note') THEN 'identify'
        WHEN JSON_VALUE(a.attribute,'$.mode_key') IN ('game:car_race','game:car-race') THEN 'car_race'
        WHEN LOWER(TRIM(a.activity_title)) IN ('note recognition','game: note recognition','recognition') THEN 'recognition'
        WHEN LOWER(TRIM(a.activity_title)) IN ('key and note','game: key and note','identify','identify note','game: identify note') THEN 'identify'
        WHEN LOWER(TRIM(a.activity_title)) IN ('car race','game: car race','piano race','game: piano race') THEN 'car_race'
        ELSE NULL END";
    $where="a.user_id=? AND a.activity_type IN ('GAME','PIANO_PLAY') AND JSON_VALID(a.attribute)
        AND (a.activity_type='PIANO_PLAY' OR ($gameKeySql) IS NOT NULL)
        AND (JSON_VALUE(a.attribute,'$.score') REGEXP '^[0-9]+([.][0-9]+)?
    $params=[$uid];
    if($filter==='song_rhythm')$where.=" AND a.activity_type='PIANO_PLAY'";
    elseif($filter!==''){$where.=" AND a.activity_type='GAME' AND ($gameKeySql)=?";$params[]=$filter;}
    $offset=($page-1)*$limit;
    $query=db()->prepare("SELECT a.activity_type,a.activity_title,a.created_at,
        ($gameKeySql) AS game_key,
        JSON_VALUE(a.attribute,'$.summary_json.difficulty') AS difficulty,
        JSON_VALUE(a.attribute,'$.score') AS score,
        JSON_VALUE(a.attribute,'$.accuracy') AS accuracy,
        JSON_VALUE(a.attribute,'$.duration_seconds') AS duration_seconds,
        JSON_VALUE(a.attribute,'$.summary_json.raw_score') AS raw_score,
        JSON_VALUE(a.attribute,'$.summary_json.rank') AS song_rank,
        JSON_VALUE(a.attribute,'$.summary_json.song') AS song_name,
        COALESCE(JSON_VALUE(a.attribute,'$.summary_json.max_combo'),JSON_VALUE(a.attribute,'$.summary_json.best_streak')) AS combo,
        CASE WHEN JSON_VALUE(a.attribute,'$.client_session_id') IS NULL OR JSON_VALUE(a.attribute,'$.client_session_id')='' THEN NULL
             ELSE COALESCE(t.amount,0) END AS tokens
        FROM user_activity_log a
        LEFT JOIN performance_session ps ON a.activity_type='PIANO_PLAY' AND ps.user_id=a.user_id AND ps.session_id=JSON_VALUE(a.attribute,'$.related_session_id')
        LEFT JOIN studio_token_ledger t ON t.user_id=a.user_id AND t.event_key=CASE
          WHEN a.activity_type='GAME' THEN CONCAT('game:',($gameKeySql),':',JSON_VALUE(a.attribute,'$.client_session_id'))
          WHEN a.activity_type='PIANO_PLAY' THEN CONCAT('song:',ps.midi_id,':',JSON_VALUE(a.attribute,'$.client_session_id')) END
        WHERE $where ORDER BY a.created_at DESC,a.activity_id DESC LIMIT ".($limit+1)." OFFSET ".$offset);
    $query->execute($params);$rows=$query->fetchAll(PDO::FETCH_ASSOC);
    $hasMore=count($rows)>$limit;if($hasMore)array_pop($rows);
} catch(Throwable $e){$error=true;}
include __DIR__.'/includes/header.php';
?>
<section class="studio-history-page">
    <header class="studio-page-hero">
        <div class="studio-hero-main">
            <div class="studio-hero-copy"><p class="eyebrow">Your activity</p><h1 class="section-title">Game History</h1><p class="studio-hero-meta">Review completed rounds and Music Tokens earned.</p></div>
            <div class="studio-hero-actions"><a class="btn secondary" href="<?= e(url_path('game.php')) ?>"><?= psm_icon('game') ?> Games</a><a class="btn primary" href="<?= e(url_path('shop.php')) ?>"><?= psm_icon('shop') ?> <?= (int)$studio['tokens'] ?> tokens</a></div>
        </div>
    </header>
    <nav class="history-game-filters" aria-label="Filter game history">
        <?php foreach([''=>'All games']+$games as $key=>$label): ?>
            <a class="<?= $filter===$key?'active':'' ?>" <?= $filter===$key?'aria-current="page"':'' ?> href="<?= e(url_path('game-history.php'.($key!==''?'?game='.rawurlencode($key):''))) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if($error): ?><p class="empty-state-block">History is currently unavailable. Check that the Studio progression database is installed.</p>
    <?php elseif(!$rows): ?><div class="empty-state-block"><h2>No completed games yet</h2><p>Finish a game to see your results here.</p><a class="btn primary" href="<?= e(url_path('game.php')) ?>">Play a game</a></div>
    <?php else: ?>
    <div class="history-results">
        <?php foreach($rows as $row):
            $song=$row['activity_type']==='PIANO_PLAY';
            $key=$song?'song_rhythm':(string)($row['game_key']??'');
            if(!isset($games[$key]))continue;
            $name=$games[$key];
            $difficulty=studio_game_difficulty($row['difficulty']);
            $storedRank=$row['song_rank']??null;
            $grade=$song?(is_string($storedRank)&&preg_match('/^(?:[A-D][+-]?|F)$/D',$storedRank)?$storedRank:studio_game_grade($row['score'])):studio_game_grade($row['accuracy']);
            $points=$song?$row['raw_score']:$row['score'];
            $points=is_numeric($points)&&$points>=0?$points:null;
            foreach(['combo','duration_seconds','tokens'] as $field){if(!is_numeric($row[$field]??null)||$row[$field]<0)$row[$field]=null;}
            $icon=['song_rhythm'=>'piano','recognition'=>'staff','identify'=>'keyboard','car_race'=>'car'][$key]??'game';
        ?>
        <article class="history-result">
            <div class="history-game-name"><span class="history-game-icon"><?= psm_icon($icon) ?></span><div><strong><?= e($name) ?></strong><small><?= $song?e($row['song_name']?:$row['activity_title']):($difficulty?e(ucfirst($difficulty)):'Difficulty not recorded') ?></small><time><?= e($row['created_at']) ?></time></div></div>
            <div class="history-game-grade"><span class="round-grade"><?= e($grade) ?></span></div>
            <div class="history-game-stat"><small>Score</small><strong><?= $points===null?'—':number_format((int)$points) ?></strong></div>
            <div class="history-game-stat"><small>Max combo</small><strong><?= $row['combo']===null?'—':(int)$row['combo'].'×' ?></strong></div>
            <div class="history-game-stat"><small>Time</small><strong><?= $row['duration_seconds']===null?'—':sprintf('%02d:%02d',intdiv((int)$row['duration_seconds'],60),(int)$row['duration_seconds']%60) ?></strong></div>
            <div class="history-game-stat history-game-tokens"><small>Tokens earned</small><strong><?= $row['tokens']===null?'—':'+'.max(0,(int)$row['tokens']) ?></strong></div>
        </article>
        <?php endforeach; ?>
    </div>
    <p class="history-note">Tokens are read from your reward ledger. A dash indicates missing or invalid information in an older session. Unrecognizable game records are skipped without deleting them.</p>
    <div class="history-pagination">
        <?php if($page>1): ?><a class="btn secondary" href="<?= e(url_path('game-history.php?'.http_build_query(['game'=>$filter,'page'=>$page-1]))) ?>">Previous</a><?php endif; ?>
        <span>Page <?= $page ?></span>
        <?php if($hasMore): ?><a class="btn secondary" href="<?= e(url_path('game-history.php?'.http_build_query(['game'=>$filter,'page'=>$page+1]))) ?>">Next</a><?php endif; ?>
    </div>
    <?php endif; ?>
</section>
<?php include __DIR__.'/includes/footer.php'; ?>
 OR JSON_VALUE(a.attribute,'$.summary_json.raw_score') REGEXP '^[0-9]+([.][0-9]+)?
    $params=[$uid];
    if($filter==='song_rhythm')$where.=" AND a.activity_type='PIANO_PLAY'";
    elseif($filter!==''){$where.=" AND a.activity_type='GAME' AND JSON_VALUE(a.attribute,'$.game_key')=?";$params[]=$filter;}
    $offset=($page-1)*$limit;
    $query=db()->prepare("SELECT a.activity_type,a.activity_title,a.created_at,
        JSON_VALUE(a.attribute,'$.game_key') AS game_key,
        JSON_VALUE(a.attribute,'$.summary_json.difficulty') AS difficulty,
        JSON_VALUE(a.attribute,'$.score') AS score,
        JSON_VALUE(a.attribute,'$.accuracy') AS accuracy,
        JSON_VALUE(a.attribute,'$.duration_seconds') AS duration_seconds,
        JSON_VALUE(a.attribute,'$.summary_json.raw_score') AS raw_score,
        JSON_VALUE(a.attribute,'$.summary_json.rank') AS song_rank,
        JSON_VALUE(a.attribute,'$.summary_json.song') AS song_name,
        COALESCE(JSON_VALUE(a.attribute,'$.summary_json.max_combo'),JSON_VALUE(a.attribute,'$.summary_json.best_streak')) AS combo,
        CASE WHEN JSON_VALUE(a.attribute,'$.client_session_id') IS NULL OR JSON_VALUE(a.attribute,'$.client_session_id')='' THEN NULL
             ELSE COALESCE(t.amount,0) END AS tokens
        FROM user_activity_log a
        LEFT JOIN performance_session ps ON a.activity_type='PIANO_PLAY' AND ps.user_id=a.user_id AND ps.session_id=JSON_VALUE(a.attribute,'$.related_session_id')
        LEFT JOIN studio_token_ledger t ON t.user_id=a.user_id AND t.event_key=CASE
          WHEN a.activity_type='GAME' THEN CONCAT('game:',JSON_VALUE(a.attribute,'$.game_key'),':',JSON_VALUE(a.attribute,'$.client_session_id'))
          WHEN a.activity_type='PIANO_PLAY' THEN CONCAT('song:',ps.midi_id,':',JSON_VALUE(a.attribute,'$.client_session_id')) END
        WHERE $where ORDER BY a.created_at DESC LIMIT ".($limit+1)." OFFSET ".$offset);
    $query->execute($params);$rows=$query->fetchAll(PDO::FETCH_ASSOC);
    $hasMore=count($rows)>$limit;if($hasMore)array_pop($rows);
} catch(Throwable $e){$error=true;}
include __DIR__.'/includes/header.php';
?>
<section class="studio-history-page">
    <header class="studio-page-hero">
        <div class="studio-hero-main">
            <div class="studio-hero-copy"><p class="eyebrow">Your activity</p><h1 class="section-title">Game History</h1><p class="studio-hero-meta">Review completed rounds and Music Tokens earned.</p></div>
            <div class="studio-hero-actions"><a class="btn secondary" href="<?= e(url_path('game.php')) ?>"><?= psm_icon('game') ?> Games</a><a class="btn primary" href="<?= e(url_path('shop.php')) ?>"><?= psm_icon('shop') ?> <?= (int)$studio['tokens'] ?> tokens</a></div>
        </div>
    </header>
    <nav class="history-game-filters" aria-label="Filter game history">
        <?php foreach([''=>'All games']+$games as $key=>$label): ?>
            <a class="<?= $filter===$key?'active':'' ?>" <?= $filter===$key?'aria-current="page"':'' ?> href="<?= e(url_path('game-history.php'.($key!==''?'?game='.rawurlencode($key):''))) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if($error): ?><p class="empty-state-block">History is currently unavailable. Check that the Studio progression database is installed.</p>
    <?php elseif(!$rows): ?><div class="empty-state-block"><h2>No completed games yet</h2><p>Finish a game to see your results here.</p><a class="btn primary" href="<?= e(url_path('game.php')) ?>">Play a game</a></div>
    <?php else: ?>
    <div class="history-results">
        <?php foreach($rows as $row):
            $song=$row['activity_type']==='PIANO_PLAY';
            $key=$song?'song_rhythm':$row['game_key'];
            $name=$games[$key]??'Game';
            $difficulty=studio_game_difficulty($row['difficulty']);
            $grade=$song?($row['song_rank']?:studio_game_grade($row['score'])):studio_game_grade($row['accuracy']);
            $points=$song?$row['raw_score']:$row['score'];
            $icon=['song_rhythm'=>'piano','recognition'=>'music','identify'=>'keyboard','car_race'=>'car'][$key]??'game';
        ?>
        <article class="history-result">
            <div class="history-game-name"><span class="history-game-icon"><?= psm_icon($icon) ?></span><div><strong><?= e($name) ?></strong><small><?= $song?e($row['song_name']?:$row['activity_title']):($difficulty?e(ucfirst($difficulty)):'Difficulty not recorded') ?></small><time><?= e($row['created_at']) ?></time></div></div>
            <div class="history-game-grade"><span class="round-grade"><?= e($grade) ?></span></div>
            <div class="history-game-stat"><small>Score</small><strong><?= $points===null?'—':number_format((int)$points) ?></strong></div>
            <div class="history-game-stat"><small>Max combo</small><strong><?= $row['combo']===null?'—':(int)$row['combo'].'×' ?></strong></div>
            <div class="history-game-stat"><small>Time</small><strong><?= $row['duration_seconds']===null?'—':gmdate('i:s',max(0,(int)$row['duration_seconds'])) ?></strong></div>
            <div class="history-game-stat history-game-tokens"><small>Tokens earned</small><strong><?= $row['tokens']===null?'—':'+'.max(0,(int)$row['tokens']) ?></strong></div>
        </article>
        <?php endforeach; ?>
    </div>
    <p class="history-note">Tokens are read from your reward ledger. A dash indicates information that was not recorded for an older session.</p>
    <div class="history-pagination">
        <?php if($page>1): ?><a class="btn secondary" href="<?= e(url_path('game-history.php?'.http_build_query(['game'=>$filter,'page'=>$page-1]))) ?>">Previous</a><?php endif; ?>
        <span>Page <?= $page ?></span>
        <?php if($hasMore): ?><a class="btn secondary" href="<?= e(url_path('game-history.php?'.http_build_query(['game'=>$filter,'page'=>$page+1]))) ?>">Next</a><?php endif; ?>
    </div>
    <?php endif; ?>
</section>
<?php include __DIR__.'/includes/footer.php'; ?>
)";
    $params=[$uid];
    if($filter==='song_rhythm')$where.=" AND a.activity_type='PIANO_PLAY'";
    elseif($filter!==''){$where.=" AND a.activity_type='GAME' AND JSON_VALUE(a.attribute,'$.game_key')=?";$params[]=$filter;}
    $offset=($page-1)*$limit;
    $query=db()->prepare("SELECT a.activity_type,a.activity_title,a.created_at,
        JSON_VALUE(a.attribute,'$.game_key') AS game_key,
        JSON_VALUE(a.attribute,'$.summary_json.difficulty') AS difficulty,
        JSON_VALUE(a.attribute,'$.score') AS score,
        JSON_VALUE(a.attribute,'$.accuracy') AS accuracy,
        JSON_VALUE(a.attribute,'$.duration_seconds') AS duration_seconds,
        JSON_VALUE(a.attribute,'$.summary_json.raw_score') AS raw_score,
        JSON_VALUE(a.attribute,'$.summary_json.rank') AS song_rank,
        JSON_VALUE(a.attribute,'$.summary_json.song') AS song_name,
        COALESCE(JSON_VALUE(a.attribute,'$.summary_json.max_combo'),JSON_VALUE(a.attribute,'$.summary_json.best_streak')) AS combo,
        CASE WHEN JSON_VALUE(a.attribute,'$.client_session_id') IS NULL OR JSON_VALUE(a.attribute,'$.client_session_id')='' THEN NULL
             ELSE COALESCE(t.amount,0) END AS tokens
        FROM user_activity_log a
        LEFT JOIN performance_session ps ON a.activity_type='PIANO_PLAY' AND ps.user_id=a.user_id AND ps.session_id=JSON_VALUE(a.attribute,'$.related_session_id')
        LEFT JOIN studio_token_ledger t ON t.user_id=a.user_id AND t.event_key=CASE
          WHEN a.activity_type='GAME' THEN CONCAT('game:',JSON_VALUE(a.attribute,'$.game_key'),':',JSON_VALUE(a.attribute,'$.client_session_id'))
          WHEN a.activity_type='PIANO_PLAY' THEN CONCAT('song:',ps.midi_id,':',JSON_VALUE(a.attribute,'$.client_session_id')) END
        WHERE $where ORDER BY a.created_at DESC LIMIT ".($limit+1)." OFFSET ".$offset);
    $query->execute($params);$rows=$query->fetchAll(PDO::FETCH_ASSOC);
    $hasMore=count($rows)>$limit;if($hasMore)array_pop($rows);
} catch(Throwable $e){$error=true;}
include __DIR__.'/includes/header.php';
?>
<section class="studio-history-page">
    <header class="studio-page-hero">
        <div class="studio-hero-main">
            <div class="studio-hero-copy"><p class="eyebrow">Your activity</p><h1 class="section-title">Game History</h1><p class="studio-hero-meta">Review completed rounds and Music Tokens earned.</p></div>
            <div class="studio-hero-actions"><a class="btn secondary" href="<?= e(url_path('game.php')) ?>"><?= psm_icon('game') ?> Games</a><a class="btn primary" href="<?= e(url_path('shop.php')) ?>"><?= psm_icon('shop') ?> <?= (int)$studio['tokens'] ?> tokens</a></div>
        </div>
    </header>
    <nav class="history-game-filters" aria-label="Filter game history">
        <?php foreach([''=>'All games']+$games as $key=>$label): ?>
            <a class="<?= $filter===$key?'active':'' ?>" <?= $filter===$key?'aria-current="page"':'' ?> href="<?= e(url_path('game-history.php'.($key!==''?'?game='.rawurlencode($key):''))) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if($error): ?><p class="empty-state-block">History is currently unavailable. Check that the Studio progression database is installed.</p>
    <?php elseif(!$rows): ?><div class="empty-state-block"><h2>No completed games yet</h2><p>Finish a game to see your results here.</p><a class="btn primary" href="<?= e(url_path('game.php')) ?>">Play a game</a></div>
    <?php else: ?>
    <div class="history-results">
        <?php foreach($rows as $row):
            $song=$row['activity_type']==='PIANO_PLAY';
            $key=$song?'song_rhythm':$row['game_key'];
            $name=$games[$key]??'Game';
            $difficulty=studio_game_difficulty($row['difficulty']);
            $grade=$song?($row['song_rank']?:studio_game_grade($row['score'])):studio_game_grade($row['accuracy']);
            $points=$song?$row['raw_score']:$row['score'];
            $icon=['song_rhythm'=>'piano','recognition'=>'music','identify'=>'keyboard','car_race'=>'car'][$key]??'game';
        ?>
        <article class="history-result">
            <div class="history-game-name"><span class="history-game-icon"><?= psm_icon($icon) ?></span><div><strong><?= e($name) ?></strong><small><?= $song?e($row['song_name']?:$row['activity_title']):($difficulty?e(ucfirst($difficulty)):'Difficulty not recorded') ?></small><time><?= e($row['created_at']) ?></time></div></div>
            <div class="history-game-grade"><span class="round-grade"><?= e($grade) ?></span></div>
            <div class="history-game-stat"><small>Score</small><strong><?= $points===null?'—':number_format((int)$points) ?></strong></div>
            <div class="history-game-stat"><small>Max combo</small><strong><?= $row['combo']===null?'—':(int)$row['combo'].'×' ?></strong></div>
            <div class="history-game-stat"><small>Time</small><strong><?= $row['duration_seconds']===null?'—':gmdate('i:s',max(0,(int)$row['duration_seconds'])) ?></strong></div>
            <div class="history-game-stat history-game-tokens"><small>Tokens earned</small><strong><?= $row['tokens']===null?'—':'+'.max(0,(int)$row['tokens']) ?></strong></div>
        </article>
        <?php endforeach; ?>
    </div>
    <p class="history-note">Tokens are read from your reward ledger. A dash indicates information that was not recorded for an older session.</p>
    <div class="history-pagination">
        <?php if($page>1): ?><a class="btn secondary" href="<?= e(url_path('game-history.php?'.http_build_query(['game'=>$filter,'page'=>$page-1]))) ?>">Previous</a><?php endif; ?>
        <span>Page <?= $page ?></span>
        <?php if($hasMore): ?><a class="btn secondary" href="<?= e(url_path('game-history.php?'.http_build_query(['game'=>$filter,'page'=>$page+1]))) ?>">Next</a><?php endif; ?>
    </div>
    <?php endif; ?>
</section>
<?php include __DIR__.'/includes/footer.php'; ?>
