<?php
/**
 * Payroll hub — Statutory deductions and the returns they produce. For a
 * payroll period: what is owed to each authority, when, the schedule to
 * file or upload, and a record of what has been paid.
 */

$runPeriods = array_values(array_filter($periods, fn($p) => (int)$p['entry_count'] > 0));
$sel = null;
$want = (string)($_GET['period_id'] ?? '');
foreach ($runPeriods as $p) if ($p['id'] === $want) $sel = $p;
$sel ??= $runPeriods[0] ?? null;

$position = $sel ? statutoryPosition($pdo, $sel) : [];
$totals   = $sel ? periodTotals($pdo, $sel['id']) : null;
$selLabel = $sel ? periodLabel((int)$sel['period_year'], (int)$sel['period_month']) : '';

$returns = [
    'PAYE' => ['paye', 'PAYE schedule (P10)',                 'Per-employee pay, deductions, reliefs and tax — the figures entered on the iTax P10 return.'],
    'NSSF' => ['nssf', 'NSSF contribution schedule',          'Member numbers, pensionable pay, Tier I and Tier II for employee and employer.'],
    'SHIF' => ['shif', 'SHIF contribution schedule',          'SHA numbers, ID numbers and the 2.75% contribution for the employer portal.'],
    'AHL'  => ['ahl',  'Housing Levy schedule',               'Gross pay and the 1.5% + 1.5% levy per employee, for the AHL return on iTax.'],
    'NITA' => ['nita', 'NITA levy schedule',                  'Employees on payroll at KSh 50 each.'],
    'HELB' => ['helb', 'HELB deductions schedule',            'Loan repayments deducted for HELB.'],
];
$tone = ['Paid' => 'chip-green', 'Due' => 'chip-orange', 'Overdue' => 'chip-red', 'Nil' => 'chip-slate'];
$accent = ['PAYE' => '#dc2626', 'NSSF' => '#ea580c', 'SHIF' => '#7c3aed', 'AHL' => '#2563eb', 'NITA' => '#0d9488', 'HELB' => '#64748b'];
?>

