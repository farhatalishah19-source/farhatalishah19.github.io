<?php
/*
 * Gulf Home Tutor - extra API actions (included by api.php).
 *   password_forgot, password_reset            reset a student's or teacher's password by email
 *   book, busy                                 save a booking (no double booking); busy slots for tutors
 *   code_check                                 discount / referral code
 *   student_bookings, review                   parent's classes and invoices; review a completed class
 *   teacher_media                              teacher uploads photo + intro video (admin approves)
 *   photo                                      approved tutor photo
 *   public_config                              social links and analytics IDs set in the admin panel
 */
declare(strict_types=1);

function ght_code_lookup(string $code): ?array
{
    $code = strtoupper(trim($code));
    if ($code === '') return null;
    $s = ght_settings();
    foreach ($s['coupons'] as $c) {
        if (!empty($c['active']) && strtoupper((string)$c['code']) === $code) {
            return ['type' => 'coupon', 'code' => $code, 'percent' => max(0, min(100, (int)$c['percent'])), 'label' => (string)($c['note'] ?? '')];
        }
    }
    if ($st = student_by_ref($code)) {
        return ['type' => 'referral', 'code' => $code, 'percent' => max(0, min(100, (int)$s['referral_percent'])), 'referrer_id' => $st['id'], 'label' => 'Referral from a friend'];
    }
    return null;
}

