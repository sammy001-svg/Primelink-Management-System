<?php
/**
 * Payroll hub — Commissions and bonuses. Approved lines for a month are added
 * to that month's gross pay (and taxed) when the payroll is generated.
 */

$cMonth = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['month'] ?? '')) ? (string)$_GET['month'] : sprintf('%04d-%02d', $curYear, $curMonth);
[$cy, $cm] = array_map('intval', explode('-', $cMonth));
$lines    = staffCommissions($pdo, $cy, $cm);
$pending  = array_filter($lines, fn($l) => $l['status'] === 'Pending');
$approved = array_filter($lines, fn($l) => $l['status'] === 'Approved');

$ytd = 0.0;
try {
    $st = $pdo->prepare("SELECT COALESCE(SUM(c.amount), 0) FROM staff_commissions c
                         JOIN payroll_periods pp ON pp.period_year = c.period_year AND pp.period_month = c.period_month
                         WHERE c.status = 'Approved' AND pp.status = 'Finalised' AND c.period_year = ?");
    $st->execute([$cy]);
    $ytd = (float)$st->fetchColumn();
} catch (PDOException $ex) {}

// Who earned most this month
$byEmp = [];
foreach ($approved as $l) $byEmp[$l['full_name']] = ($byEmp[$l['full_name']] ?? 0) + (float)$l['amount'];
arsort($byEmp);
$top = array_slice($byEmp, 0, 1, true);

$monthOptions = [];
for ($i = -1; $i <= 12; $i++) {
    $t = strtotime(sprintf('%04d-%02d-01', $curYear, $curMonth) . " -{$i} months");
    $monthOptions[date('Y-m', $t)] = date('F Y', $t);
}
?>

<div class="space-y-5">
    <div class="ph-tiles">
        <div class="ph-tile" style="--tone:#16a34a">
            <div class="ph-tile-l">Approved for <?php echo $e(periodLabel($cy, $cm)); ?></div>
            <div class="ph-tile-v"><?php echo $e(ksh(array_sum(array_column($approved, 'amount')), 0)); ?></div>
            <div class="ph-tile-s"><?php echo count($approved); ?> line<?php echo count($approved) === 1 ? '' : 's'; ?> · paid with that payroll</div>
        </div>
        <div class="ph-tile" style="--tone:#d97706">
            <div class="ph-tile-l">Awaiting approval</div>
            <div class="ph-tile-v"><?php echo $e(ksh(array_sum(array_column($pending, 'amount')), 0)); ?></div>
            <div class="ph-tile-s"><?php echo count($pending); ?> line<?php echo count($pending) === 1 ? '' : 's'; ?> — not paid until approved</div>
        </div>
        <div class="ph-tile" style="--tone:#2563eb">
            <div class="ph-tile-l">Paid in <?php echo $cy; ?></div>
            <div class="ph-tile-v"><?php echo $e(ksh($ytd, 0)); ?></div>
            <div class="ph-tile-s">through finalised payrolls</div>
        </div>
        <div class="ph-tile" style="--tone:#7c3aed">
            <div class="ph-tile-l">Top earner this month</div>
            <div class="ph-tile-v" style="font-size:16px"><?php echo $top ? $e(array_key_first($top)) : '—'; ?></div>
            <div class="ph-tile-s"><?php echo $top ? $e(ksh(reset($top), 0)) : 'no approved commission yet'; ?></div>
        </div>
    </div>

    <div class="ph-card overflow-hidden">
        <div class="ph-card-h flex-wrap">
            <div>
                <div class="ph-card-t">Commissions &amp; bonuses</div>
                <div class="ph-card-s">Letting and collection commissions, sales, referrals and bonuses — taxable pay, shown on the payslip</div>
            </div>
            <div class="flex flex-wrap items-center gap-2">
                <form method="GET" action="payroll.php">
                    <input type="hidden" name="tab" value="commissions">
                    <select name="month" class="field-input" style="width:auto" onchange="this.form.submit()" aria-label="Month">
                        <?php foreach ($monthOptions as $k => $l): ?>
                        <option value="<?php echo $k; ?>" <?php echo $k === $cMonth ? 'selected' : ''; ?>><?php echo $e($l); ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
                <?php if ($canEdit && $pending): ?>
                <form method="POST" action="actions/payroll_actions.php" onsubmit="return confirm('Approve all <?php echo count($pending); ?> pending lines for <?php echo $e(periodLabel($cy, $cm)); ?>?')">
                    <input type="hidden" name="action" value="approve_all_commissions">
                    <input type="hidden" name="period" value="<?php echo $e($cMonth); ?>">
                    <input type="hidden" name="_redirect" value="payroll.php?tab=commissions&month=<?php echo $e($cMonth); ?>">
                    <button class="btn-ghost">Approve all pending</button>
                </form>
                <?php endif; ?>
                <?php if ($canCreate): ?>
                <button class="btn-primary" onclick="openCommission('<?php echo $e($cMonth); ?>')">Record commission</button>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!$lines): ?>
        <div class="ph-empty">
            <b>No commissions for <?php echo $e(periodLabel($cy, $cm)); ?></b>
            Record what each person earned — as an amount, or as a rate on a basis such as rent collected or a letting fee.
        </div>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="ph-table">
                <thead>
                    <tr><th>Employee</th><th>Type</th><th>Details</th><th class="num">Basis</th><th class="num">Rate</th><th class="num">Amount</th><th>Status</th><th></th></tr>
                </thead>
                <tbody>
                    <?php foreach ($lines as $l):
                        $status = $l['paid'] ? 'Paid' : $l['status'];
                        $chip   = ['Paid' => 'chip-blue', 'Approved' => 'chip-green', 'Pending' => 'chip-orange', 'Rejected' => 'chip-slate'][$status] ?? 'chip-slate';
                    ?>
                    <tr>
                        <td class="ph-who"><b><?php echo $e($l['full_name']); ?></b><span><?php echo $e($l['staff_no'] ?? ''); ?></span></td>
                        <td><?php echo $e($l['commission_type']); ?></td>
                        <td style="max-width:260px">
                            <?php echo $e($l['description'] ?: '—'); ?>
                            <?php if (!empty($l['reference'])): ?><div style="font-size:11px;color:var(--text-subtle)">Ref <?php echo $e($l['reference']); ?></div><?php endif; ?>
                        </td>
                        <td class="num"><?php echo $l['basis_amount'] !== null ? number_format((float)$l['basis_amount'], 2) : '—'; ?></td>
                        <td class="num"><?php echo $l['rate'] !== null ? $e(payrollPct((float)$l['rate'])) : '—'; ?></td>
                        <td class="num" style="font-weight:700"><?php echo number_format((float)$l['amount'], 2); ?></td>
                        <td>
                            <span class="ph-chip <?php echo $chip; ?>"><?php echo $e($status); ?></span>
                            <?php if (!empty($l['approved_by']) && $l['status'] !== 'Pending'): ?><div style="font-size:10.5px;color:var(--text-subtle);margin-top:2px">by <?php echo $e($l['approved_by']); ?></div><?php endif; ?>
                        </td>
                        <td>
                            <?php if ($canEdit && !$l['paid']): ?>
                            <div class="flex gap-1 justify-end">
                                <?php if ($l['status'] === 'Pending'): ?>
                                <?php foreach ([['approve_commission', 'Approve', 'ok'], ['reject_commission', 'Reject', 'no']] as [$a, $lbl, $cls]): ?>
                                <form method="POST" action="actions/payroll_actions.php">
                                    <input type="hidden" name="action" value="<?php echo $a; ?>">
                                    <input type="hidden" name="commission_id" value="<?php echo $e($l['id']); ?>">
                                    <input type="hidden" name="_redirect" value="payroll.php?tab=commissions&month=<?php echo $e($cMonth); ?>">
                                    <button class="ph-mini <?php echo $cls; ?>"><?php echo $lbl; ?></button>
                                </form>
                                <?php endforeach; ?>
                                <?php endif; ?>
                                <form method="POST" action="actions/payroll_actions.php" onsubmit="return confirm('Remove this commission line?')">
                                    <input type="hidden" name="action" value="delete_commission">
                                    <input type="hidden" name="commission_id" value="<?php echo $e($l['id']); ?>">
                                    <input type="hidden" name="_redirect" value="payroll.php?tab=commissions&month=<?php echo $e($cMonth); ?>">
                                    <button class="ph-mini" aria-label="Remove">✕</button>
                                </form>
                            </div>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>
