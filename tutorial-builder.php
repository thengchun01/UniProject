<?php
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/classes/CustomTutorials.php';
$user=current_user();
if(!$user||!CustomTutorials::staff($user))redirect_to('custom-tutorials.php');
$db=db();$ready=CustomTutorials::ready($db);$imagesReady=$ready&&CustomTutorials::imagesReady($db);$orderingReady=$ready&&CustomTutorials::orderingReady($db);
$id=max(0,(int)($_GET['id']??0));$uid=(int)$user['user_id'];
$csrf='custom_tutorial_csrf';
if(empty($_SESSION[$csrf]))$_SESSION[$csrf]=bin2hex(random_bytes(32));
$lesson=null;$error='';
if($id&&$ready){
    $lesson=CustomTutorials::find($db,$id);
    if(!$lesson||!CustomTutorials::canEdit($user,$lesson)){http_response_code(404);exit('Tutorial not found.');}
}
$title=$lesson['title']??'';$description=$lesson['description']??'';
$blocks=$lesson?CustomTutorials::sections($lesson):[];
$audience=$lesson['audience']??(normalize_role($user['role'])==='ADMIN'?'ALL':'ASSIGNED');
$revision=(int)($lesson['revision']??0);
$orderIndex=(int)($lesson['order_index']??0);
if($_SERVER['REQUEST_METHOD']==='POST'&&$ready){
    try{
        if(!is_string($_POST['csrf_token']??null)||!hash_equals($_SESSION[$csrf],$_POST['csrf_token']))throw new RuntimeException('Your form session expired. Reload and try again.');
        $action=$_POST['action']??'';
        if(!in_array($action,['draft','publish','delete'],true))throw new RuntimeException('Invalid action.');
        $db->beginTransaction();
        $locked=$id?CustomTutorials::find($db,$id,true):null;
        if($id&&(!$locked||!CustomTutorials::canEdit($user,$locked)))throw new RuntimeException('Tutorial no longer available.');
        if($id&&(int)($_POST['revision']??-1)!==(int)$locked['revision'])throw new RuntimeException('This tutorial changed in another tab. Reload before saving.');
        if($action==='delete'){
            if(!$locked||$locked['status']!=='DRAFT')throw new RuntimeException('Save as draft before deleting.');
            $q=$db->prepare('DELETE FROM custom_tutorials WHERE custom_tutorial_id=?');$q->execute([$id]);
            $db->commit();flash_set('custom_tutorial_success','Draft deleted.');redirect_to('custom-tutorials.php');
        }
        $status=$action==='publish'?'PUBLISHED':'DRAFT';
        if($orderingReady){$orderIndex=filter_var($_POST['order_index']??0,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>9999]]);if($orderIndex===false)throw new RuntimeException('Lesson order must be between 0 and 9999.');}
        [$title,$description,$sections]=CustomTutorials::validateSections($_POST,$status==='PUBLISHED');
        if(!$locked){
            $q=$db->prepare('INSERT INTO custom_tutorials(owner_id,title,description,audience,status,blocks_json) VALUES(?,?,?,?,?,?)');
            $q->execute([$uid,$title,$description,$audience,$status,'[]']);$newId=(int)$db->lastInsertId();
        }else $newId=$id;
        $clean=CustomTutorials::saveSectionImages($db,$newId,$sections,$_FILES,$status==='PUBLISHED');
        $json=json_encode($clean,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        if($locked){
            $changed=$title!==$locked['title']||$description!==$locked['description']||$json!==$locked['blocks_json']||$status!==$locked['status'];
            if($changed){
                $q=$db->prepare('UPDATE custom_tutorials SET title=?,description=?,blocks_json=?,status=?,revision=revision+1 WHERE custom_tutorial_id=?');
                $q->execute([$title,$description,$json,$status,$id]);
            }
        }else{
            $q=$db->prepare('UPDATE custom_tutorials SET blocks_json=? WHERE custom_tutorial_id=?');$q->execute([$json,$newId]);
        }
        if($orderingReady){
            $q=$db->prepare('UPDATE custom_tutorials SET order_index=? WHERE custom_tutorial_id=? AND order_index<>?');
            $q->execute([$orderIndex,$newId,$orderIndex]);
        }
        $db->commit();flash_set('custom_tutorial_success',$status==='PUBLISHED'?'Tutorial published.':'Draft saved.');
        redirect_to('tutorial-builder.php?id='.$newId);
    }catch(Throwable $e){
        if($db->inTransaction())$db->rollBack();
        $error=$e instanceof PDOException?'Could not save the tutorial.':($e instanceof JsonException?'Invalid widget content.':$e->getMessage());
        if(is_string($_POST['title']??null))$title=mb_substr($_POST['title'],0,120);
        if(is_string($_POST['description']??null))$description=mb_substr($_POST['description'],0,500);
        if(is_string($_POST['blocks']??null)&&strlen($_POST['blocks'])<=180000){
            $posted=json_decode($_POST['blocks'],true);
            if(is_array($posted)&&array_is_list($posted))$blocks=array_slice(array_filter($posted,'is_array'),0,40);
        }
    }
}
include __DIR__.'/includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url_path('assets/css/custom-tutorial.css').'?v='.filemtime(__DIR__.'/assets/css/custom-tutorial.css')) ?>">
<section class="ct-page ct-builder" id="ct-builder">
    <div class="ct-heading"><div><p class="eyebrow">STUDIO · TUTORIAL BUILDER</p><h1><?= $lesson?'Edit tutorial':'Create tutorial' ?></h1><p>Build sections with multiple widgets and arrange them in learning order.</p></div><a class="ct-btn" href="<?= e(url_path('custom-tutorials.php')) ?>"><?= psm_icon('arrow-left') ?> Tutorial library</a></div>
    <?php if(!$ready): ?><p class="alert error">Run database/custom_tutorials.sql before creating tutorials.</p><?php else: ?>
    <?php if($error): ?><p class="alert error" role="alert"><?= e($error) ?><?php if(!empty($_FILES)): ?> Please reselect any newly uploaded images before retrying.<?php endif; ?></p><?php endif; ?>
    <?php if($message=flash_get('custom_tutorial_success')): ?><p class="alert success" role="status"><?= e($message) ?></p><?php endif; ?>
    <form method="post" enctype="multipart/form-data" id="ct-form" data-images-ready="<?= $imagesReady?'1':'0' ?>" data-published="<?= ($lesson['status']??'')==='PUBLISHED'?'1':'0' ?>">
        <input type="hidden" name="csrf_token" value="<?= e($_SESSION[$csrf]) ?>"><input type="hidden" name="revision" value="<?= $revision ?>"><input type="hidden" id="ct-blocks-input" name="blocks">
        <div class="ct-editor-toolbar">
            <div><strong><?= $lesson?e(ucfirst(strtolower($lesson['status']))):'Unsaved draft' ?></strong><small><?= $audience==='ALL'?'All signed-in learners':'Students registered with the author' ?></small></div>
            <div class="ct-actions"><button type="button" class="ct-btn" id="ct-preview" aria-pressed="false">Preview</button><button type="submit" class="ct-btn" name="action" value="draft"><?= ($lesson['status']??'')==='PUBLISHED'?'Unpublish to draft':'Save draft' ?></button><button type="submit" class="ct-btn ct-primary" name="action" value="publish"><?= ($lesson['status']??'')==='PUBLISHED'?'Update published':'Publish' ?></button></div>
        </div>
        <div class="ct-editor-grid">
            <aside class="ct-toolbox">
                <h2>Add widget</h2><p>Add widgets to the selected section. Switch sections using the tabs.</p>
                <button class="ct-insert" type="button" data-add-widget="text"><span><?= psm_icon('text') ?></span><span><strong>Text</strong><small>Explanation or instructions</small></span><b><?= psm_icon('plus') ?></b></button>
                <button class="ct-insert" type="button" data-add-widget="sheet"><span><?= psm_icon('staff') ?></span><span><strong>Music sheet</strong><small>Sequencer, notation and piano</small></span><b><?= psm_icon('plus') ?></b></button>
                <button class="ct-insert" type="button" data-add-widget="image" <?= $imagesReady?'':'disabled' ?>><span><?= psm_icon('image') ?></span><span><strong>Image</strong><small>Diagrams, photos and illustrations</small></span><b><?= psm_icon('plus') ?></b></button>
                <?php if(!$imagesReady): ?><p class="ct-muted">Re-import database/custom_tutorials.sql to enable image uploads.</p><?php endif; ?>
                <div class="ct-toolbox-note"><strong>Publishing</strong><p><?= $audience==='ALL'?'This lesson is visible to signed-in learners.':'Students with non-cancelled classes this month or later with the author can access it.' ?></p><p>Custom lessons do not change Main tutorial unlocks, XP or tokens. Changing a published lesson creates a new revision; students can complete the revised lesson again.</p></div>
            </aside>
            <div class="ct-canvas">
                <div class="ct-document"><label>Tutorial title<input name="title" maxlength="120" required value="<?= e($title) ?>" placeholder="e.g. Playing your first melody"></label><label>Description<textarea name="description" maxlength="500" rows="2" placeholder="What will students learn?"><?= e($description) ?></textarea></label><?php if($orderingReady): ?><label>Lesson order<input type="number" name="order_index" min="0" max="9999" step="1" required value="<?= (int)$orderIndex ?>"><small class="ct-muted">Lower numbers appear first within your lessons. 0 places the lesson after numbered lessons.</small></label><?php else: ?><p class="ct-muted">Re-import database/custom_tutorials.sql to customize lesson order.</p><?php endif; ?></div>
                <div class="ct-editor-parts" id="ct-section-editor"><div class="ct-section-toolbar"><h2>Lesson sections</h2><button type="button" class="ct-btn ct-primary" id="ct-add-section"><?= psm_icon('plus') ?> Add section</button></div><div id="ct-editor-outline" role="tablist" aria-label="Lesson sections"></div><div id="ct-section-settings"></div></div><div id="ct-widget-list"></div>
                <div class="ct-empty" id="ct-editor-empty"><strong>Start building your lesson</strong><p>Add text, a music sheet with optional piano, or an image from the widget library.</p></div>
                <div id="ct-preview-area" hidden><h2>Student preview</h2><nav id="ct-preview-outline" class="ct-preview-outline" aria-label="Preview parts"></nav><div id="ct-preview-content" class="ct-lesson-blocks"></div></div>
            </div>
        </div>
    </form>
    <?php if($lesson&&$lesson['status']==='DRAFT'): ?><form method="post" class="ct-delete-form" onsubmit="return confirm('Delete this draft and its completion records permanently?')"><input type="hidden" name="csrf_token" value="<?= e($_SESSION[$csrf]) ?>"><input type="hidden" name="revision" value="<?= $revision ?>"><button class="ct-btn ct-danger" type="submit" name="action" value="delete"<?= psm_icon('trash') ?> Delete draft</button></form><?php endif; ?>
    <script type="application/json" id="ct-initial"><?= json_encode($blocks,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
    <noscript><p class="alert error">Enable JavaScript to build tutorial widgets.</p></noscript>
    <script defer src="<?= e(url_path('assets/js/tutorial-score.js').'?v='.filemtime(__DIR__.'/assets/js/tutorial-score.js')) ?>"></script>
    <script defer src="<?= e(url_path('assets/js/custom-tutorial.js').'?v='.filemtime(__DIR__.'/assets/js/custom-tutorial.js')) ?>"></script>
    <?php endif; ?>
</section>
<?php include __DIR__.'/includes/footer.php'; ?>
