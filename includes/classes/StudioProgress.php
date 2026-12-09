<?php
final class StudioProgress {
    const RHYTHM_REWARD = 5;
    const MINI_GAME_REWARD = 2;
    const SECTION_REWARD = self::MINI_GAME_REWARD;
    const SONG_COST = 4 * self::RHYTHM_REWARD;
    const SLOT_COST = 5 * self::RHYTHM_REWARD;
    const GAME_COST = 40;
    const GAMES=['recognition','identify','car_race'];
    public static function uid(): int { return (int)($_SESSION['user_id'] ?? 0); }
    // Session-scoped preview: verify the active account and its current role.
    // Never create purchases or mark sections completed to simulate access.
    public static function adminPreview(int $uid): bool {
        if($uid<=0||$uid!==self::uid()||(int)($_SESSION['studio_admin_unlock_uid']??0)!==$uid)return false;
        $user=current_user();
        return $user && (int)$user['user_id']===$uid && in_array(normalize_role($user['role']??''),['ADMIN','TEACHER'],true);
    }
    public static function sections(PDO $db,int $uid): array {
        $q=$db->prepare('SELECT s.section_id,s.tutorial_id,COALESCE(MAX(p.is_completed),0) AS done FROM tutorial_section s JOIN tutorial_topic t ON t.tutorial_id=s.tutorial_id LEFT JOIN user_progress p ON p.section_id=s.section_id AND p.user_id=? GROUP BY s.section_id,s.tutorial_id,t.order_index,s.order_index ORDER BY t.order_index,s.tutorial_id,s.order_index,s.section_id');
        $q->execute([$uid]); return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function percent(PDO $db,int $uid): int {
        $rows=self::sections($db,$uid); return count($rows)?(int)floor(100*count(array_filter($rows,fn($r)=>(int)$r['done']===1))/count($rows)):0;
    }
    // Find the complete-topic boundary nearest the original target.
    // On an exact tie prefer the later boundary; no empty curriculum unlocks content.
    public static function milestones(PDO $db,int $uid): array {
        $preview=self::adminPreview($uid);
        $rows=self::sections($db,$uid);
        $topics=$db->query('SELECT tutorial_id,title,order_index FROM tutorial_topic ORDER BY order_index,tutorial_id')->fetchAll(PDO::FETCH_ASSOC);
        $counts=[];$done=[];
        foreach($rows as $r){$id=(int)$r['tutorial_id'];$counts[$id]=($counts[$id]??0)+1;$done[$id]=($done[$id]??0)+((int)$r['done']===1?1:0);}
        $total=count($rows);$boundaries=[];$cum=0;$complete=true;
        foreach($topics as $t){
            $id=(int)$t['tutorial_id'];$n=$counts[$id]??0;if(!$n)continue;
            $cum+=$n;$complete=$complete&&($done[$id]??0)===$n;
            $boundaries[]=['id'=>$id,'number'=>(int)$t['order_index'],'title'=>$t['title'],'sections'=>$cum,'percent'=>100*$cum/$total,'allowed'=>$uid>0&&($complete||$preview)];
        }
        $result=[];
        foreach(['song'=>40,'game'=>70,'midi'=>100] as $key=>$target){
            $best=null;$distance=INF;
            foreach($boundaries as $b){$d=abs($b['percent']-$target);if($d<=$distance){$best=$b;$distance=$d;}}
            $result[$key]=$best??['id'=>0,'number'=>0,'title'=>'Tutorial curriculum unavailable','sections'=>0,'percent'=>0,'allowed'=>false];
        }
        if($preview){foreach($result as &$gate)$gate['allowed']=true;unset($gate);}
        return $result;
    }
    public static function gateAllowed(PDO $db,int $uid,string $key): bool {
        return !empty(self::milestones($db,$uid)[$key]['allowed']);
    }
    public static function gateLabel(array $gate): string {
        return !empty($gate['id'])?'Lesson '.$gate['number'].' — '.$gate['title']:'the required tutorials';
    }
    public static function sectionAllowed(PDO $db,int $uid,int $sid): bool {
        $previous=true;$preview=self::adminPreview($uid);
        foreach(self::sections($db,$uid) as $r){
            if((int)$r['section_id']===$sid) return $preview || $previous || (int)$r['done']===1;
            if(!(int)$r['done']) $previous=false;
        }
        return false;
    }
    public static function slots(PDO $db,int $uid,string $type): int {
        $query = $db->prepare('SELECT COUNT(*) FROM studio_unlocks WHERE user_id=? AND item_type=?');
        $query->execute([$uid,$type]);
        return 2 + (int)$query->fetchColumn();
    }
    public static function balance(PDO $db,int $uid): int {
        if(!$uid)return 0;
        $q=$db->prepare('SELECT COALESCE(SUM(amount),0) FROM studio_token_ledger WHERE user_id=?');$q->execute([$uid]);return (int)$q->fetchColumn();
    }
    public static function reward(PDO $db,int $uid,string $key,int $amount): int {
        $q=$db->prepare('INSERT IGNORE INTO studio_token_ledger(user_id,event_key,amount) VALUES(?,?,?)');$q->execute([$uid,$key,$amount]);return $q->rowCount()?$amount:0;
    }
    public static function unlocked(PDO $db,int $uid,string $type,string $key): bool {
        $q=$db->prepare('SELECT 1 FROM studio_unlocks WHERE user_id=? AND item_type=? AND item_key=?');$q->execute([$uid,$type,$key]);return (bool)$q->fetchColumn();
    }
    public static function starterSong(PDO $db): ?array {
        // Prefer the introductory piece, falling back to the oldest playable song.
        static $starter = [];
        $key = spl_object_id($db);
        if (!array_key_exists($key, $starter)) {
            $row = $db->query("SELECT s.song_id, s.song_name FROM song s
                WHERE EXISTS (SELECT 1 FROM midi_file m WHERE m.song_id=s.song_id
                    AND (COALESCE(m.file_path,'')<>'' OR COALESCE(m.notes,'')<>''))
                ORDER BY (LOWER(TRIM(s.song_name))='mary had a little lamb') DESC, s.song_id
                LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            $starter[$key] = $row ?: null;
        }
        return $starter[$key];
    }
    public static function songAllowed(PDO $db,int $uid,int $song): bool {
        if ($song <= 0 || !$uid || !self::gateAllowed($db,$uid,'song')) return false;
        return self::adminPreview($uid) || $song === (int)(self::starterSong($db)['song_id'] ?? 0)
            || self::unlocked($db,$uid,'song',(string)$song);
    }
    public static function gameAllowed(PDO $db,int $uid,string $game): bool {
        global $classroomManager,$userManager;
        if(!$uid||!in_array($game,self::GAMES,true)||!self::gateAllowed($db,$uid,'game'))return false;
        if(isset($classroomManager,$userManager)&&$classroomManager->isGameDisabledForStudent($userManager->getUser($uid),$game))return false;
        return self::adminPreview($uid)||self::unlocked($db,$uid,'game',$game);
    }
    public static function pieceSong(PDO $db,int $piece): int {
        $q=$db->prepare('SELECT song_id FROM midi_file WHERE midi_id=?');$q->execute([$piece]);return (int)$q->fetchColumn();
    }
    public static function snapshot(): array {
        $uid=self::uid();$gates=[];$percent=0;
        try {$gates=self::milestones(db(),$uid);$percent=self::percent(db(),$uid);return ['percent'=>$percent,'tokens'=>self::balance(db(),$uid),'ready'=>true,'gates'=>$gates];}
        catch(Throwable $e){$fallback=['id'=>0,'number'=>0,'title'=>'Tutorial curriculum unavailable','allowed'=>false];return ['percent'=>$percent,'tokens'=>0,'ready'=>false,'gates'=>array_replace(['song'=>$fallback,'game'=>$fallback,'midi'=>$fallback],$gates)];}
    }
}
