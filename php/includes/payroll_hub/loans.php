<?php
/**
 * Payroll hub — Staff loans (and, through advances.php, salary advances).
 * One register: each payroll takes the instalment and the balance is what is
 * left after finalised payrolls and any repayments made by hand.
 */

$kind     = $kind ?? 'loan';
$isAdv    = $kind === 'advance';
$noun     = $isAdv ? 'advance' : 'loan';
$rows     = staffLoans($pdo, $kind);
$active   = array_filter($rows, fn($r) => $r['status'] === 'Active');
$pending  = array_filter($rows, fn($r) => $r['status'] === 'Pending');
$out      = array_sum(array_column($active, 'balance'));
$monthly  = 0.0;
foreach ($active as $r) $monthly += min((float)$r['installment'], (float)$r['balance']);
$repaidYr = 0.0;
try {
    $st = $pdo->prepare("SELECT COALESCE(SUM(p.amount), 0) FROM staff_loan_payments p
                         JOIN staff_loans l ON l.id = p.loan_id
                         LEFT JOIN payroll_periods pp ON pp.id = p.period_id
                         WHERE l.kind = ? AND YEAR(COALESCE(p.paid_on, p.created_at)) = ?
                           AND (p.period_id IS NULL OR pp.status = 'Finalised')");
    $st->execute([$kind, $curYear]);
    $repaidYr = (float)$st->fetchColumn();
} catch (PDOException $ex) {}

$statusChip = ['Active' => 'chip-green', 'Pending' => 'chip-orange', 'Suspended' => 'chip-purple',
               'Cleared' => 'chip-blue', 'Rejected' => 'chip-slate', 'Written Off' => 'chip-red'];
?>

<div class="space-y-5">
    <div class="ph-tiles">
        <div class="ph-tile" style="--tone:#16a34a">
            <div class="ph-tile-l">Outstanding</div>
            <div class="ph-tile-v"><?php echo $e(ksh($out, 0)); ?></div>
            <div class="ph-tile-s"><?php echo count($active); ?> active <?php echo $noun . (count($active) === 1 ? '' : 's'); ?></div>
        </div>
        <div class="ph-tile" style="--tone:#2563eb">
            <div class="ph-tile-l">Recovered each month</div>
            <div class="ph-tile-v"><?php echo $e(ksh($monthly, 0)); ?></div>
            <div class="ph-tile-s">through payroll</div>
        </div>
        <div class="ph-tile" style="--tone:#7c3aed">
            <div class="ph-tile-l">Repaid in <?php echo $curYear; ?></div>
            <div class="ph-tile-v"><?php echo $e(ksh($repaidYr, 0)); ?></div>
            <div class="ph-tile-s">finalised payrolls and cash</div>
        </div>
        <div class="ph-tile" style="--tone:#d97706">
            <div class="ph-tile-l">Awaiting approval</div>
            <div class="ph-tile-v"><?php echo count($pending); ?></div>
            <div class="ph-tile-s"><?php echo $e(ksh(array_sum(array_column($pending, 'principal')), 0)); ?> requested</div>
        </div>
    </div>

    <div class="ph-card overflow-hidden">
        <div class="ph-card-h">
            <div>
                <div class="ph-card-t"><?php echo $isAdv ? 'Salary advances' : 'Staff loans'; ?></div>
                <div class="ph-card-s">
                    <?php echo $isAdv
                        ? 'Advances on salary are recovered from the month chosen — in one go or over a few months, without interest.'
                        : 'Instalments come off pay automatically each payroll until the loan is cleared. Interest is a flat rate on the amount lent.'; ?>
                </div>
            </div>
            <?php if ($canCreate): ?>
            <button class="btn-primary" onclick="openLoanModal('<?php echo $kind; ?>')">New <?php echo $noun; ?></button>
            <?php endif; ?>
        </div>

        <?php if (!$rows): ?>
        <div class="ph-empty">
            <b>No <?php echo $noun; ?>s recorded</b>
            <?php echo $isAdv ? 'Record an advance when a staff member is paid early; approve it and it comes off the next payroll.'
                              : 'Record a loan with its amount, interest and number of instalments; payroll does the rest.'; ?>
        </div>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="ph-table">
                <thead>
                    <tr>
                        <th>Reference</th><th>Employee</th>
                        <?php if (!$isAdv): ?><th>Type</th><?php endif; ?>
                        <th class="num">Amount</th><th class="num">Repayable</th><th class="num">Monthly</th>
                        <th>From</th><th>Repaid</th><th class="num">Balance</th><th>Status</th><th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $r): ?>
                    <tr>
                        <td>
                            <b style="font-family:var(--font-mono);font-size:12px"><?php echo $e($r['reference'] ?: '—'); ?></b>
                            <?php if (!empty($r['purpose'])): ?><div style="font-size:11px;color:var(--text-subtle);max-width:180px" class="truncate" title="<?php echo $e($r['purpose']); ?>"><?php echo $e($r['purpose']); ?></div><?php endif; ?>
                        </td>
                        <td class="ph-who"><b><?php echo $e($r['full_name']); ?></b><span><?php echo $e(trim(($r['staff_no'] ?? '') . ' · ' . ($r['department'] ?? ''), ' ·')); ?></span></td>
                        <?php if (!$isAdv): ?>
                        <td><?php echo $e($r['loan_type']); ?><?php if ((float)$r['interest_rate'] > 0): ?><div style="font-size:11px;color:var(--text-subtle)"><?php echo $e(payrollPct((float)$r['interest_rate'])); ?> interest</div><?php endif; ?></td>
                        <?php endif; ?>
                        <td class="num"><?php echo number_format((float)$r['principal'], 2); ?>
                            <div style="font-size:11px;color:<?php echo !empty($r['disbursed_on']) ? 'var(--text-subtle)' : '#b45309'; ?>">
                                <?php echo !empty($r['disbursed_on']) ? 'paid out ' . $e(date('j M Y', strtotime($r['disbursed_on']))) : (in_array($r['status'], ['Active', 'Suspended'], true) ? 'payout not recorded' : ''); ?>
                            </div>
                        </td>
                        <td class="num"><?php echo number_format((float)$r['total_repayable'], 2); ?></td>
                        <td class="num"><?php echo number_format((float)$r['installment'], 2); ?><div style="font-size:11px;color:var(--text-subtle)">× <?php echo (int)$r['installments']; ?></div></td>
                        <td style="white-space:nowrap"><?php echo $e(date('M Y', mktime(0, 0, 0, (int)$r['start_month'], 1, (int)$r['start_year']))); ?></td>
                        <td>
                            <div class="ph-bar"><i style="width:<?php echo (int)$r['progress']; ?>%"></i></div>
                            <div style="font-size:11px;color:var(--text-subtle);margin-top:3px"><?php echo number_format($r['paid'], 0); ?> · <?php echo (int)$r['progress']; ?>%</div>
                        </td>
                        <td class="num" style="font-weight:700"><?php echo number_format($r['balance'], 2); ?></td>
                        <td><span class="ph-chip <?php echo $statusChip[$r['status']] ?? 'chip-slate'; ?>"><?php echo $e($r['status']); ?></span></td>
                        <td>
                            <?php if ($canEdit): ?>
                            <div class="flex flex-wrap gap-1 justify-end">
                                <?php
                                $acts = match ($r['status']) {
                                    'Pending'   => [['approve_loan', 'Approve', 'ok'], ['reject_loan', 'Reject', 'no'], ['delete_loan', 'Delete', '']],
                                    'Active'    => [['suspend_loan', 'Pause', ''], ['write_off_loan', 'Write off', 'no']],
                                    'Suspended' => [['resume_loan', 'Resume', 'ok']],
                                    default     => [],
                                };
                                foreach ($acts as [$a, $lbl, $cls]): ?>
                                <form method="POST" action="actions/payroll_actions.php"
                                      <?php if (in_array($a, ['write_off_loan', 'delete_loan', 'reject_loan'], true)): ?>onsubmit="return confirm('<?php echo $e($lbl); ?> <?php echo $e($r['reference']); ?>?')"<?php endif; ?>>
                                    <input type="hidden" name="action" value="<?php echo $a; ?>">
                                    <input type="hidden" name="loan_id" value="<?php echo $e($r['id']); ?>">
                                    <input type="hidden" name="_redirect" value="payroll.php?tab=<?php echo $tab; ?>">
                                    <button class="ph-mini <?php echo $cls; ?>"><?php echo $e($lbl); ?></button>
                                </form>
                                <?php endforeach; ?>
                                <?php if (in_array($r['status'], ['Active', 'Suspended', 'Cleared'], true) && empty($r['disbursed_on'])): ?>
                                <button class="ph-mini ok" onclick='openDisburse(<?php echo json_encode(["id" => $r["id"], "ref" => $r["reference"], "name" => $r["full_name"], "principal" => (float)$r["principal"]], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP); ?>)'>Pay out</button>
                                <?php endif; ?>
                                <?php if (in_array($r['status'], ['Active', 'Suspended'], true) && $r['balance'] > 0): ?>
                                <button class="ph-mini" onclick='openRepayment(<?php echo json_encode(["id" => $r["id"], "ref" => $r["reference"], "name" => $r["full_name"], "balance" => $r["balance"]], JSON_HEX_APOS | JSON_HEX_QUOT); ?>)'>Repay</button>
                                <?php endif; ?>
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
