<?php
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/classes/CustomTutorials.php';
$user=current_user();
if(!$user)redirect_to('account.php?mode=login');
$staff=CustomTutorials::staff($user);$ready=CustomTutorials::ready(db());$rows=[];$error='';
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
        <div class="ct-catalog-tabs" aria-label="Tutorial collection"><a class="ct-btn" href="<?= e(url_path('tutorial.php')) ?>">Built-in tutorials</a><a class="ct-btn ct-primary" aria-current="page" href="<?= e(url_path('custom-tutorials.php')) ?>">Custom tutorials</a></div>
    </div>
    <?php if($message=flash_get('custom_tutorial_success')): ?><p class="alert success" role="status"><?= e($message) ?></p><?php endif; ?>
    <?php if($staff&&$ready): ?><div class="ct-catalog-toolbar"><p class="ct-muted"><?= count($rows) ?> tutorials · Lessons are ordered within each author's collection.</p><a class="ct-btn ct-primary" href="<?= e(url_path('tutorial-builder.php')) ?>">＋ Create tutorial</a></div><?php endif; ?>
    <?php if(!$ready): ?><p class="alert error">Custom tutorials require the database/custom_tutorials.sql migration.</p><?php elseif($error): ?><p class="alert error"><?= e($error) ?></p><?php elseif(!$rows): ?><div class="ct-empty"><strong><?= $staff?'Create your first tutorial':'No shared tutorials yet' ?></strong><p><?= $staff?'Combine explanation, musical notation and interactive piano exercises.':'Published tutorials will appear here when available to you.' ?></p></div><?php else: ?>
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
                        <span class="progress-indicator<?= !empty($r['completed'])?' completed':'' ?>"><?= !empty($r['completed'])?'✓ Completed':(int)$r['part_count'].' parts' ?></span>
                    </div>
                    <?php if($edit): ?><div class="ct-card-author-actions"><small>Order: <?= (int)$r['order_index']?:'Auto' ?></small><a class="ct-btn" href="<?= e(url_path('custom-tutorial.php?id='.$id)) ?>">Preview</a><a class="ct-btn ct-primary" href="<?= e(url_path('tutorial-builder.php?id='.$id)) ?>">Edit tutorial</a></div><?php endif; ?>
                </article>
            <?php endforeach; ?>
            </div>
        </section>
        <?php endforeach; ?>
    <?php endif; ?>
</section>
<?php include __DIR__.'/includes/footer.php'; ?>
