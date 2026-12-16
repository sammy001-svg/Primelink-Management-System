<?php
/** Payroll hub — Overview tab. Expects the variables payroll.php sets up. */

$attention = [];
if ($awaitingApproval)   $attention[] = [$awaitingApproval . ' payroll' . ($awaitingApproval > 1 ? 's' : '') . ' awaiting approval', 'payroll.php?tab=overview', 'blue'];
if ($unpaidRuns)         $attention[] = [$unpaidRuns . ' approved payroll' . ($unpaidRuns > 1 ? 's' : '') . ' with net pay still to pay', 'payroll.php?tab=payments', 'red'];
if ($draftExits)         $attention[] = [$draftExits . ' final dues settlement' . ($draftExits > 1 ? 's' : '') . ' in draft', 'payroll.php?tab=exits', 'orange'];
if ($pendingAdvances)    $attention[] = [$pendingAdvances . ' salary advance' . ($pendingAdvances > 1 ? 's' : '') . ' awaiting approval', 'payroll.php?tab=advances', 'orange'];
if ($pendingLoans)       $attention[] = [$pendingLoans . ' loan' . ($pendingLoans > 1 ? 's' : '') . ' awaiting approval', 'payroll.php?tab=loans', 'orange'];
if ($pendingCommissions) $attention[] = [$pendingCommissions . ' commission' . ($pendingCommissions > 1 ? 's' : '') . ' to approve before the next payroll', 'payroll.php?tab=commissions', 'orange'];
if ($overdueRemits)      $attention[] = [$overdueRemits . ' statutory remittance' . ($overdueRemits > 1 ? 's' : '') . ' overdue — penalties accrue', 'payroll.php?tab=statutory', 'red'];
if ($draftAppraisals)    $attention[] = [$draftAppraisals . ' performance review' . ($draftAppraisals > 1 ? 's' : '') . ' still in draft', 'payroll.php?tab=performance', 'blue'];
$thisMonthLeave = leaveInMonth($pdo, $curYear, $curMonth);
$unpaidNow      = array_filter($thisMonthLeave, fn($l) => !$l['is_paid']);
if ($unpaidNow) $attention[] = [count($unpaidNow) . ' unpaid leave ' . (count($unpaidNow) > 1 ? 'periods' : 'period') . ' this month — deducted automatically', 'payroll.php?tab=leave', 'purple'];

$hasThisMonth = false;
foreach ($periods as $p) if ((int)$p['period_year'] === $curYear && (int)$p['period_month'] === $curMonth) $hasThisMonth = true;
?>