<?php if (!$sel): ?>
<div class="ph-card"><div class="ph-empty"><b>No payroll has been generated yet</b>Statutory amounts, due dates and returns appear here once a payroll is generated.</div></div>
<?php else: ?>
<div class="space-y-5">
    <div class="ph-card">
        <div class="ph-card-h flex-wrap">
            <div>
                <div class="ph-card-t">Statutory remittances — <?php echo $e($selLabel); ?></div>
                <div class="ph-card-s">
                    <?php echo $sel['status'] === 'Finalised' ? 'Finalised payroll — returns are final.' : 'Payroll not finalised yet — figures may still change.'; ?>
                    Each return downloads as an Excel schedule.
                </div>
            </div>
            <form method="GET" action="payroll.php">
                <input type="hidden" name="tab" value="statutory">
                <select name="period_id" class="field-input" style="width:auto" onchange="this.form.submit()" aria-label="Payroll period">
                    <?php foreach ($runPeriods as $p): ?>
                    <option value="<?php echo $e($p['id']); ?>" <?php echo $p['id'] === $sel['id'] ? 'selected' : ''; ?>>
                        <?php echo $e(periodLabel((int)$p['period_year'], (int)$p['period_month'])); ?> · <?php echo $e($p['status']); ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </form>
        </div>

        <div class="p-4 grid grid-cols-1 md:grid-cols-2 xl:grid-cols-3 gap-4">
            <?php foreach ($position as $key => $s):
                [$type, $title, $about] = $returns[$key];
                $rem = $s['remittance'];
            ?>
            <div class="rounded-xl p-4 flex flex-col gap-3" style="border:1px solid var(--border);background:var(--surface-sunk);border-top:3px solid <?php echo $accent[$key]; ?>">
                <div class="flex items-start justify-between gap-2">
                    <div>
                        <div class="text-[15px] font-extrabold" style="color:var(--text)"><?php echo $e($s['label']); ?></div>
                        <div class="text-[11px]" style="color:var(--text-subtle)"><?php echo $e($s['body']); ?></div>
                    </div>
                    <span class="ph-chip <?php echo $tone[$s['status']]; ?>"><?php echo $e($s['status']); ?></span>
                </div>
                <div>
                    <div class="text-[22px] font-extrabold tabular" style="color:var(--text)"><?php echo $e(ksh($s['amount'])); ?></div>
                    <div class="text-[11.5px]" style="color:var(--text-muted)">
                        <?php if ($rem): ?>
                        Paid <?php echo $e(date('d M Y', strtotime($rem['paid_on']))); ?>
                        <?php if (!empty($rem['reference'])): ?> · Ref <b><?php echo $e($rem['reference']); ?></b><?php endif; ?>
                        <?php if (abs((float)$rem['amount'] - $s['amount']) > 0.009): ?>
                        <span style="color:#dc2626"> · paid <?php echo number_format((float)$rem['amount'], 2); ?></span>
                        <?php endif; ?>
                        <?php elseif ($s['status'] === 'Nil'): ?>
                        Nothing to remit this month
                        <?php else: ?>
                        Due <?php echo $e(date('l d M Y', strtotime($s['due_date']))); ?>
                        <?php if ($key === 'AHL'): ?> (9th working day)<?php endif; ?>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="text-[11.5px]" style="color:var(--text-subtle)"><?php echo $e($about); ?></div>
                <div class="flex flex-wrap gap-2 mt-auto">
                    <a href="payroll_exports.php?period_id=<?php echo $e($sel['id']); ?>&type=<?php echo $type; ?>" class="ph-mini">
                        <svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4M7 10l5 5 5-5M12 15V3"/></svg>
                        <?php echo $e($title); ?>
                    </a>
                    <?php if ($canEdit && $s['status'] !== 'Nil'): ?>
                        <?php if ($rem): ?>
                        <form method="POST" action="actions/payroll_actions.php" onsubmit="return confirm('Remove the payment record for <?php echo $e($s['label']); ?>?')">
                            <input type="hidden" name="action" value="clear_remittance">
                            <input type="hidden" name="period_id" value="<?php echo $e($sel['id']); ?>">
                            <input type="hidden" name="authority" value="<?php echo $key; ?>">
                            <input type="hidden" name="_redirect" value="payroll.php?tab=statutory&period_id=<?php echo $e($sel['id']); ?>">
                            <button class="ph-mini no">Undo</button>
                        </form>
                        <?php else: ?>
                        <button class="ph-mini ok" onclick='openRemit(<?php echo json_encode(["period" => $sel["id"], "key" => $key, "label" => $s["label"], "amount" => $s["amount"]], JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>Mark as paid</button>
                        <?php endif; ?>
                    <?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="grid grid-cols-1 xl:grid-cols-3 gap-5">
        <div class="xl:col-span-2 ph-card">
            <div class="ph-card-h"><div><div class="ph-card-t">Payroll by-products — <?php echo $e($selLabel); ?></div><div class="ph-card-s">Everything the month's payroll produces, ready to file, pay and keep</div></div></div>
            <div class="p-4 grid grid-cols-1 sm:grid-cols-2 gap-3">
                <?php foreach ([
                    ['payroll_exports.php?period_id=' . $sel['id'] . '&type=register', 'Payroll register', 'Every employee, every earning and deduction, with totals', 'Excel'],
                    ['payroll_exports.php?period_id=' . $sel['id'] . '&type=bank',     'Net pay schedule', 'Bank and M-Pesa details with the amount to pay each person', 'Excel'],
                    ['payslip.php?period_id=' . $sel['id'] . '&format=pdf',            'All payslips',     'One PDF with a payslip for every employee', 'PDF'],
                    ['payroll_exports.php?period_id=' . $sel['id'] . '&type=summary',  'Remittance summary', 'Cover sheet of what is owed to whom and by when, to sign off', 'PDF'],
                    ['p9.php?year=' . (int)$sel['period_year'],                         'P9 tax cards',     'Annual P9A for each employee, for ' . (int)$sel['period_year'], 'Print'],
                    ['payroll_period.php?id=' . $sel['id'],                             'Open the payroll', 'Review entries, adjust and finalise', 'Page'],
                ] as [$href, $title, $about, $fmt]): ?>
                <a href="<?php echo $e($href); ?>" class="flex items-start gap-3 p-3 rounded-xl transition-colors" style="border:1px solid var(--border)">
                    <span class="shrink-0 inline-flex items-center justify-center rounded-lg text-[10px] font-extrabold" style="width:42px;height:42px;background:var(--surface-hover);color:var(--text)"><?php echo $e($fmt); ?></span>
                    <span>
                        <span class="block text-[13px] font-bold" style="color:var(--text)"><?php echo $e($title); ?></span>
                        <span class="block text-[11.5px]" style="color:var(--text-subtle)"><?php echo $e($about); ?></span>
                    </span>
                </a>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="ph-card">
            <div class="ph-card-h"><div><div class="ph-card-t">Rates used</div><div class="ph-card-s"><?php echo $e($selLabel); ?></div></div></div>
            <div class="p-4 space-y-2">
                <?php foreach (payrollRulesSummary((int)$sel['period_year'], (int)$sel['period_month']) as [$k, $v]): ?>
                <div class="flex gap-3 text-[12px]">
                    <span class="font-bold shrink-0" style="color:var(--text);width:88px"><?php echo $e($k); ?></span>
                    <span style="color:var(--text-muted)"><?php echo $e($v); ?></span>
                </div>
                <?php endforeach; ?>
                <div class="pt-3 mt-2 grid grid-cols-2 gap-2 text-[12px]" style="border-top:1px dashed var(--border)">
                    <span style="color:var(--text-muted)">Employees</span><b class="text-right"><?php echo (int)$totals['employees']; ?></b>
                    <span style="color:var(--text-muted)">Gross pay</span><b class="text-right"><?php echo number_format($totals['gross_pay'], 2); ?></b>
                    <span style="color:var(--text-muted)">Taxable pay</span><b class="text-right"><?php echo number_format($totals['taxable_pay'], 2); ?></b>
                    <span style="color:var(--text-muted)">Employer cost</span><b class="text-right"><?php echo number_format($totals['employer_cost'], 2); ?></b>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endif; ?>
