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
    public static function orderingReady(PDO $db): bool {
        try {$db->query('SELECT order_index FROM custom_tutorials LIMIT 0');return true;}
        catch(Throwable $e){return false;}
    }
    public static function imagesReady(PDO $db): bool {
        try {$db->query('SELECT image_id FROM custom_tutorial_images LIMIT 0');return true;}
        catch(Throwable $e){return false;}
    }
    public static function staff(array $user): bool {
        return in_array(normalize_role($user['role']??''),['ADMIN','TEACHER'],true);
    }
    // Custom learning follows completion of every Main curriculum section.
    // Staff retain authoring/preview access without modifying their progress.
    public static function accessAllowed(PDO $db,array $user): bool {
        if(self::staff($user))return true;
        $uid=(int)($user['user_id']??0);
        if($uid<=0||normalize_role($user['role']??'')!=='STUDENT')return false;
        try{return StudioProgress::percent($db,$uid)===100;}
        catch(Throwable $e){return false;}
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
        if(!self::accessAllowed($db,$user))return false;
        if(self::canEdit($user,$lesson))return true;
        if($lesson['status']!=='PUBLISHED')return false;
        if($lesson['audience']==='ALL')return true;
        if(normalize_role($user['role']??'')!=='STUDENT')return false;
        $q=$db->prepare("SELECT 1 FROM lessons l JOIN lesson_enrollments e ON e.lesson_id=l.lesson_id WHERE l.teacher_id=? AND e.student_id=? AND l.lesson_date>=? AND l.status<>'CANCELLED' LIMIT 1");
        $q->execute([(int)$lesson['owner_id'],(int)$user['user_id'],date('Y-m-01')]);return (bool)$q->fetchColumn();
    }
    public static function library(PDO $db,array $user): array {
        if(!self::accessAllowed($db,$user))return [];
        $uid=(int)$user['user_id'];$role=normalize_role($user['role']??'');
        $ordered=self::orderingReady($db);
        $position=$ordered?'t.order_index':'0';
        $sql="SELECT t.custom_tutorial_id,t.owner_id,t.title,t.description,t.audience,t.status,t.revision,t.updated_at,u.username AS author,
              $position AS order_index, CASE WHEN JSON_VALID(t.blocks_json) THEN JSON_LENGTH(t.blocks_json) ELSE 0 END AS part_count,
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
        $q=$db->prepare($sql.' ORDER BY u.username,t.owner_id,'.($ordered?'CASE WHEN t.order_index=0 THEN 1 ELSE 0 END,t.order_index,':'').'t.custom_tutorial_id');$q->execute($args);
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
    // A roll uses integer sixteenth-note ticks; notes sharing the same span
    // form a chord. Independent overlapping voices and cross-bar ties are not
    // supported, so reject them instead of silently engraving wrong rhythm.
    public static function roll($value,$bars): array {
        if(!is_int($bars)||$bars<1||$bars>64||!is_array($value)||!array_is_list($value)||count($value)>256)
            throw new RuntimeException('Use 1–64 bars and at most 256 notes per music sheet.');
        $clean=[];$spans=[];$seen=[];$names=['C','C#','D','D#','E','F','F#','G','G#','A','A#','B'];
        foreach($value as $n){
            if(!is_array($n))throw new RuntimeException('Invalid piano-roll note.');
            $m=$n['midi']??null;$start=$n['start']??null;$length=$n['length']??null;
            if(!is_int($m)||$m<21||$m>108||!is_int($start)||$start<0||!in_array($length,[1,2,4,8,16],true)||$start+$length>$bars*16||($start%16)+$length>16)
                throw new RuntimeException('Notes must fit inside one 4/4 bar, within A0–C8.');
            $key=$start.':'.$length;$noteKey=$key.':'.$m;
            if(isset($seen[$noteKey]))throw new RuntimeException('Duplicate note in chord.');
            $seen[$noteKey]=true;
            foreach($spans as [$a,$b])if($start<$b&&$start+$length>$a&&($start!==$a||$start+$length!==$b))
                throw new RuntimeException('Overlapping notes must have the same start and duration to form a chord.');
            $spans[$key]=[$start,$start+$length];
            $name=$names[$m%12].(intdiv($m,12)-1);
            if(is_string($n['name']??null)){
                $parsed=self::notes($n['name'],false);
                if(count($parsed)!==1||$parsed[0]['midi']!==$m)throw new RuntimeException('Invalid pitch spelling.');
                $name=$parsed[0]['name'];
            }
            $clean[]=['midi'=>$m,'start'=>$start,'length'=>$length,'name'=>$name];
        }
        usort($clean,static fn($a,$b)=>($a['start']<=>$b['start'])?:($a['midi']<=>$b['midi']));
        return $clean;
    }
    // Called inside the same transaction as the tutorial save. No publicly
    // accessible files or uncommitted uploads are left on disk.
    public static function saveImages(PDO $db,int $id,array $blocks,array $files,bool $publish): array {
        $images=array_filter($blocks,static fn($b)=>($b['type']??'')==='image');
        if(count($images)>6)throw new RuntimeException('Use at most six image widgets per tutorial.');
        if(!self::imagesReady($db)){
            if($images)throw new RuntimeException('Import database/custom_tutorials.sql again to enable images.');
            return $blocks;
        }
        $total=0;$keep=[];
        foreach($images as $i=>$b){
            $imageId=$b['image_id'];$file=$files['ct_image_'.$i]??null;
            if($file&&($file['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){
                if(($file['error']??-1)!==UPLOAD_ERR_OK||!is_uploaded_file($file['tmp_name']??''))
                    throw new RuntimeException('Image upload failed. Check the PHP upload limits and select the file again.');
                $size=filesize($file['tmp_name']);
                if(!$size||$size>2*1024*1024||($total+=$size)>6*1024*1024)
                    throw new RuntimeException('Images must be at most 2 MB each and 6 MB per save.');
                $mime=(new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
                $dimensions=@getimagesize($file['tmp_name']);
                if(!in_array($mime,['image/jpeg','image/png','image/webp'],true)||!$dimensions||($dimensions['mime']??'')!==$mime||$dimensions[0]>6000||$dimensions[1]>6000||$dimensions[0]*$dimensions[1]>16000000)
                    throw new RuntimeException('Upload a valid JPEG, PNG or WebP image (up to 16 megapixels).');
                $q=$db->prepare('INSERT INTO custom_tutorial_images(custom_tutorial_id,mime_type,image_data) VALUES(?,?,?)');
                $q->bindValue(1,$id,PDO::PARAM_INT);$q->bindValue(2,$mime);$q->bindValue(3,file_get_contents($file['tmp_name']),PDO::PARAM_LOB);$q->execute();
                $imageId=(int)$db->lastInsertId();
            }elseif($imageId){
                $q=$db->prepare('SELECT 1 FROM custom_tutorial_images WHERE image_id=? AND custom_tutorial_id=?');$q->execute([$imageId,$id]);
                if(!$q->fetchColumn())throw new RuntimeException('Image does not belong to this tutorial.');
            }
            if($publish&&!$imageId)throw new RuntimeException('Upload an image for every image widget before publishing.');
            $blocks[$i]['image_id']=$imageId;
            if($imageId)$keep[$imageId]=true;
        }
        $ids=array_keys($keep);
        $q=$db->prepare('DELETE FROM custom_tutorial_images WHERE custom_tutorial_id=?'.($ids?' AND image_id NOT IN ('.implode(',',array_fill(0,count($ids),'?')).')':''));
        $q->execute(array_merge([$id],$ids));
        return $blocks;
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
                $item['show_sheet']=($b['show_sheet']??true)===true;
                $item['enable_piano']=($b['enable_piano']??false)===true;
                // Existing sheet+piano widgets were always guided checkpoints.
                $item['guided_practice']=($b['guided_practice']??true)===true;
                if(array_key_exists('roll',$b)){
                    $item['bars']=$b['bars']??2;
                    $item['roll']=self::roll($b['roll'],$item['bars']);
                    $hasNotes=!empty($item['roll']);
                    $hasNotation=$hasNotes;
                }else{
                    $item['notation']=self::text($b['notation']??'',900,'Music notation');
                    $item['notes']=self::notes($item['notation'],true);
                    $hasNotes=count(array_filter($item['notes'],static fn($n)=>isset($n['midi'])))>0;
                    $hasNotation=!empty($item['notes']);
                }
                $item['clef']=($b['clef']??'')==='bass'?'bass':'treble';
                $item['hint']=($b['hint']??true)===true;
                $item['labels']=($b['labels']??true)===true;
                $item['octave']=max(1,min(7,(int)($b['octave']??4)));
                if($publish&&!$item['show_sheet']&&!$item['enable_piano'])
                    throw new RuntimeException('Show the music sheet or enable piano in every music widget.');
                if($publish&&$item['show_sheet']&&!$hasNotation)
                    throw new RuntimeException('Add notes to the music sheet or turn off notation for a free-play piano.');
                if($publish&&$item['enable_piano']&&$item['guided_practice']&&!$hasNotes)
                    throw new RuntimeException('Add playable notes before enabling guided practice.');
            }elseif($type==='image'){
                $item['image_id']=$b['image_id']??0;
                if(!is_int($item['image_id'])||$item['image_id']<0)throw new RuntimeException('Invalid image reference.');
                $item['alt']=self::text($b['alt']??'',200,'Image description',$publish);
                $item['caption']=self::text($b['caption']??'',500,'Image caption');
                $item['width']=in_array($b['width']??null,['small','medium','full'],true)?$b['width']:'full';
            }elseif($type==='piano'){
                // Keep existing content readable; old sequencer flag meant guided practice.
                if(array_key_exists('roll',$b)){
                    $item['bars']=$b['bars']??2;
                    $item['roll']=self::roll($b['roll'],$item['bars']);
                    $hasNotes=!empty($item['roll']);
                    $legacyGuided=($b['enable_sequencer']??false)===true;
                }else{
                    $item['notation']=self::text($b['notation']??'',500,'Practice notes');
                    $item['notes']=self::notes($item['notation'],false);
                    $hasNotes=!empty($item['notes']);
                    $legacyGuided=array_key_exists('enable_sequencer',$b)?$b['enable_sequencer']===true:$hasNotes;
                }
                $item['guided_practice']=array_key_exists('guided_practice',$b)?$b['guided_practice']===true:$legacyGuided;
                $item['show_sheet']=($b['show_sheet']??false)===true;
                $item['composition_enabled']=array_key_exists('composition_enabled',$b)?$b['composition_enabled']===true:($item['guided_practice']||$item['show_sheet']);
                $item['hint']=($b['hint']??false)===true;
                $item['labels']=($b['labels']??true)===true;
                $item['octave']=max(1,min(7,(int)($b['octave']??4)));
                $item['clef']=($b['clef']??'')==='bass'?'bass':'treble';
                if($publish&&$item['composition_enabled']&&($item['guided_practice']||$item['show_sheet'])&&!$hasNotes)
                    throw new RuntimeException('Add notes to the composition before publishing with guided practice or music sheet enabled.');
            }else throw new RuntimeException('Unknown widget type at position '.($i+1).'.');
            $clean[]=$item;
        }
        return [$title,$description,json_encode($clean,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)];
    }
    // Existing flat widget lists remain readable: one original widget per part.
    public static function sections(array $lesson): array {
        $data=json_decode((string)$lesson['blocks_json'],true);
        if(!is_array($data)||!array_is_list($data))return [];
        $sections=[];
        foreach($data as $entry){
            if(!is_array($entry))continue;
            if(($entry['type']??'')==='section'&&is_array($entry['widgets']??null)&&array_is_list($entry['widgets'])){
                $sections[]=['type'=>'section','title'=>(string)($entry['title']??''),'widgets'=>$entry['widgets']];
            }else{
                $sections[]=['type'=>'section','title'=>(string)($entry['title']??''),'widgets'=>[$entry]];
            }
        }
        return $sections;
    }
    // Flatten only for existing image ownership checks and upload validation.
    public static function blocks(array $lesson): array {
        $blocks=[];
        foreach(self::sections($lesson) as $section)foreach($section['widgets'] as $widget)$blocks[]=$widget;
        return $blocks;
    }
    public static function validateSections(array $input,bool $publish): array {
        $json=$input['blocks']??'';
        if(!is_string($json)||strlen($json)>180000)throw new RuntimeException('Tutorial content is too large.');
        $data=json_decode($json,true,32,JSON_THROW_ON_ERROR);
        if(!is_array($data)||!array_is_list($data)||count($data)>40||($publish&&!$data))
            throw new RuntimeException('Use 1–40 sections in a published tutorial.');
        $sections=[];$flat=[];
        foreach($data as $entry){
            if(!is_array($entry))throw new RuntimeException('Invalid tutorial section.');
            if(($entry['type']??'')==='section'){
                $widgets=$entry['widgets']??null;
                if(!is_array($widgets)||!array_is_list($widgets)||count($widgets)>40||($publish&&!$widgets))
                    throw new RuntimeException('Add at least one widget to every published section.');
                $title=self::text($entry['title']??'',100,'Section title');
            }else{
                $widgets=[$entry];$title=self::text($entry['title']??'',100,'Section title');
            }
            $sections[]=['type'=>'section','title'=>$title,'widgets'=>$widgets];
            foreach($widgets as $widget)$flat[]=$widget;
            if(count($flat)>40)throw new RuntimeException('Use at most 40 widgets across all sections.');
        }
        $input['blocks']=json_encode($flat,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        [$title,$description,$cleanJson]=self::validate($input,$publish);
        $clean=json_decode($cleanJson,true,32,JSON_THROW_ON_ERROR);
        return [$title,$description,self::regroup($sections,$clean)];
    }
    public static function regroup(array $sections,array $flat): array {
        $offset=0;
        foreach($sections as &$section){
            $count=count($section['widgets']);
            $section['widgets']=array_slice($flat,$offset,$count);$offset+=$count;
        }
        unset($section);
        if($offset!==count($flat))throw new RuntimeException('Section content mismatch.');
        return $sections;
    }
    public static function saveSectionImages(PDO $db,int $id,array $sections,array $files,bool $publish): array {
        $flat=[];
        foreach($sections as $section)foreach($section['widgets'] as $widget)$flat[]=$widget;
        return self::regroup($sections,self::saveImages($db,$id,$flat,$files,$publish));
    }
}