function ght_extra_action(string $action, string $method): void
{
    switch ($action) {

    /* ---------------- password reset ---------------- */
    case 'password_forgot':
        if ($method !== 'POST') out(405, ['ok' => false, 'error' => 'POST only']);
        if (!ght_rate_ok('forgot|' . ght_ip(), 5, 3600)) out(429, ['ok' => false, 'error' => 'Too many requests. Please try again in an hour.']);
        $role = ($_POST['role'] ?? '') === 'teacher' ? 'teacher' : 'student';
        $email = strtolower(ght_clean($_POST['email'] ?? '', 120));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) out(422, ['ok' => false, 'error' => 'Please enter a valid email address.']);
        if (!ght_mail_config()) out(503, ['ok' => false, 'error' => 'Password reset by email is not set up yet. Please contact us on WhatsApp.']);
        $acc = ght_account_by_email($role, $email);
        if ($acc) {
            $raw = bin2hex(random_bytes(24));
            $r = ['id' => ght_new_id(), 'created' => gmdate('c'), 'role' => $role, 'account_id' => $acc['id'],
                  'hash' => hash('sha256', $raw), 'expires' => time() + 3600, 'used' => false];
            ent_save('resets', $r);
            $link = GHT_SITE_URL . '/?reset=' . $r['id'] . '.' . $raw . '#reset';
            ght_defer(fn() => ght_mail_to($email, 'Reset your Gulf Home Tutor password',
                "We received a request to reset your password.\n\nOpen this link within 1 hour to choose a new password:\n$link\n\n"
                . "If you did not ask for this, you can ignore this email. Your password stays the same.\n\nGulf Home Tutor"));
        }
        // Same answer whether or not the email exists, so nobody can check who is registered.
        out(200, ['ok' => true]);

    case 'password_reset':
        if ($method !== 'POST') out(405, ['ok' => false, 'error' => 'POST only']);
        if (!ght_rate_ok('reset|' . ght_ip(), 10, 3600)) out(429, ['ok' => false, 'error' => 'Too many attempts. Please try again later.']);
        [$rid, $raw] = array_pad(explode('.', (string)($_POST['token'] ?? ''), 2), 2, '');
        $pass = (string)($_POST['password'] ?? '');
        $r = ent_load('resets', $rid);
        if (!$r || $r['used'] || $r['expires'] < time() || !hash_equals((string)$r['hash'], hash('sha256', $raw))) {
            out(400, ['ok' => false, 'error' => 'This reset link is invalid or has expired. Please ask for a new one.']);
        }
        if (strlen($pass) < 8) out(422, ['ok' => false, 'error' => 'Your new password must be at least 8 characters.']);
        $acc = $r['role'] === 'teacher' ? teacher_load($r['account_id']) : student_load($r['account_id']);
        if (!$acc) out(400, ['ok' => false, 'error' => 'Account not found.']);
        $acc['password_hash'] = password_hash($pass, PASSWORD_DEFAULT);
        ght_account_save($r['role'], $acc);
        $r['used'] = true; ent_save('resets', $r);
        out(200, ['ok' => true, 'role' => $r['role']]);

    /* ---------------- bookings ---------------- */
    case 'book':
        if ($method !== 'POST') out(405, ['ok' => false, 'error' => 'POST only']);
        if (!ght_rate_ok('book|' . ght_ip(), 12, 3600)) out(429, ['ok' => false, 'error' => 'Too many bookings from your network. Please try again later.']);
        if (!empty($_POST['website'])) out(200, ['ok' => true]);
        $p = $_POST; $errors = [];
        $kind = ($p['kind'] ?? '') === 'plan' ? 'plan' : 'demo';
        $name = ght_clean($p['name'] ?? '', 80);
        $phone = ght_clean($p['phone'] ?? '', 30);
        $email = strtolower(ght_clean($p['email'] ?? '', 120));
        $grade = ght_clean($p['grade'] ?? '', 60);
        $subjects = [];
        foreach ((array)($p['subjects'] ?? []) as $sub) { $sub = ght_clean($sub, 80); if ($sub !== '' && count($subjects) < 15) $subjects[] = $sub; }
        if ($kind === 'demo' && mb_strlen($name) < 2) $errors[] = 'Name';
        if (!preg_match('/^\+?[0-9 \-]{8,20}$/', $phone)) $errors[] = 'Phone / WhatsApp number';
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Email';
        if (!$subjects) $errors[] = 'Subject';
        if (($p['consent'] ?? '') !== 'yes') $errors[] = 'Agreement to the Student Safety Policy';

        $start = null; $len = 60; $tutor = null;
        if ($kind === 'demo') {
            $ts = strtotime((string)($p['start_utc'] ?? ''));
            if (!$ts || $ts < time() - 3600 || $ts > time() + 200 * 86400) $errors[] = 'Preferred time';
            else $start = $ts;
            $len = in_array((int)($p['length'] ?? 60), [30, 60, 90, 120], true) ? (int)$p['length'] : 60;
            $tid = (string)($p['tutor_id'] ?? '');
            if ($tid !== '') {
                $tutor = teacher_load($tid);
                if (!$tutor || $tutor['status'] !== 'approved') $errors[] = 'Tutor';
            }
        }
        if ($errors) out(422, ['ok' => false, 'error' => 'Please check: ' . implode(', ', $errors) . '.']);

        // No double booking: the same tutor cannot have two active classes that overlap.
        if ($tutor && $start) {
            $end = $start + $len * 60;
            foreach (ent_all('bookings') as $b) {
                if (($b['tutor_id'] ?? '') !== $tutor['id'] || !in_array($b['status'], ['new', 'confirmed'], true) || empty($b['start_ts'])) continue;
                $bs = (int)$b['start_ts']; $be = $bs + (int)$b['length'] * 60;
                if ($start < $be && $end > $bs) out(409, ['ok' => false, 'error' => 'This tutor already has a class at that time. Please choose another time or another tutor.']);
            }
        }

        $code = ght_code_lookup((string)($p['code'] ?? ''));
        ght_session();
        $details = [];
        foreach ((array)($p['details'] ?? []) as $k => $v) { if (count($details) < 20 && is_scalar($v)) $details[ght_clean((string)$k, 40)] = ght_clean((string)$v, 300); }
        $b = [
            'id' => ght_new_id(), 'created' => gmdate('c'), 'status' => 'new', 'kind' => $kind,
            'tutor_id' => $tutor['id'] ?? '', 'tutor_name' => $tutor ? $tutor['profile']['name'] : ght_clean($p['tutor_name'] ?? '', 80),
            'start_ts' => $start, 'length' => $len,
            'parent_time' => ght_clean($p['parent_time'] ?? '', 120), 'tutor_time' => ght_clean($p['tutor_time'] ?? '', 120),
            'name' => $name, 'phone' => $phone, 'email' => $email, 'grade' => $grade, 'subjects' => $subjects,
            'plan' => ght_clean($p['plan'] ?? '', 120), 'currency' => preg_match('/^[A-Z]{3}$/', (string)($p['currency'] ?? '')) ? $p['currency'] : '',
            'code' => $code['code'] ?? '', 'discount' => $code['percent'] ?? 0, 'referrer_id' => $code['referrer_id'] ?? '',
            'student_id' => (string)($_SESSION['student_id'] ?? ''), 'details' => $details,
            'consent_at' => gmdate('c'), 'reminders' => ['h24' => false, 'h1' => false], 'invoice_id' => '',
        ];
        ent_save('bookings', $b);

        $lines = "Kind: " . ($kind === 'demo' ? 'Free demo class' : 'Custom study plan request') . "\n"
            . ($b['tutor_name'] ? "Tutor: {$b['tutor_name']}\n" : '')
            . ($b['parent_time'] ? "Parent's time: {$b['parent_time']}\n" : '') . ($b['tutor_time'] ? "Tutor's time: {$b['tutor_time']}\n" : '')
            . "Name: $name\nPhone / WhatsApp: $phone\n" . ($email ? "Email: $email\n" : '')
            . "Grade: $grade\nSubjects: " . implode(', ', $subjects) . "\n" . ($b['plan'] ? "Plan: {$b['plan']}\n" : '')
            . ($b['code'] ? "Code: {$b['code']} ({$b['discount']}% off)\n" : '');
        foreach ($details as $k => $v) $lines .= "$k: $v\n";
        ght_defer(function () use ($lines, $email, $name) {
            ght_mail_admin('New booking - Gulf Home Tutor', "A new booking was made on gulfhometutor.com.\n\n$lines\nManage it: " . GHT_SITE_URL . "/admin.php?tab=bookings\n", $email ?: null);
            if ($email) {
                ght_mail_to($email, 'We received your booking - Gulf Home Tutor',
                    "Assalam o Alaikum $name,\n\nThank you for booking with Gulf Home Tutor. We have received your request and will confirm it shortly on WhatsApp or email.\n\n$lines\nAll classes are online on our LMS, recorded and monitored 24/7.\n\nGulf Home Tutor\n" . GHT_SITE_URL . "\n");
            }
        });
        out(200, ['ok' => true, 'id' => $b['id']]);

    case 'busy':
        // Busy time ranges of approved tutors (no names or contact details).
        $list = [];
        $now = time();
        foreach (ent_all('bookings') as $b) {
            if (empty($b['tutor_id']) || empty($b['start_ts']) || !in_array($b['status'], ['new', 'confirmed'], true)) continue;
            if ((int)$b['start_ts'] + (int)$b['length'] * 60 < $now) continue;
            $list[] = ['tutor_id' => $b['tutor_id'], 'start' => (int)$b['start_ts'], 'end' => (int)$b['start_ts'] + (int)$b['length'] * 60];
        }
        header('Cache-Control: no-store');
        out(200, ['ok' => true, 'busy' => $list]);

    case 'code_check':
        if (!ght_rate_ok('code|' . ght_ip(), 30, 600)) out(429, ['ok' => false, 'error' => 'Too many tries. Please wait a few minutes.']);
        $c = ght_code_lookup((string)($_GET['code'] ?? ''));
        if (!$c) out(404, ['ok' => false, 'error' => 'This code is not valid.']);
        out(200, ['ok' => true, 'code' => $c['code'], 'type' => $c['type'], 'percent' => $c['percent'], 'label' => $c['label']]);

    /* ---------------- parent dashboard + reviews ---------------- */
    case 'student_bookings':
        ght_session();
        $s = student_load((string)($_SESSION['student_id'] ?? ''));
        if (!$s) out(401, ['ok' => false, 'error' => 'Please log in again.']);
        $reviewed = [];
        foreach (ent_all('reviews') as $r) $reviewed[$r['booking_id']] = $r['status'];
        $out = [];
        foreach (ent_all('bookings') as $b) {
            if ($b['student_id'] !== $s['id'] && ($b['email'] === '' || $b['email'] !== $s['email'])) continue;
            $inv = $b['invoice_id'] ? ent_load('invoices', $b['invoice_id']) : null;
            $out[] = [
                'id' => $b['id'], 'kind' => $b['kind'], 'status' => $b['status'], 'tutor_name' => $b['tutor_name'], 'has_tutor' => $b['tutor_id'] !== '',
                'start_ts' => $b['start_ts'], 'length' => $b['length'], 'subjects' => $b['subjects'], 'plan' => $b['plan'],
                'invoice' => $inv ? ['url' => GHT_SITE_URL . '/invoice.php?id=' . $inv['id'] . '&t=' . $inv['token'], 'amount' => $inv['amount'], 'currency' => $inv['currency'], 'status' => $inv['status']] : null,
                'review' => $reviewed[$b['id']] ?? '',
            ];
        }
        if (empty($s['ref_code'])) { $s['ref_code'] = ght_referral_code(); student_save($s); }
        out(200, ['ok' => true, 'bookings' => $out, 'ref_code' => $s['ref_code'], 'ref_percent' => (int)ght_settings()['referral_percent']]);

    case 'review':
        if ($method !== 'POST') out(405, ['ok' => false, 'error' => 'POST only']);
        ght_session();
        $s = student_load((string)($_SESSION['student_id'] ?? ''));
        if (!$s) out(401, ['ok' => false, 'error' => 'Please log in again.']);
        $b = ent_load('bookings', (string)($_POST['booking_id'] ?? ''));
        if (!$b || ($b['student_id'] !== $s['id'] && $b['email'] !== $s['email'])) out(404, ['ok' => false, 'error' => 'Class not found.']);
        if ($b['status'] !== 'completed' || $b['tutor_id'] === '') out(422, ['ok' => false, 'error' => 'You can review a tutor after the class is completed.']);
        foreach (ent_all('reviews') as $r) if ($r['booking_id'] === $b['id']) out(409, ['ok' => false, 'error' => 'You have already reviewed this class.']);
        $rating = (int)($_POST['rating'] ?? 0);
        $text = ght_clean($_POST['text'] ?? '', 600);
        if ($rating < 1 || $rating > 5) out(422, ['ok' => false, 'error' => 'Please choose 1 to 5 stars.']);
        $first = preg_split('/\s+/', trim((string)$s['parent_name'] ?: (string)$s['student_name']))[0] ?? 'Parent';
        ent_save('reviews', ['id' => ght_new_id(), 'created' => gmdate('c'), 'booking_id' => $b['id'], 'tutor_id' => $b['tutor_id'],
            'student_id' => $s['id'], 'reviewer' => mb_substr($first, 0, 30), 'country' => $s['country'], 'rating' => $rating, 'text' => $text, 'status' => 'pending']);
        ght_defer(fn() => ght_mail_admin('New review waiting for approval - Gulf Home Tutor', "A parent left a $rating-star review for {$b['tutor_name']}.\n\n$text\n\nApprove it: " . GHT_SITE_URL . "/admin.php?tab=reviews\n"));
        out(200, ['ok' => true]);

    /* ---------------- tutor photo + intro video ---------------- */
    case 'teacher_media':
        if ($method !== 'POST') out(405, ['ok' => false, 'error' => 'POST only']);
        ght_session();
        $t = teacher_load((string)($_SESSION['teacher_id'] ?? ''));
        if (!$t) out(401, ['ok' => false, 'error' => 'Please log in again.']);
        $changed = false;
        $f = $_FILES['photo'] ?? null;
        if ($f && ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if ($f['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name']) || $f['size'] > 2 * 1024 * 1024) out(422, ['ok' => false, 'error' => 'The photo must be a JPG, PNG or WebP under 2 MB.']);
            $mime = (string)(new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
            $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'][$mime] ?? null;
            if (!$ext) out(422, ['ok' => false, 'error' => 'The photo must be a JPG, PNG or WebP under 2 MB.']);
            $dir = ght_dir('uploads') . '/' . $t['id'];
            @mkdir($dir, 0750, true);
            foreach (glob("$dir/photo_pending.*") ?: [] as $old) @unlink($old);
            if (!move_uploaded_file($f['tmp_name'], "$dir/photo_pending.$ext")) out(500, ['ok' => false, 'error' => 'Could not save the photo.']);
            @chmod("$dir/photo_pending.$ext", 0640);
            $t['media']['photo_pending'] = "photo_pending.$ext";
            $changed = true;
        }
        $url = trim((string)($_POST['video'] ?? ''));
        if ($url !== '') {
            if (!preg_match('~^https?://(?:www\.|m\.)?(?:youtube\.com/(?:watch\?v=|shorts/|embed/)|youtu\.be/)([A-Za-z0-9_-]{11})~', $url, $m)) {
                out(422, ['ok' => false, 'error' => 'Please paste a YouTube link (youtube.com or youtu.be).']);
            }
            $t['media']['video_pending'] = $m[1];
            $changed = true;
        }
        if (!$changed) out(422, ['ok' => false, 'error' => 'Choose a photo or paste a video link.']);
        $t['media']['status'] = 'pending';
        teacher_save($t);
        ght_defer(fn() => ght_mail_admin('Tutor photo or video waiting for approval', "{$t['profile']['name']} uploaded a new photo or intro video.\n\nReview it: " . GHT_SITE_URL . "/admin.php?tab=approved\n"));
        out(200, ['ok' => true]);

    case 'photo':
        $t = teacher_load((string)($_GET['id'] ?? ''));
        $file = $t['media']['photo'] ?? '';
        if (!$t || $t['status'] !== 'approved' || $file === '') { http_response_code(404); exit; }
        $path = ght_dir('uploads') . '/' . $t['id'] . '/' . basename($file);
        if (!is_file($path)) { http_response_code(404); exit; }
        $ext = pathinfo($path, PATHINFO_EXTENSION);
        header('Content-Type: ' . (['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'application/octet-stream'));
        header('Cache-Control: public, max-age=86400');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;

    case 'public_config':
        $s = ght_settings();
        header('Cache-Control: public, max-age=300');
        out(200, ['ok' => true, 'social' => $s['social'], 'ga4' => $s['ga4'], 'meta_pixel' => $s['meta_pixel'], 'referral_percent' => (int)$s['referral_percent']]);
    }
}
