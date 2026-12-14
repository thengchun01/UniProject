<?php
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/game-results.php';
if (!current_user()) redirect_to('account.php');
$uid=StudioProgress::uid();
$games=['recognition'=>['Note Recognition','staff'],'identify'=>['Key and Note','keyboard'],'car_race'=>['Car Race','car']];
$levels=['easy'=>'Easy','medium'=>'Medium','hard'=>'Hard'];
$game=is_string($_GET['game']??null)?$_GET['game']:'';
if(!isset($games[$game])&&$game!=='song_rhythm')$game='';
$level=is_string($_GET['difficulty']??null)?$_GET['difficulty']:'';
if(!isset($levels[$level]))$level='';
$full=isset($games[$game])&&$level!=='';
$songMode=$game==='song_rhythm';
$perPageChoice=strtolower(trim((string)($_GET['per_page']??'10')));
if(!in_array($perPageChoice,['5','10','all'],true))$perPageChoice='10';
$limit=$perPageChoice==='all'?null:(int)$perPageChoice;
$page=$limit===null?1:max(1,min(10000,(int)($_GET['page']??1)));
$offset=$limit===null?0:($page-1)*$limit;
$boards=[];$error=false;$more=false;$resultTotal=0;
$pieceId=max(0,(int)($_GET['piece_id']??0));
$trackKey=is_string($_GET['tracks']??null)?$_GET['tracks']:'';
$search=trim(is_string($_GET['q']??null)?$_GET['q']:'');
$search=mb_substr($search,0,100);
$pieces=[];$piece=null;$trackOptions=[];$songRows=[];$catalogMore=false;
function ranking_url(array $params=[]): string {
    return url_path('rankings.php'.($params?'?'.http_build_query($params):''));
}
function ranking_track_label(string $key): string {
    return 'Track'.(str_contains($key,',')?'s ':' ').implode(', ',array_map(static fn($v)=>(int)$v+1,explode(',',$key)));
}

