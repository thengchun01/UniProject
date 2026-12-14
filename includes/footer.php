
</div>

<footer class="site-footer">
    <div class="site-footer-inner">
        <div class="site-footer-brand">
            <a href="<?= e(url_path('index.php')); ?>" class="site-footer-logo">Tasto</a>
            <p>Interactive lessons, songs, and practice tools for every stage of learning.</p>
        </div>
        <nav class="site-footer-links" aria-label="Footer navigation">
            <a href="<?= e(url_path('tutorial.php')); ?>">Tutorials</a>
            <a href="<?= e(url_path('songs.php')); ?>">Songs</a>
            <a href="<?= e(url_path('piano.php')); ?>">Piano</a>
            <a href="<?= e(url_path('schedule.php')); ?>">Schedule</a>
            <a href="<?= e(url_path('transactions.php')); ?>">Transactions</a>
            <a href="<?= e(url_path('account.php')); ?>">Account</a>
        </nav>
        <p class="site-footer-copyright">&copy; <?= date('Y'); ?> Tasto</p>
    </div>
</footer>

<button id="scroll-top-btn" type="button" aria-label="Back to top" title="Back to top">↑</button>

<script src="<?php echo e(url_path('assets/js/psm-modal.js') . '?v=' . filemtime(__DIR__ . '/../assets/js/psm-modal.js')); ?>"></script>
<script src="<?= e(url_path('assets/js/studio-lock.js').'?v='.filemtime(__DIR__.'/../assets/js/studio-lock.js')) ?>"></script>
<!-- Loaded after page-specific styles so the shared responsive rules win. -->
<link rel="stylesheet" href="<?= e(url_path('assets/css/responsive.css').'?v='.filemtime(__DIR__.'/../assets/css/responsive.css')) ?>">
<script src="<?php echo e(url_path('assets/js/main.js') . '?v=' . filemtime(__DIR__ . '/../assets/js/main.js')); ?>"></script>
<script src="<?= e(url_path('assets/js/responsive.js').'?v='.filemtime(__DIR__.'/../assets/js/responsive.js')) ?>"></script>
<script src="<?php echo e(url_path('assets/js/midi-manager.js') . '?v=' . filemtime(__DIR__ . '/../assets/js/midi-manager.js')); ?>"></script>
<script src="<?php echo e(url_path('assets/js/piano-core.js') . '?v=' . filemtime(__DIR__ . '/../assets/js/piano-core.js')); ?>"></script>
<script src="<?= e(url_path('assets/js/rhythm-judge.js').'?v='.filemtime(__DIR__.'/../assets/js/rhythm-judge.js')) ?>"></script>
<script src="<?php echo e(url_path('assets/js/piano.js') . '?v=' . filemtime(__DIR__ . '/../assets/js/piano.js')); ?>"></script>
<?php if(basename($_SERVER['PHP_SELF']??'')==='piano.php' && !empty($canSequence)): ?>
<script src="<?= e(url_path('assets/js/sequencer.js').'?v='.filemtime(__DIR__.'/../assets/js/sequencer.js')) ?>"></script>
<?php endif; ?>
<script src="<?php echo e(url_path('assets/js/user-widget.js') . '?v=' . filemtime(__DIR__ . '/../assets/js/user-widget.js')); ?>"></script>
<script src="<?php echo e(url_path('assets/js/date-picker.js') . '?v=' . filemtime(__DIR__ . '/../assets/js/date-picker.js')); ?>"></script>
<script src="<?php echo e(url_path('assets/js/password-toggle.js') . '?v=' . filemtime(__DIR__ . '/../assets/js/password-toggle.js')); ?>"></script>
<script src="<?php echo e(url_path('assets/js/dropdown.js') . '?v=' . filemtime(__DIR__ . '/../assets/js/dropdown.js')); ?>"></script>

<?php // Workspace landing pages and Discover courses show their entire existing collections. ?>
<?php if (!in_array(basename($_SERVER['PHP_SELF'] ?? ''), ['index.php', 'manage.php', 'studio.php', 'discover-courses.php'], true)): ?>
<script src="<?= e(url_path('assets/js/list-pagination.js').'?v='.filemtime(__DIR__.'/../assets/js/list-pagination.js')) ?>"></script>
<?php endif; ?>

</body>
</html>
