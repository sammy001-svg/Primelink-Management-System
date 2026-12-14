<?php
/**
 * Payroll hub — Leave and its effect on pay. Applications and approvals stay
 * in Leave Management; this shows who is away, which leave is unpaid (and so
 * comes off pay), and everyone's balances.
 */

$lYear   = (int)($_GET['year'] ?? $curYear);
$lMonth  = (int)($_GET['m'] ?? $curMonth);
if ($lMonth < 1 || $lMonth > 12) $lMonth = $curMonth;
$away    = leaveInMonth($pdo, $lYear, $lMonth);
$matrix  = leaveMatrix($pdo, $lYear);
$wd      = workingDaysInMonth($lYear, $lMonth);
$salary  = array_column($employees, 'salary', 'id');

$unpaidDays = 0;
$unpaidCost = 0.0;
foreach ($away as $a) {
    if ($a['is_paid']) continue;
    $unpaidDays += $a['days_in_month'];
    $unpaidCost += (float)($salary[$a['employee_id']] ?? 0) * $a['days_in_month'] / $wd;
}
$onLeaveToday = array_filter($away, fn($a) => $a['start_date'] <= date('Y-m-d') && $a['end_date'] >= date('Y-m-d'));

$toneHex = ['green' => '#16a34a', 'orange' => '#d97706', 'pink' => '#db2777', 'blue' => '#2563eb', 'purple' => '#7c3aed',
            'indigo' => '#4f46e5', 'slate' => '#64748b', 'red' => '#dc2626', 'yellow' => '#ca8a04', 'teal' => '#0d9488'];
?>

