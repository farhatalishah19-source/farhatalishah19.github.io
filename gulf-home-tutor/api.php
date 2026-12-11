<?php
/*
 * Gulf Home Tutor - teacher API.
 *   GET  api.php?action=public_teachers   approved teachers, public fields only
 *   POST api.php?action=register          teacher registration (multipart, with documents)
 *   POST api.php?action=login             teacher login
 *   POST api.php?action=logout
 *   GET  api.php?action=me                logged-in teacher's own status and details
 *   POST api.php?action=availability      logged-in teacher updates days and timing
 * POST requests must send the header "X-Requested-With: fetch" (blocks cross-site form posts).
 */
declare(strict_types=1);
require __DIR__ . '/_lib/common.php';
require __DIR__ . '/_lib/mail.php';
require __DIR__ . '/_lib/api_more.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function out(int $code, array $data): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    ght_run_deferred();   // emails are sent after the answer
    exit;
}

$action = (string)($_GET['action'] ?? '');
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

if ($method === 'POST' && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'fetch') {
    out(403, ['ok' => false, 'error' => 'Forbidden']);
}

switch ($action) {

    case 'public_teachers':
        $list = [];
        $revs = [];
        foreach (ent_all('reviews') as $r) if ($r['status'] === 'approved') $revs[$r['tutor_id']][] = $r;
        foreach (teachers_all() as $t) {
            if (($t['status'] ?? '') !== 'approved') continue;
            $pub = teacher_public($t);
            $rs = $revs[$t['id']] ?? [];
            $pub['rating'] = $rs ? round(array_sum(array_column($rs, 'rating')) / count($rs), 1) : 0;
            $pub['reviews_count'] = count($rs);
            $pub['reviews'] = array_map(fn($r) => ['name' => $r['reviewer'], 'country' => $r['country'], 'rating' => $r['rating'], 'text' => $r['text'], 'date' => substr($r['created'], 0, 10)], array_slice($rs, 0, 5));
            $pub['photo'] = !empty($t['media']['photo']);
            $pub['video'] = (string)($t['media']['video'] ?? '');
            $list[] = $pub;
        }
        header('Cache-Control: public, max-age=60');
        out(200, ['ok' => true, 'teachers' => $list]);

    case 'register':
        if ($method !== 'POST') out(405, ['ok' => false, 'error' => 'POST only']);
        if (!ght_rate_ok('register|' . ght_ip(), 5, 3600)) out(429, ['ok' => false, 'error' => 'Too many registrations from your network. Please try again in an hour.']);
        if (!empty($_POST['website'])) out(200, ['ok' => true]); // honeypot

        $p = $_POST;
        $errors = [];
        $name  = ght_clean($p['name'] ?? '', 80);
        $email = strtolower(ght_clean($p['email'] ?? '', 120));
        $phone = ght_clean($p['phone'] ?? '', 30);
        $pass  = (string)($p['password'] ?? '');
        $cnic  = ght_clean($p['cnic'] ?? '', 20);
        $gender = in_array($p['gender'] ?? '', ['Female', 'Male'], true) ? $p['gender'] : '';
        $title = ght_clean($p['title'] ?? '', 20);
        $subjects = ght_pick_list($p['subjects'] ?? [], GHT_SUBJECTS);
        $grades   = ght_pick_list($p['grades'] ?? [], GHT_GRADES);
        $exp   = (int)($p['experience'] ?? -1);
        $degree = ght_clean($p['degree'] ?? '', 120);
        $institute = ght_clean($p['institute'] ?? '', 120);
        $bio   = ght_clean($p['bio'] ?? '', 600);
        $days  = ght_pick_list($p['days'] ?? [], GHT_DAYS);
        $from  = (string)($p['from'] ?? '');
        $to    = (string)($p['to'] ?? '');
        $tz    = array_key_exists($p['tz'] ?? '', GHT_TIMEZONES) ? $p['tz'] : '';

        if (mb_strlen($name) < 3) $errors[] = 'Full name';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Email';
        if (!preg_match('/^\+?[0-9 \-]{8,20}$/', $phone)) $errors[] = 'Phone number';
        if (strlen($pass) < 8) $errors[] = 'Password (at least 8 characters)';
        if (!preg_match('/^\d{5}-?\d{7}-?\d$/', $cnic)) $errors[] = 'CNIC number (13 digits)';
        if ($gender === '') $errors[] = 'Gender';
        if (!$subjects) $errors[] = 'At least one subject';
        if (!$grades) $errors[] = 'At least one grade level';
        if ($exp < 0 || $exp > 50) $errors[] = 'Years of experience';
        if (mb_strlen($degree) < 2) $errors[] = 'Current degree';
        if (!$days) $errors[] = 'Available days';
        if (!ght_valid_time($from) || !ght_valid_time($to) || $to <= $from) $errors[] = 'Available timing (To must be after From)';
        if ($tz === '') $errors[] = 'Time zone';
        if (($p['conduct'] ?? '') !== 'yes') $errors[] = 'Agreement to the Teacher Code of Conduct';

        // Documents
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $docs = [];
        foreach (GHT_DOCS as $key => $label) {
            $f = $_FILES[$key] ?? null;
            if ($f && in_array($f['error'] ?? 0, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)) { $errors[] = "$label file is larger than 5 MB"; continue; }
            if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) {
                $errors[] = "$label file";
                continue;
            }
            if ($f['size'] > GHT_MAX_UPLOAD) { $errors[] = "$label file is larger than 5 MB"; continue; }
            $mime = (string)$finfo->file($f['tmp_name']);
            if (!isset(GHT_MIME_EXT[$mime])) { $errors[] = "$label must be a PDF, JPG or PNG"; continue; }
            $docs[$key] = ['tmp' => $f['tmp_name'], 'mime' => $mime, 'ext' => GHT_MIME_EXT[$mime], 'orig' => ght_clean($f['name'] ?? '', 120), 'size' => (int)$f['size']];
        }

        if ($errors) out(422, ['ok' => false, 'error' => 'Please check: ' . implode(', ', $errors) . '.']);
        if (teacher_by_email($email)) out(409, ['ok' => false, 'error' => 'This email is already registered. Please log in instead.']);

        $id = bin2hex(random_bytes(8));
        $updir = ght_dir('uploads') . "/$id";
        @mkdir($updir, 0750, true);
        $stored = [];
        foreach ($docs as $key => $d) {
            $file = "$key." . $d['ext'];
            if (!move_uploaded_file($d['tmp'], "$updir/$file")) out(500, ['ok' => false, 'error' => 'Could not save your documents. Please try again.']);
            @chmod("$updir/$file", 0640);
            $stored[$key] = ['file' => $file, 'mime' => $d['mime'], 'orig' => $d['orig'], 'size' => $d['size']];
        }

        $t = [
            'id'       => $id,
            'created'  => gmdate('c'),
            'status'   => 'pending',
            'email'    => $email,
            'password_hash' => password_hash($pass, PASSWORD_DEFAULT),
            'private'  => ['phone' => $phone, 'cnic' => $cnic, 'gender' => $gender, 'institute' => $institute],
            'profile'  => ['name' => $name, 'title' => $title, 'subjects' => $subjects, 'grades' => $grades,
                           'experience' => $exp, 'degree' => $degree, 'bio' => $bio],
            'availability' => ['days' => $days, 'from' => $from, 'to' => $to, 'tz' => $tz],
            'rate'     => 1500,
            'docs'     => $stored,
            'conduct_accepted_at' => gmdate('c'),
            'conduct_accepted_ip' => ght_ip(),
        ];
        teacher_save($t);

        ght_session();
        session_regenerate_id(true);
        $_SESSION['teacher_id'] = $id;

        if ($cfg = ght_mail_config()) ght_defer(function () use ($cfg, $name, $subjects, $exp, $degree) {
            try {
                smtp_send($cfg, 'New teacher registration - Gulf Home Tutor',
                    "A new teacher has registered and is waiting for approval.\n\n"
                    . "Name: $name\nSubjects: " . implode(', ', $subjects) . "\nExperience: $exp years\nDegree: $degree\n\n"
                    . "Review and approve in the admin panel: https://gulfhometutor.com/admin.php\n");
            } catch (Throwable $e) {
                error_log('gulfhometutor api.php mail: ' . $e->getMessage());
            }
        });
        out(200, ['ok' => true, 'status' => 'pending']);

    case 'login':
        if ($method !== 'POST') out(405, ['ok' => false, 'error' => 'POST only']);
        if (!ght_rate_ok('tlogin|' . ght_ip(), 10, 900)) out(429, ['ok' => false, 'error' => 'Too many login attempts. Please wait 15 minutes.']);
        $t = teacher_by_email((string)($_POST['email'] ?? ''));
        if (!$t || !password_verify((string)($_POST['password'] ?? ''), (string)$t['password_hash'])) {
            out(401, ['ok' => false, 'error' => 'Email or password is incorrect.']);
        }
        ght_session();
        session_regenerate_id(true);
        $_SESSION['teacher_id'] = $t['id'];
        out(200, ['ok' => true]);

    case 'logout':
        ght_session();
        unset($_SESSION['teacher_id']);
        out(200, ['ok' => true]);

    case 'me':
        ght_session();
        $t = teacher_load((string)($_SESSION['teacher_id'] ?? ''));
        if (!$t) out(200, ['ok' => true, 'loggedIn' => false]);
        out(200, ['ok' => true, 'loggedIn' => true, 'teacher' => [
            'status'       => $t['status'],
            'email'        => $t['email'],
            'name'         => $t['profile']['name'],
            'subjects'     => $t['profile']['subjects'],
            'availability' => $t['availability'],
            'public'       => teacher_public($t),
            'note'         => (string)($t['admin_note'] ?? ''),
            'media'        => ['status' => (string)($t['media']['status'] ?? ''), 'photo' => !empty($t['media']['photo']), 'video' => (string)($t['media']['video'] ?? ''), 'id' => $t['id']],
        ]]);

    case 'availability':
        if ($method !== 'POST') out(405, ['ok' => false, 'error' => 'POST only']);
        ght_session();
        $t = teacher_load((string)($_SESSION['teacher_id'] ?? ''));
        if (!$t) out(401, ['ok' => false, 'error' => 'Please log in again.']);
        $days = ght_pick_list($_POST['days'] ?? [], GHT_DAYS);
        $from = (string)($_POST['from'] ?? '');
        $to   = (string)($_POST['to'] ?? '');
        $tz   = array_key_exists($_POST['tz'] ?? '', GHT_TIMEZONES) ? $_POST['tz'] : '';
        if (!$days || !ght_valid_time($from) || !ght_valid_time($to) || $to <= $from || $tz === '') {
            out(422, ['ok' => false, 'error' => 'Choose at least one day, a time zone, and a To time after the From time.']);
        }
        $t['availability'] = ['days' => $days, 'from' => $from, 'to' => $to, 'tz' => $tz];
        $t['updated'] = gmdate('c');
        teacher_save($t);
        out(200, ['ok' => true]);

    /* ---------------- students ---------------- */

    case 'student_register':
        if ($method !== 'POST') out(405, ['ok' => false, 'error' => 'POST only']);
        if (!ght_rate_ok('sregister|' . ght_ip(), 5, 3600)) out(429, ['ok' => false, 'error' => 'Too many registrations from your network. Please try again in an hour.']);
        if (!empty($_POST['website'])) out(200, ['ok' => true]); // honeypot

        $p = $_POST;
        $errors = [];
        $student = ght_clean($p['student_name'] ?? '', 80);
        $parent  = ght_clean($p['parent_name'] ?? '', 80);
        $email   = strtolower(ght_clean($p['email'] ?? '', 120));
        $phone   = ght_clean($p['phone'] ?? '', 30);
        $pass    = (string)($p['password'] ?? '');
        $grade   = in_array($p['grade'] ?? '', GHT_STUDENT_GRADES, true) ? $p['grade'] : '';
        $curr    = in_array($p['curriculum'] ?? '', GHT_CURRICULA, true) ? $p['curriculum'] : '';
        $country = in_array($p['country'] ?? '', GHT_COUNTRIES, true) ? $p['country'] : '';
        $city    = ght_clean($p['city'] ?? '', 60);
        // subjects come from the chosen curriculum's list (see SYLLABUS in index.html); keep plain text only
        $subjects = [];
        foreach ((array)($p['subjects'] ?? []) as $sub) {
            $sub = ght_clean($sub, 80);
            if ($sub !== '' && preg_match('/^[\p{L}\p{N} &(),:\/.+\-]+$/u', $sub) && count($subjects) < 40) $subjects[] = $sub;
        }
        $subjects = array_values(array_unique($subjects));
        $notes   = ght_clean($p['notes'] ?? '', 500);

        if (mb_strlen($student) < 2) $errors[] = 'Student name';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) $errors[] = 'Email';
        if (!preg_match('/^\+?[0-9 \-]{8,20}$/', $phone)) $errors[] = 'Phone / WhatsApp number';
        if (strlen($pass) < 8) $errors[] = 'Password (at least 8 characters)';
        if ($grade === '') $errors[] = 'Grade';
        if ($country === '') $errors[] = 'Country';
        if ($curr === '') $errors[] = 'Curriculum';
        if (!$subjects) $errors[] = 'At least one subject';
        if (($p['consent'] ?? '') !== 'yes') $errors[] = 'Agreement to the Student Safety Policy';
        if ($errors) out(422, ['ok' => false, 'error' => 'Please check: ' . implode(', ', $errors) . '.']);
        if (student_by_email($email)) out(409, ['ok' => false, 'error' => 'This email is already registered. Please log in instead.']);

        $s = [
            'id'       => bin2hex(random_bytes(8)),
            'created'  => gmdate('c'),
            'email'    => $email,
            'password_hash' => password_hash($pass, PASSWORD_DEFAULT),
            'student_name' => $student,
            'parent_name'  => $parent,
            'phone'    => $phone,
            'grade'    => $grade,
            'curriculum' => $curr,
            'country'  => $country,
            'city'     => $city,
            'subjects' => $subjects,
            'notes'    => $notes,
            'consent_accepted_at' => gmdate('c'),
            'consent_accepted_ip' => ght_ip(),
            'ref_code' => ght_referral_code(),
        ];
        student_save($s);

        ght_session();
        session_regenerate_id(true);
        $_SESSION['student_id'] = $s['id'];

        if ($cfg = ght_mail_config()) ght_defer(function () use ($cfg, $student, $parent, $grade, $curr, $subjects, $country, $city, $phone, $email, $notes) {
            try {
                smtp_send($cfg, 'New student registration - Gulf Home Tutor',
                    "A new student has registered on gulfhometutor.com.\n\n"
                    . "Student: $student\n" . ($parent !== '' ? "Parent: $parent\n" : '')
                    . "Grade: $grade\n" . ($curr !== '' ? "Curriculum: $curr\n" : '')
                    . "Subjects: " . implode(', ', $subjects) . "\n"
                    . "Country: $country" . ($city !== '' ? ", $city" : '') . "\n"
                    . "Phone / WhatsApp: $phone\nEmail: $email\n"
                    . ($notes !== '' ? "Notes: $notes\n" : '')
                    . "Student Safety Policy: agreed\n\n"
                    . "All students: https://gulfhometutor.com/admin.php?tab=students\n", $email);
            } catch (Throwable $e) {
                error_log('gulfhometutor api.php student mail: ' . $e->getMessage());
            }
        });
        out(200, ['ok' => true]);

    case 'student_login':
        if ($method !== 'POST') out(405, ['ok' => false, 'error' => 'POST only']);
        if (!ght_rate_ok('slogin|' . ght_ip(), 10, 900)) out(429, ['ok' => false, 'error' => 'Too many login attempts. Please wait 15 minutes.']);
        $s = student_by_email((string)($_POST['email'] ?? ''));
        if (!$s || !password_verify((string)($_POST['password'] ?? ''), (string)$s['password_hash'])) {
            out(401, ['ok' => false, 'error' => 'Email or password is incorrect.']);
        }
        ght_session();
        session_regenerate_id(true);
        $_SESSION['student_id'] = $s['id'];
        out(200, ['ok' => true]);

    case 'student_logout':
        ght_session();
        unset($_SESSION['student_id']);
        out(200, ['ok' => true]);

    case 'student_me':
        ght_session();
        $s = student_load((string)($_SESSION['student_id'] ?? ''));
        if (!$s) out(200, ['ok' => true, 'loggedIn' => false]);
        out(200, ['ok' => true, 'loggedIn' => true, 'student' => [
            'student_name' => $s['student_name'],
            'parent_name'  => $s['parent_name'],
            'email'        => $s['email'],
            'phone'        => $s['phone'],
            'grade'        => $s['grade'],
            'curriculum'   => $s['curriculum'],
            'country'      => $s['country'],
            'city'         => $s['city'],
            'subjects'     => $s['subjects'],
        ]]);

    default:
        ght_extra_action($action, $method);
        out(404, ['ok' => false, 'error' => 'Unknown action']);
}
