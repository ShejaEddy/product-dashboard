<?php

$root = dirname(__DIR__, 2);
$names = ['login', 'today', 'tickets', 'reporter-filter', 'reminders', 'personal-reminders', 'reminder-schedules', 'investigations', 'investigations-email', 'investigations-people', 'actions', 'drafts', 'draft-detail', 'draft-delete-confirmation', 'draft-discard-confirmation', 'settings', 'email', 'activity', 'reports', 'my-day', 'ticket', 'ticket-manage', 'conversation', 'investigation', 'new-reminder', 'new-reminder-options', 'reminder', 'reminder-validation', 'reminder-error', 'reminder-saved', 'intake', 'shortcuts', 'bulk-preview', 'standup', 'standup-agenda', 'standup-examination', 'held-discussion', 'save-filter', 'bulk-reminders', 'closure', 'notifications', 'image-viewer', 'received-reply', 'investigation-result', 'bulk-investigations', 'bulk-investigation-results', 'review-labels', 'review-label-preview', 'review-label-confirmation', 'assistant-request', 'assistant-result', 'ai-notifications'];
$folder = $root.'/storage/framework/testing/contact-sheets';
if (! is_dir($folder)) {
    mkdir($folder, 0775, true);
}
foreach (['en', 'de'] as $locale) {
    foreach ([1440, 1024, 768, 390] as $width) {
        $sheet = imagecreatetruecolor(1440, (int) ceil(count($names) / 6) * 380);
        imagefill($sheet, 0, 0, imagecolorallocate($sheet, 235, 239, 234));
        $ink = imagecolorallocate($sheet, 25, 61, 48);
        foreach ($names as $index => $name) {
            $path = $root.'/tests/Browser/specs/visual.spec.js-snapshots/'.$locale.'-'.$width.'-'.$name.'-linux.png';
            if (! is_file($path)) {
                throw new RuntimeException('Missing screenshot: '.$name);
            }
            $source = imagecreatefrompng($path);
            $ratio = min(224 / imagesx($source), 348 / imagesy($source));
            $left = ($index % 6) * 240;
            $top = intdiv($index, 6) * 380;
            imagestring($sheet, 3, $left + 8, $top + 6, $name, $ink);
            $w = (int) round(imagesx($source) * $ratio);
            $h = (int) round(imagesy($source) * $ratio);
            imagecopyresampled($sheet, $source, $left + 8, $top + 26, 0, 0, $w, $h, imagesx($source), imagesy($source));
            imagedestroy($source);
        }
        imagepng($sheet, $folder.'/'.$locale.'-'.$width.'.png');
        imagedestroy($sheet);
    }
}
echo "Eight screenshot contact sheets created.\n";
