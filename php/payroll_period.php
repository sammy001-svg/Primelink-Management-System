<?php
/**
 * One payroll run — Primelink Management System
 *
 *   Generate → review the checks → submit → approve → pay staff → remit
 *
 * Generating brings in salaries (part months pro rata), recurring and one-off
 * pay items, approved commissions, unpaid leave, loan and advance instalments
 * and final dues. Approving locks it, issues payslips and returns and posts
 * the payroll journal. Paying records net pay by bank, M-Pesa, cash or cheque
 * from one of the company's accounts.
 */

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'staff']);
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/payroll_extras.php';
ensurePayrollExtras($pdo);
ensureGlSchema($pdo);

$periodId = trim($_GET['id'] ?? '');
if (!$periodId) { header('Location: payroll.php'); exit(); }

$st = $pdo->prepare("SELECT * FROM payroll_periods WHERE id = ?");
$st->execute([$periodId]);
$period = $st->fetch();
if (!$period) { header('Location: payroll.php?error=' . urlencode('Payroll period not found.')); exit(); }

$Y          = (int)$period['period_year'];
$M          = (int)$period['period_month'];
$label      = periodLabel($Y, $M);
$status     = (string)$period['status'];
$canEdit    = payrollCan($pdo, 'edit');
$canApprove = payrollCan($pdo, 'approve');
$isFinal    = $status === 'Finalised';
$isOpen     = in_array($status, ['Draft', 'Processing'], true);
$e          = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$ym         = sprintf('%04d-%02d', $Y, $M);

