<?php
/*
 * Gulf Home Tutor - admin panel: review teacher registrations, view documents, approve or reject.
 * Login details are stored in /etc/gulfhometutor/admin.php (created by the setup command):
 *   <?php return ['user' => 'admin', 'hash' => password_hash('...', PASSWORD_DEFAULT)];
 */
declare(strict_types=1);
require __DIR__ . '/_lib/common.php';
require __DIR__ . '/_lib/mail.php';
require __DIR__ . '/_lib/admin_more.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Cache-Control: no-store');
ght_session();

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$cfgFile = GHT_CONF . '/admin.php';
$cfg = is_readable($cfgFile) ? require $cfgFile : null;
$isAdmin = !empty($_SESSION['admin']);
$msg = '';

/* ---------- login / logout ---------- */
if (($_POST['do'] ?? '') === 'login') {
    if (!is_array($cfg)) {
        $msg = 'Admin login is not set up yet. Run the admin setup command on the server.';
    } elseif (!ght_rate_ok('alogin|' . ght_ip(), 8, 900)) {
        $msg = 'Too many attempts. Please wait 15 minutes.';
    } elseif (ght_csrf_ok($_POST['csrf'] ?? null)
        && hash_equals((string)$cfg['user'], (string)($_POST['user'] ?? ''))
        && password_verify((string)($_POST['pass'] ?? ''), (string)$cfg['hash'])) {
        session_regenerate_id(true);
        $_SESSION['admin'] = true;
        header('Location: admin.php');
        exit;
    } else {
        $msg = 'Wrong username or password.';
    }
}
if ($isAdmin && ($_POST['do'] ?? '') === 'logout' && ght_csrf_ok($_POST['csrf'] ?? null)) {
    unset($_SESSION['admin']);
    header('Location: admin.php');
    exit;
}

/* ---------- document viewer (admin only) ---------- */
if ($isAdmin && isset($_GET['doc'], $_GET['kind'])) {
    $t = teacher_load((string)$_GET['doc']);
    $kind = (string)$_GET['kind'];
    $d = $t['docs'][$kind] ?? null;
    if (!$t || !$d || !isset(GHT_DOCS[$kind])) { http_response_code(404); exit('Not found'); }
    $path = ght_dir('uploads') . '/' . $t['id'] . '/' . basename((string)$d['file']);
    if (!is_file($path)) { http_response_code(404); exit('File missing'); }
    header('Content-Type: ' . $d['mime']);
    header('Content-Length: ' . filesize($path));
    header('Content-Disposition: inline; filename="' . $kind . '.' . pathinfo($path, PATHINFO_EXTENSION) . '"');
    readfile($path);
    exit;
}

/* ---------- tutor photo viewer (admin only; approved or pending) ---------- */
if ($isAdmin && isset($_GET['photo'])) {
    $t = teacher_load((string)$_GET['photo']);
    $file = $t ? (string)(!empty($_GET['pending']) ? ($t['media']['photo_pending'] ?? '') : ($t['media']['photo'] ?? '')) : '';
    $path = $file !== '' ? ght_dir('uploads') . '/' . $t['id'] . '/' . basename($file) : '';
    if ($path === '' || !is_file($path)) { http_response_code(404); exit('Not found'); }
    $ext = pathinfo($path, PATHINFO_EXTENSION);
    header('Content-Type: ' . (['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'][$ext] ?? 'application/octet-stream'));
    readfile($path);
    exit;
}

/* ---------- bookings, invoices, reviews, payouts, settings ---------- */
if ($isAdmin && ($m = admin_more_actions()) !== '') $msg = $m;

