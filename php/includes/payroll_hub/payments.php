<?php
/**
 * Payroll hub — Payments: net pay paid and still owed for each approved
 * payroll, and every payment batch with the account it was paid from.
 * Expects payroll.php's variables.
 */

$pmRuns = [];
$pmOwed = 0.0; $pmPaidYear = 0.0;
foreach ($periods as $p) {
    if ($p['status'] !== 'Finalised' || (int)$p['entry_count'] === 0) continue;
    $sum = periodPaymentSummary($pdo, $p['id']);
    $pmRuns[] = $p + ['pay' => $sum];
    $pmOwed += $sum['unpaid'];
    if ((int)$p['period_year'] === $curYear) $pmPaidYear += $sum['paid'];
}
$pmBatches = salaryBatches($pdo, null, 25);
$pmUsers   = payrollUserNames($pdo, array_column($pmBatches, 'recorded_by'));
$pmWaiting = array_filter($periods, fn($p) => in_array($p['status'], ['Processing', 'Submitted'], true) && (int)$p['entry_count'] > 0);
$pmChip    = ['Paid' => 'chip-green', 'Part paid' => 'chip-orange', 'Unpaid' => 'chip-red', 'Nil' => 'chip-slate'];
?>

<div class="space-y-5">
    <div class="ph-tiles">
        <div class="ph-tile" style="--tone:#dc2626"><div class="ph-tile-l">Net pay still owed</div><div class="ph-tile-v"><?php echo $e(ksh($pmOwed, 0)); ?></div><div class="ph-tile-s">on approved payrolls</div></div>
        <div class="ph-tile" style="--tone:#16a34a"><div class="ph-tile-l">Paid to staff in <?php echo $curYear; ?></div><div class="ph-tile-v"><?php echo $e(ksh($pmPaidYear, 0)); ?></div><div class="ph-tile-s">net pay recorded</div></div>
        <div class="ph-tile" style="--tone:#2563eb"><div class="ph-tile-l">Awaiting approval</div><div class="ph-tile-v"><?php echo count($pmWaiting); ?></div><div class="ph-tile-s">payrolls not yet payable</div></div>
        <div class="ph-tile" style="--tone:#7c3aed"><div class="ph-tile-l">Payment batches</div><div class="ph-tile-v"><?php echo count($pmBatches); ?></div><div class="ph-tile-s">most recent shown</div></div>
    </div>

    <div class="ph-card overflow-hidden">
        <div class="ph-card-h">
            <div>
                <div class="ph-card-t">Net pay by payroll</div>
                <div class="ph-card-s">Open a payroll to pay staff, download the bank or M-Pesa file and print the payment instruction.</div>
            </div>
        </div>
        <?php if (!$pmRuns): ?>
        <div class="ph-empty"><b>Nothing to pay yet</b>Staff can be paid once a payroll is approved.</div>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="ph-table">
                <thead><tr><th>Payroll</th><th class="num">Staff</th><th class="num">Net pay</th><th class="num">Paid</th><th class="num">Still owed</th><th>Progress</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($pmRuns as $p): $s = $p['pay']; ?>
                <tr>
                    <td><b><?php echo $e(periodLabel((int)$p['period_year'], (int)$p['period_month'])); ?></b></td>
                    <td class="num"><?php echo $s['paid_staff']; ?>/<?php echo $s['staff']; ?></td>
                    <td class="num"><?php echo number_format($s['net'], 2); ?></td>
                    <td class="num"><?php echo number_format($s['paid'], 2); ?></td>
                    <td class="num" style="font-weight:700;<?php echo $s['unpaid'] > 0.009 ? 'color:#b91c1c' : ''; ?>"><?php echo number_format($s['unpaid'], 2); ?></td>
                    <td><div class="ph-bar" style="width:90px"><i style="width:<?php echo $s['net'] > 0 ? min(100, round($s['paid'] / $s['net'] * 100)) : 100; ?>%"></i></div></td>
                    <td><span class="ph-chip <?php echo $pmChip[$s['status']] ?? 'chip-slate'; ?>"><?php echo $e($s['status']); ?></span></td>
                    <td class="num"><a class="ph-mini <?php echo $s['status'] !== 'Paid' ? 'ok' : ''; ?>" href="payroll_period.php?id=<?php echo $e($p['id']); ?>"><?php echo $s['status'] !== 'Paid' ? 'Pay staff →' : 'Open →'; ?></a></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>

    <div class="ph-card overflow-hidden">
        <div class="ph-card-h">
            <div>
                <div class="ph-card-t">Payment batches</div>
                <div class="ph-card-s">Each batch is one line in the cash book of the account it was paid from, ready for the bank reconciliation.</div>
            </div>
            <a href="reconciliations.php" class="btn-ghost">Reconciliations →</a>
        </div>
        <?php if (!$pmBatches): ?>
        <div class="ph-empty"><b>No payments recorded</b>Use “Pay staff” on an approved payroll.</div>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="ph-table">
                <thead><tr><th>Paid</th><th>Payroll</th><th>Method</th><th>Paid from</th><th>Reference</th><th class="num">Staff</th><th class="num">Amount</th><th>Recorded by</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($pmBatches as $b): ?>
                <tr>
                    <td style="white-space:nowrap"><?php echo $e(date('j M Y', strtotime($b['paid_on']))); ?></td>
                    <td><a href="payroll_period.php?id=<?php echo $e($b['period_id']); ?>" style="font-weight:600;color:var(--text)"><?php echo $e(periodLabel((int)$b['period_year'], (int)$b['period_month'])); ?></a></td>
                    <td><?php echo $e($b['method']); ?></td>
                    <td><?php echo $b['account_name'] ? $e($b['account_name']) : '<span style="color:#b45309">Not recorded</span>'; ?></td>
                    <td><?php echo $e($b['reference'] ?: '—'); ?></td>
                    <td class="num"><?php echo (int)$b['staff']; ?></td>
                    <td class="num" style="font-weight:700"><?php echo number_format((float)$b['amount'], 2); ?></td>
                    <td style="color:var(--text-muted)"><?php echo $e($pmUsers[$b['recorded_by'] ?? ''] ?? '—'); ?></td>
                    <td class="num"><?php echo salaryBatchCleared($pdo, $b['batch_id']) ? '<span class="ph-chip chip-green">Reconciled</span>' : ''; ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>
