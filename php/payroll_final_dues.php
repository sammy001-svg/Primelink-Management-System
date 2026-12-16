<?php
/**
 * Final dues settlement — Primelink Management System
 *
 *   ?id=…                     the settlement: figures, approval, payment
 *   ?id=…&doc=statement       the final dues statement to print and sign
 *   ?id=…&doc=certificate     the certificate of service (Employment Act s.51)
 *
 * Until the month's payroll is generated the figures are an estimate worked
 * out exactly as the pay run will; afterwards they are the payroll's own.
 */

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'staff']);
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/payroll_extras.php';
require_once __DIR__ . '/includes/payslip_doc.php';
ensurePayrollExtras($pdo);

$id = trim((string)($_GET['id'] ?? ''));
$f  = $id !== '' ? finalDues($pdo, $id) : null;
if (!$f) { header('Location: payroll.php?tab=exits&error=' . urlencode('Settlement not found.')); exit(); }

$e          = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$canEdit    = payrollCan($pdo, 'edit');
$canApprove = payrollCan($pdo, 'approve');
$entry      = finalDuesEntry($pdo, $id);
$co         = payslipCompany($pdo);
$service    = finalDuesService($f['hire_date'] ?? null, (string)$f['exit_date']);
$daily      = finalDuesDailyRate($pdo, (float)$f['salary']);
$payLabel   = periodLabel((int)$f['pay_year'], (int)$f['pay_month']);

// ── The figures: the payroll's own once it exists, else an estimate ──
if ($entry) {
    $c     = $entry;
    $lines = entryItems($pdo, (string)$entry['id']);
    $source = $entry['period_status'] === 'Finalised' ? 'From the approved ' . $payLabel . ' payroll' : 'From the ' . $payLabel . ' payroll (not yet approved)';
    $final  = $entry['period_status'] === 'Finalised';
} else {
    $pv     = $f['status'] === 'Cancelled' ? null : finalDuesPreview($pdo, $f);
    $c      = $pv['calc'] ?? null;
    $lines  = $pv['lines'] ?? [];
    $source = 'Estimate — worked out as the ' . $payLabel . ' payroll will';
    $final  = false;
}
$fv = fn(string $k) => (float)($c[$k] ?? 0);

$earn = [];
$ded  = [];
if ($c) {
    $salaryPaid = $fv('basic_salary') - $fv('prorata_deduction') - $fv('unpaid_leave_deduction');
    $earn[] = ['Salary for ' . rtrim(rtrim(number_format($fv('employed_days'), 1), '0'), '.') . ' of ' . (int)$fv('work_days') . ' working days', $salaryPaid];
    foreach (['house_allowance' => 'House allowance', 'transport_allowance' => 'Transport allowance', 'medical_allowance' => 'Medical allowance',
              'other_allowances' => 'Other allowances', 'commission' => 'Commission'] as $k => $l) {
        if ($fv($k) > 0) $earn[] = [$l, $fv($k)];
    }
    // Statutory first, then recoveries, then the settlement's own deductions
    foreach (['paye' => 'PAYE', 'nssf_employee' => 'NSSF', 'shif' => 'SHIF', 'housing_levy' => 'Housing Levy', 'helb' => 'HELB',
              'loan_deduction' => 'Staff loans recovered', 'advance_deduction' => 'Salary advances recovered', 'other_deductions' => 'Other deductions'] as $k => $l) {
        if ($fv($k) > 0) $ded[] = [$l, $fv($k)];
    }
    foreach ($lines as $l) {
        if ($l['kind'] === 'earning') $earn[] = [$l['name'], (float)$l['amount']];
        if ($l['kind'] === 'deduction') $ded[] = [$l['name'], (float)$l['amount']];
    }
}
$totalEarn = array_sum(array_column($earn, 1));
$totalDed  = array_sum(array_column($ded, 1));
$net       = $c ? $fv('net_pay') : 0.0;
$paid      = (float)($entry['paid'] ?? 0);
$names     = payrollUserNames($pdo, [$f['created_by'] ?? null, $f['approved_by'] ?? null]);
[$stage, $tone] = finalDuesStage(['status' => $f['status'], 'entry_id' => $entry['id'] ?? null, 'period_status' => $entry['period_status'] ?? null,
                                  'paid' => $paid, 'net_pay' => $entry['net_pay'] ?? 0, 'pay_year' => $f['pay_year'], 'pay_month' => $f['pay_month']]);