<div class="grid grid-cols-1 xl:grid-cols-3 gap-5">

    <!-- Payroll periods -->
    <div class="xl:col-span-2 ph-card overflow-hidden">
        <div class="ph-card-h">
            <div>
                <div class="ph-card-t">Payroll runs</div>
                <div class="ph-card-s">Generate, check, finalise — then payslips and statutory returns are ready</div>
            </div>
            <?php if ($canCreate && !$hasThisMonth): ?>
            <button class="btn-primary" onclick="openModal('createPeriodModal')">Start <?php echo $e(periodLabel($curYear, $curMonth)); ?></button>
            <?php endif; ?>
        </div>
        <?php if (!$periods): ?>
        <div class="ph-empty">
            <b>No payroll has been run yet</b>
            Start a period for the month; generating it pulls in salaries, allowances, approved commissions,
            unpaid leave and loan and advance instalments, and works out PAYE, NSSF, SHIF and the Housing Levy.
        </div>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="ph-table">
                <thead>
                    <tr><th>Month</th><th>Status</th><th class="num">Staff</th><th class="num">Gross</th><th class="num">PAYE</th><th class="num">Net pay</th><th>Staff paid</th><th>Remitted</th><th></th></tr>
                </thead>
                <tbody>
                    <?php foreach ($periods as $p):
                        $chip = match ($p['status']) { 'Finalised' => 'chip-green', 'Processing' => 'chip-orange', 'Submitted' => 'chip-blue', default => 'chip-slate' };
                        $word = ['Draft' => 'Not generated', 'Processing' => 'Being prepared', 'Submitted' => 'Awaiting approval', 'Finalised' => 'Approved'][$p['status']] ?? $p['status'];
                        $ps   = $p['status'] === 'Finalised' && (int)$p['entry_count'] > 0 ? periodPaymentSummary($pdo, $p['id']) : null;
                        $done = 0; $owed = 0;
                        if ((int)$p['entry_count'] > 0) {
                            foreach (statutoryPosition($pdo, $p) as $s) {
                                if ($s['status'] === 'Nil') continue;
                                $owed++;
                                if ($s['status'] === 'Paid') $done++;
                            }
                        }
                    ?>
                    <tr>
                        <td><b><?php echo $e(periodLabel((int)$p['period_year'], (int)$p['period_month'])); ?></b></td>
                        <td><span class="ph-chip <?php echo $chip; ?>"><?php echo $e($word); ?></span></td>
                        <td class="num"><?php echo (int)$p['entry_count']; ?></td>
                        <td class="num"><?php echo number_format((float)$p['total_gross'], 0); ?></td>
                        <td class="num"><?php echo number_format((float)$p['total_paye'], 0); ?></td>
                        <td class="num" style="font-weight:700;color:var(--positive)"><?php echo number_format((float)$p['total_net'], 0); ?></td>
                        <td>
                            <?php if (!$ps): ?><span style="color:var(--text-subtle);font-size:11px">—</span>
                            <?php else: ?>
                            <span class="ph-chip <?php echo ['Paid' => 'chip-green', 'Part paid' => 'chip-orange', 'Unpaid' => 'chip-red'][$ps['status']] ?? 'chip-slate'; ?>"><?php echo $e($ps['status']); ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($owed): ?>
                            <div class="flex items-center gap-2">
                                <div class="ph-bar" style="width:70px"><i style="width:<?php echo round($done / $owed * 100); ?>%"></i></div>
                                <span style="font-size:11px;color:var(--text-subtle)"><?php echo $done; ?>/<?php echo $owed; ?></span>
                            </div>
                            <?php else: ?><span style="color:var(--text-subtle);font-size:11px">—</span><?php endif; ?>
                        </td>
                        <td class="num"><a href="payroll_period.php?id=<?php echo $e($p['id']); ?>" class="ph-mini">Open →</a></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>

    <!-- Right column -->
    <div class="space-y-5">

        <!-- Statutory calendar -->
        <div class="ph-card">
            <div class="ph-card-h">
                <div>
                    <div class="ph-card-t">Statutory calendar</div>
                    <div class="ph-card-s"><?php echo $latest ? $e(periodLabel((int)$latest['period_year'], (int)$latest['period_month'])) . ' payroll' : 'No payroll run yet'; ?></div>
                </div>
                <a href="payroll.php?tab=statutory" class="ph-mini">Returns →</a>
            </div>
            <div class="p-4 space-y-2">
                <?php if (!$latestStat): ?>
                <p class="text-xs" style="color:var(--text-muted)">Amounts and due dates appear once a payroll has been generated.</p>
                <?php endif; ?>
                <?php foreach ($latestStat as $s):
                    $chip = ['Paid' => 'chip-green', 'Due' => 'chip-orange', 'Overdue' => 'chip-red', 'Nil' => 'chip-slate'][$s['status']];
                ?>
                <div class="flex items-center justify-between gap-3 py-1.5" style="border-bottom:1px dashed var(--border)">
                    <div>
                        <div class="text-[13px] font-semibold" style="color:var(--text)"><?php echo $e($s['label']); ?></div>
                        <div class="text-[11px]" style="color:var(--text-subtle)">
                            <?php echo $s['status'] === 'Paid'
                                ? 'Paid ' . $e(date('d M', strtotime($s['remittance']['paid_on'])))
                                : 'Due ' . $e(date('D d M', strtotime($s['due_date']))); ?>
                        </div>
                    </div>
                    <div class="text-right">
                        <div class="text-[13px] font-bold tabular" style="color:var(--text)"><?php echo number_format($s['amount'], 2); ?></div>
                        <span class="ph-chip <?php echo $chip; ?>"><?php echo $e($s['status']); ?></span>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Needs attention -->
        <div class="ph-card">
            <div class="ph-card-h"><div class="ph-card-t">Needs attention</div></div>
            <div class="p-4 space-y-2">
                <?php if (!$attention): ?>
                <p class="text-xs" style="color:var(--text-muted)">Nothing waiting. Approvals, overdue remittances and draft reviews show here.</p>
                <?php endif; ?>
                <?php foreach ($attention as [$text, $href, $tone]): ?>
                <a href="<?php echo $e($href); ?>" class="flex items-center justify-between gap-2 p-2.5 rounded-lg transition-colors" style="background:var(--surface-sunk)">
                    <span class="ph-chip chip-<?php echo $tone; ?>" style="border:0;background:transparent;padding:0"></span>
                    <span class="flex-1 text-[12.5px]" style="color:var(--text)"><?php echo $e($text); ?></span>
                    <span style="color:var(--text-subtle)">→</span>
                </a>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- Rates in force -->
        <div class="ph-card">
            <div class="ph-card-h">
                <div>
                    <div class="ph-card-t">Rates in force</div>
                    <div class="ph-card-s"><?php echo $e(periodLabel($curYear, $curMonth)); ?> · applied automatically by pay month</div>
                </div>
            </div>
            <div class="p-4 space-y-2">
                <?php foreach (payrollRulesSummary($curYear, $curMonth) as [$k, $v]): ?>
                <div class="flex gap-3 text-[12px]">
                    <span class="font-bold shrink-0" style="color:var(--text);width:88px"><?php echo $e($k); ?></span>
                    <span style="color:var(--text-muted)"><?php echo $e($v); ?></span>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
    </div>
</div>
