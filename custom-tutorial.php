<?php
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/classes/CustomTutorials.php';
$user=current_user();
if(!$user)redirect_to('account.php?mode=login');
$db=db();$id=(int)($_GET['id']??0);
if(!CustomTutorials::ready($db))redirect_to('custom-tutorials.php');
$lesson=CustomTutorials::find($db,$id);
if(!$lesson||!CustomTutorials::canView($db,$user,$lesson)){http_response_code(404);exit('Tutorial not found.');}
$editor=CustomTutorials::canEdit($user,$lesson);
$role=normalize_role($user['role']);
$canComplete=$role==='STUDENT'&&$lesson['status']==='PUBLISHED'&&!$editor;
$csrf='custom_tutorial_csrf';if(empty($_SESSION[$csrf]))$_SESSION[$csrf]=bin2hex(random_bytes(32));
$error='';
if($_SERVER['REQUEST_METHOD']==='POST'&&$canComplete){
    try{
        if(!is_string($_POST['csrf_token']??null)||!hash_equals($_SESSION[$csrf],$_POST['csrf_token']))throw new RuntimeException('Form session expired. Reload and try again.');
        $db->beginTransaction();
        $locked=CustomTutorials::find($db,$id,true);
        if(!$locked||$locked['status']!=='PUBLISHED'||!CustomTutorials::canView($db,$user,$locked)||(int)($_POST['revision']??0)!==(int)$locked['revision'])throw new RuntimeException('This tutorial has changed. Reload before completing it.');
        $q=$db->prepare('INSERT INTO custom_tutorial_progress(custom_tutorial_id,user_id,revision) VALUES (?,?,?) ON DUPLICATE KEY UPDATE revision=VALUES(revision),completed_at=CURRENT_TIMESTAMP');
        $q->execute([$id,(int)$user['user_id'],(int)$locked['revision']]);
        $db->commit();flash_set('custom_tutorial_success','Tutorial marked complete.');redirect_to('custom-tutorial.php?id='.$id);
    }catch(Throwable $e){if($db->inTransaction())$db->rollBack();$error=$e instanceof PDOException?'Could not save completion.':$e->getMessage();}
}
$q=$db->prepare('SELECT revision FROM custom_tutorial_progress WHERE custom_tutorial_id=? AND user_id=?');
$q->execute([$id,(int)$user['user_id']]);
$completed=(int)$q->fetchColumn()===(int)$lesson['revision'];
$blocks=CustomTutorials::blocks($lesson);
include __DIR__.'/includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url_path('assets/css/custom-tutorial.css').'?v='.filemtime(__DIR__.'/assets/css/custom-tutorial.css')) ?>">
<section class="ct-page ct-viewer" id="ct-viewer">
    <div class="ct-heading"><div><p class="eyebrow">STUDIO · CUSTOM TUTORIAL</p><h1><?= e($lesson['title']) ?></h1><p><?= e($lesson['description']) ?></p><small>By <?= e($lesson['author']) ?> · <?= count($blocks) ?> widget(s)</small></div><div class="ct-actions"><a class="ct-btn" href="<?= e(url_path('custom-tutorials.php')) ?>">← Tutorial library</a><?php if($editor): ?><a class="ct-btn ct-primary" href="<?= e(url_path('tutorial-builder.php?id='.$id)) ?>">Edit tutorial</a><?php endif; ?></div></div>
    <?php if($editor): ?><p class="ct-notice"><?= $lesson['status']==='DRAFT'?'Draft preview · Not visible to students.':'Author preview · Student completion is not recorded here.' ?></p><?php endif; ?>
    <?php if($error): ?><p class="alert error" role="alert"><?= e($error) ?></p><?php endif; ?>
    <?php if($message=flash_get('custom_tutorial_success')): ?><p class="alert success" role="status"><?= e($message) ?></p><?php endif; ?>
    <div class="ct-viewer-grid">
        <aside class="ct-toolbox ct-outline"><h2>Lesson outline</h2><nav aria-label="Lesson outline" id="ct-outline"></nav><p>Complete each required piano checkpoint to unlock the following sections. Use the on-screen piano, computer keyboard or connected MIDI device.</p></aside>
        <div>
            <div class="ct-lesson-blocks" id="ct-viewer-content" data-completed="<?= $completed?'1':'0' ?>"></div>
            <?php if($canComplete): ?>
                <form method="post" class="ct-completion" id="ct-completion">
                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION[$csrf]) ?>"><input type="hidden" name="revision" value="<?= (int)$lesson['revision'] ?>">
                    <div><h2><?= $completed?'Tutorial completed':'Finish this tutorial' ?></h2><p id="ct-completion-hint"><?= $completed?'You can review the lesson anytime.':'Complete the required piano checkpoints in order, then mark this lesson complete. Completion is separate from Studio rewards.' ?></p></div>
                    <?php if(!$completed): ?><button class="ct-btn ct-primary" type="submit" id="ct-complete-btn" disabled>Mark complete</button><?php endif; ?>
                </form>
            <?php endif; ?>
        </div>
    </div>
    <script type="application/json" id="ct-initial"><?= json_encode($blocks,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_INVALID_UTF8_SUBSTITUTE) ?></script>
    <noscript><p class="alert error">Enable JavaScript to view this interactive tutorial and complete its required exercises.</p></noscript>
    <script defer src="<?= e(url_path('assets/js/tutorial-score.js').'?v='.filemtime(__DIR__.'/assets/js/tutorial-score.js')) ?>"></script>
    <script defer src="<?= e(url_path('assets/js/custom-tutorial.js').'?v='.filemtime(__DIR__.'/assets/js/custom-tutorial.js')) ?>"></script>
</section>
<?php include __DIR__.'/includes/footer.php'; ?>
