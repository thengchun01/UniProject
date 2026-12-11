<?php
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/classes/CustomTutorials.php';
$user=current_user();
if(!$user)redirect_to('account.php?mode=login');
if(!CustomTutorials::accessAllowed(db(),$user))redirect_to('tutorial.php');
$staff=CustomTutorials::staff($user);$ready=CustomTutorials::ready(db());$rows=[];$error='';
$orderingReady=$ready&&CustomTutorials::orderingReady(db());
$csrf='custom_tutorial_csrf';if(empty($_SESSION[$csrf]))$_SESSION[$csrf]=bin2hex(random_bytes(32));
if($_SERVER['REQUEST_METHOD']==='POST'){
    try{
        if(!$staff||!$orderingReady||($_POST['action']??'')!=='reorder'||!is_string($_POST['csrf_token']??null)||!hash_equals($_SESSION[$csrf],$_POST['csrf_token']))throw new RuntimeException('Unable to change lesson order. Reload and try again.');
        $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $position=filter_var($_POST['order_index']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>0,'max_range'=>9999]]);
        if($id===false||$position===false)throw new RuntimeException('Enter a lesson order between 0 and 9999.');
        $db=db();$db->beginTransaction();$lesson=CustomTutorials::find($db,$id,true);
        if(!$lesson||!CustomTutorials::canEdit($user,$lesson))throw new RuntimeException('Tutorial not found.');
        $q=$db->prepare('UPDATE custom_tutorials SET order_index=? WHERE custom_tutorial_id=? AND order_index<>?');
        $q->execute([$position,$id,$position]);$db->commit();
        flash_set('custom_tutorial_success','Lesson order updated.');redirect_to('custom-tutorials.php');
    }catch(Throwable $e){if(isset($db)&&$db->inTransaction())$db->rollBack();$error=$e instanceof PDOException?'Could not change lesson order.':$e->getMessage();}
}
if($ready){try{$rows=CustomTutorials::library(db(),$user);}catch(Throwable $e){$error='The tutorial library is temporarily unavailable.';}}
include __DIR__.'/includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url_path('assets/css/tutorial.css')) ?>">
<link rel="stylesheet" href="<?= e(url_path('assets/css/custom-tutorial.css').'?v='.filemtime(__DIR__.'/assets/css/custom-tutorial.css')) ?>">
<section class="tutorial-page ct-page ct-catalog">
    <div class="tutorial-hero">
        <p class="eyebrow">Custom studies</p>
        <h1>Custom Tutorials</h1>
        <p><?= $staff?'Create and arrange interactive piano lessons.':'Learn step by step with lessons shared by your teachers and the academy.' ?></p>
        <div class="ct-catalog-tabs" aria-label="Tutorial collection"><a class="ct-btn" href="<?= e(url_path('tutorial.php')) ?>"><?= psm_icon('book') ?> Main</a><a class="ct-btn ct-primary" aria-current="page" href="<?= e(url_path('custom-tutorials.php')) ?>"><?= psm_icon('staff') ?> Custom</a></div>
    </div>
    <?php if($message=flash_get('custom_tutorial_success')): ?><p class="alert success" role="status"><?= e($message) ?></p><?php endif; ?>
    <?php if($staff&&$ready): ?><div class="ct-catalog-toolbar"><p class="ct-muted"><?= count($rows) ?> tutorials · Lessons are ordered within each author's collection. Lower numbers first; 0 = auto.</p><a class="ct-btn ct-primary" href="<?= e(url_path('tutorial-builder.php')) ?>"><?= psm_icon('plus') ?> Create tutorial</a></div><?php endif; ?>
    <?php if(!$ready): ?><p class="alert error">Custom tutorials require the database/custom_tutorials.sql migration.</p><?php else: ?><?php if($error): ?><p class="alert error"><?= e($error) ?></p><?php endif; ?><?php if(!$orderingReady&&$staff): ?><p class="ct-muted">Re-import database/custom_tutorials.sql to customize lesson order.</p><?php endif; ?><?php if(!$rows): ?><div class="ct-empty"><strong><?= $staff?'Create your first tutorial':'No shared tutorials yet' ?></strong><p><?= $staff?'Combine explanation, musical notation and interactive piano exercises.':'Published tutorials will appear here when available to you.' ?></p></div><?php else: ?>
        <?php $collections=[];foreach($rows as $r)$collections[(int)$r['owner_id']][]=$r; ?>
        <?php foreach($collections as $collection): ?>
        <section class="ct-author-collection">
            <div class="ct-collection-heading"><h2><?= e($collection[0]['author']) ?>'s tutorials</h2><span class="ct-muted"><?= count($collection) ?> lessons</span></div>
            <div class="tutorial-list">
            <?php $lessonNumber=0;foreach($collection as $r): $edit=CustomTutorials::canEdit($user,$r);$id=(int)$r['custom_tutorial_id'];$draft=$r['status']==='DRAFT';$number=$draft?0:++$lessonNumber; ?>
                <article class="tutorial-card ct-ordered-card">
                    <a class="ct-lesson-link" href="<?= e(url_path('custom-tutorial.php?id='.$id)) ?>">
                        <span class="card-number"><?= $draft?'Draft':'Lesson '.$number ?></span>
                        <h2><?= e($r['title']) ?></h2>
                        <p><?= e($r['description']?:'Interactive piano tutorial') ?></p>
                    </a>
                    <div class="card-footer">
                        <span class="difficulty-badge"><?= $draft?'Draft':($r['audience']==='ALL'?'Academy':'Teacher lesson') ?></span>
                        <span class="progress-indicator<?= !empty($r['completed'])?' completed':'' ?>"><?php if(!empty($r['completed'])): ?><?= psm_icon('check') ?> Completed<?php else: ?><?= (int)$r['part_count'] ?> parts<?php endif; ?></span>
                    </div>
                    <?php if($edit): ?><div class="ct-card-author-actions"><a class="ct-btn" href="<?= e(url_path('custom-tutorial.php?id='.$id)) ?>">Preview</a><a class="ct-btn ct-primary" href="<?= e(url_path('tutorial-builder.php?id='.$id)) ?>">Edit tutorial</a></div><?php if($orderingReady): ?><form class="ct-order-form" method="post"><input type="hidden" name="action" value="reorder"><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="csrf_token" value="<?= e($_SESSION[$csrf]) ?>"><label for="ct-order-<?= $id ?>">Order</label><input id="ct-order-<?= $id ?>" type="number" name="order_index" min="0" max="9999" required value="<?= (int)$r['order_index'] ?>"><button class="ct-btn" type="submit">Apply</button></form><?php endif; ?><?php endif; ?>
                </article>
            <?php endforeach; ?>
            </div>
        </section>
        <?php endforeach; ?>
    <?php endif; ?><?php endif; ?>
</section>
<?php include __DIR__.'/includes/footer.php'; ?>
