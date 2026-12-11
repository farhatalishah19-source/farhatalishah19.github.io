<?php
/*
 * Gulf Home Tutor - admin panel: bookings, invoices, reviews, payouts, settings, tutor media.
 * Included by admin.php after the admin is logged in.
 */
declare(strict_types=1);

const GHT_BOOKING_STATUS = ['new' => 'New', 'confirmed' => 'Confirmed', 'completed' => 'Completed (class held)', 'cancelled' => 'Cancelled'];

function pkt(?int $ts): string { return $ts ? gmdate('D j M Y, g:i A', $ts + 5 * 3600) . ' PKT' : '-'; }
function money_txt(string $cur, float $amt): string { return $cur . ' ' . number_format($amt, in_array($cur, ['KWD', 'OMR', 'BHD'], true) ? 2 : 0); }
function wa_link(string $phone, string $text = ''): string { return 'https://wa.me/' . preg_replace('/\D/', '', $phone) . ($text !== '' ? '?text=' . rawurlencode($text) : ''); }
function invoice_url(array $inv): string { return GHT_SITE_URL . '/invoice.php?id=' . $inv['id'] . '&t=' . $inv['token']; }

/** Teacher pay summary from completed bookings. */
function teacher_pay(array $t, array $bookings): array
{
    $classes = 0; $minutes = 0;
    foreach ($bookings as $b) if ($b['tutor_id'] === $t['id'] && $b['status'] === 'completed') { $classes++; $minutes += (int)$b['length']; }
    $rate = (int)($t['pay_rate'] ?? 0);
    $earned = round($minutes / 60 * $rate);
    $paid = array_sum(array_map(fn($p) => (float)$p['amount'], $t['payouts'] ?? []));
    return ['classes' => $classes, 'hours' => round($minutes / 60, 1), 'rate' => $rate, 'earned' => $earned, 'paid' => $paid, 'due' => $earned - $paid];
}

