<?php
/**
 * Payroll hub — Final dues: settlements for staff who are leaving, from draft
 * to paid. Expects payroll.php's variables.
 */

$fdRows   = finalDuesList($pdo);
$fdOpen   = array_filter($fdRows, fn($r) => in_array($r['status'], ['Draft', 'Approved'], true) && $r['stage'][0] !== 'Paid');
$fdYear   = array_filter($fdRows, fn($r) => $r['status'] !== 'Cancelled' && (int)substr((string)$r['exit_date'], 0, 4) === $curYear);
$fdPaid   = 0.0;
foreach ($fdRows as $r) if ($r['stage'][0] === 'Paid') $fdPaid += (float)$r['net_pay'];
?>

<div class="space-y-5">
    <div class="ph-tiles">
        <div class="ph-tile" style="--tone:#d97706"><div class="ph-tile-l">In progress</div><div class="ph-tile-v"><?php echo count($fdOpen); ?></div><div class="ph-tile-s">drafts and settlements to pay</div></div>
        <div class="ph-tile" style="--tone:#2563eb"><div class="ph-tile-l">Leavers in <?php echo $curYear; ?></div><div class="ph-tile-v"><?php echo count($fdYear); ?></div><div class="ph-tile-s">with a settlement</div></div>
        <div class="ph-tile" style="--tone:#16a34a"><div class="ph-tile-l">Final dues paid</div><div class="ph-tile-v"><?php echo $e(ksh($fdPaid, 0)); ?></div><div class="ph-tile-s">net, all time</div></div>
        <div class="ph-tile" style="--tone:#7c3aed"><div class="ph-tile-l">Daily rate basis</div><div class="ph-tile-v"><?php echo $e(rtrim(rtrim(number_format(payrollRateBases($pdo)['days'], 1), '0'), '.')); ?> days</div><div class="ph-tile-s">monthly basic ÷ this</div></div>
    </div>

    <div class="ph-card overflow-hidden">
        <div class="ph-card-h">
            <div>
                <div class="ph-card-t">Final dues</div>
                <div class="ph-card-s">Salary to the last day, leave pay, notice pay, severance and gratuity, less loans still owed — paid through payroll so tax and statutory returns are right.</div>
            </div>
            <?php if ($canCreate): ?><button class="btn-primary" onclick="openFinalDues()">Start final dues</button><?php endif; ?>
        </div>
        <?php if (!$fdRows): ?>
        <div class="ph-empty"><b>No settlements yet</b>When someone leaves, start their final dues here. Approving marks them as having left, and the dues are paid with the month's payroll.</div>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="ph-table">
                <thead><tr><th>Employee</th><th>Last day</th><th>Reason</th><th>Paid with</th><th class="num">Net</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($fdRows as $r): [$stage, $tone] = $r['stage']; ?>
                <tr style="<?php echo $r['status'] === 'Cancelled' ? 'opacity:.55' : ''; ?>">
                    <td class="ph-who"><b><?php echo $e($r['full_name']); ?></b><span><?php echo $e(trim(($r['staff_no'] ?? '') . ' · ' . ($r['department'] ?? ''), ' ·')); ?></span></td>
                    <td style="white-space:nowrap"><?php echo $e(date('j M Y', strtotime($r['exit_date']))); ?></td>
                    <td><?php echo $e($r['exit_reason']); ?></td>
                    <td><?php echo $e(periodLabel((int)$r['pay_year'], (int)$r['pay_month'])); ?> payroll</td>
                    <td class="num" style="font-weight:700"><?php echo $r['entry_id'] ? number_format((float)$r['net_pay'], 2) : '<span style="color:var(--text-subtle);font-weight:400">when generated</span>'; ?></td>
                    <td><span class="ph-chip chip-<?php echo $tone; ?>"><?php echo $e($stage); ?></span></td>
                    <td class="num"><a class="ph-mini" href="payroll_final_dues.php?id=<?php echo $e($r['id']); ?>">Open →</a></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>
