<?php
/*
 * Minimal SMTP client (SSL, AUTH LOGIN). No external libraries needed.
 * The BCC address in the config is only used as an SMTP recipient: it is never written
 * into the email headers, so the person who receives the email cannot see it.
 */
declare(strict_types=1);

if (!function_exists('smtp_send')) {
    function smtp_send(array $c, string $subject, string $body, ?string $replyTo = null): void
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
        // No Bcc header is written, so the BCC recipient stays hidden.

        $data = implode("\r\n", $headers) . "\r\n\r\n" . rtrim(chunk_split(base64_encode($body), 76, "\r\n")) . "\r\n.";
        $cmd($data, [250]);
        fwrite($fp, "QUIT\r\n");
        fclose($fp);
    }
}
