<?php
/*
 * Gulf Home Tutor - shared helpers for api.php and admin.php.
 * This folder (/_lib/) is blocked from the web by Nginx; files here are only included by PHP.
 *
 * Private data lives OUTSIDE the website folder:
 *   /var/lib/gulfhometutor/teachers/<id>.json   teacher records (incl. phone, CNIC)
 *   /var/lib/gulfhometutor/uploads/<id>/        degree and CNIC files
 *   /etc/gulfhometutor/mail.php                 SMTP settings (see send.php)
 *   /etc/gulfhometutor/admin.php                admin login (user + password hash)
 */
declare(strict_types=1);

const GHT_DATA = '/var/lib/gulfhometutor';
const GHT_CONF = '/etc/gulfhometutor';

const GHT_SUBJECTS = ['Mathematics', 'Science', 'English', 'Urdu', 'Quran & Tajweed', 'Arabic', 'Islamic Studies', 'Exam Prep', 'Computer Science'];
const GHT_GRADES   = ['K-12', 'High School', 'College', 'Test Prep'];
const GHT_DAYS     = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
const GHT_TIMEZONES = [
    'PKT' => 'Pakistan time (PKT, UTC+5)',
    'GST' => 'UAE / Oman time (GST, UTC+4)',
    'AST' => 'Saudi / Qatar / Kuwait / Bahrain time (AST, UTC+3)',
];
const GHT_DOCS = [
    'degree_doc' => 'Current degree',
    'cnic_front' => 'CNIC front',
    'cnic_back'  => 'CNIC back',
];
const GHT_MAX_UPLOAD = 5 * 1024 * 1024; // 5 MB per file
const GHT_MIME_EXT = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

function ght_dir(string $sub): string
{
    $d = GHT_DATA . '/' . $sub;
    if (!is_dir($d)) {
        @mkdir($d, 0750, true);
    }
    return $d;
}

/** Simple sliding-window rate limit. Returns false when the limit is reached. */
function ght_rate_ok(string $key, int $max, int $windowSeconds): bool
{
    $f = ght_dir('ratelimit') . '/' . hash('sha256', $key);
    $now = time();
    $fp = @fopen($f, 'c+');
    if (!$fp) return true;
    flock($fp, LOCK_EX);
    $hits = json_decode((string)stream_get_contents($fp), true);
    $hits = array_values(array_filter(is_array($hits) ? $hits : [], fn($t) => is_int($t) && $t > $now - $windowSeconds));
    $ok = count($hits) < $max;
    if ($ok) $hits[] = $now;
    ftruncate($fp, 0);
    rewind($fp);
    fwrite($fp, json_encode($hits));
    flock($fp, LOCK_UN);
    fclose($fp);
    return $ok;
}

function ght_ip(): string
{
    return (string)($_SERVER['REMOTE_ADDR'] ?? '0');
}

function ght_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    session_name('ghtsid');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function ght_csrf_token(): string
{
    ght_session();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}

function ght_csrf_ok(?string $t): bool
{
    ght_session();
    return is_string($t) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $t);
}

/** Strip control characters and limit length. */
function ght_clean($s, int $max): string
{
    $s = is_scalar($s) ? (string)$s : '';
    $s = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $s) ?? '';
    return mb_substr(trim($s), 0, $max);
}

function ght_pick_list($values, array $allowed): array
{
    $values = is_array($values) ? $values : [];
    return array_values(array_intersect($allowed, array_map('strval', $values)));
}

function ght_valid_time(string $t): bool
{
    return (bool)preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $t);
}

/* ---------- teacher storage ---------- */

function ght_valid_id(string $id): bool
{
    return (bool)preg_match('/^[a-f0-9]{16}$/', $id);
}

function teacher_file(string $id): string
{
    if (!ght_valid_id($id)) throw new InvalidArgumentException('bad id');
    return ght_dir('teachers') . "/$id.json";
}

function teacher_load(string $id): ?array
{
    if (!ght_valid_id($id)) return null;
    $f = teacher_file($id);
    if (!is_file($f)) return null;
    $t = json_decode((string)file_get_contents($f), true);
    return is_array($t) ? $t : null;
}