/** Handle POST actions for the new tabs. Returns a message or ''. */
function admin_more_actions(): string
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') return '';
    $do = (string)($_POST['do'] ?? '');
    if (!preg_match('/^(bk|inv|rv|media|pay|set|cp)_/', $do)) return '';
    if (!ght_csrf_ok($_POST['csrf'] ?? null)) return 'Session expired. Please try again.';

    /* ----- bookings ----- */
    if (str_starts_with($do, 'bk_')) {
        $b = ent_load('bookings', (string)($_POST['bid'] ?? ''));
        if (!$b) return 'Booking not found.';
        if ($do === 'bk_status' && isset(GHT_BOOKING_STATUS[$_POST['status'] ?? ''])) {
            $b['status'] = $_POST['status'];
            ent_save('bookings', $b);
            if ($b['status'] === 'confirmed' && $b['email']) {
                ght_mail_to($b['email'], 'Your class is confirmed - Gulf Home Tutor',
                    "Assalam o Alaikum {$b['name']},\n\nYour class is confirmed.\n\n" . ($b['tutor_name'] ? "Tutor: {$b['tutor_name']}\n" : '')
                    . ($b['parent_time'] ? "Time (your time): {$b['parent_time']}\n" : '') . 'Subjects: ' . implode(', ', $b['subjects'])
                    . "\n\nWe will send you a reminder before the class. Log in to the LMS: https://lms.learnexa.tech/login/index.php\n\nGulf Home Tutor\n");
            }
            return 'Booking for ' . $b['name'] . ' is now: ' . GHT_BOOKING_STATUS[$b['status']] . '.';
        }
        if ($do === 'bk_invoice') {
            $amount = (float)($_POST['amount'] ?? 0);
            $cur = preg_match('/^[A-Z]{3}$/', (string)($_POST['currency'] ?? '')) ? $_POST['currency'] : 'PKR';
            $link = trim((string)($_POST['payment_link'] ?? ''));
            if ($amount <= 0) return 'Enter an amount for the invoice.';
            if ($link !== '' && !preg_match('~^https://~', $link)) return 'The payment link must start with https://';
            $n = count(ent_all('invoices')) + 1;
            $inv = ['id' => ght_new_id(), 'token' => bin2hex(random_bytes(16)), 'created' => gmdate('c'), 'number' => 'GHT-' . gmdate('Y') . '-' . str_pad((string)$n, 4, '0', STR_PAD_LEFT),
                'booking_id' => $b['id'], 'student_id' => $b['student_id'], 'name' => $b['name'], 'email' => $b['email'], 'phone' => $b['phone'],
                'description' => ght_clean($_POST['description'] ?? '', 500), 'amount' => $amount, 'currency' => $cur, 'payment_link' => $link,
                'status' => 'unpaid', 'paid_at' => '', 'method' => ''];
            ent_save('invoices', $inv);
            $b['invoice_id'] = $inv['id']; ent_save('bookings', $b);
            $sent = $b['email'] ? ght_mail_to($b['email'], "Invoice {$inv['number']} - Gulf Home Tutor",
                "Assalam o Alaikum {$b['name']},\n\nPlease find your invoice for " . money_txt($cur, $amount) . ".\n\n{$inv['description']}\n\nView and pay: " . invoice_url($inv)
                . "\n\nFees are paid 100% in advance after confirmation.\n\nGulf Home Tutor\n") : false;
            return "Invoice {$inv['number']} created" . ($sent ? ' and emailed to the parent.' : '. Send the link from the Invoices tab on WhatsApp.');
        }
        if ($do === 'bk_delete' && ($_POST['confirm'] ?? '') === 'DELETE') { ent_delete('bookings', $b['id']); return 'Booking deleted.'; }
        return 'To delete, type DELETE in the box first.';
    }

    /* ----- invoices ----- */
    if (str_starts_with($do, 'inv_')) {
        $inv = ent_load('invoices', (string)($_POST['iid'] ?? ''));
        if (!$inv) return 'Invoice not found.';
        if ($do === 'inv_paid') {
            $inv['status'] = 'paid'; $inv['paid_at'] = gmdate('c'); $inv['method'] = ght_clean($_POST['method'] ?? '', 60);
            ent_save('invoices', $inv);
            if ($inv['email']) ght_mail_to($inv['email'], "Receipt {$inv['number']} - Gulf Home Tutor", "Thank you! We received your payment of " . money_txt($inv['currency'], (float)$inv['amount']) . ".\n\nYour receipt: " . invoice_url($inv) . "\n\nGulf Home Tutor\n");
            return "Invoice {$inv['number']} marked as paid.";
        }
        if ($do === 'inv_cancel') { $inv['status'] = 'cancelled'; ent_save('invoices', $inv); return "Invoice {$inv['number']} cancelled."; }
        if ($do === 'inv_unpaid') { $inv['status'] = 'unpaid'; $inv['paid_at'] = ''; ent_save('invoices', $inv); return "Invoice {$inv['number']} set back to unpaid."; }
        return '';
    }

    /* ----- reviews ----- */
    if (str_starts_with($do, 'rv_')) {
        $r = ent_load('reviews', (string)($_POST['rid'] ?? ''));
        if (!$r) return 'Review not found.';
        if ($do === 'rv_approve') { $r['status'] = 'approved'; ent_save('reviews', $r); return 'Review approved. It now shows on the tutor\'s profile.'; }
        if ($do === 'rv_reject') { $r['status'] = 'rejected'; ent_save('reviews', $r); return 'Review rejected (hidden).'; }
        if ($do === 'rv_delete') { ent_delete('reviews', $r['id']); return 'Review deleted.'; }
        return '';
    }

    /* ----- tutor photo / video ----- */
    if (str_starts_with($do, 'media_')) {
        $t = teacher_load((string)($_POST['tid'] ?? ''));
        if (!$t) return 'Teacher not found.';
        $dir = ght_dir('uploads') . '/' . $t['id'];
        if ($do === 'media_approve') {
            if (!empty($t['media']['photo_pending']) && is_file("$dir/" . basename($t['media']['photo_pending']))) {
                foreach (glob("$dir/photo.*") ?: [] as $old) @unlink($old);
                $ext = pathinfo($t['media']['photo_pending'], PATHINFO_EXTENSION);
                rename("$dir/" . basename($t['media']['photo_pending']), "$dir/photo.$ext");
                $t['media']['photo'] = "photo.$ext";
            }
            if (!empty($t['media']['video_pending'])) $t['media']['video'] = $t['media']['video_pending'];
            unset($t['media']['photo_pending'], $t['media']['video_pending']);
            $t['media']['status'] = 'approved';
            teacher_save($t);
            return 'Photo / video approved for ' . $t['profile']['name'] . '.';
        }
        if ($do === 'media_reject') {
            if (!empty($t['media']['photo_pending'])) @unlink("$dir/" . basename($t['media']['photo_pending']));
            unset($t['media']['photo_pending'], $t['media']['video_pending']);
            $t['media']['status'] = 'rejected';
            teacher_save($t);
            return 'Photo / video rejected for ' . $t['profile']['name'] . '.';
        }
        if ($do === 'media_remove') {
            foreach (glob("$dir/photo.*") ?: [] as $old) @unlink($old);
            $t['media'] = ['status' => ''];
            teacher_save($t);
            return 'Photo and video removed for ' . $t['profile']['name'] . '.';
        }
        return '';
    }

    /* ----- teacher pay ----- */
    if (str_starts_with($do, 'pay_')) {
        $t = teacher_load((string)($_POST['tid'] ?? ''));
        if (!$t) return 'Teacher not found.';
        if ($do === 'pay_rate') { $t['pay_rate'] = max(0, min(100000, (int)($_POST['pay_rate'] ?? 0))); teacher_save($t); return 'Pay rate saved for ' . $t['profile']['name'] . '.'; }
        if ($do === 'pay_add') {
            $amt = (float)($_POST['amount'] ?? 0);
            if ($amt <= 0) return 'Enter the amount paid.';
            $t['payouts'][] = ['date' => gmdate('Y-m-d'), 'amount' => $amt, 'note' => ght_clean($_POST['note'] ?? '', 120)];
            teacher_save($t);
            return 'Payment of Rs. ' . number_format($amt) . ' recorded for ' . $t['profile']['name'] . '.';
        }
        return '';
    }

    /* ----- settings + coupons ----- */
    $s = ght_settings();
    if ($do === 'set_save') {
        foreach (array_keys($s['payment']) as $k) $s['payment'][$k] = ght_clean($_POST['pay_' . $k] ?? '', $k === 'note' ? 400 : 80);
        foreach (array_keys($s['social']) as $k) {
            $u = trim((string)($_POST['soc_' . $k] ?? ''));
            $s['social'][$k] = preg_match('~^https://[^\s"<>]+$~', $u) ? $u : '';
        }
        $s['ga4'] = preg_match('/^G-[A-Z0-9]{4,15}$/', trim((string)($_POST['ga4'] ?? ''))) ? trim($_POST['ga4']) : '';
        $s['meta_pixel'] = preg_match('/^\d{6,20}$/', trim((string)($_POST['meta_pixel'] ?? ''))) ? trim($_POST['meta_pixel']) : '';
        $s['whatsapp'] = preg_replace('/\D/', '', (string)($_POST['whatsapp'] ?? $s['whatsapp'])) ?: $s['whatsapp'];
        $s['referral_percent'] = max(0, min(100, (int)($_POST['referral_percent'] ?? 10)));
        $s['referral_reward'] = ght_clean($_POST['referral_reward'] ?? '', 200);
        ght_settings_save($s);
        return 'Settings saved.';
    }
    if ($do === 'cp_add') {
        $code = strtoupper(preg_replace('/[^A-Za-z0-9-]/', '', (string)($_POST['code'] ?? '')));
        $pct = (int)($_POST['percent'] ?? 0);
        if (strlen($code) < 3 || $pct < 1 || $pct > 100) return 'Enter a code (3+ letters/numbers) and a discount from 1 to 100%.';
        $s['coupons'] = array_values(array_filter($s['coupons'], fn($c) => strtoupper($c['code']) !== $code));
        $s['coupons'][] = ['code' => $code, 'percent' => $pct, 'active' => true, 'note' => ght_clean($_POST['note'] ?? '', 80)];
        ght_settings_save($s);
        return "Code $code added ($pct% off).";
    }
    if ($do === 'cp_toggle' || $do === 'cp_delete') {
        $code = strtoupper((string)($_POST['code'] ?? ''));
        foreach ($s['coupons'] as $i => $c) {
            if (strtoupper($c['code']) !== $code) continue;
            if ($do === 'cp_toggle') $s['coupons'][$i]['active'] = empty($c['active']);
            else unset($s['coupons'][$i]);
        }
        $s['coupons'] = array_values($s['coupons']);
        ght_settings_save($s);
        return $do === 'cp_toggle' ? "Code $code updated." : "Code $code deleted.";
    }
    return '';
}

