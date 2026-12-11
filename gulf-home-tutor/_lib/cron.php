<?php
/*
 * Gulf Home Tutor - scheduled jobs (run by cron, command line only).
 *   php cron.php reminders   email the parent and the tutor 24 hours and 1 hour before each confirmed class
 * Installed by deploy.sh in /etc/cron.d/gulfhometutor (every 15 minutes).
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/common.php';
require __DIR__ . '/mail.php';

$job = $argv[1] ?? '';
if ($job !== 'reminders') { fwrite(STDERR, "usage: php cron.php reminders\n"); exit(1); }
if (!ght_mail_config()) { echo "email not set up, skipping\n"; exit(0); }

$now = time();
$sent = 0;
foreach (ent_all('bookings') as $b) {
    if ($b['status'] !== 'confirmed' || empty($b['start_ts'])) continue;
    $left = (int)$b['start_ts'] - $now;
    if ($left <= 0) continue;
    $which = null;
    if ($left <= 3600 + 300 && empty($b['reminders']['h1'])) $which = 'h1';
    elseif ($left <= 86400 && $left > 3600 + 300 && empty($b['reminders']['h24'])) $which = 'h24';
    if (!$which) continue;

    $when = $which === 'h1' ? 'in about 1 hour' : 'tomorrow (within 24 hours)';
    $subj = implode(', ', $b['subjects']);
    if ($b['email']) {
        ght_mail_to($b['email'], 'Class reminder - Gulf Home Tutor',
            "Assalam o Alaikum {$b['name']},\n\nThis is a reminder that your class starts $when.\n\n"
            . ($b['tutor_name'] ? "Tutor: {$b['tutor_name']}\n" : '') . "Subjects: $subj\n"
            . ($b['parent_time'] ? "Time (your time): {$b['parent_time']}\n" : '')
            . "\nPlease log in to the LMS a few minutes early: https://lms.learnexa.tech/login/index.php\n\nGulf Home Tutor\n");
    }
    if ($b['tutor_id'] && ($t = teacher_load($b['tutor_id']))) {
        ght_mail_to($t['email'], 'Class reminder - Gulf Home Tutor',
            "Dear {$t['profile']['name']},\n\nYou have a class $when.\n\nStudent grade: {$b['grade']}\nSubjects: $subj\n"
            . ($b['tutor_time'] ? "Time (your time): {$b['tutor_time']}\n" : '')
            . "\nReminder: all lectures are recorded and monitored. Never share or ask for personal details.\n\nGulf Home Tutor\n");
    }
    $b['reminders'][$which] = true;
    if ($which === 'h1') $b['reminders']['h24'] = true;
    ent_save('bookings', $b);
    $sent++;
}
echo "reminders sent: $sent\n";