function teacher_save(array $t): void
{
    $f = teacher_file($t['id']);
    $tmp = $f . '.tmp' . bin2hex(random_bytes(4));
    file_put_contents($tmp, json_encode($t, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod($tmp, 0640);
    rename($tmp, $f);
}

/** @return array<int,array> newest first */
function teachers_all(): array
{
    $out = [];
    foreach (glob(ght_dir('teachers') . '/*.json') ?: [] as $f) {
        $t = json_decode((string)file_get_contents($f), true);
        if (is_array($t) && isset($t['id'])) $out[] = $t;
    }
    usort($out, fn($a, $b) => strcmp((string)($b['created'] ?? ''), (string)($a['created'] ?? '')));
    return $out;
}

function teacher_by_email(string $email): ?array
{
    $email = strtolower(trim($email));
    foreach (teachers_all() as $t) {
        if (($t['email'] ?? '') === $email) return $t;
    }
    return null;
}

/** Only the fields that may appear on the public website. No contact or personal details. */
function teacher_public(array $t): array
{
    $parts = preg_split('/\s+/', trim((string)($t['profile']['name'] ?? ''))) ?: [];
    $first = $parts[0] ?? 'Tutor';
    $lastInitial = count($parts) > 1 ? mb_strtoupper(mb_substr((string)end($parts), 0, 1)) . '.' : '';
    $a = $t['availability'] ?? [];
    return [
        'id'       => $t['id'],
        'name'     => trim("$first $lastInitial"),
        'title'    => (string)($t['profile']['title'] ?? ''),
        'subjects' => array_values($t['profile']['subjects'] ?? []),
        'grades'   => array_values($t['profile']['grades'] ?? []),
        'exp'      => (int)($t['profile']['experience'] ?? 0),
        'degree'   => (string)($t['profile']['degree'] ?? ''),
        'bio'      => (string)($t['profile']['bio'] ?? ''),
        'rate'     => (int)($t['rate'] ?? 1500),
        'days'     => array_values($a['days'] ?? []),
        'from'     => (string)($a['from'] ?? ''),
        'to'       => (string)($a['to'] ?? ''),
        'tz'       => (string)($a['tz'] ?? ''),
    ];
}

function ght_mail_config(): ?array
{
    $f = GHT_CONF . '/mail.php';
    if (!is_readable($f)) return null;
    $c = require $f;
    return is_array($c) ? $c : null;
}

/* ---------- student storage (private: never shown on the website) ---------- */

const GHT_STUDENT_GRADES = ['KG / Early Years', 'Grade 1-5', 'Grade 6-8', 'Grade 9-10 / GCSE / IGCSE / O Level', 'Grade 11-12 / A Level / IB DP', 'College / University', 'Adult learner'];
const GHT_CURRICULA = ['UAE Ministry (MOE)', 'Saudi Ministry (MOE)', 'Qatar Ministry (MOEHE)', 'Kuwait Ministry (MOE)', 'Oman Ministry (MOE)', 'Bahrain Ministry (MOE)', 'British (IGCSE, O Level & A Level)', 'American (Common Core, AP & SAT)', 'IB (PYP, MYP & DP)', 'Indian (CBSE / ICSE)', 'Pakistani (FBISE: Matric & FSc)', 'Quran & Islamic Studies', 'Other'];
const GHT_COUNTRIES = ['UAE', 'Saudi Arabia', 'Qatar', 'Oman', 'Kuwait', 'Bahrain', 'Pakistan', 'Other'];

function student_file(string $id): string
{
    if (!ght_valid_id($id)) throw new InvalidArgumentException('bad id');
    return ght_dir('students') . "/$id.json";
}

function student_load(string $id): ?array
{
    if (!ght_valid_id($id)) return null;
    $f = student_file($id);
    if (!is_file($f)) return null;
    $s = json_decode((string)file_get_contents($f), true);
    return is_array($s) ? $s : null;
}

function student_save(array $s): void
{
    $f = student_file($s['id']);
    $tmp = $f . '.tmp' . bin2hex(random_bytes(4));
    file_put_contents($tmp, json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    @chmod($tmp, 0640);
    rename($tmp, $f);
}

/** @return array<int,array> newest first */
function students_all(): array
{
    $out = [];
    foreach (glob(ght_dir('students') . '/*.json') ?: [] as $f) {
        $s = json_decode((string)file_get_contents($f), true);
        if (is_array($s) && isset($s['id'])) $out[] = $s;
    }
    usort($out, fn($a, $b) => strcmp((string)($b['created'] ?? ''), (string)($a['created'] ?? '')));
    return $out;
}

function student_by_email(string $email): ?array
{
    $email = strtolower(trim($email));
    foreach (students_all() as $s) {
        if (($s['email'] ?? '') === $email) return $s;
    }
    return null;
}
