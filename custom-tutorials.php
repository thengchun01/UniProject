<?php
require_once __DIR__.'/includes/config.php';
require_once __DIR__.'/includes/classes/CustomTutorials.php';
$user=current_user();
if(!$user)redirect_to('account.php?mode=login');
$staff=CustomTutorials::staff($user);$ready=CustomTutorials::ready(db());$rows=[];$error='';
if($ready){try{$rows=CustomTutorials::library(db(),$user);}catch(Throwable $e){$error='The tutorial library is temporarily unavailable.';}}
include __DIR__.'/includes/header.php';
?>
<link rel="stylesheet" href="<?= e(url_path('assets/css/custom-tutorial.css').'?v='.filemtime(__DIR__.'/assets/css/custom-tutorial.css')) ?>">
<section class="ct-page">
    <div class="ct-heading"><div><p class="eyebrow">STUDIO · CUSTOM LEARNING</p><h1><?= $staff?'Tutorial library':'My tutorials' ?></h1><p><?= $staff?'Create and share your own interactive piano lessons.':'Additional lessons shared by your teachers and the academy.' ?></p></div><div class="ct-actions"><a class="ct-btn" href="<?= e(url_path('tutorial.php')) ?>">Built-in tutorials</a><?php if($staff&&$ready): ?><a class="ct-btn ct-primary" href="<?= e(url_path('tutorial-builder.php')) ?>">＋ Create tutorial</a><?php endif; ?></div></div>
    <?php if($message=flash_get('custom_tutorial_success')): ?><p class="alert success" role="status"><?= e($message) ?></p><?php endif; ?>
    <?php if(!$ready): ?><p class="alert error">Custom tutorials require the database/custom_tutorials.sql migration.</p><?php elseif($error): ?><p class="alert error"><?= e($error) ?></p><?php elseif(!$rows): ?><div class="ct-empty"><strong><?= $staff?'Create your first tutorial':'No shared tutorials yet' ?></strong><p><?= $staff?'Combine explanation, musical notation and interactive piano exercises.':'Published tutorials will appear here when available to you.' ?></p></div><?php else: ?>
    <div class="ct-library-grid">
        <?php foreach($rows as $r): $edit=CustomTutorials::canEdit($user,$r);$id=(int)$r['custom_tutorial_id']; ?>
        <article class="ct-library-card">
            <div class="ct-card-meta"><span class="ct-symbol"><?= psm_icon('book') ?></span><span class="ct-status <?= $r['status']==='PUBLISHED'?'is-published':'' ?>"><?= $r['status']==='DRAFT'?'Draft':(!empty($r['completed'])?'Completed':'Published') ?></span></div>
            <h2><?= e($r['title']) ?></h2><p><?= e($r['description']?:'Interactive piano tutorial') ?></p>
            <small>By <?= e($r['author']) ?> · <?= $r['audience']==='ALL'?'All signed-in learners':'Registered students' ?></small>
            <div class="ct-actions"><a class="ct-btn <?= !$edit?'ct-primary':'' ?>" href="<?= e(url_path('custom-tutorial.php?id='.$id)) ?>"><?= $edit?'Preview':(!empty($r['completed'])?'Review':'Open tutorial') ?></a><?php if($edit): ?><a class="ct-btn ct-primary" href="<?= e(url_path('tutorial-builder.php?id='.$id)) ?>">Edit tutorial</a><?php endif; ?></div>
        </article>
        <?php endforeach; ?>
    </div><?php endif; ?>
</section>
<?php include __DIR__.'/includes/footer.php'; ?>