function ranking_pagination_controls(array $params,string $choice,int $page,?int $limit,int $total,bool $more,string $placement='bottom'): void {
    $start=$total?($page-1)*($limit??$total)+1:0;
    $end=$total?min($total,$limit===null?$total:($page*$limit)):0;
    $pages=$limit===null?1:max(1,(int)ceil($total/$limit));
    $paramsWithSize=$params+['per_page'=>$choice];
    ?>
    <div class="history-pagination<?= $placement==='top'?' psm-pagination-top':'' ?>" role="navigation" aria-label="<?= e('Ranking pages, '.$placement) ?>">
        <span class="history-page-count">Showing <?= $start ?>–<?= $end ?> of <?= $total ?> results</span>
        <form class="history-page-size-form" method="get" action="<?= e(url_path('rankings.php')) ?>">
            <?php foreach($params as $name=>$value): ?><input type="hidden" name="<?= e((string)$name) ?>" value="<?= e((string)$value) ?>"><?php endforeach; ?>
            <label for="ranking-per-page-<?= e($placement) ?>">Show</label>
            <select id="ranking-per-page-<?= e($placement) ?>" name="per_page" onchange="this.form.submit()">
                <option value="5" <?= $choice==='5'?'selected':'' ?>>5</option>
                <option value="10" <?= $choice==='10'?'selected':'' ?>>10</option>
                <option value="all" <?= $choice==='all'?'selected':'' ?>>All</option>
            </select>
        </form>
        <?php if($limit!==null&&$pages>1): ?>
            <?php if($page>1): ?><a class="btn secondary" href="<?= e(ranking_url($paramsWithSize+['page'=>$page-1])) ?>">Previous</a><?php endif; ?>
            <span>Page <?= $page ?> of <?= $pages ?></span>
            <?php if($more): ?><a class="btn secondary" href="<?= e(ranking_url($paramsWithSize+['page'=>$page+1])) ?>">Next</a><?php endif; ?>
        <?php endif; ?>
    </div>
    <?php
}
try {
    $db=db();
    if(!$songMode) {
        // One best attempt per player, game and difficulty; never mix difficulty levels.
        $where="a.activity_type='GAME' AND JSON_VALID(a.attribute)
            AND JSON_VALUE(a.attribute,'$.game_key') IN ('recognition','identify','car_race')
            AND JSON_VALUE(a.attribute,'$.summary_json.difficulty') IN ('easy','medium','hard')
            AND JSON_VALUE(a.attribute,'$.score') IS NOT NULL
            AND JSON_VALUE(a.attribute,'$.accuracy') IS NOT NULL";
        $params=[];
        if(isset($games[$game])){$where.=" AND JSON_VALUE(a.attribute,'$.game_key')=?";$params[]=$game;}
        if($full){$where.=" AND JSON_VALUE(a.attribute,'$.summary_json.difficulty')=?";$params[]=$level;}
        $rankLimitClause=$full?($limit===null?'':' AND display_row<='.($offset+$limit+1)):' AND display_row<=5';
        $sql="WITH attempts AS (
            SELECT a.activity_id,a.user_id,u.username,
                JSON_VALUE(a.attribute,'$.game_key') AS game_key,
                JSON_VALUE(a.attribute,'$.summary_json.difficulty') AS difficulty,
                CAST(JSON_VALUE(a.attribute,'$.score') AS SIGNED) AS points,
                CAST(JSON_VALUE(a.attribute,'$.accuracy') AS DECIMAL(6,2)) AS grade_score
            FROM user_activity_log a JOIN users u ON u.user_id=a.user_id WHERE $where
        ), personal AS (
            SELECT attempts.*,ROW_NUMBER() OVER(PARTITION BY game_key,difficulty,user_id ORDER BY points DESC,grade_score DESC,activity_id ASC) AS personal_row FROM attempts
        ), ranked AS (
            SELECT personal.*,RANK() OVER(PARTITION BY game_key,difficulty ORDER BY points DESC,grade_score DESC) AS place,
                ROW_NUMBER() OVER(PARTITION BY game_key,difficulty ORDER BY points DESC,grade_score DESC,user_id ASC) AS display_row,
                COUNT(*) OVER(PARTITION BY game_key,difficulty) AS total_rows
            FROM personal WHERE personal_row=1
        )
        SELECT * FROM ranked WHERE display_row>".($full?$offset:0).$rankLimitClause." ORDER BY game_key,difficulty,display_row";
        $q=$db->prepare($sql);$q->execute($params);
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$boards[$row['game_key']][$row['difficulty']][]=$row;
        if($full){
            $resultTotal=(int)($boards[$game][$level][0]['total_rows']??0);
            if($limit!==null&&count($boards[$game][$level]??[])>$limit){array_pop($boards[$game][$level]);$more=true;}
        }
    } else {
        // Only shared library versions appear in public rankings.
        $q=$db->prepare("SELECT m.midi_id,m.file_name,m.difficulty,s.song_name FROM midi_file m JOIN song s ON s.song_id=m.song_id
            WHERE (m.file_path IS NOT NULL AND m.file_path<>'' OR m.notes IS NOT NULL AND m.notes<>'')
            AND (s.song_name LIKE ? OR m.file_name LIKE ?) ORDER BY LOWER(s.song_name),CASE LOWER(TRIM(m.difficulty)) WHEN 'easy' THEN 1 WHEN 'beginner' THEN 1 WHEN 'medium' THEN 2 WHEN 'intermediate' THEN 2 WHEN 'hard' THEN 3 WHEN 'advanced' THEN 3 ELSE 4 END,LOWER(m.file_name),m.midi_id LIMIT 51");
        $like='%'.$search.'%';$q->execute([$like,$like]);$pieces=$q->fetchAll(PDO::FETCH_ASSOC);
        $catalogMore=count($pieces)>50;if($catalogMore)array_pop($pieces);
        if($pieceId){
            $q=$db->prepare("SELECT m.midi_id,m.file_name,m.difficulty,s.song_name FROM midi_file m JOIN song s ON s.song_id=m.song_id WHERE m.midi_id=?");
            $q->execute([$pieceId]);$piece=$q->fetch(PDO::FETCH_ASSOC)?:null;
        }
        if($piece){
            $where="a.activity_type='PIANO_PLAY' AND JSON_VALID(a.attribute) AND ps.midi_id=?
                AND JSON_VALUE(a.attribute,'$.summary_json.scoring_version')='grades-v1'
                AND JSON_VALUE(a.attribute,'$.summary_json.ranked_tracks') IS NOT NULL
                AND JSON_VALUE(a.attribute,'$.summary_json.ranked_tracks')<>''
                AND JSON_VALUE(a.attribute,'$.summary_json.raw_score') IS NOT NULL
                AND JSON_VALUE(a.attribute,'$.score') IS NOT NULL";
            $join="FROM user_activity_log a JOIN performance_session ps ON ps.user_id=a.user_id AND ps.session_id=JSON_VALUE(a.attribute,'$.related_session_id')
                JOIN users u ON u.user_id=a.user_id";
            $q=$db->prepare("SELECT JSON_VALUE(a.attribute,'$.summary_json.ranked_tracks') AS tracks,COUNT(DISTINCT a.user_id) AS players $join WHERE $where GROUP BY tracks ORDER BY players DESC,tracks");
            $q->execute([$pieceId]);$trackOptions=$q->fetchAll(PDO::FETCH_ASSOC);
            if(!preg_match('/^[0-9]+(?:,[0-9]+)*$/D',$trackKey) || strlen($trackKey)>512)$trackKey=$trackOptions[0]['tracks']??'';
            if($trackKey!==''){
                $songLimitClause=$limit===null?'':' AND display_row<='.($offset+$limit+1);
                $q=$db->prepare("WITH attempts AS (
                    SELECT a.activity_id,a.user_id,u.username,
                        CAST(JSON_VALUE(a.attribute,'$.summary_json.raw_score') AS SIGNED) AS points,
                        CAST(JSON_VALUE(a.attribute,'$.score') AS DECIMAL(6,2)) AS grade_score
                    $join WHERE $where AND JSON_VALUE(a.attribute,'$.summary_json.ranked_tracks')=?
                ), personal AS (
                    SELECT attempts.*,ROW_NUMBER() OVER(PARTITION BY user_id ORDER BY points DESC,grade_score DESC,activity_id ASC) AS personal_row FROM attempts
                ), ranked AS (
                    SELECT personal.*,RANK() OVER(ORDER BY points DESC,grade_score DESC) AS place,
                    ROW_NUMBER() OVER(ORDER BY points DESC,grade_score DESC,user_id ASC) AS display_row,
                    COUNT(*) OVER() AS total_rows FROM personal WHERE personal_row=1
                ) SELECT * FROM ranked WHERE display_row>$offset".$songLimitClause." ORDER BY display_row");
                $q->execute([$pieceId,$trackKey]);$songRows=$q->fetchAll(PDO::FETCH_ASSOC);
                $resultTotal=(int)($songRows[0]['total_rows']??0);
                if($limit!==null&&count($songRows)>$limit){array_pop($songRows);$more=true;}
            }
        }
    }
} catch(Throwable $e){$error=true;}
function ranking_rows(array $rows,int $uid): void { ?>
    <div class="ranking-table-wrap"><table class="ranking-table">
        <thead><tr><th>Rank</th><th>Player</th><th>Grade</th><th>Score</th></tr></thead>
        <tbody><?php if(!$rows): ?><tr><td colspan="4" class="ranking-empty">No ranked results yet.</td></tr>
        <?php else: foreach($rows as $row): $mine=(int)$row['user_id']===$uid; ?>
            <tr class="<?= $mine?'ranking-mine':'' ?>"><td><span class="ranking-place" data-place="<?= (int)$row['place'] ?>">#<?= (int)$row['place'] ?></span></td><td><?= e($row['username']) ?><?= $mine?' <small class="ranking-you">You</small>':'' ?></td><td><span class="ranking-grade"><?= e(studio_game_grade($row['grade_score'])) ?></span></td><td class="ranking-points"><?= number_format((int)$row['points']) ?></td></tr>
        <?php endforeach; endif; ?></tbody>
    </table></div>
<?php }
include __DIR__.'/includes/header.php';
?>
<section class="studio-rankings-page">
    <header class="studio-page-hero"><div class="studio-hero-main">
        <div class="studio-hero-copy"><p class="eyebrow">Global leaderboards</p><h1 class="section-title"><?= psm_icon('star') ?> Rankings</h1><p class="studio-hero-meta">Compete with other players. One personal best per leaderboard.</p></div>
        <div class="studio-hero-actions"><a class="btn secondary" href="<?= e(url_path('game.php')) ?>"><?= psm_icon('game') ?> Games</a><a class="btn secondary" href="<?= e(url_path('game-history.php')) ?>"><?= psm_icon('history') ?> My History</a></div>
    </div></header>
    <nav class="history-game-filters" aria-label="Choose leaderboard">
        <?php foreach([''=>'All mini-games','recognition'=>'Note Recognition','identify'=>'Key and Note','car_race'=>'Car Race','song_rhythm'=>'Song Rhythm'] as $key=>$label): ?>
            <a class="<?= $game===$key?'active':'' ?>" <?= $game===$key?'aria-current="page"':'' ?> href="<?= e(ranking_url($key?['game'=>$key,'per_page'=>$perPageChoice]:['per_page'=>$perPageChoice])) ?>"><?= e($label) ?></a>
        <?php endforeach; ?>
    </nav>
    <?php if($error): ?><p class="empty-state-block">Rankings are currently unavailable. Please try again.</p>
    <?php elseif($songMode): ?>
        <div class="ranking-song-split" id="ranking-song-split">
        <section class="ranking-song-picker">
            <h2>Song Rhythm</h2><p>Choose a shared song version, then a track combination. Scores are compared only within the same arrangement and selection.</p>
            <form method="get" class="ranking-search"><input type="hidden" name="game" value="song_rhythm"><input type="hidden" name="per_page" value="<?= e($perPageChoice) ?>"><label for="ranking-song-search">Search songs or versions</label><input id="ranking-song-search" type="search" name="q" value="<?= e($search) ?>" placeholder="Search the song collection"><button class="btn secondary" type="submit"><?= psm_icon('search') ?> Search</button></form>
            <?php if($pieces): ?>
                <div class="ranking-song-list" id="ranking-song-list">
                    <?php foreach($pieces as $p): ?><a class="ranking-song-option<?= (int)$p['midi_id']===$pieceId?' active':'' ?>" href="<?= e(ranking_url(['game'=>'song_rhythm','piece_id'=>(int)$p['midi_id'],'q'=>$search,'per_page'=>$perPageChoice])) ?>"><span><?= e($p['song_name']) ?><small><?= e($p['file_name']) ?></small></span><span class="diff-badge"><?= e($p['difficulty']?:'Standard') ?></span><span class="ranking-song-open">View <?= psm_icon('external') ?></span></a><?php endforeach; ?>
                </div>
                <?php if($catalogMore): ?><p class="history-note">Showing the first 50 matching versions. Refine your search to find another version.</p><?php endif; ?>
            <?php else: ?><p class="ranking-empty">No matching song versions.</p><?php endif; ?>
        </section>
        <div class="ranking-song-detail" id="ranking-song-detail" aria-live="polite">
        <?php if($piece): ?>
            <section class="ranking-board ranking-song-board">
                <div class="ranking-board-head"><div><p class="eyebrow">Selected version</p><h2><?= e($piece['song_name']) ?></h2><p><?= e($piece['file_name']) ?> · <?= e($piece['difficulty']?:'Standard') ?></p></div><a class="btn secondary" href="<?= e(ranking_url(['game'=>'song_rhythm','q'=>$search,'per_page'=>$perPageChoice])) ?>" data-ranking-clear>Clear</a></div>
                <?php if($trackOptions||$trackKey!==''): ?>
                    <form method="get" class="ranking-track-form"><input type="hidden" name="game" value="song_rhythm"><input type="hidden" name="piece_id" value="<?= $pieceId ?>"><input type="hidden" name="q" value="<?= e($search) ?>"><input type="hidden" name="per_page" value="<?= e($perPageChoice) ?>"><label for="ranking-tracks">Track combination</label><select id="ranking-tracks" name="tracks"><?php if($trackKey!==''&&!in_array($trackKey,array_column($trackOptions,'tracks'),true)): ?><option value="<?= e($trackKey) ?>"><?= e(ranking_track_label($trackKey)) ?> · 0 players</option><?php endif; ?><?php foreach($trackOptions as $t): ?><option value="<?= e($t['tracks']) ?>" <?= $trackKey===$t['tracks']?'selected':'' ?>><?= e(ranking_track_label($t['tracks'])) ?> · <?= (int)$t['players'] ?> players</option><?php endforeach; ?></select><button class="btn secondary" type="submit">View rankings</button></form>
                    <?php if($trackKey!==''): ranking_pagination_controls(['game'=>'song_rhythm','piece_id'=>$pieceId,'tracks'=>$trackKey,'q'=>$search],$perPageChoice,$page,$limit,$resultTotal,$more,'top'); endif; ?>
                    <?php ranking_rows($songRows,$uid); ?>
                <?php else: ?><p class="ranking-empty">No comparable scores yet. Complete this version to enter its leaderboard.</p><?php endif; ?>
                <p class="history-note">Older sessions without saved track selections and private MIDI uploads remain in personal History, not the public rankings.</p>
            </section>
            <?php if($trackKey!==''): $params=['game'=>'song_rhythm','piece_id'=>$pieceId,'tracks'=>$trackKey,'q'=>$search]; ?>
            <?php ranking_pagination_controls($params,$perPageChoice,$page,$limit,$resultTotal,$more); ?>
            <?php endif; ?>
        <?php else: ?>
            <section class="ranking-board ranking-empty-detail"><div class="ranking-board-head"><h2>Song leaderboard</h2></div><p class="ranking-empty">Select a song version from the list to view its rankings here.</p></section>
        <?php endif; ?>
        </div>
        </div>
        <script>
        (() => {
            const split=document.getElementById('ranking-song-split'), detail=document.getElementById('ranking-song-detail');
            if(!split||!detail)return;
            let sequence=0;
            async function open(url) {
                const request=++sequence;
                detail.setAttribute('aria-busy','true');
                try {
                    const response=await fetch(url,{credentials:'same-origin'});
                    if(!response.ok)throw Error('Unable to load ranking');
                    const doc=new DOMParser().parseFromString(await response.text(),'text/html');
                    const next=doc.getElementById('ranking-song-detail');
                    if(request!==sequence)return;
                    if(!next)throw Error('Ranking unavailable');
                    detail.replaceChildren(...Array.from(next.childNodes));
                    const selected=new URL(url,location.href).searchParams.get('piece_id');
                    split.querySelectorAll('.ranking-song-option').forEach(a=>{
                        const active=new URL(a.href).searchParams.get('piece_id')===selected;
                        a.classList.toggle('active',active);
                        if(active)a.setAttribute('aria-current','true');else a.removeAttribute('aria-current');
                    });
                    history.replaceState(null,'',url);
                    if(matchMedia('(max-width: 800px)').matches)detail.scrollIntoView({block:'start',behavior:'smooth'});
                }catch(error){if(request===sequence)location.assign(url);}
                finally{if(request===sequence)detail.removeAttribute('aria-busy');}
            }
            split.addEventListener('click',event=>{
                const a=event.target.closest('a');
                if(!a||(!a.matches('.ranking-song-option,[data-ranking-clear]')&&!a.closest('#ranking-song-detail .history-pagination'))||event.ctrlKey||event.metaKey||event.shiftKey||event.altKey)return;
                event.preventDefault();open(a.href);
            });
            split.addEventListener('submit',event=>{
                if(!event.target.matches('.ranking-track-form'))return;
                event.preventDefault();const url=new URL(location.pathname,location.href);url.search=new URLSearchParams(new FormData(event.target)).toString();open(url.href);
            });
        })();
        </script>
    <?php elseif($full): ?>
        <section class="ranking-board">
            <div class="ranking-board-head"><div><p class="eyebrow"><?= e($levels[$level]) ?></p><h2><?= psm_icon($games[$game][1]) ?> <?= e($games[$game][0]) ?></h2></div><a class="btn secondary" href="<?= e(ranking_url(['game'=>$game,'per_page'=>$perPageChoice])) ?>">All difficulties</a></div>
            <?php ranking_pagination_controls(['game'=>$game,'difficulty'=>$level],$perPageChoice,$page,$limit,$resultTotal,$more,'top'); ?>
            <?php ranking_rows($boards[$game][$level]??[],$uid); ?>
        </section>
    <?php else: ?>
        <?php foreach($games as $key=>[$label,$icon]): if($game!==''&&$game!==$key)continue; ?>
        <section class="ranking-game-section">
            <h2><?= psm_icon($icon) ?> <?= e($label) ?></h2>
            <div class="ranking-difficulty-grid">
                <?php foreach($levels as $d=>$difficulty): ?>
                    <article class="ranking-board">
                        <div class="ranking-board-head"><h3><?= e($difficulty) ?></h3><small><?= ['easy'=>8,'medium'=>5,'hard'=>3][$d] ?>s / note</small></div>
                        <?php ranking_rows($boards[$key][$d]??[],$uid); ?>
                        <a class="ranking-view-all" href="<?= e(ranking_url(['game'=>$key,'difficulty'=>$d,'per_page'=>$perPageChoice])) ?>">View all rankings <?= psm_icon('external') ?></a>
                    </article>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endforeach; ?>
        <p class="history-note">Ranked by score, then grade score (accuracy for mini-games). Older rounds without a recorded difficulty are excluded.</p>
    <?php endif; ?>
    <?php if(!$error&&$full): ?>
        <?php ranking_pagination_controls(['game'=>$game,'difficulty'=>$level],$perPageChoice,$page,$limit,$resultTotal,$more); ?>
    <?php endif; ?>
</section>
<?php include __DIR__.'/includes/footer.php'; ?>
