<?php
// Shared authoring, visibility and validation. No custom lesson can modify core rewards.
final class CustomTutorials
{
    public static function ready(PDO $db): bool {
        try {
            $db->query('SELECT custom_tutorial_id,revision,blocks_json FROM custom_tutorials LIMIT 0');
            $db->query('SELECT revision FROM custom_tutorial_progress LIMIT 0');
            return true;
        } catch(Throwable $e){return false;}
    }
    public static function staff(array $user): bool {
        return in_array(normalize_role($user['role']??''),['ADMIN','TEACHER'],true);
    }
    public static function canEdit(array $user,array $lesson): bool {
        return normalize_role($user['role']??'')==='ADMIN'||(normalize_role($user['role']??'')==='TEACHER'&&(int)$lesson['owner_id']===(int)$user['user_id']);
    }
    public static function find(PDO $db,int $id,bool $lock=false): ?array {
        $q=$db->prepare('SELECT t.*,u.username AS author FROM custom_tutorials t JOIN users u ON u.user_id=t.owner_id WHERE t.custom_tutorial_id=?'.($lock?' FOR UPDATE':''));
        $q->execute([$id]);return $q->fetch(PDO::FETCH_ASSOC)?:null;
    }
    // Teacher-authored lessons are available to their current/future registered
    // students. An author or admin may preview drafts but cannot record completion.
    public static function canView(PDO $db,array $user,array $lesson): bool {
        if(self::canEdit($user,$lesson))return true;
        if($lesson['status']!=='PUBLISHED')return false;
        if($lesson['audience']==='ALL')return true;
        if(normalize_role($user['role']??'')!=='STUDENT')return false;
        $q=$db->prepare("SELECT 1 FROM lessons l JOIN lesson_enrollments e ON e.lesson_id=l.lesson_id WHERE l.teacher_id=? AND e.student_id=? AND l.lesson_date>=? AND l.status<>'CANCELLED' LIMIT 1");
        $q->execute([(int)$lesson['owner_id'],(int)$user['user_id'],date('Y-m-01')]);return (bool)$q->fetchColumn();
    }
    public static function library(PDO $db,array $user): array {
        $uid=(int)$user['user_id'];$role=normalize_role($user['role']??'');
        $sql="SELECT t.custom_tutorial_id,t.owner_id,t.title,t.description,t.audience,t.status,t.revision,t.updated_at,u.username AS author,
              CASE WHEN p.revision=t.revision THEN 1 ELSE 0 END AS completed
              FROM custom_tutorials t JOIN users u ON u.user_id=t.owner_id
              LEFT JOIN custom_tutorial_progress p ON p.custom_tutorial_id=t.custom_tutorial_id AND p.user_id=?
              WHERE ";
        $args=[$uid];
        if($role==='ADMIN')$sql.='1=1';
        elseif($role==='TEACHER'){$sql.="(t.owner_id=? OR (t.status='PUBLISHED' AND t.audience='ALL'))";$args[]=$uid;}
        elseif($role==='STUDENT'){
            $sql.="t.status='PUBLISHED' AND (t.audience='ALL' OR EXISTS(SELECT 1 FROM lessons l JOIN lesson_enrollments e ON e.lesson_id=l.lesson_id WHERE l.teacher_id=t.owner_id AND e.student_id=? AND l.lesson_date>=? AND l.status<>'CANCELLED'))";
            $args[]=$uid;$args[]=date('Y-m-01');
        }else $sql.='1=0';
        $q=$db->prepare($sql.' ORDER BY t.updated_at DESC,t.custom_tutorial_id DESC');$q->execute($args);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    private static function text($value,int $max,string $label,bool $required=false): string {
        if(!is_string($value))throw new RuntimeException('Invalid '.$label.'.');
        $value=trim($value);
        if(($required&&$value==='')||mb_strlen($value)>$max)throw new RuntimeException($label.' must be '.($required?'1–':'at most ').$max.' characters.');
        return $value;
    }
    // Syntax: C4/q D#4/8 R/q; duration defaults to quarter note.
    public static function notes(string $raw,bool $sheet): array {
        $parts=preg_split('/[\s,]+/u',trim($raw),-1,PREG_SPLIT_NO_EMPTY)?:[];
        if(count($parts)>64)throw new RuntimeException('Use at most 64 notes per widget.');
        $result=[];$base=['C'=>0,'D'=>2,'E'=>4,'F'=>5,'G'=>7,'A'=>9,'B'=>11];
        foreach($parts as $part){
            if($sheet&&preg_match('/^R(?:\/(w|h|q|8|16))?$/iD',$part,$m)){
                $result[]=['rest'=>true,'duration'=>strtolower($m[1]??'q')];continue;
            }
            if(!preg_match($sheet?'/^([A-G])(#|b)?([0-8])(?:\/(w|h|q|8|16))?$/iD':'/^([A-G])(#|b)?([0-8])$/iD',$part,$m))
                throw new RuntimeException('Invalid note: '.$part.'. Use C4, F#4 or Bb4'.($sheet?' with optional /q, /h, /8, /16 or /w.':'.'));
            $letter=strtoupper($m[1]);$acc=$m[2]??'';$acc=strtolower($acc);$octave=(int)$m[3];
            $midi=12*($octave+1)+$base[$letter]+($acc==='#'?1:($acc==='b'?-1:0));
            if($midi<21||$midi>108)throw new RuntimeException('Notes must be within A0–C8.');
            $result[]=['midi'=>$midi,'name'=>$letter.$acc.$octave,'duration'=>strtolower($m[4]??'q')];
        }
        return $result;
    }
    public static function validate(array $input,bool $publish): array {
        $title=self::text($input['title']??'',120,'Title',true);
        $description=self::text($input['description']??'',500,'Description');
        $json=$input['blocks']??'';
        if(!is_string($json)||strlen($json)>180000)throw new RuntimeException('Tutorial content is too large.');
        $blocks=json_decode($json,true,32,JSON_THROW_ON_ERROR);
        if(!is_array($blocks)||!array_is_list($blocks)||count($blocks)>40||($publish&&!$blocks))throw new RuntimeException('Use 1–40 widgets for a published tutorial (a draft may be empty).');
        $clean=[];
        foreach($blocks as $i=>$b){
            if(!is_array($b))throw new RuntimeException('Invalid widget.');
            $type=$b['type']??'';
            $name=self::text($b['title']??'',100,'Widget title');
            $item=['type'=>$type,'title'=>$name];
            if($type==='text'){
                $item['text']=self::text($b['text']??'',5000,'Text', $publish);
            }elseif($type==='sheet'){
                $item['notation']=self::text($b['notation']??'',900,'Music notation',$publish);
                $item['notes']=self::notes($item['notation'],true);
                $item['clef']=($b['clef']??'')==='bass'?'bass':'treble';
            }elseif($type==='piano'){
                $item['notation']=self::text($b['notation']??'',500,'Practice notes');
                $item['notes']=self::notes($item['notation'],false);
                $item['hint']=($b['hint']??false)===true;
                $item['labels']=($b['labels']??true)===true;
                $item['octave']=max(1,min(7,(int)($b['octave']??4)));
            }else throw new RuntimeException('Unknown widget type at position '.($i+1).'.');
            $clean[]=$item;
        }
        return [$title,$description,json_encode($clean,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)];
    }
    public static function blocks(array $lesson): array {
        $blocks=json_decode((string)$lesson['blocks_json'],true);
        return is_array($blocks)&&array_is_list($blocks)?$blocks:[];
    }
}
