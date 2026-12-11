<?php
/*
 * Gulf Home Tutor - invoice / receipt page for parents.
 * Link format (sent by the admin panel): invoice.php?id=<invoice id>&t=<secret token>
 */
declare(strict_types=1);
require __DIR__ . '/_lib/common.php';

header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }

$inv = ent_load('invoices', (string)($_GET['id'] ?? ''));
if (!$inv || !hash_equals((string)$inv['token'], (string)($_GET['t'] ?? ''))) {
    http_response_code(404);
    exit('<!doctype html><meta charset="utf-8"><title>Invoice not found</title><p style="font:16px system-ui;padding:40px">This invoice link is not valid. Please contact Gulf Home Tutor on WhatsApp.</p>');
}
$s = ght_settings();
$pay = $s['payment'];
$paid = $inv['status'] === 'paid';
$amount = number_format((float)$inv['amount'], in_array($inv['currency'], ['KWD', 'OMR', 'BHD'], true) ? 2 : 0);
$wa = 'https://wa.me/' . preg_replace('/\D/', '', (string)$s['whatsapp']) . '?text=' . rawurlencode("Assalam o Alaikum, I have paid invoice {$inv['number']} ({$inv['currency']} $amount). Sending the payment proof.");
?><!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= $paid ? 'Receipt' : 'Invoice' ?> <?= h($inv['number']) ?> · Gulf Home Tutor</title>
<style>
:root{--navy:#123a63;--teal:#1ba6a8;--ink:#16263a;--muted:#5d6b7c;--line:#dfe5ec;--bg:#f3f6f9}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--ink);font:15px/1.55 system-ui,-apple-system,"Segoe UI",sans-serif}
.wrap{max-width:760px;margin:30px auto;padding:0 16px}
.card{background:#fff;border:1px solid var(--line);border-radius:12px;padding:28px}
.top{display:flex;justify-content:space-between;gap:16px;flex-wrap:wrap;border-bottom:2px solid var(--navy);padding-bottom:16px;margin-bottom:18px}
.brand{font-size:22px;font-weight:700;color:var(--navy)}.muted{color:var(--muted)}
.stamp{display:inline-block;font-weight:800;letter-spacing:.08em;padding:6px 14px;border-radius:6px;border:2px solid}
.unpaid{color:#8a5a00;border-color:#e5b94a;background:#fff8e6}.paidst{color:#145c37;border-color:#2e9a63;background:#e9f8ef}.cancelled{color:#8a1c14;border-color:#d9776f;background:#fdecea}
table{width:100%;border-collapse:collapse;margin:16px 0}th,td{text-align:left;padding:10px 8px;border-bottom:1px solid var(--line)}th{font-size:13px;color:var(--muted);text-transform:uppercase;letter-spacing:.04em}
td.r,th.r{text-align:right}.total td{font-weight:700;font-size:18px;color:var(--navy);border-bottom:0}
h3{color:var(--navy);margin:22px 0 8px}.methods{display:grid;gap:10px}
.m{border:1px solid var(--line);border-radius:8px;padding:12px 14px}.m b{color:var(--navy)}
.btn{display:inline-block;background:var(--teal);color:#fff;text-decoration:none;font-weight:700;padding:11px 18px;border-radius:8px;margin:4px 8px 4px 0}
.btn.wa{background:#22b35e}.btn.alt{background:#fff;color:var(--navy);border:1.5px solid var(--navy)}
.foot{font-size:13px;color:var(--muted);margin-top:18px}
@media print{body{background:#fff}.wrap{margin:0}.no-print{display:none}.card{border:0}}
</style>
</head>
<body>
<div class="wrap">
  <div class="card">
    <div class="top">
      <div><div class="brand">Gulf Home Tutor</div><div class="muted">Online tutoring for the Gulf region · gulfhometutor.com</div></div>
      <div style="text-align:right">
        <div style="font-size:20px;font-weight:700"><?= $paid ? 'RECEIPT' : 'INVOICE' ?> <?= h($inv['number']) ?></div>
        <div class="muted">Date: <?= h(substr((string)$inv['created'], 0, 10)) ?></div>
        <div style="margin-top:8px"><span class="stamp <?= $paid ? 'paidst' : ($inv['status'] === 'cancelled' ? 'cancelled' : 'unpaid') ?>"><?= $paid ? 'PAID' : strtoupper(h($inv['status'])) ?></span></div>
      </div>
    </div>
    <div><span class="muted">Billed to:</span> <b><?= h($inv['name']) ?></b><?= $inv['email'] ? ' · ' . h($inv['email']) : '' ?></div>
    <table>
      <tr><th>Description</th><th class="r">Amount</th></tr>
      <tr><td><?= nl2br(h($inv['description'])) ?></td><td class="r"><?= h($inv['currency']) ?> <?= h($amount) ?></td></tr>
      <tr class="total"><td>Total</td><td class="r"><?= h($inv['currency']) ?> <?= h($amount) ?></td></tr>
    </table>
    <?php if ($paid): ?>
      <p><b>Payment received.</b> Paid on <?= h(substr((string)$inv['paid_at'], 0, 10)) ?><?= $inv['method'] ? ' via ' . h($inv['method']) : '' ?>. Receipt number: <b><?= h($inv['number']) ?>-R</b>. Thank you!</p>
    <?php elseif ($inv['status'] !== 'cancelled'): ?>
      <p>Fees are paid 100% in advance for the classes you booked. Please pay using one of the options below, then send us the payment proof on WhatsApp.</p>
      <h3>How to pay</h3>
      <div class="methods">
        <?php if (!empty($inv['payment_link'])): ?><div class="m"><b>Pay online (card)</b><br><a class="btn" href="<?= h($inv['payment_link']) ?>" target="_blank" rel="noopener">Pay <?= h($inv['currency']) ?> <?= h($amount) ?> online</a></div><?php endif; ?>
        <?php if ($pay['account_number'] || $pay['iban']): ?><div class="m"><b>Bank transfer</b><br>
          <?= $pay['bank_name'] ? 'Bank: ' . h($pay['bank_name']) . '<br>' : '' ?><?= $pay['account_title'] ? 'Account title: ' . h($pay['account_title']) . '<br>' : '' ?>
          <?= $pay['account_number'] ? 'Account number: ' . h($pay['account_number']) . '<br>' : '' ?><?= $pay['iban'] ? 'IBAN: ' . h($pay['iban']) : '' ?></div><?php endif; ?>
        <?php if ($pay['jazzcash']): ?><div class="m"><b>JazzCash</b> (Pakistan): <?= h($pay['jazzcash']) ?></div><?php endif; ?>
        <?php if ($pay['easypaisa']): ?><div class="m"><b>Easypaisa</b> (Pakistan): <?= h($pay['easypaisa']) ?></div><?php endif; ?>
        <?php if ($pay['note']): ?><div class="m"><?= nl2br(h($pay['note'])) ?></div><?php endif; ?>
        <?php if (!$inv['payment_link'] && !$pay['account_number'] && !$pay['iban'] && !$pay['jazzcash'] && !$pay['easypaisa'] && !$pay['note']): ?><div class="m">Please contact us on WhatsApp for payment details.</div><?php endif; ?>
      </div>
      <p class="no-print" style="margin-top:16px"><a class="btn wa" href="<?= h($wa) ?>" target="_blank" rel="noopener">Send payment proof on WhatsApp</a></p>
    <?php else: ?>
      <p>This invoice was cancelled. Please contact us if you have any questions.</p>
    <?php endif; ?>
    <p class="no-print"><a class="btn alt" href="javascript:window.print()">Print / Save as PDF</a></p>
    <div class="foot">The one-time LMS subscription is valid for life. Classes are online on our LMS, recorded and monitored 24/7. Questions? WhatsApp +<?= h($s['whatsapp']) ?> · gulfhometutor@gmail.com</div>
  </div>
</div>
</body>
</html>