/* ═══════════════════════════════════════════════════════════════════════
   PRINTED DOCUMENTS
   ═══════════════════════════════════════════════════════════════════════ */

$doc = (string)($_GET['doc'] ?? '');
if ($doc === 'statement' || $doc === 'certificate') {
    $title = $doc === 'statement' ? 'Final dues statement' : 'Certificate of service';
    ?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo $e($title . ' — ' . $f['full_name']); ?></title>
<style>
* { box-sizing:border-box; margin:0; padding:0; }
body { font-family:Inter, "Segoe UI", Arial, sans-serif; font-size:12px; color:#111827; background:#e9edf2; padding:24px 14px 40px; }
.bar { max-width:800px; margin:0 auto 14px; display:flex; justify-content:space-between; gap:10px; }
.bar a, .bar button { font:inherit; font-weight:600; font-size:12.5px; padding:8px 14px; border-radius:9px; border:1px solid #cbd5e1; background:#fff; color:#1f2937; text-decoration:none; cursor:pointer; }
.bar .go { background:#059669; border-color:#059669; color:#fff; }
.sheet { max-width:800px; margin:0 auto; background:#fff; border-radius:12px; overflow:hidden; box-shadow:0 18px 40px -18px rgba(15,23,42,.35); }
.head { display:flex; justify-content:space-between; gap:20px; padding:26px 32px 20px; border-bottom:3px solid #059669; }
.head img { max-height:54px; max-width:120px; margin-bottom:6px; }
.co { font-size:18px; font-weight:800; }
.contact { font-size:10.5px; color:#6b7280; margin-top:3px; }
.doc { text-align:right; }
.doc b { display:block; font-size:19px; letter-spacing:.04em; text-transform:uppercase; }
.doc span { display:block; font-size:11px; color:#6b7280; margin-top:3px; }
.body { padding:24px 32px 30px; }
.grid { display:grid; grid-template-columns:repeat(3, 1fr); gap:12px 20px; padding-bottom:18px; border-bottom:1px solid #e5e7eb; }
.grid label { display:block; font-size:9px; font-weight:700; letter-spacing:.1em; text-transform:uppercase; color:#6b7280; }
.grid div { font-weight:600; margin-top:2px; }
h4 { font-size:10px; font-weight:800; letter-spacing:.1em; text-transform:uppercase; color:#374151; margin:20px 0 6px; display:flex; justify-content:space-between; border-bottom:2px solid #111827; padding-bottom:5px; }
table { width:100%; border-collapse:collapse; }
td { padding:7px 0; border-bottom:1px solid #f1f5f9; }
td.n { text-align:right; font-variant-numeric:tabular-nums; }
tr.t td { font-weight:800; border-bottom:0; background:#f8fafc; padding:8px 6px; }
.net { margin-top:18px; border-radius:10px; padding:14px 18px; display:flex; justify-content:space-between; align-items:center; background:#ecfdf5; border:1px solid #a7f3d0; border-left:6px solid #059669; }
.net small { font-size:10px; font-weight:800; letter-spacing:.12em; color:#065f46; }
.net b { font-size:22px; color:#064e3b; font-variant-numeric:tabular-nums; }
.est { margin-top:12px; padding:9px 12px; border-radius:8px; background:#fffbeb; color:#92400e; font-size:11.5px; }
.ack { margin-top:22px; font-size:11.5px; color:#374151; line-height:1.6; }
.sign { display:grid; grid-template-columns:repeat(3, 1fr); gap:24px; margin-top:44px; }
.sign div { border-top:1px solid #111827; padding-top:4px; font-size:9.5px; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:#4b5563; }
.letter p { font-size:13px; line-height:1.75; margin-bottom:14px; }
.letter dl { display:grid; grid-template-columns:220px 1fr; gap:8px 16px; margin:18px 0 24px; font-size:13px; }
.letter dt { color:#6b7280; }
.letter dd { font-weight:600; }
.foot { padding:12px 32px; background:#f8fafc; border-top:1px solid #e5e7eb; font-size:10px; color:#6b7280; display:flex; justify-content:space-between; }
@media print { body { background:#fff; padding:0; } .bar { display:none; } .sheet { box-shadow:none; border-radius:0; max-width:none; }
               .net, tr.t td { -webkit-print-color-adjust:exact; print-color-adjust:exact; } }
</style>
</head>
<body>
<div class="bar">
    <a href="payroll_final_dues.php?id=<?php echo $e($id); ?>">← Settlement</a>
    <button class="go" onclick="window.print()">Print / save as PDF</button>
</div>
<div class="sheet">
    <div class="head">
        <div>
            <?php if ($co['logo'] !== ''): ?><img src="<?php echo $e($co['logo']); ?>" alt="" onerror="this.remove()"><?php endif; ?>
            <div class="co"><?php echo $e($co['name']); ?></div>
            <div class="contact"><?php echo $e($co['contact']); ?><?php echo $co['pin'] !== '' ? ' · PIN ' . $e($co['pin']) : ''; ?></div>
        </div>
        <div class="doc">
            <b><?php echo $e($title); ?></b>
            <span>Ref FD-<?php echo $e(strtoupper(substr(str_replace('-', '', $id), 0, 8))); ?> · <?php echo $e(date('j M Y')); ?></span>
        </div>
    </div>
    <div class="body">
    <?php if ($doc === 'certificate'): ?>
        <div class="letter">
            <p>This is to certify that the person named below was employed by <b><?php echo $e($co['name']); ?></b>.</p>
            <dl>
                <dt>Name of employer</dt><dd><?php echo $e($co['name']); ?></dd>
                <dt>Employer's address</dt><dd><?php echo $e(trim((string)getSetting($pdo, 'company_address', '')) ?: '—'); ?></dd>
                <dt>Name of employee</dt><dd><?php echo $e($f['full_name']); ?></dd>
                <dt>ID number</dt><dd><?php echo $e($f['id_number'] ?: '—'); ?></dd>
                <dt>Date employment began</dt><dd><?php echo $f['hire_date'] ? $e(date('j F Y', strtotime($f['hire_date']))) : '—'; ?></dd>
                <dt>Nature of employment</dt><dd><?php echo $e(trim(($f['employment_status'] ?: 'Employee') . ($f['role_title'] ? ' — ' . $f['role_title'] : ''))); ?></dd>
                <dt>Usual place of work</dt><dd><?php echo $e($f['work_location'] ?: ($f['department'] ?: '—')); ?></dd>
                <dt>Date employment ended</dt><dd><?php echo $e(date('j F Y', strtotime($f['exit_date']))); ?></dd>
                <dt>Length of service</dt><dd><?php echo $e($service['text']); ?></dd>
            </dl>
            <p>This certificate is issued under section 51 of the Employment Act, 2007.</p>
            <div class="sign" style="grid-template-columns:1fr 1fr"><div>For <?php echo $e($co['name']); ?> · name &amp; signature</div><div>Date &amp; official stamp</div></div>
        </div>
    <?php else: ?>
        <div class="grid">
            <?php foreach ([
                ['Employee', $f['full_name']], ['Staff no.', $f['staff_no'] ?: '—'], ['ID no.', $f['id_number'] ?: '—'],
                ['Job title', $f['role_title'] ?: '—'], ['KRA PIN', $f['kra_pin'] ?: '—'], ['Department', $f['department'] ?: '—'],
                ['Date joined', $f['hire_date'] ? date('j M Y', strtotime($f['hire_date'])) : '—'], ['Last day of work', date('j M Y', strtotime($f['exit_date']))],
                ['Length of service', $service['text']], ['Reason for leaving', $f['exit_reason']], ['Monthly basic', ksh((float)$f['salary'])],
                ['Daily rate', ksh($daily) . ' (basic ÷ ' . rtrim(rtrim(number_format(payrollRateBases($pdo)['days'], 1), '0'), '.') . ')'],
            ] as [$l, $v]): ?>
            <section><label><?php echo $e($l); ?></label><div><?php echo $e($v); ?></div></section>
            <?php endforeach; ?>
        </div>
        <h4><span>Dues</span><span>KSh</span></h4>
        <table>
            <?php foreach ($earn as [$l, $v]): ?><tr><td><?php echo $e($l); ?></td><td class="n"><?php echo number_format($v, 2); ?></td></tr><?php endforeach; ?>
            <tr class="t"><td>Total dues</td><td class="n"><?php echo number_format($totalEarn, 2); ?></td></tr>
        </table>
        <h4><span>Less</span><span>KSh</span></h4>
        <table>
            <?php foreach ($ded as [$l, $v]): ?><tr><td><?php echo $e($l); ?></td><td class="n"><?php echo number_format($v, 2); ?></td></tr><?php endforeach; ?>
            <?php if (!$ded): ?><tr><td colspan="2" style="color:#6b7280">Nothing</td></tr><?php endif; ?>
            <tr class="t"><td>Total deductions</td><td class="n"><?php echo number_format($totalDed, 2); ?></td></tr>
        </table>
        <div class="net"><small>NET AMOUNT PAYABLE</small><b>KSh <?php echo number_format($net, 2); ?></b></div>
        <?php if (!$final): ?><div class="est"><?php echo $e($source); ?>. Figures are final once the payroll is approved.</div><?php endif; ?>
        <?php if (!empty($entry['notes'])): ?><div class="est" style="background:#f8fafc;color:#374151"><?php echo $e($entry['notes']); ?></div><?php endif; ?>
        <p class="ack">I, <b><?php echo $e($f['full_name']); ?></b>, acknowledge receipt of KSh <?php echo number_format($net, 2); ?> in full and final settlement of all
            dues owed to me by <?php echo $e($co['name']); ?> on the termination of my employment.</p>
        <div class="sign"><div>Prepared by · date</div><div>Approved by · date</div><div>Employee · signature &amp; date</div></div>
    <?php endif; ?>
    </div>
    <div class="foot"><span><?php echo $e($co['name']); ?> · confidential</span><span>Generated <?php echo date('d/m/Y H:i'); ?></span></div>
</div>
</body>
</html>
<?php
    exit();
}

/* ═══════════════════════════════════════════════════════════════════════
   THE SETTLEMENT PAGE
   ═══════════════════════════════════════════════════════════════════════ */

$fdMonths = '';
for ($i = -1; $i <= 3; $i++) {
    $t = strtotime(date('Y-m-01') . " {$i} months");
    $v = date('Y-m', $t);
    $fdMonths .= '<option value="' . $v . '"' . ($v === sprintf('%04d-%02d', $f['pay_year'], $f['pay_month']) ? ' selected' : '') . '>' . date('F Y', $t) . '</option>';
}

$pageTitle = 'Final dues — ' . $f['full_name'];
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/sidebar.php';
include __DIR__ . '/includes/payroll_hub/styles.php';
?>

<div class="space-y-5 animate-in">
    <div class="ph-head">
        <div class="flex flex-col lg:flex-row lg:items-end justify-between gap-4 relative" style="z-index:1">
            <div>
                <a href="payroll.php?tab=exits" class="back">← Final dues</a>
                <h1><?php echo $e($f['full_name']); ?></h1>
                <div class="meta">
                    <span class="ph-chip chip-<?php echo $tone; ?>" style="background:rgba(255,255,255,.08)"><?php echo $e($stage); ?></span>
                    · <?php echo $e($f['exit_reason']); ?> · last day <b><?php echo $e(date('j M Y', strtotime($f['exit_date']))); ?></b>
                    · paid with <b><?php echo $e($payLabel); ?></b> payroll
                </div>
            </div>
            <div class="ph-actions">
                <?php if ($f['status'] === 'Draft' && $canApprove): ?>
                <form method="POST" action="actions/payroll_actions.php" data-confirm="<?php echo $e($f['full_name']); ?> is marked as having left on <?php echo $e(date('j M Y', strtotime($f['exit_date']))); ?>, and the dues are paid with the <?php echo $e($payLabel); ?> payroll." data-confirm-title="Approve final dues?" data-confirm-ok="Approve" data-confirm-tone="primary">
                    <input type="hidden" name="action" value="approve_final_dues">
                    <input type="hidden" name="final_id" value="<?php echo $e($id); ?>">
                    <button class="ph-act primary">✓ Approve</button>
                </form>
                <?php endif; ?>
                <?php if ($f['status'] === 'Draft' && $canEdit): ?>
                <button type="button" class="ph-act" onclick="openModal('editDuesModal')">Edit</button>
                <?php endif; ?>
                <a class="ph-act" href="payroll_final_dues.php?id=<?php echo $e($id); ?>&doc=statement" target="_blank">Statement</a>
                <a class="ph-act" href="payroll_final_dues.php?id=<?php echo $e($id); ?>&doc=certificate" target="_blank">Certificate of service</a>
                <?php if ($entry): ?><a class="ph-act" href="payroll_period.php?id=<?php echo $e($entry['period_id']); ?>">Open payroll</a><?php endif; ?>
                <?php if ($f['status'] === 'Draft' && $canEdit): ?>
                <form method="POST" action="actions/payroll_actions.php" data-confirm="The draft settlement is deleted." data-confirm-title="Delete this draft?" data-confirm-ok="Delete">
                    <input type="hidden" name="action" value="delete_final_dues">
                    <input type="hidden" name="final_id" value="<?php echo $e($id); ?>">
                    <button class="ph-act warn">Delete</button>
                </form>
                <?php elseif ($f['status'] === 'Approved' && $canApprove && (!$entry || !in_array($entry['period_status'], ['Submitted', 'Finalised'], true))): ?>
                <form method="POST" action="actions/payroll_actions.php" data-confirm="The settlement is cancelled. The employee record is not changed." data-confirm-title="Cancel these final dues?" data-confirm-ok="Yes, cancel">
                    <input type="hidden" name="action" value="cancel_final_dues">
                    <input type="hidden" name="final_id" value="<?php echo $e($id); ?>">
                    <button class="ph-act warn">Cancel settlement</button>
                </form>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <?php if ($c): ?>
    <div class="ph-kpis">
        <?php foreach ([
            ['Net payable',      ksh($net, 0), $final ? ($paid >= $net - 0.009 ? 'paid' : ksh($net - $paid, 0) . ' to pay') : 'estimate'],
            ['Total dues',       ksh($totalEarn, 0), 'before deductions'],
            ['Tax & statutory',  ksh($fv('paye') + $fv('nssf_employee') + $fv('shif') + $fv('housing_levy'), 0), 'PAYE, NSSF, SHIF, AHL'],
            ['Recovered',        ksh($fv('loan_deduction') + $fv('advance_deduction') + $fv('item_deductions'), 0), 'loans, advances, property'],
            ['Daily rate',       ksh($daily, 2), 'basic ÷ ' . rtrim(rtrim(number_format(payrollRateBases($pdo)['days'], 1), '0'), '.')],
            ['Service',          $service['text'], $service['completed'] . ' completed year' . ($service['completed'] === 1 ? '' : 's')],
        ] as [$l, $v, $s]): ?>
        <div class="ph-kpi"><div class="ph-kpi-l"><?php echo $e($l); ?></div><div class="ph-kpi-v"><?php echo $e($v); ?></div><div class="ph-kpi-s"><?php echo $e($s); ?></div></div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <div class="grid grid-cols-1 xl:grid-cols-3 gap-5">
        <div class="xl:col-span-2 ph-card overflow-hidden">
            <div class="ph-card-h">
                <div><div class="ph-card-t">Settlement</div><div class="ph-card-s"><?php echo $e($source); ?></div></div>
                <?php if (!$final && $c): ?><span class="ph-chip chip-orange">Estimate</span><?php elseif ($final): ?><span class="ph-chip chip-green">Final</span><?php endif; ?>
            </div>
            <?php if (!$c): ?>
            <div class="ph-empty"><b>Cancelled</b>This settlement is not paid.</div>
            <?php else: ?>
            <div class="grid grid-cols-1 md:grid-cols-2">
                <div class="p-4" style="border-right:1px solid var(--border)">
                    <div class="ph-label" style="text-transform:uppercase;letter-spacing:.08em;font-size:10.5px">Dues</div>
                    <table class="ph-table"><tbody>
                        <?php foreach ($earn as [$l, $v]): ?><tr><td style="padding-left:0"><?php echo $e($l); ?></td><td class="num"><?php echo number_format($v, 2); ?></td></tr><?php endforeach; ?>
                        <tr><td style="padding-left:0;font-weight:800">Total</td><td class="num" style="font-weight:800"><?php echo number_format($totalEarn, 2); ?></td></tr>
                    </tbody></table>
                </div>
                <div class="p-4">
                    <div class="ph-label" style="text-transform:uppercase;letter-spacing:.08em;font-size:10.5px">Less</div>
                    <table class="ph-table"><tbody>
                        <?php foreach ($ded as [$l, $v]): ?><tr><td style="padding-left:0"><?php echo $e($l); ?></td><td class="num"><?php echo number_format($v, 2); ?></td></tr><?php endforeach; ?>
                        <tr><td style="padding-left:0;font-weight:800">Total</td><td class="num" style="font-weight:800"><?php echo number_format($totalDed, 2); ?></td></tr>
                    </tbody></table>
                </div>
            </div>
            <div class="px-5 py-4 flex items-center justify-between" style="border-top:1px solid var(--border);background:rgba(5,150,105,.06)">
                <span class="text-[12px] font-bold" style="color:var(--text-muted);letter-spacing:.08em">NET PAYABLE</span>
                <span class="text-[22px] font-extrabold" style="color:var(--positive)"><?php echo $e(ksh($net)); ?></span>
            </div>
            <?php if (!empty($c['notes'])): ?><div class="px-5 py-3 text-[12px]" style="border-top:1px solid var(--border);color:#b45309"><?php echo $e($c['notes']); ?></div><?php endif; ?>
            <?php endif; ?>
        </div>

        <div class="space-y-5">
            <div class="ph-card">
                <div class="ph-card-h"><div class="ph-card-t">What was agreed</div></div>
                <dl class="ph-dlist">
                    <?php foreach ([
                        ['Leave days', rtrim(rtrim(number_format((float)$f['leave_days'], 1), '0'), '.') ?: '0'],
                        ['Notice in lieu', (rtrim(rtrim(number_format((float)$f['notice_days'], 1), '0'), '.') ?: '0') . ' days'],
                        ['Severance', (rtrim(rtrim(number_format((float)$f['severance_days'], 1), '0'), '.') ?: '0') . ' days / year'],
                        ['Gratuity', (rtrim(rtrim(number_format((float)$f['gratuity_days'], 1), '0'), '.') ?: '0') . ' days / year'],
                        ['Other dues', (float)$f['other_earnings'] > 0 ? ksh((float)$f['other_earnings']) : '—'],
                        ['Other recoveries', (float)$f['other_deductions'] > 0 ? ksh((float)$f['other_deductions']) : '—'],
                        ['Loans', (int)$f['recover_loans'] ? 'Recovered from dues' : 'Not recovered'],
                        ['Prepared', !empty($names[$f['created_by'] ?? '']) ? $names[$f['created_by']] : '—'],
                        ['Approved', $f['approved_at'] ? date('j M Y', strtotime($f['approved_at'])) . (!empty($names[$f['approved_by'] ?? '']) ? ' · ' . $names[$f['approved_by']] : '') : '—'],
                        ['Payment', $entry && $entry['period_status'] === 'Finalised' ? ($paid >= (float)$entry['net_pay'] - 0.009 ? 'Paid' : ksh((float)$entry['net_pay'] - $paid) . ' to pay') : 'After payroll approval'],
                    ] as [$k, $v]): ?>
                    <div><dt><?php echo $e($k); ?></dt><dd><?php echo $e($v); ?></dd></div>
                    <?php endforeach; ?>
                </dl>
                <?php if (!empty($f['notes'])): ?><div class="px-4 py-3 text-[12px]" style="color:var(--text-muted)"><?php echo nl2br($e($f['notes'])); ?></div><?php endif; ?>
            </div>
            <div class="ph-card p-4 text-[12px] space-y-2" style="color:var(--text-muted)">
                <div class="ph-card-t">How it is paid</div>
                <p>Approving marks <?php echo $e($f['full_name']); ?> as having left on the last day. When the <?php echo $e($payLabel); ?> payroll is generated it pays salary to that day plus these dues,
                   taxes them, recovers what is owed and puts it all on the payslip, P9 and statutory returns.</p>
                <p>Once that payroll is approved, pay the net amount from the payroll page like any other salary.</p>
            </div>
        </div>
    </div>
</div>

<?php if ($f['status'] === 'Draft' && $canEdit): ?>
<div id="editDuesModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:620px">
        <h3>Edit final dues</h3>
        <p>Changes are saved to the draft; the estimate updates straight away.</p>
        <form method="POST" action="actions/payroll_actions.php" class="space-y-4">
            <input type="hidden" name="action" value="save_final_dues">
            <input type="hidden" name="final_id" value="<?php echo $e($id); ?>">
            <input type="hidden" name="employee_id" value="<?php echo $e($f['employee_id']); ?>">
            <input type="hidden" name="_redirect" value="payroll_final_dues.php?id=<?php echo $e($id); ?>">
            <div class="ph-grid2">
                <div><label class="ph-label">Reason for leaving</label><select name="exit_reason" class="field-input"><?php foreach (FINAL_EXIT_REASONS as $r): ?><option <?php echo $r === $f['exit_reason'] ? 'selected' : ''; ?>><?php echo $e($r); ?></option><?php endforeach; ?></select></div>
                <div><label class="ph-label">Last day of work</label><input type="date" name="exit_date" class="field-input" value="<?php echo $e($f['exit_date']); ?>" required></div>
            </div>
            <div class="ph-grid2">
                <div><label class="ph-label">Pay with payroll for</label><select name="pay_month" class="field-input"><?php echo $fdMonths; ?></select></div>
                <div class="flex items-end"><label class="flex items-center gap-2 text-[12.5px] pb-2" style="color:var(--text)"><input type="checkbox" name="recover_loans" value="1" <?php echo (int)$f['recover_loans'] ? 'checked' : ''; ?>> Recover loans and advances</label></div>
            </div>
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                <div><label class="ph-label">Leave days due</label><input type="number" step="0.5" min="0" name="leave_days" class="field-input" value="<?php echo $e((float)$f['leave_days']); ?>"></div>
                <div><label class="ph-label">Notice in lieu (days)</label><input type="number" step="0.5" min="0" name="notice_days" class="field-input" value="<?php echo $e((float)$f['notice_days']); ?>"></div>
                <div><label class="ph-label">Severance days / year</label><input type="number" step="0.5" min="0" name="severance_days" class="field-input" value="<?php echo $e((float)$f['severance_days']); ?>"></div>
                <div><label class="ph-label">Gratuity days / year</label><input type="number" step="0.5" min="0" name="gratuity_days" class="field-input" value="<?php echo $e((float)$f['gratuity_days']); ?>"></div>
            </div>
            <div class="ph-grid2">
                <div><label class="ph-label">Other dues (KSh)</label><input type="number" step="0.01" min="0" name="other_earnings" class="field-input" value="<?php echo $e((float)$f['other_earnings']); ?>"><input name="other_earnings_note" class="field-input mt-2" maxlength="255" value="<?php echo $e($f['other_earnings_note']); ?>" placeholder="What for"></div>
                <div><label class="ph-label">Other recoveries (KSh)</label><input type="number" step="0.01" min="0" name="other_deductions" class="field-input" value="<?php echo $e((float)$f['other_deductions']); ?>"><input name="other_deductions_note" class="field-input mt-2" maxlength="255" value="<?php echo $e($f['other_deductions_note']); ?>" placeholder="What for"></div>
            </div>
            <div><label class="ph-label">Notes</label><textarea name="notes" rows="2" class="field-input"><?php echo $e($f['notes']); ?></textarea></div>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('editDuesModal')">Cancel</button>
                <button class="btn-primary">Save draft</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
