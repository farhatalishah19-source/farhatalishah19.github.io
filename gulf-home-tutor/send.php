<?php
/*
 * Gulf Home Tutor - form notification.
 * Receives a form submission (JSON) from index.html and emails it through Gmail SMTP.
 *
 * Settings (SMTP login, recipient, hidden BCC) live OUTSIDE the website folder in:
 *   /etc/gulfhometutor/mail.php
 * so no password or private address is ever in this public file. Example of that file:
 *   <?php return [
 *     'smtp_host' => 'ssl://smtp.gmail.com', 'smtp_port' => 465,
 *     'smtp_user' => 'you@gmail.com', 'smtp_pass' => 'gmail-app-password',
 *     'to' => 'you@gmail.com', 'bcc' => 'hidden-copy@example.com',
 *   ];
 * The BCC address is only used as an SMTP recipient: it is never written into the
 * email headers, so the person who receives the email cannot see it.
 */
declare(strict_types=1);
require __DIR__ . '/_lib/mail.php';
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

function out(int $code, array $data): void { http_response_code($code); echo json_encode($data); exit; }

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(405, ['ok' => false, 'error' => 'POST only']);

$cfgFile = '/etc/gulfhometutor/mail.php';
if (!is_readable($cfgFile)) out(500, ['ok' => false, 'error' => 'Mail is not configured']);
$cfg = require $cfgFile;

$raw = file_get_contents('php://input', false, null, 0, 20000);
$d = json_decode($raw ?: '', true);
if (!is_array($d)) out(400, ['ok' => false, 'error' => 'Bad request']);

// Honeypot: real visitors never fill this hidden field.
if (!empty($d['website'])) out(200, ['ok' => true]);

// Rate limit: at most 5 submissions per IP every 10 minutes.
$ip = (string)($_SERVER['REMOTE_ADDR'] ?? '0');
$rl = sys_get_temp_dir() . '/ght_rl_' . md5($ip);
$now = time();
$hits = json_decode((string)@file_get_contents($rl), true);
$hits = array_values(array_filter(is_array($hits) ? $hits : [], fn($t) => is_int($t) && $t > $now - 600));
if (count($hits) >= 5) out(429, ['ok' => false, 'error' => 'Too many requests, please try again later']);
$hits[] = $now;
@file_put_contents($rl, json_encode($hits), LOCK_EX);

$clean = fn(string $s, int $max) => mb_substr(trim(preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/u', ' ', $s) ?? ''), 0, $max);
$form = $clean(preg_replace('/[^\p{L}\p{N} \-]/u', '', (string)($d['form'] ?? 'Form')) ?? 'Form', 60) ?: 'Form';
$fields = is_array($d['fields'] ?? null) ? $d['fields'] : [];

$lines = [];
foreach ($fields as $k => $v) {
    if (count($lines) >= 20) break;
    if (!is_scalar($v)) continue;
    $lines[] = $clean(str_replace(["\r", "\n"], ' ', (string)$k), 60) . ': ' . $clean((string)$v, 1000);
}
if (!$lines) out(400, ['ok' => false, 'error' => 'Empty form']);

$body = "New form submission on gulfhometutor.com\n"
      . "Form: $form\n\n"
      . implode("\n", $lines) . "\n\n"
      . 'Received: ' . gmdate('Y-m-d H:i') . " UTC\n"
      . "Visitor IP: $ip\n";
$replyTo = filter_var((string)($fields['Email'] ?? ''), FILTER_VALIDATE_EMAIL) ?: null;

try {
    smtp_send($cfg, "New $form - Gulf Home Tutor", $body, $replyTo);
    out(200, ['ok' => true]);
} catch (Throwable $e) {
    error_log('gulfhometutor send.php: ' . $e->getMessage());
    out(502, ['ok' => false, 'error' => 'Could not send email']);
}