/** Hidden field + CSRF helper for small forms. */
function fh(string $csrf, array $fields): string
{
    $o = '<input type="hidden" name="csrf" value="' . h($csrf) . '">';
    foreach ($fields as $k => $v) $o .= '<input type="hidden" name="' . h($k) . '" value="' . h($v) . '">';
    return $o;
}

/** Extra block inside each teacher card: photo/video approval + pay summary. */
function admin_teacher_extra(array $t, string $csrf, array $bookings): string
{
    $m = $t['media'] ?? [];
    $o = '';
    if (!empty($m['photo_pending']) || !empty($m['video_pending'])) {
        $o .= '<div class="private" style="background:#eef7ff;border-color:#cfe3f7"><b style="color:#1b4f7a">New photo / intro video waiting for approval</b><br>';
        if (!empty($m['photo_pending'])) $o .= '<img src="?photo=' . h($t['id']) . '&amp;pending=1" alt="Pending photo" style="width:96px;height:96px;object-fit:cover;border-radius:50%;margin:8px 8px 0 0;vertical-align:middle">';
        if (!empty($m['video_pending'])) $o .= ' <a href="https://www.youtube.com/watch?v=' . h($m['video_pending']) . '" target="_blank" rel="noopener">▶ Watch intro video</a>';
        $o .= '<div class="acts" style="border:0;padding-top:8px"><form method="post">' . fh($csrf, ['do' => 'media_approve', 'tid' => $t['id']]) . '<button class="btn b-teal">Approve photo / video</button></form>'
            . '<form method="post">' . fh($csrf, ['do' => 'media_reject', 'tid' => $t['id']]) . '<button class="btn b-ghost">Reject</button></form></div></div>';
    } elseif (!empty($m['photo']) || !empty($m['video'])) {
        $o .= '<div class="sub" style="margin:6px 0">Approved media: ' . (!empty($m['photo']) ? '<img src="?photo=' . h($t['id']) . '" alt="" style="width:40px;height:40px;object-fit:cover;border-radius:50%;vertical-align:middle"> photo ' : '')
            . (!empty($m['video']) ? '· <a href="https://www.youtube.com/watch?v=' . h($m['video']) . '" target="_blank" rel="noopener">intro video</a>' : '')
            . ' <form method="post" style="display:inline">' . fh($csrf, ['do' => 'media_remove', 'tid' => $t['id']]) . '<button class="btn b-ghost" style="padding:3px 8px;font-size:13px">Remove</button></form></div>';
    }
    if ($t['status'] === 'approved') {
        $p = teacher_pay($t, $bookings);
        $o .= '<div class="sub" style="margin-top:6px">Classes held: <b>' . $p['classes'] . '</b> (' . $p['hours'] . ' hrs) · Teacher pay rate: Rs. ' . number_format($p['rate']) . '/hr · Due: <b>Rs. ' . number_format($p['due']) . '</b> (see Payouts tab)</div>';
    }
    return $o;
}

