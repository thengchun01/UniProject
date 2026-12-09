<?php
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/classes/CustomTutorials.php';
$user=current_user();
if(!$user)redirect_to('account.php?mode=login');
if(!CustomTutorials::accessAllowed(db(),$user))redirect_to('tutorial.php');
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
$blocks=CustomTutorials::sections($lesson);
include __DIR__.'/includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url_path('assets/css/tutorial.css')) ?>">
<link rel="stylesheet" href="<?= e(url_path('assets/css/custom-tutorial.css').'?v='.filemtime(__DIR__.'/assets/css/custom-tutorial.css')) ?>">
<section class="ct-page ct-viewer ct-part-viewer" id="ct-viewer">
    <div class="lesson-container">
        <aside class="lesson-sidebar ct-part-sidebar">
            <h2><?= e($lesson['title']) ?></h2>
            <div class="sidebar-desc"><?= e($lesson['description']) ?><br><small>By <?= e($lesson['author']) ?></small></div>
            <div class="ct-part-progress" id="ct-part-progress" role="status"></div>
            <nav aria-label="Lesson parts" id="ct-outline"></nav>
            <a class="ct-back-link" href="<?= e(url_path('custom-tutorials.php')) ?>"><?= psm_icon('arrow-left') ?> Back to all lessons</a>
            <?php if($editor): ?><a class="ct-back-link" href="<?= e(url_path('tutorial-builder.php?id='.$id)) ?>">Edit tutorial</a><?php endif; ?>
        </aside>
        <div class="lesson-content ct-part-content">
            <?php if($editor): ?><p class="ct-notice"><?= $lesson['status']==='DRAFT'?'Draft preview · Not visible to students.':'Author preview · Student completion is not recorded here.' ?></p><?php endif; ?>
            <?php if($error): ?><p class="alert error" role="alert"><?= e($error) ?></p><?php endif; ?>
            <?php if($message=flash_get('custom_tutorial_success')): ?><p class="alert success" role="status"><?= e($message) ?></p><?php endif; ?>
            <div class="ct-lesson-blocks" id="ct-viewer-content" data-completed="<?= $completed?'1':'0' ?>"></div>
            <?php if($canComplete): ?>
                <form method="post" class="ct-completion" id="ct-completion" hidden>
                    <input type="hidden" name="csrf_token" value="<?= e($_SESSION[$csrf]) ?>"><input type="hidden" name="revision" value="<?= (int)$lesson['revision'] ?>">
                    <div><h2><?= $completed?'Tutorial completed':'Finish this tutorial' ?></h2><p id="ct-completion-hint"><?= $completed?'You can review the lesson anytime.':'Finish every part, including required piano exercises, then mark this lesson complete. Completion is separate from Studio rewards.' ?></p></div>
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
