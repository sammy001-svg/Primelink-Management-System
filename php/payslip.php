<?php
/**
 * Payslip — Primelink Management System
 *
 *   ?entry_id=…                 the payslip on screen
 *   ?entry_id=…&format=pdf      that payslip as a PDF
 *   ?period_id=…&format=pdf     every payslip in a payroll, one PDF
 */

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'staff']);
require_once __DIR__ . '/includes/payslip_doc.php';
ensurePayrollExtras($pdo);

$format   = (string)($_GET['format'] ?? '');
$entryId  = trim((string)($_GET['entry_id'] ?? ''));
$periodId = trim((string)($_GET['period_id'] ?? ''));
$co       = payslipCompany($pdo);

// ── Every payslip in a payroll ────────────────────────────────────────
if ($periodId !== '' && $format === 'pdf') {
    $st = $pdo->prepare("SELECT pe.id FROM payroll_entries pe JOIN employees e ON e.id = pe.employee_id
                         WHERE pe.period_id = ? ORDER BY e.full_name");
    $st->execute([$periodId]);
    $ids = $st->fetchAll(PDO::FETCH_COLUMN);
    if (!$ids) { header('Location: payroll_period.php?id=' . urlencode($periodId) . '&error=' . urlencode('Generate the payroll first.')); exit(); }

    $pdf = new PdfWriter('A4', false);
    $label = '';
    foreach ($ids as $id) {
        $d = payslipData($pdo, (string)$id);
        if (!$d) continue;
        $label = $d['period'];
        payslipPdfPage($pdf, $d, $co);
    }
    $pdf->title  = 'Payslips — ' . $label;
    $pdf->author = $co['name'];
    $pdf->download('Payslips ' . $label . '.pdf');
    exit();
}

if ($entryId === '') { header('Location: payroll.php'); exit(); }
$d = payslipData($pdo, $entryId);
if (!$d) { header('Location: payroll.php?error=' . urlencode('Payslip not found.')); exit(); }
$e = $d['entry'];

// ── One payslip as a PDF ──────────────────────────────────────────────
if ($format === 'pdf') {
    $pdf = new PdfWriter('A4', false);
    $pdf->title  = 'Payslip — ' . $e['full_name'] . ' — ' . $d['period'];
    $pdf->author = $co['name'];
    payslipPdfPage($pdf, $d, $co);
    $pdf->download(preg_replace('/[^A-Za-z0-9 _.-]+/', '', $e['full_name']) . ' Payslip ' . $d['period'] . '.pdf');
    exit();
}

$h   = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$amt = fn(float $v) => $v < 0 ? '(' . number_format(-$v, 2) . ')' : number_format($v, 2);
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Payslip — <?php echo $h($e['full_name']); ?> — <?php echo $h($d['period']); ?></title>
<style>
* { box-sizing:border-box; margin:0; padding:0; }
body { font-family:Inter, "Segoe UI", Arial, sans-serif; font-size:12px; color:#111827; background:#e9edf2; padding:24px 14px 40px; }
.bar { max-width:820px; margin:0 auto 14px; display:flex; justify-content:space-between; align-items:center; gap:10px; }
.bar a, .bar button { font:inherit; font-weight:600; font-size:12.5px; padding:8px 14px; border-radius:9px; border:1px solid #cbd5e1;
                      background:#fff; color:#1f2937; text-decoration:none; cursor:pointer; }
.bar .go { background:#16a34a; border-color:#16a34a; color:#fff; }
.slip { max-width:820px; margin:0 auto; background:#fff; border-radius:14px; overflow:hidden; box-shadow:0 18px 40px -18px rgba(15,23,42,.35); }
.head { background:linear-gradient(135deg, #0f172a, #13233a 60%, #0d3b2a); color:#fff; padding:24px 28px; display:flex; justify-content:space-between; gap:20px;
        border-bottom:4px solid #16a34a; }
.brand { display:flex; gap:14px; align-items:center; }
.brand img { max-height:52px; max-width:110px; background:#fff; border-radius:8px; padding:4px; }
.co { font-size:19px; font-weight:800; }
.tag { font-size:9.5px; font-weight:700; letter-spacing:.12em; text-transform:uppercase; color:#86efac; margin-top:2px; }
.contact { font-size:10.5px; color:#94a3b8; margin-top:3px; }
.title { text-align:right; }
.title b { display:block; font-size:24px; letter-spacing:.06em; }
.title span { display:block; color:#86efac; font-weight:700; font-size:13px; margin-top:2px; }
.title small { display:block; color:#94a3b8; font-size:10.5px; margin-top:3px; }
.draft { display:inline-block; margin-top:6px; padding:2px 8px; border-radius:6px; background:#f59e0b; color:#111; font-weight:800; font-size:10px; letter-spacing:.08em; }
.body { padding:22px 28px 26px; }
.who { display:grid; grid-template-columns:repeat(4, 1fr); gap:14px 18px; padding-bottom:18px; border-bottom:1px solid #e5e7eb; }
.who label { display:block; font-size:9px; font-weight:700; letter-spacing:.1em; text-transform:uppercase; color:#6b7280; }
.who div { font-weight:700; font-size:12.5px; margin-top:2px; }
.cols { display:grid; grid-template-columns:1fr 1fr; gap:22px; margin-top:18px; }
h4 { font-size:10px; font-weight:800; letter-spacing:.1em; text-transform:uppercase; color:#6b7280; display:flex; justify-content:space-between;
     padding-bottom:6px; border-bottom:2px solid #111827; }
table { width:100%; border-collapse:collapse; }
td { padding:7px 0; border-bottom:1px solid #f1f5f9; }
td.n { text-align:right; font-variant-numeric:tabular-nums; }
td.neg { color:#7c3aed; }
tr.tot td { font-weight:800; background:#f8fafc; padding:8px 6px; border-bottom:0; }
.net { margin-top:18px; border-radius:12px; padding:16px 20px; display:flex; justify-content:space-between; align-items:center;
       background:linear-gradient(90deg, #ecfdf5, #f0fdf4); border:1px solid #bbf7d0; border-left:6px solid #16a34a; }
.net small { display:block; font-size:10px; font-weight:800; letter-spacing:.12em; color:#166534; }
.net span { display:block; font-size:11px; color:#3f6212; margin-top:3px; }
.net b { font-size:26px; color:#14532d; font-variant-numeric:tabular-nums; }
.three { display:grid; grid-template-columns:repeat(3, 1fr); gap:18px; margin-top:20px; }
.three td { font-size:11.5px; padding:5px 0; }
.two { display:grid; grid-template-columns:1fr 1fr; gap:22px; margin-top:20px; }
.pill { display:flex; justify-content:space-between; align-items:center; padding:6px 0; border-bottom:1px solid #f1f5f9; font-size:11.5px; }
.meter { height:5px; border-radius:5px; background:#e5e7eb; overflow:hidden; margin-top:3px; }
.meter i { display:block; height:100%; background:#16a34a; }
.muted { color:#6b7280; font-style:italic; font-size:11.5px; padding:6px 0; }
.note { margin-top:16px; padding:10px 12px; border-radius:8px; background:#fffbeb; color:#92400e; font-size:11.5px; }
.foot { padding:12px 28px; background:#f8fafc; border-top:1px solid #e5e7eb; display:flex; justify-content:space-between; gap:12px;
        font-size:10px; color:#6b7280; }
@media (max-width: 640px) { .who, .cols, .three, .two { grid-template-columns:1fr 1fr; } .head { flex-direction:column; } .title { text-align:left; } }
@media print { body { background:#fff; padding:0; } .bar { display:none; } .slip { box-shadow:none; border-radius:0; max-width:none; }
               .head, .net, tr.tot td, .foot, .meter i { -webkit-print-color-adjust:exact; print-color-adjust:exact; } }
</style>
</head>
<body>
<div class="bar">
    <a href="payroll_period.php?id=<?php echo $h($e['period_id']); ?>">← <?php echo $h($d['period']); ?> payroll</a>
    <span>
        <button onclick="window.print()">Print</button>
        <a class="go" href="payslip.php?entry_id=<?php echo $h($entryId); ?>&format=pdf">Download PDF</a>
    </span>
</div>

<div class="slip">
    <div class="head">
        <div class="brand">
            <?php if ($co['logo'] !== ''): ?><img src="<?php echo $h($co['logo']); ?>" alt="" onerror="this.remove()"><?php endif; ?>
            <div>
                <div class="co"><?php echo $h($co['name']); ?></div>
                <?php if ($co['tagline'] !== ''): ?><div class="tag"><?php echo $h($co['tagline']); ?></div><?php endif; ?>
                <div class="contact"><?php echo $h($co['contact']); ?></div>
            </div>
        </div>
        <div class="title">
            <b>PAYSLIP</b>
            <span><?php echo $h($d['period']); ?></span>
            <small><?php echo $h($d['ref']); ?></small>
            <?php if (!$d['final']): ?><span class="draft">DRAFT — NOT FINALISED</span><?php endif; ?>
        </div>
    </div>

    <div class="body">
        <div class="who">
            <?php foreach ($d['details'] as [$l, $v]): ?>
            <section><label><?php echo $h($l); ?></label><div><?php echo $h($v); ?></div></section>
            <?php endforeach; ?>
        </div>

        <div class="cols">
            <div>
                <h4><span>Earnings</span><span>KSh</span></h4>
                <table>
                    <?php foreach ($d['earnings'] as [$l, $v]): ?>
                    <tr><td><?php echo $h($l); ?></td><td class="n <?php echo $v < 0 ? 'neg' : ''; ?>"><?php echo $amt($v); ?></td></tr>
                    <?php endforeach; ?>
                    <tr class="tot"><td><?php echo $h($d['earn_label']); ?></td><td class="n"><?php echo number_format((float)$d['earn_total'], 2); ?></td></tr>
                </table>
            </div>
            <div>
                <h4><span>Deductions</span><span>KSh</span></h4>
                <table>
                    <?php foreach ($d['deductions'] as [$l, $v]): ?>
                    <tr><td><?php echo $h($l); ?></td><td class="n"><?php echo $amt($v); ?></td></tr>
                    <?php endforeach; ?>
                    <tr class="tot"><td>Total deductions</td><td class="n"><?php echo number_format((float)$e['total_deductions'], 2); ?></td></tr>
                </table>
            </div>
        </div>

        <div class="net">
            <div><small>NET PAY</small><span><?php echo $d['paid'] ? '' : 'Paid to '; ?><?php echo $h($d['pay_to']); ?></span></div>
            <b>KSh <?php echo number_format((float)$e['net_pay'], 2); ?></b>
        </div>

        <div class="three">
            <div>
                <h4><span>How PAYE was worked out</span></h4>
                <table>
                    <?php foreach ($d['tax'] as $row): ?>
                    <tr<?php echo !empty($row[2]) ? ' style="font-weight:800"' : ''; ?>><td><?php echo $h($row[0]); ?></td><td class="n"><?php echo $amt((float)$row[1]); ?></td></tr>
                    <?php endforeach; ?>
                </table>
            </div>
            <div>
                <h4><span>Employer contributions</span></h4>
                <table>
                    <?php foreach ($d['employer'] as [$l, $v]): ?>
                    <tr><td><?php echo $h($l); ?></td><td class="n"><?php echo number_format((float)$v, 2); ?></td></tr>
                    <?php endforeach; ?>
                    <tr><td style="color:#6b7280">Paid by the employer, not deducted from you</td><td></td></tr>
                </table>
            </div>
            <div>
                <h4><span>Year to date · <?php echo (int)$d['year']; ?></span></h4>
                <table>
                    <?php foreach ([['Gross pay', 'gross_pay'], ['Taxable pay', 'taxable_pay'], ['PAYE', 'paye'], ['NSSF', 'nssf_employee'],
                                    ['SHIF', 'shif'], ['Housing Levy', 'housing_levy'], ['Net pay', 'net_pay']] as [$l, $k]): ?>
                    <tr<?php echo $k === 'net_pay' ? ' style="font-weight:800"' : ''; ?>><td><?php echo $l; ?></td><td class="n"><?php echo number_format((float)$d['ytd'][$k], 2); ?></td></tr>
                    <?php endforeach; ?>
                </table>
            </div>
        </div>

        <div class="two">
            <div>
                <h4><span>Leave balances · <?php echo (int)$d['year']; ?></span><span>days left</span></h4>
                <?php if (!$d['leave']): ?><div class="muted">No leave recorded.</div><?php endif; ?>
                <?php foreach ($d['leave'] as $lv): ?>
                <div class="pill">
                    <div style="flex:1;padding-right:14px">
                        <?php echo $h($lv['name']); ?><?php if (!$lv['is_paid']): ?> <span style="color:#dc2626">(unpaid)</span><?php endif; ?>
                        <div class="meter"><i style="width:<?php echo $lv['entitlement'] > 0 ? round($lv['remaining'] / $lv['entitlement'] * 100) : 0; ?>%"></i></div>
                    </div>
                    <b><?php echo (int)$lv['remaining']; ?> / <?php echo (int)$lv['entitlement']; ?></b>
                </div>
                <?php endforeach; ?>
            </div>
            <div>
                <h4><span>Loans &amp; advances</span><span>still owing</span></h4>
                <?php if (!$d['owing']): ?><div class="muted">Nothing owing.</div><?php endif; ?>
                <?php foreach ($d['owing'] as [$name, $total, $left]): ?>
                <div class="pill">
                    <div style="flex:1;padding-right:14px">
                        <?php echo $h($name); ?>
                        <div class="meter"><i style="width:<?php echo $total > 0 ? round(($total - $left) / $total * 100) : 0; ?>%"></i></div>
                    </div>
                    <b><?php echo number_format($left, 2); ?></b>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <?php if (!empty($e['notes'])): ?><div class="note"><?php echo $h($e['notes']); ?></div><?php endif; ?>
    </div>

    <div class="foot">
        <span>Computer-generated payslip. Statutory deductions are remitted to KRA, NSSF, the Social Health Authority and the Housing Fund.</span>
        <span><?php echo $co['pin'] !== '' ? 'Employer PIN ' . $h($co['pin']) . ' · ' : ''; ?>Confidential</span>
    </div>
</div>
</body>
</html>
