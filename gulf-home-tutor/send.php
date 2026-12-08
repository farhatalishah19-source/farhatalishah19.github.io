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

/* Minimal SMTP client (SSL, AUTH LOGIN). No external libraries needed. */
function smtp_send(array $c, string $subject, string $body, ?string $replyTo): void
{
    $user = (string)$c['smtp_user'];
    $to   = (string)$c['to'];
    $bcc  = trim((string)($c['bcc'] ?? ''));

    $fp = @stream_socket_client($c['smtp_host'] . ':' . (int)$c['smtp_port'], $errno, $errstr, 20);
    if (!$fp) throw new RuntimeException("connect failed: $errstr");
    stream_set_timeout($fp, 20);

    $read = function () use ($fp): string {
        $resp = '';
        while (($line = fgets($fp, 1024)) !== false) {
            $resp .= $line;
            if (strlen($line) < 4 || $line[3] === ' ') break;
        }
        return $resp;
    };
    $cmd = function (?string $line, array $okCodes) use ($fp, $read): string {
        if ($line !== null) fwrite($fp, $line . "\r\n");
        $resp = $read();
        if (!in_array((int)substr($resp, 0, 3), $okCodes, true)) {
            throw new RuntimeException('SMTP error: ' . trim($resp));
        }
        return $resp;
    };

    $cmd(null, [220]);
    $cmd('EHLO gulfhometutor.com', [250]);
    $cmd('AUTH LOGIN', [334]);
    $cmd(base64_encode($user), [334]);
    $cmd(base64_encode((string)$c['smtp_pass']), [235]);
    $cmd("MAIL FROM:<$user>", [250]);
    $cmd("RCPT TO:<$to>", [250, 251]);
    if ($bcc !== '' && filter_var($bcc, FILTER_VALIDATE_EMAIL)) $cmd("RCPT TO:<$bcc>", [250, 251]);
    $cmd('DATA', [354]);

    $headers = [
        'From: =?UTF-8?B?' . base64_encode('Gulf Home Tutor') . "?= <$user>",
        "To: <$to>",
        'Subject: =?UTF-8?B?' . base64_encode($subject) . '?=',
        'Date: ' . date(DATE_RFC2822),
        'Message-ID: <' . bin2hex(random_bytes(12)) . '@gulfhometutor.com>',
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: base64',
    ];
    if ($replyTo) $headers[] = "Reply-To: <$replyTo>";
    // Note: no Bcc header is written, so the BCC recipient stays hidden.

    $data = implode("\r\n", $headers) . "\r\n\r\n" . rtrim(chunk_split(base64_encode($body), 76, "\r\n")) . "\r\n.";
    $cmd($data, [250]);
    fwrite($fp, "QUIT\r\n");
    fclose($fp);
}
