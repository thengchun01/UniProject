<?php
function studio_lock_attrs(string $title,string $message,bool $teacher=false): string {
    $url=StudioProgress::uid()?url_path('tutorial.php'):url_path('account.php?mode=login');
    $action=StudioProgress::uid()?'Continue tutorials':'Log in';
    if(!StudioProgress::uid())$message='Log in or create an account to save tutorial progress. '.$message;
    return ' data-studio-lock data-lock-title="'.e($title).'" data-lock-message="'.e($message).'"'
        .($teacher?'':' data-lock-url="'.e($url).'" data-lock-action="'.e($action).'"');
}
function studio_gate_message(array $gate): string {
    if(empty($gate['id']))return 'The tutorial curriculum is not available yet.';
    return 'Complete '.StudioProgress::gateLabel($gate).' and all preceding lessons to unlock this feature.';
}
function studio_gate_attrs(array $gate,string $title): string {
    return studio_lock_attrs($title,studio_gate_message($gate));
}
function studio_gate_overlay(array $gate,string $title): string {
    return '<button type="button" class="studio-gate-overlay" '.studio_gate_attrs($gate,$title).'><span class="studio-gate-content"><span class="studio-gate-icon">'.psm_icon('lock').'</span><strong>'.e($title).'</strong><span>'.e(studio_gate_message($gate)).'</span><span class="studio-gate-hint">View unlock requirements</span></span></button>';
}
