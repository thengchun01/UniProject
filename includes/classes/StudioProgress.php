<?php
final class StudioProgress {
    const SONG_COST=20, GAME_COST=40, SECTION_REWARD=10;
    const GAMES=['recognition','identify','car_race'];
    public static function uid(): int { return (int)($_SESSION['user_id'] ?? 0); }
    public static function sections(PDO $db,int $uid): array {
        $q=$db->prepare('SELECT s.section_id,s.tutorial_id,COALESCE(MAX(p.is_completed),0) AS done FROM tutorial_section s JOIN tutorial_topic t ON t.tutorial_id=s.tutorial_id LEFT JOIN user_progress p ON p.section_id=s.section_id AND p.user_id=? GROUP BY s.section_id,s.tutorial_id,t.order_index,s.order_index ORDER BY t.order_index,s.tutorial_id,s.order_index,s.section_id');
        $q->execute([$uid]); return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    public static function percent(PDO $db,int $uid): int {
        $rows=self::sections($db,$uid); return count($rows)?(int)floor(100*count(array_filter($rows,fn($r)=>(int)$r['done']===1))/count($rows)):0;
    }
    public static function sectionAllowed(PDO $db,int $uid,int $sid): bool {
        $previous=true;
        foreach(self::sections($db,$uid) as $r){
            if((int)$r['section_id']===$sid) return $previous || (int)$r['done']===1;
            if(!(int)$r['done']) $previous=false;
        }
        return false;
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
    public static function songAllowed(PDO $db,int $uid,int $song): bool {
        if(!$uid||self::percent($db,$uid)<40)return false;
        $q=$db->prepare('SELECT song_name FROM song WHERE song_id=?');$q->execute([$song]);$name=$q->fetchColumn();
        return $name!==false && (strcasecmp(trim($name),'Mary Had a Little Lamb')===0||self::unlocked($db,$uid,'song',(string)$song));
    }
    public static function gameAllowed(PDO $db,int $uid,string $game): bool {
        global $classroomManager,$userManager;
        if(!$uid||!in_array($game,self::GAMES,true)||self::percent($db,$uid)<70)return false;
        if(isset($classroomManager,$userManager)&&$classroomManager->isGameDisabledForStudent($userManager->getUser($uid),$game))return false;
        return self::unlocked($db,$uid,'game',$game);
    }
    public static function pieceSong(PDO $db,int $piece): int {
        $q=$db->prepare('SELECT song_id FROM midi_file WHERE midi_id=?');$q->execute([$piece]);return (int)$q->fetchColumn();
    }
    public static function snapshot(): array {
        try { $uid=self::uid(); return ['percent'=>self::percent(db(),$uid),'tokens'=>self::balance(db(),$uid),'ready'=>true]; }
        catch(Throwable $e){return ['percent'=>0,'tokens'=>0,'ready'=>false];}
    }
}
