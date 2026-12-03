<?php
function studio_lock_attrs(string $title,string $message,bool $teacher=false): string {
    $url=StudioProgress::uid()?url_path('tutorial.php'):url_path('account.php?mode=login');
    $action=StudioProgress::uid()?'Continue tutorials':'Log in';
    if(!StudioProgress::uid())$message='Log in or create an account to save tutorial progress. '.$message;
    return ' data-studio-lock data-lock-title="'.e($title).'" data-lock-message="'.e($message).'"'
        .($teacher?'':' data-lock-url="'.e($url).'" data-lock-action="'.e($action).'"');
}
function studio_milestone_message(int $required,int $current): string {
    return 'Complete '.$required.'% of the tutorial sections to unlock this feature. Your current progress is '.$current.'%.';
}