$entries = $pdo->prepare("
    SELECT pe.*, e.full_name, e.staff_no, e.role AS role_title, e.department,
           tp.kra_pin, tp.nssf_number, tp.shif_number
    FROM payroll_entries pe
    JOIN employees e ON e.id = pe.employee_id
    LEFT JOIN employee_tax_profile tp ON tp.employee_id = pe.employee_id
    WHERE pe.period_id = ?
    ORDER BY e.full_name
");
$entries->execute([$periodId]);
$entries = $entries->fetchAll();

$t        = periodTotals($pdo, $periodId);
$position = $entries ? statutoryPosition($pdo, $period) : [];
$checks   = ($entries && !$isFinal) ? payrollChecks($pdo, $period, $entries) : null;
$paidBy   = $isFinal ? periodPaidByEntry($pdo, $periodId) : [];
$paySum   = $isFinal ? periodPaymentSummary($pdo, $periodId) : null;
$batches  = $isFinal ? salaryBatches($pdo, $periodId) : [];
$payHow   = $entries ? employeePayDetails($pdo, array_column($entries, 'employee_id')) : [];
$glPost   = payrollGlPosting($pdo, 'payroll', $periodId);
$names    = payrollUserNames($pdo, [$period['created_by'] ?? null, $period['generated_by'] ?? null, $period['submitted_by'] ?? null, $period['approved_by'] ?? null]);
$items    = [];
if ($entries) {
    $q = $pdo->prepare("SELECT entry_id, kind, taxable, name, amount FROM payroll_entry_items WHERE period_id = ?");
    $q->execute([$periodId]);
    foreach ($q->fetchAll() as $i) $items[$i['entry_id']][] = $i;
}

// What generating will bring in
$preview = null;
if ($isOpen) {
    $preview = [
        'commissions' => array_sum(approvedCommissions($pdo, $Y, $M)),
        'pendingComm' => 0,
        'unpaid'      => array_sum(unpaidLeaveDays($pdo, $Y, $M)),
        'recoveries'  => 0.0,
        'variations'  => monthVariations($pdo, $Y, $M),
        'recurring'   => count(employeeRecurringItems($pdo, null, $Y, $M)),
        'finals'      => count(finalDuesForMonth($pdo, $Y, $M)),
    ];
    foreach (dueRecoveries($pdo, $periodId, $Y, $M) as $r) $preview['recoveries'] += $r['loan'] + $r['advance'];
    try {
        $pc = $pdo->prepare("SELECT COUNT(*) FROM staff_commissions WHERE status = 'Pending' AND period_year = ? AND period_month = ?");
        $pc->execute([$Y, $M]);
        $preview['pendingComm'] = (int)$pc->fetchColumn();
    } catch (PDOException $ex) {}
}

$remitDone = $position && !array_filter($position, fn($s) => in_array($s['status'], ['Due', 'Overdue'], true));
$steps = [
    ['Generate', !empty($entries)],
    ['Approve',  $isFinal],
    ['Pay staff', $paySum && $paySum['status'] === 'Paid'],
    ['Remit',    $isFinal && $remitDone],
];
$nowStep = count($steps);
foreach ($steps as $i => [, $done]) { if (!$done) { $nowStep = $i; break; } }

$statusChip = ['Draft' => 'chip-slate', 'Processing' => 'chip-orange', 'Submitted' => 'chip-blue', 'Finalised' => 'chip-green'][$status] ?? 'chip-slate';
$statusWord = ['Draft' => 'Not generated', 'Processing' => 'Being prepared', 'Submitted' => 'Awaiting approval', 'Finalised' => 'Approved'][$status] ?? $status;

$employees = $pdo->query("SELECT id, full_name, staff_no, salary FROM employees WHERE status IN ('Active', 'On Leave') ORDER BY full_name")->fetchAll();

$pageTitle = "Payroll — {$label}";
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/sidebar.php';
include __DIR__ . '/includes/payroll_hub/styles.php';
?>

<div class="space-y-5 animate-in">

    <!-- ── Header ─────────────────────────────────────────────────── -->
    <div class="ph-head">
        <div class="flex flex-col lg:flex-row lg:items-end justify-between gap-4 relative" style="z-index:1">
            <div>
                <a href="payroll.php" class="back">← Payroll &amp; People</a>
                <h1><?php echo $e($label); ?> payroll</h1>
                <div class="meta">
                    <span class="ph-chip <?php echo $statusChip; ?>" style="background:rgba(255,255,255,.08)"><?php echo $e($statusWord); ?></span>
                    <?php if ($entries): ?> · <b><?php echo count($entries); ?></b> staff<?php endif; ?>
                    · pay date <b><?php echo $e(date('j M Y', strtotime($period['pay_date'] ?: date('Y-m-t', mktime(0, 0, 0, $M, 1, $Y))))); ?></b>
                    <?php if (!empty($period['notes'])): ?> · <?php echo $e($period['notes']); ?><?php endif; ?>
                </div>
            </div>
            <div class="ph-actions">
                <?php if ($canEdit && $isOpen): ?>
                <form method="POST" action="actions/payroll_actions.php"
                      data-confirm="<?php echo $entries ? 'Every entry is worked out again and hand adjustments are replaced.' : 'Works out pay for everyone on the payroll this month.'; ?>"
                      data-confirm-title="<?php echo $entries ? 'Re-generate payroll?' : 'Generate payroll?'; ?>" data-confirm-ok="<?php echo $entries ? 'Re-generate' : 'Generate'; ?>" data-confirm-tone="primary">
                    <input type="hidden" name="action" value="generate_payroll">
                    <input type="hidden" name="period_id" value="<?php echo $e($periodId); ?>">
                    <button class="ph-act <?php echo $entries ? '' : 'primary'; ?>"><?php echo $entries ? '↺ Re-generate' : 'Generate payroll'; ?></button>
                </form>
                <button type="button" class="ph-act" onclick="openVariation('', '<?php echo $ym; ?>')">+ Overtime, bonus…</button>
                <?php endif; ?>

                <?php if ($status === 'Processing' && $entries && $canEdit): ?>
                <form method="POST" action="actions/payroll_actions.php" data-confirm="It is locked until it is approved or sent back." data-confirm-title="Submit <?php echo $e($label); ?> for approval?" data-confirm-ok="Submit" data-confirm-tone="primary">
                    <input type="hidden" name="action" value="submit_period">
                    <input type="hidden" name="period_id" value="<?php echo $e($periodId); ?>">
                    <button class="ph-act <?php echo $canApprove ? '' : 'primary'; ?>">Submit for approval</button>
                </form>
                <?php endif; ?>

                <?php if (in_array($status, ['Processing', 'Submitted'], true) && $entries && $canApprove): ?>
                <form method="POST" action="actions/payroll_actions.php"
                      data-confirm="It is locked, payslips and returns are issued, loan instalments count as repaid and the payroll journal is posted."
                      data-confirm-title="Approve <?php echo $e($label); ?> payroll?" data-confirm-ok="Approve" data-confirm-tone="primary">
                    <input type="hidden" name="action" value="approve_period">
                    <input type="hidden" name="period_id" value="<?php echo $e($periodId); ?>">
                    <button class="ph-act primary" <?php echo $checks && $checks['errors'] ? 'disabled title="Fix the problems flagged in red first" style="opacity:.55;cursor:not-allowed"' : ''; ?>>✓ Approve payroll</button>
                </form>
                <?php if ($status === 'Submitted'): ?>
                <button type="button" class="ph-act warn" onclick="openModal('returnModal')">Send back</button>
                <?php endif; ?>
                <?php endif; ?>

                <?php if ($isFinal && $canEdit && $paySum && $paySum['status'] !== 'Paid' && $paySum['status'] !== 'Nil'): ?>
                <button type="button" class="ph-act primary" onclick="openModal('payStaffModal')">Pay staff</button>
                <?php endif; ?>
                <?php if ($isFinal && $canApprove && (!$paySum || $paySum['paid'] <= 0)): ?>
                <form method="POST" action="actions/payroll_actions.php" data-confirm="Its ledger journal is reversed and it must be approved again." data-confirm-title="Reopen this approved payroll?" data-confirm-ok="Reopen">
                    <input type="hidden" name="action" value="reopen_period">
                    <input type="hidden" name="period_id" value="<?php echo $e($periodId); ?>">
                    <button class="ph-act">Reopen</button>
                </form>
                <?php endif; ?>
                <?php if ($isOpen && $canEdit): ?>
                <form method="POST" action="actions/payroll_actions.php" data-confirm="The payroll and all its entries are deleted." data-confirm-title="Delete this payroll?" data-confirm-ok="Delete">
                    <input type="hidden" name="action" value="delete_period">
                    <input type="hidden" name="period_id" value="<?php echo $e($periodId); ?>">
                    <button class="ph-act warn">Delete</button>
                </form>
                <?php endif; ?>
            </div>
        </div>
        <div class="ph-steps relative" style="z-index:1">
            <?php foreach ($steps as $i => [$name, $done]): ?>
            <span class="ph-step <?php echo $done ? 'done' : ($i === $nowStep ? 'now' : ''); ?>"><i><?php echo $done ? '✓' : $i + 1; ?></i><?php echo $name; ?></span>
            <?php endforeach; ?>
        </div>
    </div>

    <?php if ($status === 'Processing' && !empty($period['returned_note'])): ?>
    <div class="ph-flash bad">Sent back for changes: <?php echo $e($period['returned_note']); ?></div>
    <?php elseif ($status === 'Submitted'): ?>
    <div class="ph-flash" style="background:rgba(37,99,235,.08);color:#1d4ed8;border:1px solid rgba(37,99,235,.2)">
        Submitted <?php echo $period['submitted_at'] ? $e(date('j M, H:i', strtotime($period['submitted_at']))) : ''; ?>
        <?php if (!empty($names[$period['submitted_by'] ?? ''])): ?> by <?php echo $e($names[$period['submitted_by']]); ?><?php endif; ?>
        — locked until it is approved or sent back.
    </div>
    <?php endif; ?>

    <?php if ($preview): ?>
    <!-- What generating brings in -->
    <div class="ph-card p-4 flex flex-wrap gap-x-6 gap-y-2 text-[12.5px]" style="color:var(--text-muted)">
        <span><b style="color:var(--text)">Brought in when generated:</b></span>
        <span>Recurring items <b style="color:var(--text)"><?php echo (int)$preview['recurring']; ?></b></span>
        <span>One-off items <b style="color:var(--text)"><?php echo count($preview['variations']); ?></b>
            <?php if ($preview['variations']): ?>(<?php echo $e(ksh(array_sum(array_column($preview['variations'], 'amount')), 0)); ?>)<?php endif; ?></span>
        <span>Approved commission <b style="color:var(--text)"><?php echo $e(ksh($preview['commissions'], 0)); ?></b><?php if ($preview['pendingComm']): ?> · <a href="payroll.php?tab=commissions" style="color:#d97706;font-weight:600"><?php echo $preview['pendingComm']; ?> pending approval</a><?php endif; ?></span>
        <span>Loan &amp; advance instalments <b style="color:var(--text)"><?php echo $e(ksh($preview['recoveries'], 0)); ?></b></span>
        <span>Unpaid leave <b style="color:var(--text)"><?php echo (int)$preview['unpaid']; ?> day<?php echo (int)$preview['unpaid'] === 1 ? '' : 's'; ?></b></span>
        <?php if ($preview['finals']): ?><span>Final dues <b style="color:var(--text)"><?php echo (int)$preview['finals']; ?></b></span><?php endif; ?>
        <?php if ($entries): ?><span style="color:var(--text-subtle)">Re-generate after changes to include them.</span><?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if (!$entries): ?>
    <div class="ph-card ph-empty">
        <b>Not generated yet</b>
        Generating works out everyone's pay for <?php echo $e($label); ?> — salary (part months pro rata), allowances, overtime and other items,
        commission, unpaid leave, loans and final dues — with the statutory rates in force for the month.
    </div>
    <?php else: ?>

    <!-- ── Totals ─────────────────────────────────────────────────── -->
    <div class="ph-kpis">
        <?php foreach ([
            ['Gross pay',        ksh($t['gross_pay'], 0), $t['nontax_earnings'] > 0 ? '+ ' . ksh($t['nontax_earnings'], 0) . ' not taxable' : 'taxable cash pay'],
            ['PAYE',             ksh($t['paye'], 0), 'to KRA by the 9th'],
            ['Other statutory',  ksh($t['nssf_employee'] + $t['shif'] + $t['housing_levy'], 0), 'NSSF, SHIF, Housing Levy'],
            ['Other deductions', ksh($t['helb'] + $t['loan_deduction'] + $t['advance_deduction'] + $t['other_deductions'] + $t['pension_employee'] + $t['item_deductions'], 0), 'loans, pension, SACCO…'],
            ['Net pay',          ksh($t['net_pay'], 0), $paySum ? ($paySum['status'] === 'Paid' ? 'all paid' : ksh($paySum['unpaid'], 0) . ' to pay') : count($entries) . ' staff'],
            ['Cost to company',  ksh($t['employer_cost'], 0), 'with employer contributions'],
        ] as [$l, $v, $s]): ?>
        <div class="ph-kpi"><div class="ph-kpi-l"><?php echo $e($l); ?></div><div class="ph-kpi-v"><?php echo $e($v); ?></div><div class="ph-kpi-s"><?php echo $e($s); ?></div></div>
        <?php endforeach; ?>
    </div>

    <?php if ($checks): ?>
    <!-- ── Checks before approval ─────────────────────────────────── -->
    <div class="ph-card overflow-hidden">
        <div class="ph-card-h">
            <div>
                <div class="ph-card-t">Checks before approval</div>
                <div class="ph-card-s">Red stops approval; amber should be fixed for the returns; blue is worth a look.</div>
            </div>
            <div class="flex gap-1.5 flex-wrap">
                <span class="ph-chip <?php echo $checks['errors'] ? 'chip-red' : 'chip-green'; ?>"><?php echo $checks['errors']; ?> to fix</span>
                <span class="ph-chip <?php echo $checks['warnings'] ? 'chip-orange' : 'chip-slate'; ?>"><?php echo $checks['warnings']; ?> warnings</span>
                <span class="ph-chip chip-blue"><?php echo $checks['info']; ?> notes</span>
            </div>
        </div>
        <?php if (!$checks['items']): ?>
        <div class="p-4 text-[12.5px]" style="color:var(--positive)">Everything checks out.</div>
        <?php else: ?>
        <div style="max-height:260px;overflow:auto">
            <?php foreach ($checks['items'] as $c): ?>
            <div class="ph-check"><i class="lv <?php echo $c['level']; ?>"></i><div><b><?php echo $e($c['name']); ?></b> <span>— <?php echo $e($c['text']); ?></span></div></div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($paySum): ?>
    <!-- ── Paying staff ───────────────────────────────────────────── -->
    <div class="ph-card overflow-hidden">
        <div class="ph-card-h">
            <div>
                <div class="ph-card-t">Net pay to staff</div>
                <div class="ph-card-s"><?php echo $e(ksh($paySum['paid'])); ?> of <?php echo $e(ksh($paySum['net'])); ?> paid · <?php echo $paySum['paid_staff']; ?> of <?php echo $paySum['staff']; ?> staff</div>
            </div>
            <div class="flex gap-2 flex-wrap">
                <a class="btn-ghost" href="payroll_exports.php?period_id=<?php echo $e($periodId); ?>&type=eft">Bank transfer file</a>
                <a class="btn-ghost" href="payroll_exports.php?period_id=<?php echo $e($periodId); ?>&type=mpesa">M-Pesa bulk file</a>
                <a class="btn-ghost" href="payroll_exports.php?period_id=<?php echo $e($periodId); ?>&type=advice">Payment instruction</a>
                <?php if ($canEdit && !in_array($paySum['status'], ['Paid', 'Nil'], true)): ?><button type="button" class="btn-primary" onclick="openModal('payStaffModal')">Pay staff</button><?php endif; ?>
            </div>
        </div>
        <div class="px-5 py-4">
            <div class="ph-progress"><i style="width:<?php echo $paySum['net'] > 0 ? min(100, round($paySum['paid'] / $paySum['net'] * 100)) : 0; ?>%"></i></div>
        </div>
        <?php if ($batches): ?>
        <div class="overflow-x-auto" style="border-top:1px solid var(--border)">
            <table class="ph-table">
                <thead><tr><th>Paid</th><th>Method</th><th>From</th><th>Reference</th><th class="num">Staff</th><th class="num">Amount</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($batches as $b): ?>
                <tr>
                    <td><?php echo $e(date('j M Y', strtotime($b['paid_on']))); ?></td>
                    <td><?php echo $e($b['method']); ?></td>
                    <td><?php echo $e($b['account_name'] ?: '— not recorded'); ?></td>
                    <td><?php echo $e($b['reference'] ?: '—'); ?></td>
                    <td class="num"><?php echo (int)$b['staff']; ?></td>
                    <td class="num" style="font-weight:700"><?php echo number_format((float)$b['amount'], 2); ?></td>
                    <td class="num">
                        <?php if (salaryBatchCleared($pdo, $b['batch_id'])): ?><span class="ph-chip chip-green">Reconciled</span>
                        <?php elseif ($canEdit): ?>
                        <form method="POST" action="actions/payroll_actions.php" data-confirm="Its ledger journal is reversed." data-confirm-title="Undo this payment of <?php echo $e(ksh((float)$b['amount'])); ?>?" data-confirm-ok="Undo payment">
                            <input type="hidden" name="action" value="undo_salary_batch">
                            <input type="hidden" name="batch_id" value="<?php echo $e($b['batch_id']); ?>">
                            <input type="hidden" name="_redirect" value="payroll_period.php?id=<?php echo $e($periodId); ?>">
                            <button class="ph-mini no">Undo</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- ── Register ───────────────────────────────────────────────── -->
    <div class="ph-card overflow-hidden">
        <div class="ph-card-h">
            <div>
                <div class="ph-card-t">Payroll register</div>
                <div class="ph-card-s">Statutory figures on <?php echo $e($label); ?> rules · amounts in KSh</div>
            </div>
            <a href="payroll_exports.php?period_id=<?php echo $e($periodId); ?>&type=register" class="btn-ghost">Download Excel</a>
        </div>
        <div class="overflow-x-auto" style="max-height:70vh">
            <table class="ph-reg">
                <thead>
                    <tr>
                        <th>Employee</th><th>Basic</th><th>Allowances &amp; other</th><th>Gross</th>
                        <th>NSSF</th><th>SHIF</th><th>Housing</th><th>PAYE</th><th>Loans</th><th>Other ded.</th><th>Net pay</th>
                        <?php if ($isFinal): ?><th>Paid</th><?php endif; ?><th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($entries as $r):
                        $basicPaid = (float)$r['basic_salary'] - (float)$r['prorata_deduction'] - (float)$r['unpaid_leave_deduction'];
                        $allow = (float)$r['house_allowance'] + (float)$r['transport_allowance'] + (float)$r['medical_allowance'] + (float)$r['other_allowances']
                               + (float)$r['commission'] + (float)$r['extra_earnings'];
                        $recov = (float)$r['loan_deduction'] + (float)$r['advance_deduction'];
                        $other = (float)$r['helb'] + (float)$r['other_deductions'] + (float)$r['pension_employee'] + (float)$r['item_deductions'];
                        $flags = $checks['by_entry'][$r['id']] ?? [];
                        $paid  = $paidBy[$r['id']]['paid'] ?? 0.0;
                        $tip   = implode("\n", array_map(fn($i) => $i['name'] . ': ' . number_format((float)$i['amount'], 2), $items[$r['id']] ?? []));
                    ?>
                    <tr>
                        <td>
                            <a href="payroll_employee.php?id=<?php echo $e($r['employee_id']); ?>" style="font-weight:600;color:var(--text)"><?php echo $e($r['full_name']); ?></a>
                            <?php if (in_array('error', $flags, true)): ?><span class="ph-flag" style="background:rgba(220,38,38,.1);color:#b91c1c">check</span><?php endif; ?>
                            <?php if (($r['entry_type'] ?? '') === 'final'): ?><span class="ph-flag" style="background:rgba(37,99,235,.1);color:#1d4ed8">final dues</span><?php endif; ?>
                            <?php if ($r['employed_days'] !== null && (float)$r['employed_days'] < (float)$r['work_days']): ?><span class="ph-flag" style="background:rgba(124,58,237,.1);color:#7c3aed"><?php echo $e(rtrim(rtrim((string)$r['employed_days'], '0'), '.') ?: '0'); ?>/<?php echo (int)$r['work_days']; ?> days</span><?php endif; ?>
                            <?php if ((float)$r['unpaid_leave_days'] > 0): ?><span class="ph-flag" style="background:rgba(124,58,237,.1);color:#7c3aed"><?php echo $e(rtrim(rtrim((string)$r['unpaid_leave_days'], '0'), '.')); ?>d unpaid</span><?php endif; ?>
                            <?php if (!empty($r['notes'])): ?><span class="ph-flag" style="background:rgba(217,119,6,.1);color:#b45309" title="<?php echo $e($r['notes']); ?>">note</span><?php endif; ?>
                            <div style="font-size:10.5px;color:var(--text-subtle)"><?php echo $e(trim(($r['role_title'] ?? '') . ' · ' . ($payHow[$r['employee_id']]['label'] ?? ''), ' ·')); ?></div>
                        </td>
                        <td><?php echo number_format($basicPaid, 0); ?><?php if ($basicPaid < (float)$r['basic_salary'] - 0.5): ?><div style="font-size:10.5px;color:var(--text-subtle)">of <?php echo number_format((float)$r['basic_salary'], 0); ?></div><?php endif; ?></td>
                        <td title="<?php echo $e($tip); ?>"><?php echo $allow > 0 ? number_format($allow, 0) : '—'; ?><?php if ((float)$r['nontax_earnings'] > 0): ?><div style="font-size:10.5px;color:var(--text-subtle)">+ <?php echo number_format((float)$r['nontax_earnings'], 0); ?> tax-free</div><?php endif; ?></td>
                        <td style="font-weight:700"><?php echo number_format((float)$r['gross_pay'], 0); ?></td>
                        <td class="ded"><?php echo number_format((float)$r['nssf_employee'], 0); ?></td>
                        <td class="ded"><?php echo number_format((float)$r['shif'], 0); ?></td>
                        <td class="ded"><?php echo number_format((float)$r['housing_levy'], 0); ?></td>
                        <td class="tax"><?php echo number_format((float)$r['paye'], 0); ?></td>
                        <td><?php echo $recov > 0 ? number_format($recov, 0) : '—'; ?></td>
                        <td title="<?php echo $e($tip); ?>"><?php echo $other > 0 ? number_format($other, 0) : '—'; ?></td>
                        <td class="net"><?php echo number_format((float)$r['net_pay'], 0); ?></td>
                        <?php if ($isFinal): $left = round((float)$r['net_pay'] - $paid, 2); ?>
                        <td>
                            <?php if ((float)$r['net_pay'] <= 0): ?><span style="color:var(--text-subtle)">—</span>
                            <?php elseif ($left <= 0.009): ?><span class="ph-pay" style="color:#15803d"><i></i>Paid</span>
                            <?php elseif ($paid > 0): ?><span class="ph-pay" style="color:#b45309"><i></i><?php echo number_format($left, 0); ?> left</span>
                            <?php else: ?><span class="ph-pay" style="color:var(--text-subtle)"><i></i>Unpaid</span><?php endif; ?>
                        </td>
                        <?php endif; ?>
                        <td>
                            <div class="flex gap-1 justify-end">
                                <a href="payslip.php?entry_id=<?php echo $e($r['id']); ?>" target="_blank" class="ph-mini">Payslip</a>
                                <?php if ($canEdit && $status === 'Processing'): ?>
                                <button type="button" class="ph-mini" onclick='openEditEntry(<?php echo json_encode($r, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP); ?>)'>Edit</button>
                                <?php endif; ?>
                                <?php if ($canEdit && $isFinal && (float)$r['net_pay'] - $paid > 0.009): ?>
                                <button type="button" class="ph-mini ok" onclick='openPayOne(<?php echo json_encode(["id" => $r["id"], "name" => $r["full_name"], "left" => round((float)$r["net_pay"] - $paid, 2), "method" => $payHow[$r["employee_id"]]["method"] ?? ""], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP); ?>)'>Pay</button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td>Totals · <?php echo count($entries); ?> staff</td>
                        <td><?php echo number_format($t['basic_salary'] - $t['prorata_deduction'] - $t['unpaid_leave_deduction'], 0); ?></td>
                        <td><?php echo number_format($t['house_allowance'] + $t['transport_allowance'] + $t['medical_allowance'] + $t['other_allowances'] + $t['commission'] + $t['extra_earnings'], 0); ?></td>
                        <td><?php echo number_format($t['gross_pay'], 0); ?></td>
                        <td class="ded"><?php echo number_format($t['nssf_employee'], 0); ?></td>
                        <td class="ded"><?php echo number_format($t['shif'], 0); ?></td>
                        <td class="ded"><?php echo number_format($t['housing_levy'], 0); ?></td>
                        <td class="tax"><?php echo number_format($t['paye'], 0); ?></td>
                        <td><?php echo number_format($t['loan_deduction'] + $t['advance_deduction'], 0); ?></td>
                        <td><?php echo number_format($t['helb'] + $t['other_deductions'] + $t['pension_employee'] + $t['item_deductions'], 0); ?></td>
                        <td class="net"><?php echo number_format($t['net_pay'], 0); ?></td>
                        <?php if ($isFinal): ?><td><?php echo $paySum ? $e($paySum['status']) : ''; ?></td><?php endif; ?>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

    <div class="grid grid-cols-1 xl:grid-cols-3 gap-5">
        <!-- Statutory -->
        <div class="xl:col-span-2 ph-card overflow-hidden">
            <div class="ph-card-h">
                <div class="ph-card-t">Statutory remittances</div>
                <a href="payroll.php?tab=statutory&period_id=<?php echo $e($periodId); ?>" class="btn-ghost">Returns &amp; payments →</a>
            </div>
            <div class="overflow-x-auto">
                <table class="ph-reg">
                    <thead><tr><th>Authority</th><th>Employee</th><th>Employer</th><th>To remit</th><th>Due</th><th>Status</th></tr></thead>
                    <tbody>
                        <?php
                        $split = [
                            'PAYE' => [$t['paye'], 0.0],
                            'NSSF' => [$t['nssf_employee'], $t['nssf_employer']],
                            'SHIF' => [$t['shif'], 0.0],
                            'AHL'  => [$t['housing_levy'], $t['housing_levy_employer']],
                            'NITA' => [0.0, $position['NITA']['amount'] ?? 0.0],
                            'HELB' => [$t['helb'], 0.0],
                        ];
                        foreach ($position as $key => $s):
                            $chip = ['Paid' => 'chip-green', 'Due' => 'chip-orange', 'Overdue' => 'chip-red', 'Nil' => 'chip-slate'][$s['status']];
                        ?>
                        <tr>
                            <td><b><?php echo $e($s['label']); ?></b><div style="font-size:10.5px;color:var(--text-subtle)"><?php echo $e($s['body']); ?></div></td>
                            <td><?php echo $split[$key][0] > 0 ? number_format($split[$key][0], 2) : '—'; ?></td>
                            <td><?php echo $split[$key][1] > 0 ? number_format($split[$key][1], 2) : '—'; ?></td>
                            <td style="font-weight:800"><?php echo number_format($s['amount'], 2); ?></td>
                            <td><?php echo $e(date('d M', strtotime($s['due_date']))); ?></td>
                            <td><span class="ph-chip <?php echo $chip; ?>"><?php echo $e($s['status']); ?></span></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="space-y-5">
            <!-- Downloads -->
            <div class="ph-card p-4 space-y-2.5">
                <div class="ph-card-t mb-1">Payslips &amp; returns</div>
                <?php foreach ([
                    ['payslip.php?period_id=' . $periodId . '&format=pdf',           'PDF',  'All payslips',         'One PDF, a page per employee'],
                    ['payroll_exports.php?period_id=' . $periodId . '&type=bank',    'XLSX', 'Net pay schedule',     'Bank and M-Pesa payment list'],
                    ['payroll_exports.php?period_id=' . $periodId . '&type=paye',    'XLSX', 'PAYE (P10) schedule',  'For the iTax return'],
                    ['payroll_exports.php?period_id=' . $periodId . '&type=nssf',    'XLSX', 'NSSF schedule',        'Tier I & II by member'],
                    ['payroll_exports.php?period_id=' . $periodId . '&type=shif',    'XLSX', 'SHIF schedule',        'For the SHA portal'],
                    ['payroll_exports.php?period_id=' . $periodId . '&type=ahl',     'XLSX', 'Housing Levy schedule', 'Employee + employer'],
                    ['payroll_exports.php?period_id=' . $periodId . '&type=summary', 'PDF',  'Remittance summary',   'Sign-off cover sheet'],
                    ['payroll.php?tab=reports&report=journal&period_id=' . $periodId, 'VIEW', 'Payroll journal',     'How it posts to the ledger'],
                ] as [$href, $fmt, $title, $about]): ?>
                <a href="<?php echo $e($href); ?>" class="ph-dl">
                    <span class="f"><?php echo $fmt; ?></span>
                    <span><span class="block text-[12.5px] font-bold" style="color:var(--text)"><?php echo $e($title); ?></span><span class="block text-[11px]" style="color:var(--text-subtle)"><?php echo $e($about); ?></span></span>
                </a>
                <?php endforeach; ?>
                <?php if (!$isFinal): ?><p class="text-[11px] pt-1" style="color:#b45309">Not approved — figures change if the payroll is re-generated.</p><?php endif; ?>
            </div>

            <!-- Approval & ledger -->
            <div class="ph-card">
                <div class="ph-card-h"><div class="ph-card-t">Approval &amp; ledger</div></div>
                <dl class="ph-dlist" style="grid-template-columns:1fr">
                    <?php foreach ([
                        ['Generated', $period['generated_at'] ? date('j M Y, H:i', strtotime($period['generated_at'])) . (!empty($names[$period['generated_by'] ?? '']) ? ' · ' . $names[$period['generated_by']] : '') : '—'],
                        ['Submitted', $period['submitted_at'] ? date('j M Y, H:i', strtotime($period['submitted_at'])) . (!empty($names[$period['submitted_by'] ?? '']) ? ' · ' . $names[$period['submitted_by']] : '') : '—'],
                        ['Approved',  $period['approved_at'] ? date('j M Y, H:i', strtotime($period['approved_at'])) . (!empty($names[$period['approved_by'] ?? '']) ? ' · ' . $names[$period['approved_by']] : '')
                                      : ($isFinal && $period['processed_at'] ? date('j M Y, H:i', strtotime($period['processed_at'])) . ' (finalised)' : '—')],
                    ] as [$k, $v]): ?>
                    <div><dt><?php echo $k; ?></dt><dd><?php echo $e($v); ?></dd></div>
                    <?php endforeach; ?>
                    <div>
                        <dt>General ledger</dt>
                        <dd>
                            <?php if ($glPost): ?>
                            Posted · <a href="journals.php" style="color:var(--accent)"><?php echo $e($glPost['reference'] ?? 'journal'); ?></a>
                            <?php elseif (!glEnabled($pdo)): ?>
                            Automatic posting is off
                            <?php elseif ($isFinal): ?>
                            Not posted
                            <?php if ($canApprove): ?>
                            <form method="POST" action="actions/payroll_actions.php" class="mt-2"
                                  data-confirm="Its salary payments and remittances are posted with it. Skip this if it was already journalled by hand." data-confirm-title="Post <?php echo $e($label); ?> payroll to the ledger?" data-confirm-ok="Post to ledger" data-confirm-tone="primary">
                                <input type="hidden" name="action" value="post_period_gl">
                                <input type="hidden" name="period_id" value="<?php echo $e($periodId); ?>">
                                <button class="ph-mini ok">Post to ledger</button>
                            </form>
                            <?php endif; ?>
                            <?php else: ?>
                            Posts when approved
                            <?php endif; ?>
                        </dd>
                    </div>
                </dl>
            </div>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php if ($canEdit && $status === 'Processing' && $entries): ?>
<!-- Adjust an entry -->
<div id="editEntryModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:620px">
        <h3 id="editEntryTitle">Adjust entry</h3>
        <p>Statutory deductions are recalculated on save. Pay items, loans, commission and unpaid leave come from their registers — change them there and re-generate.</p>
        <form method="POST" action="actions/payroll_actions.php" class="space-y-4">
            <input type="hidden" name="action" value="update_entry">
            <input type="hidden" name="period_id" value="<?php echo $e($periodId); ?>">
            <input type="hidden" name="entry_id" id="edit_entry_id">
            <div class="ph-label" style="text-transform:uppercase;letter-spacing:.08em;font-size:10.5px">Earnings for the full month</div>
            <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
                <?php foreach ([['basic_salary', 'Basic salary'], ['house_allowance', 'House'], ['transport_allowance', 'Transport'],
                                ['medical_allowance', 'Medical'], ['other_allowances', 'Other allowances']] as [$f, $l]): ?>
                <div><label class="ph-label"><?php echo $l; ?></label><input type="number" step="0.01" min="0" name="<?php echo $f; ?>" id="edit_<?php echo $f; ?>" class="field-input"></div>
                <?php endforeach; ?>
            </div>
            <div class="ph-label" style="text-transform:uppercase;letter-spacing:.08em;font-size:10.5px">Deductions &amp; reliefs</div>
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                <?php foreach ([['helb', 'HELB'], ['other_deductions', 'Other'], ['insurance_premiums', 'Insurance premium'], ['mortgage_interest', 'Mortgage interest']] as [$f, $l]): ?>
                <div><label class="ph-label"><?php echo $l; ?></label><input type="number" step="0.01" min="0" name="<?php echo $f; ?>" id="edit_<?php echo $f; ?>" class="field-input" value="0"></div>
                <?php endforeach; ?>
            </div>
            <div class="rounded-lg p-3 text-[12px]" style="background:var(--surface-sunk);color:var(--text-muted)" id="edit_fixed"></div>
            <div><label class="ph-label">Note</label><textarea name="notes" id="edit_notes" rows="2" class="field-input"></textarea></div>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('editEntryModal')">Cancel</button>
                <button class="btn-primary">Save &amp; recalculate</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($status === 'Submitted' && $canApprove): ?>
<div id="returnModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:460px">
        <h3>Send back for changes</h3>
        <p>The payroll is unlocked so it can be corrected and submitted again.</p>
        <form method="POST" action="actions/payroll_actions.php" class="space-y-4">
            <input type="hidden" name="action" value="return_period">
            <input type="hidden" name="period_id" value="<?php echo $e($periodId); ?>">
            <div><label class="ph-label">What needs changing</label><textarea name="note" rows="3" class="field-input" maxlength="255" required placeholder="e.g. Include J. Wanjiru's overtime for the 14th"></textarea></div>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('returnModal')">Cancel</button>
                <button class="btn-primary">Send back</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($isFinal && $canEdit && $paySum && !in_array($paySum['status'], ['Paid', 'Nil'], true)): ?>
<!-- Pay staff -->
<div id="payStaffModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:640px">
        <h3>Pay staff — <?php echo $e($label); ?></h3>
        <p>Records net pay as paid and posts it. Download the bank or M-Pesa file to make the payment itself.</p>
        <form method="POST" action="actions/payroll_actions.php" class="space-y-4">
            <input type="hidden" name="action" value="pay_salaries">
            <input type="hidden" name="period_id" value="<?php echo $e($periodId); ?>">
            <div class="ph-grid2">
                <div>
                    <label class="ph-label">Paid by</label>
                    <select name="method" class="field-input">
                        <option value="auto">Each employee's usual method</option>
                        <?php foreach (SALARY_PAY_METHODS as $m): ?><option><?php echo $e($m); ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div><label class="ph-label">Date paid</label><input type="date" name="paid_on" class="field-input" value="<?php echo date('Y-m-d'); ?>" required></div>
            </div>
            <div class="ph-grid2">
                <div><?php echo renderBankAccountSelect($pdo, ['label' => 'Paid from', 'label_class' => 'ph-label', 'class' => 'field-input', 'required' => false, 'id' => 'ps_account']); ?></div>
                <div><label class="ph-label">Reference</label><input name="reference" class="field-input" maxlength="100" placeholder="Bank batch or M-Pesa reference"></div>
            </div>
            <div>
                <div class="flex items-center justify-between mb-1.5">
                    <span class="ph-label" style="margin:0">Staff to pay</span>
                    <label class="text-[12px] flex items-center gap-2" style="color:var(--text-muted)"><input type="checkbox" checked onchange="document.querySelectorAll('.ps-pick').forEach(c => { c.checked = this.checked; }); psTotal()"> All</label>
                </div>
                <div class="ph-picklist">
                    <?php foreach ($entries as $r):
                        $left = round((float)$r['net_pay'] - ($paidBy[$r['id']]['paid'] ?? 0), 2);
                        if ($left <= 0.009) continue;
                        $how = $payHow[$r['employee_id']] ?? ['label' => 'No payment details', 'ready' => false]; ?>
                    <label>
                        <input type="checkbox" class="ps-pick" name="entry_ids[]" value="<?php echo $e($r['id']); ?>" data-amt="<?php echo $left; ?>" checked onchange="psTotal()">
                        <span><?php echo $e($r['full_name']); ?><small style="<?php echo $how['ready'] ? '' : 'color:#b45309'; ?>"><?php echo $e($how['label']); ?></small></span>
                        <span class="amt"><?php echo number_format($left, 2); ?></span>
                    </label>
                    <?php endforeach; ?>
                </div>
            </div>
            <div class="rounded-lg p-3 text-[12.5px] flex justify-between" style="background:var(--surface-sunk);color:var(--text-muted)">
                <span>To record as paid</span><b id="ps_total" style="color:var(--text)"></b>
            </div>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('payStaffModal')">Cancel</button>
                <button class="btn-primary">Record payment</button>
            </div>
        </form>
    </div>
</div>

<div id="payOneModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:460px">
        <h3 id="po_title">Record payment</h3>
        <p id="po_sub">Net pay still owed.</p>
        <form method="POST" action="actions/payroll_actions.php" class="space-y-4">
            <input type="hidden" name="action" value="record_salary_payment">
            <input type="hidden" name="period_id" value="<?php echo $e($periodId); ?>">
            <input type="hidden" name="entry_id" id="po_entry">
            <div class="ph-grid2">
                <div><label class="ph-label">Amount (KSh)</label><input type="number" step="0.01" min="0.01" name="amount" id="po_amount" class="field-input" required></div>
                <div><label class="ph-label">Date paid</label><input type="date" name="paid_on" class="field-input" value="<?php echo date('Y-m-d'); ?>"></div>
            </div>
            <div class="ph-grid2">
                <div><label class="ph-label">Paid by</label><select name="method" id="po_method" class="field-input"><?php foreach (SALARY_PAY_METHODS as $m): ?><option><?php echo $e($m); ?></option><?php endforeach; ?></select></div>
                <div><label class="ph-label">Reference</label><input name="reference" class="field-input" maxlength="100"></div>
            </div>
            <div><?php echo renderBankAccountSelect($pdo, ['label' => 'Paid from', 'label_class' => 'ph-label', 'class' => 'field-input', 'required' => false, 'id' => 'po_account']); ?></div>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('payOneModal')">Cancel</button>
                <button class="btn-primary">Record payment</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php
$imBack  = 'payroll_period.php?id=' . $periodId;
$imMonth = $ym;
if ($canEdit && $isOpen) include __DIR__ . '/includes/payroll_hub/item_modals.php';
?>

<script>
function openEditEntry(e) {
    document.getElementById('editEntryTitle').textContent = 'Adjust — ' + e.full_name;
    document.getElementById('edit_entry_id').value = e.id;
    var f = (Number(e.work_days) > 0 && e.employed_days !== null) ? Number(e.employed_days) / Number(e.work_days) : 1;
    ['house_allowance', 'transport_allowance', 'medical_allowance', 'other_allowances'].forEach(function (k) {
        document.getElementById('edit_' + k).value = f > 0 ? (Number(e[k]) / f).toFixed(2) : e[k];
    });
    ['basic_salary', 'helb', 'other_deductions'].forEach(function (k) { document.getElementById('edit_' + k).value = e[k]; });
    document.getElementById('edit_mortgage_interest').value = e.mortgage_deduction || 0;
    document.getElementById('edit_insurance_premiums').value = 0;
    document.getElementById('edit_notes').value = e.notes || '';
    var n = function (v) { return Number(v || 0).toLocaleString('en-KE', { minimumFractionDigits: 2 }); };
    document.getElementById('edit_fixed').innerHTML =
        'Kept from registers: pay items <b>' + n(Number(e.extra_earnings) + Number(e.nontax_earnings)) + '</b> earned · <b>' + n(Number(e.pension_employee) + Number(e.item_deductions)) +
        '</b> deducted · commission <b>' + n(e.commission) + '</b> · loans <b>' + n(Number(e.loan_deduction) + Number(e.advance_deduction)) +
        '</b> · unpaid leave <b>' + Number(e.unpaid_leave_days || 0) + ' days</b>' +
        (f < 1 ? ' · part month <b>' + Number(e.employed_days) + ' of ' + e.work_days + ' days</b>' : '');
    openModal('editEntryModal');
}
function psTotal() {
    var t = 0, n = 0;
    document.querySelectorAll('.ps-pick:checked').forEach(function (c) { t += parseFloat(c.getAttribute('data-amt')) || 0; n++; });
    var el = document.getElementById('ps_total');
    if (el) el.textContent = 'KSh ' + t.toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 }) + ' · ' + n + ' staff';
}
function openPayOne(r) {
    document.getElementById('po_title').textContent = 'Pay ' + r.name;
    document.getElementById('po_sub').textContent = 'KSh ' + Number(r.left).toLocaleString('en-KE', { minimumFractionDigits: 2 }) + ' still to pay.';
    document.getElementById('po_entry').value = r.id;
    document.getElementById('po_amount').value = r.left;
    document.getElementById('po_amount').max = r.left;
    if (r.method) document.getElementById('po_method').value = r.method;
    openModal('payOneModal');
}
psTotal();
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