/* ---------- student actions ---------- */
if ($isAdmin && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['sid'])) {
    if (!ght_csrf_ok($_POST['csrf'] ?? null)) {
        $msg = 'Session expired. Please try again.';
    } elseif ($s = student_load((string)$_POST['sid'])) {
        if (($_POST['do'] ?? '') === 'delete_student' && ($_POST['confirm'] ?? '') === 'DELETE') {
            @unlink(student_file($s['id']));
            $msg = 'Deleted student ' . $s['student_name'] . '.';
        } elseif (($_POST['do'] ?? '') === 'contacted') {
            $s['contacted'] = empty($s['contacted']) ? gmdate('c') : null;
            student_save($s);
            $msg = $s['contacted'] ? 'Marked ' . $s['student_name'] . ' as contacted.' : 'Marked ' . $s['student_name'] . ' as not contacted.';
        } else {
            $msg = 'To delete, type DELETE in the box first.';
        }
    }
}

/* ---------- actions ---------- */
if ($isAdmin && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['id'])) {
    if (!ght_csrf_ok($_POST['csrf'] ?? null)) {
        $msg = 'Session expired. Please try again.';
    } elseif ($t = teacher_load((string)$_POST['id'])) {
        $do = (string)($_POST['do'] ?? '');
        $rate = max(500, min(10000, (int)($_POST['rate'] ?? ($t['rate'] ?? 1500))));
        if ($do === 'approve') {
            $t['status'] = 'approved'; $t['rate'] = $rate; $t['approved_at'] = gmdate('c'); $t['admin_note'] = '';
            teacher_save($t); $msg = 'Approved: ' . $t['profile']['name'] . '. They now show on the Find Tutors page.';
        } elseif ($do === 'reject') {
            $t['status'] = 'rejected'; $t['admin_note'] = ght_clean($_POST['note'] ?? '', 300);
            teacher_save($t); $msg = 'Rejected: ' . $t['profile']['name'] . '.';
        } elseif ($do === 'pending') {
            $t['status'] = 'pending';
            teacher_save($t); $msg = 'Moved back to pending (hidden from the website): ' . $t['profile']['name'] . '.';
        } elseif ($do === 'rate') {
            $t['rate'] = $rate; teacher_save($t); $msg = 'Rate updated for ' . $t['profile']['name'] . '.';
        } elseif ($do === 'delete' && ($_POST['confirm'] ?? '') === 'DELETE') {
            $dir = ght_dir('uploads') . '/' . $t['id'];
            foreach (glob("$dir/*") ?: [] as $f) @unlink($f);
            @rmdir($dir);
            @unlink(teacher_file($t['id']));
            $msg = 'Deleted ' . $t['profile']['name'] . ' and their documents.';
        } elseif ($do === 'delete') {
            $msg = 'To delete, type DELETE in the box first.';
        }
    }
}