/** Render the new tabs. */
function admin_more_tab(string $tab, string $csrf): void
{
    $bookings = ent_all('bookings');
    if ($tab === 'bookings') {
        $f = in_array($_GET['f'] ?? '', array_keys(GHT_BOOKING_STATUS), true) ? $_GET['f'] : '';
        echo '<nav class="tabs" style="margin-top:-6px"><a href="?tab=bookings" class="' . ($f === '' ? 'on' : '') . '">All</a>';
        foreach (GHT_BOOKING_STATUS as $k => $label) {
            $n = count(array_filter($bookings, fn($b) => $b['status'] === $k));
            echo '<a href="?tab=bookings&amp;f=' . $k . '" class="' . ($f === $k ? 'on' : '') . '">' . h(explode(' ', $label)[0]) . " ($n)</a>";
        }
        echo '</nav>';
        $shown = 0;
        foreach ($bookings as $b) {
            if ($f !== '' && $b['status'] !== $f) continue;
            $shown++;
            $inv = $b['invoice_id'] ? ent_load('invoices', $b['invoice_id']) : null;
            $ref = $b['referrer_id'] ? student_load($b['referrer_id']) : null;
            echo '<div class="card"><h3>' . ($b['kind'] === 'demo' ? 'Free demo class' : 'Custom study plan request') . ' · ' . h($b['name']) . ' <span class="pill p-' . ($b['status'] === 'cancelled' ? 'rejected' : ($b['status'] === 'new' ? 'pending' : 'approved')) . '">' . h(GHT_BOOKING_STATUS[$b['status']]) . '</span></h3>'
                . '<div class="sub">Booked ' . h(substr($b['created'], 0, 16)) . ' UTC' . ($b['student_id'] ? ' · registered student' : '') . '</div><div class="grid">'
                . ($b['tutor_name'] ? '<div><span>Tutor</span>' . h($b['tutor_name']) . ($b['tutor_id'] ? '' : ' (sample profile)') . '</div>' : '')
                . ($b['start_ts'] ? '<div><span>Class time</span>' . h(pkt($b['start_ts'])) . ' · ' . (int)$b['length'] . ' min</div>' : '')
                . ($b['parent_time'] ? '<div><span>Parent\'s time</span>' . h($b['parent_time']) . '</div>' : '')
                . ($b['tutor_time'] ? '<div><span>Tutor\'s time</span>' . h($b['tutor_time']) . '</div>' : '')
                . '<div><span>Grade</span>' . h($b['grade']) . '</div><div><span>Subjects</span>' . h(implode(', ', $b['subjects'])) . '</div>'
                . ($b['plan'] ? '<div><span>Plan</span>' . h($b['plan']) . '</div>' : '')
                . ($b['code'] ? '<div><span>Code</span>' . h($b['code']) . ' (' . (int)$b['discount'] . '% off)' . ($ref ? ' · referred by ' . h($ref['student_name']) : '') . '</div>' : '')
                . '</div>';
            foreach ($b['details'] as $k => $v) echo '<div class="sub">' . h($k) . ': ' . h($v) . '</div>';
            echo '<div class="private"><b>Contact (admin only):</b> ' . h($b['phone']) . ($b['email'] ? ' · ' . h($b['email']) : '')
                . ' · <a href="' . h(wa_link($b['phone'], "Assalam o Alaikum {$b['name']}, this is Gulf Home Tutor about your booking.")) . '" target="_blank" rel="noopener">WhatsApp parent</a></div>';
            echo '<div class="acts"><form method="post">' . fh($csrf, ['do' => 'bk_status', 'bid' => $b['id']]) . '<select name="status">';
            foreach (GHT_BOOKING_STATUS as $k => $label) echo '<option value="' . $k . '"' . ($k === $b['status'] ? ' selected' : '') . '>' . h($label) . '</option>';
            echo '</select><button class="btn b-teal">Update status</button></form>';
            if ($inv) {
                echo '<span class="sub">Invoice <b>' . h($inv['number']) . '</b> · ' . h(money_txt($inv['currency'], (float)$inv['amount'])) . ' · ' . h(strtoupper($inv['status'])) . ' · <a href="' . h(invoice_url($inv)) . '" target="_blank" rel="noopener">open</a></span>';
            } else {
                echo '<form method="post">' . fh($csrf, ['do' => 'bk_invoice', 'bid' => $b['id']])
                    . '<input type="number" name="amount" step="0.01" min="0" placeholder="Amount" style="width:100px" required>'
                    . '<select name="currency">' . implode('', array_map(fn($c) => '<option' . ($c === ($b['currency'] ?: 'PKR') ? ' selected' : '') . '>' . $c . '</option>', ['PKR', 'AED', 'SAR', 'QAR', 'KWD', 'OMR', 'BHD', 'USD'])) . '</select>'
                    . '<input type="text" name="description" value="' . h(trim(($b['plan'] ?: 'Online tuition') . ' · ' . implode(', ', $b['subjects']) . ($b['discount'] ? ' · ' . $b['discount'] . '% discount applied' : ''))) . '" style="width:260px">'
                    . '<input type="text" name="payment_link" placeholder="Online payment link (optional)" style="width:200px"><button class="btn b-ghost">Create invoice</button></form>';
            }
            echo '<form method="post">' . fh($csrf, ['do' => 'bk_delete', 'bid' => $b['id']]) . '<input type="text" name="confirm" placeholder="Type DELETE" style="width:110px"><button class="btn b-red">Delete</button></form></div></div>';
        }
        if (!$shown) echo '<div class="empty">No bookings here yet.</div>';
    }

    if ($tab === 'invoices') {
        $invs = ent_all('invoices');
        foreach ($invs as $inv) {
            $url = invoice_url($inv);
            echo '<div class="card"><h3>' . h($inv['number']) . ' · ' . h($inv['name']) . ' <span class="pill p-' . ($inv['status'] === 'paid' ? 'approved' : ($inv['status'] === 'cancelled' ? 'rejected' : 'pending')) . '">' . h(strtoupper($inv['status'])) . '</span></h3>'
                . '<div class="grid"><div><span>Amount</span><b>' . h(money_txt($inv['currency'], (float)$inv['amount'])) . '</b></div><div><span>Created</span>' . h(substr($inv['created'], 0, 10)) . '</div>'
                . ($inv['status'] === 'paid' ? '<div><span>Paid</span>' . h(substr($inv['paid_at'], 0, 10)) . ($inv['method'] ? ' via ' . h($inv['method']) : '') . '</div>' : '') . '</div>'
                . '<div class="sub">' . h($inv['description']) . '</div>'
                . '<div class="acts"><a class="btn b-ghost" href="' . h($url) . '" target="_blank" rel="noopener">Open invoice</a>'
                . '<a class="btn b-ghost" href="' . h(wa_link($inv['phone'], "Assalam o Alaikum {$inv['name']}, here is your Gulf Home Tutor invoice {$inv['number']}: $url")) . '" target="_blank" rel="noopener">Send on WhatsApp</a>';
            if ($inv['status'] === 'unpaid') {
                echo '<form method="post">' . fh($csrf, ['do' => 'inv_paid', 'iid' => $inv['id']]) . '<input type="text" name="method" placeholder="Paid via (bank, JazzCash…)" style="width:180px"><button class="btn b-teal">Mark as paid</button></form>'
                    . '<form method="post">' . fh($csrf, ['do' => 'inv_cancel', 'iid' => $inv['id']]) . '<button class="btn b-ghost">Cancel invoice</button></form>';
            } else {
                echo '<form method="post">' . fh($csrf, ['do' => 'inv_unpaid', 'iid' => $inv['id']]) . '<button class="btn b-ghost">Set back to unpaid</button></form>';
            }
            echo '</div></div>';
        }
        if (!$invs) echo '<div class="empty">No invoices yet. Create one from a booking in the Bookings tab.</div>';
    }

    if ($tab === 'reviews') {
        $revs = ent_all('reviews');
        foreach ($revs as $r) {
            $t = teacher_load($r['tutor_id']);
            echo '<div class="card"><h3>' . str_repeat('★', (int)$r['rating']) . str_repeat('☆', 5 - (int)$r['rating']) . ' for ' . h($t ? $t['profile']['name'] : 'deleted tutor')
                . ' <span class="pill p-' . ($r['status'] === 'approved' ? 'approved' : ($r['status'] === 'rejected' ? 'rejected' : 'pending')) . '">' . h(ucfirst($r['status'])) . '</span></h3>'
                . '<div class="sub">By ' . h($r['reviewer']) . ' (' . h($r['country']) . ') · ' . h(substr($r['created'], 0, 10)) . ' · after a completed class</div>'
                . '<p>' . nl2br(h($r['text'] ?: '(no comment)')) . '</p><div class="acts">';
            if ($r['status'] !== 'approved') echo '<form method="post">' . fh($csrf, ['do' => 'rv_approve', 'rid' => $r['id']]) . '<button class="btn b-teal">Approve &amp; show</button></form>';
            if ($r['status'] !== 'rejected') echo '<form method="post">' . fh($csrf, ['do' => 'rv_reject', 'rid' => $r['id']]) . '<button class="btn b-ghost">Reject</button></form>';
            echo '<form method="post">' . fh($csrf, ['do' => 'rv_delete', 'rid' => $r['id']]) . '<button class="btn b-red">Delete</button></form></div></div>';
        }
        if (!$revs) echo '<div class="empty">No reviews yet. Parents can review a tutor after a class is marked as completed.</div>';
    }

    if ($tab === 'payouts') {
        echo '<p class="sub">A class counts here when its booking is marked <b>Completed (class held)</b>. Earned = hours × the teacher\'s pay rate (Rs. per hour, what you pay the teacher).</p>';
        $any = false;
        foreach (teachers_all() as $t) {
            if ($t['status'] !== 'approved') continue;
            $any = true; $p = teacher_pay($t, $bookings);
            echo '<div class="card"><h3>' . h($t['profile']['name']) . '</h3><div class="grid">'
                . '<div><span>Classes held</span>' . $p['classes'] . ' (' . $p['hours'] . ' hrs)</div><div><span>Earned</span>Rs. ' . number_format($p['earned']) . '</div>'
                . '<div><span>Paid</span>Rs. ' . number_format($p['paid']) . '</div><div><span>Due</span><b>Rs. ' . number_format($p['due']) . '</b></div></div>';
            if (!empty($t['payouts'])) {
                echo '<div class="sub">Payments: ' . implode(' · ', array_map(fn($x) => h($x['date']) . ' Rs. ' . number_format((float)$x['amount']) . ($x['note'] ? ' (' . h($x['note']) . ')' : ''), $t['payouts'])) . '</div>';
            }
            echo '<div class="acts"><form method="post">' . fh($csrf, ['do' => 'pay_rate', 'tid' => $t['id']]) . 'Pay rate Rs. <input type="number" name="pay_rate" min="0" step="50" value="' . (int)($t['pay_rate'] ?? 0) . '"> /hr<button class="btn b-ghost">Save rate</button></form>'
                . '<form method="post">' . fh($csrf, ['do' => 'pay_add', 'tid' => $t['id']]) . '<input type="number" name="amount" min="1" step="1" placeholder="Amount Rs." required><input type="text" name="note" placeholder="Note (e.g. November)" style="width:160px"><button class="btn b-teal">Record payment</button></form></div></div>';
        }
        if (!$any) echo '<div class="empty">No approved teachers yet.</div>';
    }

    if ($tab === 'settings') {
        $s = ght_settings(); $pay = $s['payment'];
        $in = fn($name, $val, $ph = '', $w = '100%') => '<input type="text" name="' . $name . '" value="' . h($val) . '" placeholder="' . h($ph) . '" style="width:' . $w . '">';
        echo '<form method="post" class="card">' . fh($csrf, ['do' => 'set_save']) . '<h3>Payment details (shown on invoices)</h3><div class="grid">'
            . '<div><span>Bank name</span>' . $in('pay_bank_name', $pay['bank_name']) . '</div><div><span>Account title</span>' . $in('pay_account_title', $pay['account_title']) . '</div>'
            . '<div><span>Account number</span>' . $in('pay_account_number', $pay['account_number']) . '</div><div><span>IBAN</span>' . $in('pay_iban', $pay['iban']) . '</div>'
            . '<div><span>JazzCash number</span>' . $in('pay_jazzcash', $pay['jazzcash']) . '</div><div><span>Easypaisa number</span>' . $in('pay_easypaisa', $pay['easypaisa']) . '</div></div>'
            . '<div><span class="sub">Extra payment note (optional)</span>' . $in('pay_note', $pay['note'], 'e.g. For UAE parents: pay by bank transfer to …') . '</div>'
            . '<h3 style="margin-top:18px">Referrals</h3><div class="grid"><div><span>Discount for a new student using a friend\'s code (%)</span><input type="number" name="referral_percent" min="0" max="100" value="' . (int)$s['referral_percent'] . '"></div>'
            . '<div><span>Reward for the student who referred (shown to students)</span>' . $in('referral_reward', $s['referral_reward']) . '</div></div>'
            . '<h3 style="margin-top:18px">Social media links (footer icons)</h3><div class="grid">';
        foreach ($s['social'] as $k => $v) echo '<div><span>' . h(ucfirst($k === 'x' ? 'X (Twitter)' : $k)) . '</span>' . $in('soc_' . $k, $v, 'https://…') . '</div>';
        echo '</div><h3 style="margin-top:18px">Analytics</h3><div class="grid"><div><span>Google Analytics 4 ID</span>' . $in('ga4', $s['ga4'], 'G-XXXXXXXXXX') . '</div>'
            . '<div><span>Meta (Facebook) Pixel ID</span>' . $in('meta_pixel', $s['meta_pixel'], '123456789012345') . '</div>'
            . '<div><span>WhatsApp number (digits)</span>' . $in('whatsapp', $s['whatsapp']) . '</div></div>'
            . '<p><button class="btn b-teal">Save settings</button></p></form>';
        echo '<div class="card"><h3>Discount codes</h3><p class="sub">Parents enter a code on the booking form. Example: SIBLING10 for a sibling discount.</p>';
        foreach ($s['coupons'] as $c) {
            echo '<div class="acts" style="border-top:1px solid var(--line)"><b>' . h($c['code']) . '</b> · ' . (int)$c['percent'] . '% off' . ($c['note'] ? ' · ' . h($c['note']) : '') . ' · ' . (empty($c['active']) ? '<span class="pill p-rejected">Off</span>' : '<span class="pill p-approved">Active</span>')
                . '<form method="post">' . fh($csrf, ['do' => 'cp_toggle', 'code' => $c['code']]) . '<button class="btn b-ghost">' . (empty($c['active']) ? 'Turn on' : 'Turn off') . '</button></form>'
                . '<form method="post">' . fh($csrf, ['do' => 'cp_delete', 'code' => $c['code']]) . '<button class="btn b-red">Delete</button></form></div>';
        }
        echo '<form method="post" class="acts">' . fh($csrf, ['do' => 'cp_add']) . '<input type="text" name="code" placeholder="CODE" style="width:130px" required><input type="number" name="percent" min="1" max="100" placeholder="% off" required><input type="text" name="note" placeholder="Note (e.g. Sibling discount)" style="width:220px"><button class="btn b-teal">Add code</button></form></div>';
    }
}