<div class="space-y-5">
    <div class="ph-tiles">
        <div class="ph-tile" style="--tone:#2563eb">
            <div class="ph-tile-l">Away today</div>
            <div class="ph-tile-v"><?php echo count($onLeaveToday); ?></div>
            <div class="ph-tile-s">on approved leave</div>
        </div>
        <div class="ph-tile" style="--tone:#16a34a">
            <div class="ph-tile-l">Leave in <?php echo $e(periodLabel($lYear, $lMonth)); ?></div>
            <div class="ph-tile-v"><?php echo array_sum(array_column($away, 'days_in_month')); ?> days</div>
            <div class="ph-tile-s"><?php echo count($away); ?> approved application<?php echo count($away) === 1 ? '' : 's'; ?></div>
        </div>
        <div class="ph-tile" style="--tone:#7c3aed">
            <div class="ph-tile-l">Unpaid days</div>
            <div class="ph-tile-v"><?php echo $unpaidDays; ?></div>
            <div class="ph-tile-s">deducted from basic pay</div>
        </div>
        <div class="ph-tile" style="--tone:#dc2626">
            <div class="ph-tile-l">Payroll effect</div>
            <div class="ph-tile-v"><?php echo $e(ksh($unpaidCost, 0)); ?></div>
            <div class="ph-tile-s">basic × days ÷ <?php echo $wd; ?> working days</div>
        </div>
    </div>

    <div class="grid grid-cols-1 xl:grid-cols-3 gap-5">
        <div class="xl:col-span-2 ph-card overflow-hidden">
            <div class="ph-card-h flex-wrap">
                <div>
                    <div class="ph-card-t">Away in <?php echo $e(periodLabel($lYear, $lMonth)); ?></div>
                    <div class="ph-card-s">Approved leave only. Unpaid leave is deducted automatically when the payroll is generated.</div>
                </div>
                <div class="flex items-center gap-2">
                    <form method="GET" action="payroll.php" class="flex gap-2">
                        <input type="hidden" name="tab" value="leave">
                        <select name="m" class="field-input" style="width:auto" onchange="this.form.submit()" aria-label="Month">
                            <?php for ($m = 1; $m <= 12; $m++): ?>
                            <option value="<?php echo $m; ?>" <?php echo $m === $lMonth ? 'selected' : ''; ?>><?php echo monthName($m); ?></option>
                            <?php endfor; ?>
                        </select>
                        <select name="year" class="field-input" style="width:auto" onchange="this.form.submit()" aria-label="Year">
                            <?php for ($y = $curYear + 1; $y >= $curYear - 3; $y--): ?>
                            <option value="<?php echo $y; ?>" <?php echo $y === $lYear ? 'selected' : ''; ?>><?php echo $y; ?></option>
                            <?php endfor; ?>
                        </select>
                    </form>
                    <a href="leave.php" class="btn-ghost">Leave management →</a>
                </div>
            </div>
            <?php if (!$away): ?>
            <div class="ph-empty"><b>Nobody is on approved leave this month</b>Applications are made and approved in Leave Management.</div>
            <?php else: ?>
            <div class="overflow-x-auto">
                <table class="ph-table">
                    <thead><tr><th>Employee</th><th>Leave</th><th>Dates</th><th class="num">Days this month</th><th>Pay</th><th class="num">Deduction</th></tr></thead>
                    <tbody>
                        <?php foreach ($away as $a):
                            $ded = $a['is_paid'] ? 0.0 : (float)($salary[$a['employee_id']] ?? 0) * $a['days_in_month'] / $wd;
                            $hex = $toneHex[$a['color'] ?? 'slate'] ?? '#64748b';
                        ?>
                        <tr>
                            <td class="ph-who"><b><?php echo $e($a['full_name']); ?></b><span><?php echo $e($a['staff_no'] ?? ''); ?></span></td>
                            <td><span class="inline-flex items-center gap-2"><span style="width:8px;height:8px;border-radius:50%;background:<?php echo $hex; ?>"></span><?php echo $e($a['leave_type']); ?></span></td>
                            <td style="white-space:nowrap"><?php echo $e(date('d M', strtotime($a['start_date']))); ?> – <?php echo $e(date('d M Y', strtotime($a['end_date']))); ?></td>
                            <td class="num"><?php echo (int)$a['days_in_month']; ?></td>
                            <td><span class="ph-chip <?php echo $a['is_paid'] ? 'chip-green' : 'chip-red'; ?>"><?php echo $a['is_paid'] ? 'Paid' : 'Unpaid'; ?></span></td>
                            <td class="num"><?php echo $ded > 0 ? number_format($ded, 2) : '—'; ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <div class="ph-card">
            <div class="ph-card-h"><div><div class="ph-card-t">Statutory minimums</div><div class="ph-card-s">Employment Act, 2007</div></div></div>
            <div class="p-4 space-y-3 text-[12.5px]" style="color:var(--text-muted)">
                <div><b style="color:var(--text)">Annual leave</b> — at least 21 working days with full pay after 12 months' service.</div>
                <div><b style="color:var(--text)">Sick leave</b> — 7 days on full pay, then 7 days on half pay, a year, with a medical certificate.</div>
                <div><b style="color:var(--text)">Maternity leave</b> — 3 months on full pay.</div>
                <div><b style="color:var(--text)">Paternity leave</b> — 2 weeks on full pay.</div>
                <div class="pt-2" style="border-top:1px dashed var(--border)">Entitlements per leave type are set in Leave Management. Mark a type as unpaid there and it is deducted from pay here.</div>
            </div>
        </div>
    </div>

    <!-- Balances -->
    <div class="ph-card overflow-hidden">
        <div class="ph-card-h">
            <div>
                <div class="ph-card-t">Leave balances — <?php echo $lYear; ?></div>
                <div class="ph-card-s">Days left of each entitlement. Shown on every payslip as well.</div>
            </div>
        </div>
        <?php if (!$matrix['types'] || !$matrix['employees']): ?>
        <div class="ph-empty"><b>No leave set up yet</b>Leave types and balances are created in Leave Management.</div>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="ph-table">
                <thead>
                    <tr>
                        <th>Employee</th>
                        <?php foreach ($matrix['types'] as $t): ?>
                        <th class="num"><?php echo $e($t['name']); ?><?php if (!(int)$t['is_paid']): ?> <span style="color:#dc2626">(unpaid)</span><?php endif; ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($matrix['employees'] as $emp): ?>
                    <tr>
                        <td class="ph-who"><b><?php echo $e($emp['full_name']); ?></b><span><?php echo $e($emp['department'] ?? ''); ?></span></td>
                        <?php foreach ($matrix['types'] as $t):
                            $b     = $matrix['balances'][$emp['id']][$t['id']] ?? null;
                            $ent   = $b ? (int)$b['entitlement'] : (int)$t['days_per_year'];
                            $used  = $b ? (int)$b['used'] : 0;
                            $left  = max(0, $ent - $used);
                            $hex   = $toneHex[$t['color'] ?? 'slate'] ?? '#64748b';
                        ?>
                        <td class="num">
                            <?php if ($ent <= 0 && $used <= 0): ?>
                            <span style="color:var(--text-subtle)">—</span>
                            <?php else: ?>
                            <div style="font-weight:700"><?php echo $left; ?><span style="color:var(--text-subtle);font-weight:500"> / <?php echo $ent; ?></span></div>
                            <div class="ph-bar" style="min-width:56px;margin-left:auto;margin-top:3px">
                                <i style="width:<?php echo $ent > 0 ? round($left / $ent * 100) : 0; ?>%;background:<?php echo $hex; ?>"></i>
                            </div>
                            <?php endif; ?>
                        </td>
                        <?php endforeach; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>