$csrf = ght_csrf_token();
$tab = in_array($_GET['tab'] ?? '', ['pending', 'approved', 'rejected', 'students', 'bookings', 'invoices', 'reviews', 'payouts', 'settings'], true) ? $_GET['tab'] : 'pending';
$all = $isAdmin ? teachers_all() : [];
$counts = ['pending' => 0, 'approved' => 0, 'rejected' => 0];
$students = $isAdmin ? students_all() : [];
$tbookings = $isAdmin ? ent_all('bookings') : [];
foreach ($all as $t) { if (isset($counts[$t['status']])) $counts[$t['status']]++; }
$fmt12 = function (string $t): string { if (!ght_valid_time($t)) return $t; [$H, $M] = array_map('intval', explode(':', $t)); return (($H % 12) ?: 12) . ':' . sprintf('%02d', $M) . ($H < 12 ? ' AM' : ' PM'); };
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Admin · Gulf Home Tutor</title>
<style>
:root{--navy:#123a63;--teal:#1ba6a8;--ink:#16263a;--muted:#5d6b7c;--line:#dfe5ec;--bg:#f3f6f9;--red:#b3261e;--green:#1e7a4c}
*{box-sizing:border-box}body{margin:0;font:15px/1.5 system-ui,-apple-system,Segoe UI,sans-serif;color:var(--ink);background:var(--bg)}
header{background:var(--navy);color:#fff;padding:14px 20px;display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap}
header b{font-size:18px}.wrap{max-width:1100px;margin:0 auto;padding:20px 16px}
.btn{font:inherit;border:0;border-radius:6px;padding:8px 14px;cursor:pointer;font-weight:600}
.b-teal{background:var(--teal);color:#fff}.b-red{background:var(--red);color:#fff}.b-ghost{background:#fff;border:1px solid var(--line);color:var(--ink)}.b-out{background:transparent;color:#fff;border:1px solid rgba(255,255,255,.6)}
.msg{background:#e3f4f4;border:1px solid #bfe3e3;padding:10px 14px;border-radius:8px;margin-bottom:16px}
.tabs{display:flex;gap:6px;margin-bottom:16px;flex-wrap:wrap}.tabs a{padding:8px 14px;border-radius:6px;background:#fff;border:1px solid var(--line);text-decoration:none;color:var(--ink);font-weight:600}
.tabs a.on{background:var(--navy);color:#fff;border-color:var(--navy)}
.card{background:#fff;border:1px solid var(--line);border-radius:10px;padding:18px;margin-bottom:14px}
.card h3{margin:0 0 4px;color:var(--navy)}.sub{color:var(--muted);font-size:13px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:6px 20px;margin:12px 0}
.grid div span{color:var(--muted);display:block;font-size:12px;text-transform:uppercase;letter-spacing:.04em}
.private{background:#fff8e6;border:1px solid #f1dfae;border-radius:8px;padding:10px 12px;margin:10px 0}
.private b{color:#7a5a00}
.docs a{display:inline-block;margin:4px 8px 4px 0;padding:6px 10px;border:1px solid var(--line);border-radius:6px;text-decoration:none;color:var(--navy);font-weight:600}
.acts{display:flex;gap:8px;flex-wrap:wrap;align-items:center;border-top:1px solid var(--line);padding-top:12px;margin-top:12px}
.acts form{display:flex;gap:6px;align-items:center;flex-wrap:wrap;margin:0}
select{font:inherit;padding:7px 9px;border:1px solid #cdd6e0;border-radius:6px;background:#fff}
input[type=number],input[type=text],input[type=password]{font:inherit;padding:7px 9px;border:1px solid #cdd6e0;border-radius:6px}
input[type=number]{width:110px}
.pill{display:inline-block;font-size:12px;font-weight:700;padding:2px 8px;border-radius:999px}
.p-pending{background:#fff1cc;color:#7a5a00}.p-approved{background:#d8f3e3;color:var(--green)}.p-rejected{background:#fbe0de;color:var(--red)}
.login{max-width:360px;margin:60px auto;background:#fff;border:1px solid var(--line);border-radius:12px;padding:24px}
.login label{display:block;font-weight:600;margin:10px 0 4px}.login input{width:100%}
.empty{color:var(--muted);text-align:center;padding:40px;background:#fff;border:1px dashed var(--line);border-radius:10px}
</style>
</head>
<body>
<?php if (!$isAdmin): ?>
  <form class="login" method="post" action="admin.php" autocomplete="off">
    <h2 style="margin:0 0 6px;color:var(--navy)">Gulf Home Tutor · Admin</h2>
    <div class="sub">Sign in to manage teachers, students, bookings and invoices.</div>
    <?php if ($msg): ?><p class="msg" style="margin-top:12px"><?= h($msg) ?></p><?php endif; ?>
    <input type="hidden" name="do" value="login"><input type="hidden" name="csrf" value="<?= h($csrf) ?>">
    <label for="u">Username</label><input id="u" name="user" required>
    <label for="p">Password</label><input id="p" name="pass" type="password" required>
    <p><button class="btn b-teal" style="width:100%">Sign in</button></p>
  </form>
<?php else: ?>
  <header><b>Gulf Home Tutor · Admin</b>
    <form method="post" style="margin:0"><input type="hidden" name="do" value="logout"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><button class="btn b-out">Sign out</button></form>
  </header>
  <div class="wrap">
    <?php if ($msg): ?><div class="msg"><?= h($msg) ?></div><?php endif; ?>
    <nav class="tabs">
      <?php foreach ($counts as $k => $n): ?><a href="?tab=<?= $k ?>" class="<?= $k === $tab ? 'on' : '' ?>">Teachers: <?= ucfirst($k) ?> (<?= $n ?>)</a><?php endforeach; ?>
      <a href="?tab=students" class="<?= $tab === 'students' ? 'on' : '' ?>">Students (<?= count($students) ?>)</a>
      <?php $nb = count(array_filter(ent_all('bookings'), fn($b) => $b['status'] === 'new')); $nr = count(array_filter(ent_all('reviews'), fn($r) => $r['status'] === 'pending')); ?>
      <a href="?tab=bookings" class="<?= $tab === 'bookings' ? 'on' : '' ?>">Bookings<?= $nb ? " ($nb new)" : '' ?></a>
      <a href="?tab=invoices" class="<?= $tab === 'invoices' ? 'on' : '' ?>">Invoices</a>
      <a href="?tab=reviews" class="<?= $tab === 'reviews' ? 'on' : '' ?>">Reviews<?= $nr ? " ($nr new)" : '' ?></a>
      <a href="?tab=payouts" class="<?= $tab === 'payouts' ? 'on' : '' ?>">Teacher payouts</a>
      <a href="?tab=settings" class="<?= $tab === 'settings' ? 'on' : '' ?>">Settings</a>
    </nav>
    <?php $shown = 0; foreach ($all as $t): if ($t['status'] !== $tab) continue; $shown++; $pr = $t['profile']; $av = $t['availability']; ?>
      <div class="card">
        <h3><?= h(trim(($pr['title'] ?? '') . ' ' . $pr['name'])) ?> <span class="pill p-<?= h($t['status']) ?>"><?= h(ucfirst($t['status'])) ?></span></h3>
        <div class="sub">Registered <?= h(substr((string)$t['created'], 0, 16)) ?> UTC · Code of Conduct accepted <?= h(substr((string)$t['conduct_accepted_at'], 0, 16)) ?> UTC</div>
        <div class="grid">
          <div><span>Subjects</span><?= h(implode(', ', $pr['subjects'])) ?></div>
          <div><span>Grade levels</span><?= h(implode(', ', $pr['grades'])) ?></div>
          <div><span>Experience</span><?= (int)$pr['experience'] ?> years</div>
          <div><span>Current degree</span><?= h($pr['degree']) ?></div>
          <div><span>Availability</span><?= h(implode(', ', $av['days'])) ?> · <?= h($fmt12($av['from'])) ?> – <?= h($fmt12($av['to'])) ?> (<?= h($av['tz']) ?>)</div>
          <div><span>Hourly rate on site</span><?= 'Rs. ' . number_format((int)($t['rate'] ?? 1500)) ?></div>
        </div>
        <?php if (!empty($pr['bio'])): ?><p style="margin:6px 0"><?= nl2br(h($pr['bio'])) ?></p><?php endif; ?>
        <div class="private"><b>Private (admin only, never shown on the website):</b><br>
          Email: <?= h($t['email']) ?> · Phone: <?= h($t['private']['phone']) ?> · CNIC: <?= h($t['private']['cnic']) ?> · Gender: <?= h($t['private']['gender']) ?><?= !empty($t['private']['institute']) ? ' · Institute: ' . h($t['private']['institute']) : '' ?>
        </div>
        <div class="docs"><?php foreach (GHT_DOCS as $k => $label): if (empty($t['docs'][$k])) continue; ?>
          <a href="?doc=<?= h($t['id']) ?>&amp;kind=<?= h($k) ?>" target="_blank" rel="noopener">📄 <?= h($label) ?></a>
        <?php endforeach; ?></div>
        <?= admin_teacher_extra($t, $csrf, $tbookings) ?>
        <?php if (!empty($t['admin_note'])): ?><div class="sub">Note: <?= h($t['admin_note']) ?></div><?php endif; ?>
        <div class="acts">
          <?php if ($t['status'] !== 'approved'): ?>
          <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= h($t['id']) ?>"><input type="hidden" name="do" value="approve">
            Rate Rs. <input type="number" name="rate" min="500" max="10000" step="100" value="<?= (int)($t['rate'] ?? 1500) ?>"> /hr
            <button class="btn b-teal">Approve &amp; show on site</button></form>
          <?php else: ?>
          <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= h($t['id']) ?>"><input type="hidden" name="do" value="rate">
            Rate Rs. <input type="number" name="rate" min="500" max="10000" step="100" value="<?= (int)($t['rate'] ?? 1500) ?>"> /hr <button class="btn b-ghost">Update rate</button></form>
          <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= h($t['id']) ?>"><input type="hidden" name="do" value="pending"><button class="btn b-ghost">Hide from site</button></form>
          <?php endif; ?>
          <?php if ($t['status'] !== 'rejected'): ?>
          <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= h($t['id']) ?>"><input type="hidden" name="do" value="reject">
            <input type="text" name="note" placeholder="Reason (optional, teacher sees it)" maxlength="300"> <button class="btn b-ghost">Reject</button></form>
          <?php endif; ?>
          <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="id" value="<?= h($t['id']) ?>"><input type="hidden" name="do" value="delete">
            <input type="text" name="confirm" placeholder="Type DELETE" style="width:120px"> <button class="btn b-red">Delete</button></form>
        </div>
      </div>
    <?php endforeach; if (!$shown && in_array($tab, ['pending', 'approved', 'rejected'], true)): ?><div class="empty">No <?= h($tab) ?> teachers.</div><?php endif; ?>
    <?php if ($tab === 'students'): foreach ($students as $s): ?>
      <div class="card">
        <h3><?= h($s['student_name']) ?> <?php if (!empty($s['contacted'])): ?><span class="pill p-approved">Contacted</span><?php else: ?><span class="pill p-pending">New</span><?php endif; ?></h3>
        <div class="sub">Registered <?= h(substr((string)$s['created'], 0, 16)) ?> UTC · Student Safety Policy accepted <?= h(substr((string)$s['consent_accepted_at'], 0, 16)) ?> UTC</div>
        <div class="grid">
          <div><span>Grade</span><?= h($s['grade']) ?></div>
          <div><span>Curriculum</span><?= h($s['curriculum'] ?: '-') ?></div>
          <div><span>Subjects</span><?= h(implode(', ', $s['subjects'])) ?></div>
          <div><span>Location</span><?= h($s['country'] . ($s['city'] ? ', ' . $s['city'] : '')) ?></div>
        </div>
        <?php if (!empty($s['notes'])): ?><p style="margin:6px 0"><?= nl2br(h($s['notes'])) ?></p><?php endif; ?>
        <div class="private"><b>Contact (admin only):</b><br>
          <?= $s['parent_name'] ? 'Parent: ' . h($s['parent_name']) . ' · ' : '' ?>Phone / WhatsApp: <?= h($s['phone']) ?> · Email: <?= h($s['email']) ?>
        </div>
        <div class="acts">
          <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="sid" value="<?= h($s['id']) ?>"><input type="hidden" name="do" value="contacted">
            <button class="btn b-ghost"><?= empty($s['contacted']) ? 'Mark as contacted' : 'Mark as not contacted' ?></button></form>
          <form method="post"><input type="hidden" name="csrf" value="<?= h($csrf) ?>"><input type="hidden" name="sid" value="<?= h($s['id']) ?>"><input type="hidden" name="do" value="delete_student">
            <input type="text" name="confirm" placeholder="Type DELETE" style="width:120px"> <button class="btn b-red">Delete</button></form>
        </div>
      </div>
    <?php endforeach; if (!$students): ?><div class="empty">No students have registered yet.</div><?php endif; endif; ?>
    <?php admin_more_tab($tab, $csrf); ?>
  </div>
<?php endif; ?>
</body>
</html>
