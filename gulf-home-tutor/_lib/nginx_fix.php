<?php
/*
 * Gulf Home Tutor - make Nginx run send.php, api.php, admin.php and invoice.php, and block /_lib/ and other .php.
 * Command line only (run by deploy.sh as root):  php nginx_fix.php /run/php/phpX.Y-fpm.sock [nginx-dir]
 * - finds every server block whose server_name includes gulfhometutor.com (other sites are not touched)
 * - removes older Gulf Home Tutor PHP rules, then puts the rules at the top of each block,
 *   so they win over any other "location ~ \.php$" rule further down
 * - keeps a backup of each changed file in <nginx-dir>/ght-backups/ (outside the folders Nginx loads)
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$sock = $argv[1] ?? '';
$dir = rtrim($argv[2] ?? '/etc/nginx', '/');
if (!preg_match('~^/[\w./-]+\.sock$~', $sock)) { fwrite(STDERR, "usage: php nginx_fix.php /run/php/phpX.Y-fpm.sock\n"); exit(1); }

$rules = "\n    location ~ ^/(send|api|admin|invoice)\\.php$ { include snippets/fastcgi-php.conf; fastcgi_pass unix:$sock; client_max_body_size 20m; } # GHT-PHP"
       . "\n    location ^~ /_lib/ { deny all; } # GHT-LIB"
       . "\n    location ~ \\.php$ { deny all; } # GHT-DENY";

$files = [];
foreach (array_merge(glob("$dir/sites-enabled/*") ?: [], glob("$dir/conf.d/*.conf") ?: []) as $f) {
    if (preg_match('/\.bak|~$|\.orig$|\.save$/', $f)) continue;   // never treat backups as live config
    $real = realpath($f);
    if ($real && is_file($real) && preg_match('/server_name[^;]*gulfhometutor\.com/', (string)file_get_contents($real))) $files[$real] = true;
}
if (!$files) { echo "No Nginx server block for gulfhometutor.com found.\n"; exit(2); }

$changedFiles = 0;
foreach (array_keys($files) as $file) {
    $src = (string)file_get_contents($file);
    $out = ''; $pos = 0; $blocks = 0;
    while (preg_match('/\bserver\s*\{/', $src, $m, PREG_OFFSET_CAPTURE, $pos)) {
        $start = $m[0][1];
        $open = $start + strlen($m[0][0]);           // just after "{"
        $depth = 1; $i = $open; $len = strlen($src);
        while ($i < $len && $depth > 0) {             // find the matching "}"
            $ch = $src[$i];
            if ($ch === '#') { $nl = strpos($src, "\n", $i); $i = $nl === false ? $len : $nl; continue; }
            if ($ch === '{') $depth++;
            elseif ($ch === '}') $depth--;
            $i++;
        }
        $end = $i;                                     // after the closing "}"
        $block = substr($src, $start, $end - $start);
        $isOurs = preg_match('/server_name[^;]*gulfhometutor\.com/', $block);
        $serves = preg_match('/\b(root|location)\b/', $block);   // skip pure redirect blocks
        if ($isOurs && $serves) {
            $body = substr($block, strlen($m[0][0]));
            $body = preg_replace('/^[^\n]*# GHT-(PHP|LIB|DENY)[^\n]*\n?/m', '', $body);
            $body = preg_replace('~[ \t]*location\s*=\s*/send\.php\s*\{[^}]*\}[ \t]*\n?~', '', $body);
            $block = $m[0][0] . $rules . $body;
            $blocks++;
        }
        $out .= substr($src, $pos, $start - $pos) . $block;
        $pos = $end;
    }
    $out .= substr($src, $pos);
    if ($blocks && $out !== $src) {
        @mkdir("$dir/ght-backups", 0750, true);
        copy($file, "$dir/ght-backups/" . basename($file) . '.' . date('Ymd-His'));
        file_put_contents($file, $out);
        $changedFiles++;
    }
    echo "Nginx: $file -> PHP rules set in $blocks gulfhometutor.com server block(s)\n";
}
exit($changedFiles >= 0 ? 0 : 1);
