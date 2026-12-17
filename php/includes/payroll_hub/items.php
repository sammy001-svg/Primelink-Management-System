<?php
/**
 * Payroll hub — Earnings & deductions: the month's one-off items, recurring
 * items by employee, and the catalogue with the rates behind overtime and
 * daily pay. Expects payroll.php's variables.
 */

$ivMonth = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['month'] ?? '')) ? (string)$_GET['month'] : date('Y-m');
[$ivY, $ivM] = array_map('intval', explode('-', $ivMonth));
$variations = monthVariations($pdo, $ivY, $ivM);
// Hours, days and percentages are worked out on current basic pay, as the pay run will
foreach ($variations as &$v) {
    if ($v['calc'] !== 'fixed') {
        $v['amount'] = payItemAmount($pdo, $v, $v['quantity'] !== null ? (float)$v['quantity'] : null, $v['rate'] !== null ? (float)$v['rate'] : null,
                                     (float)$v['amount'], (float)$v['salary'], (float)$v['salary']);
    }
}
unset($v);
$recurring  = employeeRecurringItems($pdo);
$catalogue  = payItems($pdo);
$rates      = payrollRateBases($pdo);
$ivOpen     = true;
foreach ($periods as $p) {
    if ((int)$p['period_year'] === $ivY && (int)$p['period_month'] === $ivM) $ivOpen = in_array($p['status'], ['Draft', 'Processing'], true);
}
$ivNow = ymIndex($curYear, $curMonth);
$kindChip = ['earning' => 'chip-green', 'benefit' => 'chip-purple', 'deduction' => 'chip-orange', 'employer' => 'chip-blue'];
$imBack  = 'payroll.php?tab=items&month=' . $ivMonth;
$imMonth = $ivMonth;

// Deductions set by law: worked out on every payslip, not chosen per person
$ahlNotLiable = [];
try {
    $ahlNotLiable = $pdo->query("SELECT e.full_name FROM employee_tax_profile tp JOIN employees e ON e.id = tp.employee_id
                                 WHERE tp.housing_levy_applies = 0 AND e.status IN ('Active', 'On Leave') ORDER BY e.full_name")->fetchAll(PDO::FETCH_COLUMN);
} catch (PDOException $ex) {}
$statutoryDeductions = [
    ['PAYE',         'PAYE', 'Income tax',                   'Tax bands on taxable pay, less personal and insurance relief', 'Remitted to KRA by the 9th'],
    ['NSSF',         'NSSF', 'Tier I & II pension',          (NSSF_RATE * 100) . '% of pensionable pay up to the limits; employer matches', 'Allowed before tax'],
    ['SHIF',         'SHIF', 'Social Health Insurance Fund', (SHIF_RATE * 100) . '% of gross, at least KSh ' . number_format(SHIF_MINIMUM), 'Allowed before tax'],
    ['Housing Levy', 'AHL',  'Affordable Housing Levy',      (HOUSING_LEVY_RATE * 100) . '% of gross; employer adds ' . (HOUSING_LEVY_RATE * 100) . '%', 'Allowed before tax'],
];
?>

<div class="space-y-5">

    <!-- This month -->
    <div class="ph-card overflow-hidden">
        <div class="ph-card-h">
            <div>
                <div class="ph-card-t">One-off items · <?php echo $e(periodLabel($ivY, $ivM)); ?></div>
                <div class="ph-card-s">Overtime, bonuses, arrears, per diem and one-off deductions for the month. They go in when the payroll is generated.</div>
            </div>
            <div class="flex items-center gap-2">
                <form method="GET" class="flex items-center gap-2">
                    <input type="hidden" name="tab" value="items">
                    <input type="month" name="month" value="<?php echo $e($ivMonth); ?>" class="field-input" style="width:160px" onchange="this.form.submit()">
                </form>
                <?php if ($canCreate && $ivOpen): ?><button class="btn-primary" onclick="openVariation('', '<?php echo $e($ivMonth); ?>')">Add item</button><?php endif; ?>
            </div>
        </div>
        <?php if (!$ivOpen): ?><div class="px-5 py-2.5 text-[12px]" style="background:var(--surface-sunk);color:var(--text-muted)">This month's payroll is submitted or approved, so its items are locked.</div><?php endif; ?>
        <?php if (!$variations): ?>
        <div class="ph-empty"><b>Nothing extra this month</b>Add overtime hours, a bonus or arrears for one person or for everyone.</div>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="ph-table">
                <thead><tr><th>Employee</th><th>Item</th><th>Worked out</th><th>Note</th><th class="num">Amount</th><th></th></tr></thead>
                <tbody>
                <?php $vt = ['earning' => 0.0, 'deduction' => 0.0]; foreach ($variations as $v):
                    $vt[$v['kind'] === 'deduction' ? 'deduction' : 'earning'] += (float)$v['amount']; ?>
                <tr>
                    <td class="ph-who"><b><?php echo $e($v['full_name']); ?></b><span><?php echo $e($v['staff_no'] ?? ''); ?></span></td>
                    <td><?php echo $e($v['name']); ?> <span class="ph-chip <?php echo $kindChip[$v['kind']] ?? 'chip-slate'; ?>" style="margin-left:4px"><?php echo $e(PAY_ITEM_KINDS[$v['kind']] ?? $v['kind']); ?></span></td>
                    <td style="color:var(--text-muted)">
                        <?php
                        if ($v['calc'] === 'hours')      echo $e(rtrim(rtrim((string)$v['quantity'], '0'), '.') . ' h × ' . rtrim(rtrim(number_format((float)($v['rate'] ?? $v['default_rate'] ?? 1), 2), '0'), '.'));
                        elseif ($v['calc'] === 'days')   echo $e(rtrim(rtrim((string)$v['quantity'], '0'), '.') . ' days');
                        elseif ($v['calc'] === 'percent') echo $e(payrollPct((float)($v['rate'] ?? $v['default_rate'] ?? 0)) . ' of basic');
                        else echo 'Fixed';
                        ?>
                    </td>
                    <td style="color:var(--text-muted);max-width:240px" class="truncate"><?php echo $e($v['note'] ?? ''); ?></td>
                    <td class="num" style="font-weight:700;<?php echo $v['kind'] === 'deduction' ? 'color:#b45309' : ''; ?>"><?php echo ($v['kind'] === 'deduction' ? '−' : '') . number_format((float)$v['amount'], 2); ?></td>
                    <td class="num">
                        <?php if ($canEdit && $ivOpen): ?>
                        <form method="POST" action="actions/payroll_actions.php" data-confirm="Remove <?php echo $e($v['name']); ?> for <?php echo $e($v['full_name']); ?>?">
                            <input type="hidden" name="action" value="delete_variation">
                            <input type="hidden" name="variation_id" value="<?php echo $e($v['id']); ?>">
                            <input type="hidden" name="_redirect" value="<?php echo $e($imBack); ?>">
                            <button class="ph-mini no">Remove</button>
                        </form>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
                <tfoot><tr><td colspan="4" style="padding:10px 14px;font-weight:700;color:var(--text)">Earnings <?php echo $e(ksh($vt['earning'])); ?> · deductions <?php echo $e(ksh($vt['deduction'])); ?></td><td></td><td></td></tr></tfoot>
            </table>
        </div>
        <?php endif; ?>
    </div>

    <!-- Recurring -->
    <div class="ph-card overflow-hidden">
        <div class="ph-card-h">
            <div>
                <div class="ph-card-t">Recurring items</div>
                <div class="ph-card-s">Paid or deducted every month from the start month — pension, SACCO, benefits, standing allowances.</div>
            </div>
            <?php if ($canCreate): ?><button class="btn-primary" onclick="openEmployeeItem()">Set up item</button><?php endif; ?>
        </div>
        <?php if (!$recurring): ?>
        <div class="ph-empty"><b>No recurring items</b>House, transport and medical allowances live on each employee's tax profile; set up anything else here.</div>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="ph-table">
                <thead><tr><th>Employee</th><th>Item</th><th>Amount</th><th>From</th><th>Until</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($recurring as $r):
                    $from = ymIndex((int)$r['start_year'], (int)$r['start_month']);
                    $to   = $r['end_year'] ? ymIndex((int)$r['end_year'], (int)$r['end_month']) : null;
                    $state = !$r['active'] ? ['Off', 'chip-slate'] : ($from > $ivNow ? ['Starts later', 'chip-blue'] : ($to !== null && $to < $ivNow ? ['Ended', 'chip-slate'] : ['Running', 'chip-green']));
                    $amt = $r['calc'] === 'fixed' ? ksh((float)$r['amount']) : payItemCalcLabel($r, $r['rate'] !== null ? (float)$r['rate'] : null);
                    $estimate = $r['calc'] !== 'fixed' ? payItemAmount($pdo, $r, $r['quantity'] !== null ? (float)$r['quantity'] : null, $r['rate'] !== null ? (float)$r['rate'] : null, null, (float)$r['salary'], (float)$r['salary']) : null;
                ?>
                <tr style="<?php echo $state[0] === 'Ended' ? 'opacity:.6' : ''; ?>">
                    <td class="ph-who"><b><a href="payroll_employee.php?id=<?php echo $e($r['employee_id']); ?>" style="color:inherit"><?php echo $e($r['full_name']); ?></a></b><span><?php echo $e($r['staff_no'] ?? ''); ?></span></td>
                    <td><?php echo $e($r['name']); ?> <span class="ph-chip <?php echo $kindChip[$r['kind']] ?? 'chip-slate'; ?>" style="margin-left:4px"><?php echo $e(PAY_ITEM_KINDS[$r['kind']] ?? $r['kind']); ?></span>
                        <?php if (!empty($r['note'])): ?><div style="font-size:11px;color:var(--text-subtle)"><?php echo $e($r['note']); ?></div><?php endif; ?></td>
                    <td><?php echo $e($amt); ?><?php if ($estimate !== null): ?><div style="font-size:11px;color:var(--text-subtle)">≈ <?php echo $e(ksh($estimate)); ?> a month</div><?php endif; ?></td>
                    <td style="white-space:nowrap"><?php echo $e(date('M Y', mktime(0, 0, 0, (int)$r['start_month'], 1, (int)$r['start_year']))); ?></td>
                    <td style="white-space:nowrap"><?php echo $r['end_year'] ? $e(date('M Y', mktime(0, 0, 0, (int)$r['end_month'], 1, (int)$r['end_year']))) : '<span style="color:var(--text-subtle)">Ongoing</span>'; ?></td>
                    <td><span class="ph-chip <?php echo $state[1]; ?>"><?php echo $state[0]; ?></span></td>
                    <td class="num">
                        <?php if ($canEdit): ?>
                        <div class="flex gap-1 justify-end">
                            <button class="ph-mini" onclick='openEmployeeItem(<?php echo json_encode([
                                "id" => $r["id"], "employee_id" => $r["employee_id"], "item_id" => $r["item_id"], "amount" => $r["amount"], "rate" => $r["rate"],
                                "quantity" => $r["quantity"], "note" => $r["note"],
                                "start" => sprintf('%04d-%02d', $r["start_year"], $r["start_month"]),
                                "end" => $r["end_year"] ? sprintf('%04d-%02d', $r["end_year"], $r["end_month"]) : "",
                            ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP); ?>)'>Edit</button>
                            <?php if ($state[0] === 'Running'): ?>
                            <form method="POST" action="actions/payroll_actions.php" data-confirm="Stop <?php echo $e($r['name']); ?> for <?php echo $e($r['full_name']); ?> after last month?" data-confirm-ok="Stop">
                                <input type="hidden" name="action" value="end_employee_item">
                                <input type="hidden" name="ei_id" value="<?php echo $e($r['id']); ?>">
                                <input type="hidden" name="_redirect" value="<?php echo $e($imBack); ?>">
                                <button class="ph-mini no">Stop</button>
                            </form>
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

    <div class="grid grid-cols-1 xl:grid-cols-3 gap-5">
        <!-- Catalogue -->
        <div class="xl:col-span-2 ph-card overflow-hidden">
            <div class="ph-card-h">
                <div>
                    <div class="ph-card-t">Pay items</div>
                    <div class="ph-card-s">What can be paid or deducted, how each is worked out, and how it is taxed.</div>
                </div>
                <?php if ($canEdit): ?><button class="btn-ghost" onclick="openPayItem()">New item</button><?php endif; ?>
            </div>
            <div class="overflow-x-auto">
                <table class="ph-table">
                    <thead><tr><th>Item</th><th>Type</th><th>Worked out</th><th>Tax</th><th></th></tr></thead>
                    <tbody>
                    <tr><td colspan="5" style="background:var(--surface-sunk);font-size:10.5px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:var(--text-subtle);padding:7px 14px">Statutory deductions — set by law, on every payslip</td></tr>
                    <?php foreach ($statutoryDeductions as [$sName, $sCode, $sDesc, $sCalc, $sTax]): ?>
                    <tr>
                        <td><b style="font-weight:600"><?php echo $e($sName); ?></b> <span style="font-family:var(--font-mono);font-size:11px;color:var(--text-subtle)"><?php echo $e($sCode); ?></span>
                            <div style="font-size:11px;color:var(--text-subtle)"><?php echo $e($sDesc); ?><?php if ($sCode === 'AHL' && $ahlNotLiable): ?> · <span style="color:#b45309" title="<?php echo $e(implode(', ', $ahlNotLiable)); ?>"><?php echo count($ahlNotLiable); ?> not liable</span><?php endif; ?></div></td>
                        <td><span class="ph-chip chip-red">Statutory</span></td>
                        <td style="color:var(--text-muted)"><?php echo $e($sCalc); ?></td>
                        <td style="color:var(--text-muted);white-space:nowrap"><?php echo $e($sTax); ?></td>
                        <td class="num" style="font-size:11px;color:var(--text-subtle);white-space:nowrap">Automatic</td>
                    </tr>
                    <?php endforeach; ?>
                    <tr><td colspan="5" style="background:var(--surface-sunk);font-size:10.5px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;color:var(--text-subtle);padding:7px 14px">Your pay items</td></tr>
                    <?php foreach ($catalogue as $it): ?>
                    <tr style="<?php echo $it['active'] ? '' : 'opacity:.55'; ?>">
                        <td><b style="font-weight:600"><?php echo $e($it['name']); ?></b> <span style="font-family:var(--font-mono);font-size:11px;color:var(--text-subtle)"><?php echo $e($it['code']); ?></span>
                            <?php if (!empty($it['description'])): ?><div style="font-size:11px;color:var(--text-subtle);max-width:340px" class="truncate"><?php echo $e($it['description']); ?></div><?php endif; ?></td>
                        <td><span class="ph-chip <?php echo $kindChip[$it['kind']] ?? 'chip-slate'; ?>"><?php echo $e(PAY_ITEM_KINDS[$it['kind']] ?? $it['kind']); ?></span></td>
                        <td style="color:var(--text-muted);white-space:nowrap"><?php echo $e(payItemCalcLabel($it)); ?><?php if ($it['prorate']): ?> · part months<?php endif; ?></td>
                        <td style="color:var(--text-muted);white-space:nowrap"><?php echo $e(payItemTaxLabel($it)); ?></td>
                        <td class="num">
                            <?php if ($canEdit): ?>
                            <div class="flex gap-1 justify-end">
                                <button class="ph-mini" onclick='openPayItem(<?php echo json_encode($it, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP); ?>)'>Edit</button>
                                <?php if (!$it['is_system'] && $it['active']): ?>
                                <form method="POST" action="actions/payroll_actions.php" data-confirm="Delete <?php echo $e($it['name']); ?>? If it has been used it is switched off instead.">
                                    <input type="hidden" name="action" value="delete_pay_item">
                                    <input type="hidden" name="item_id" value="<?php echo $e($it['id']); ?>">
                                    <input type="hidden" name="_redirect" value="<?php echo $e($imBack); ?>">
                                    <button class="ph-mini no">Delete</button>
                                </form>
                                <?php endif; ?>
                            </div>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Rates -->
        <div class="space-y-5">
            <div class="ph-card">
                <div class="ph-card-h"><div><div class="ph-card-t">Overtime &amp; daily rates</div><div class="ph-card-s">The bases for hourly and daily items and final dues</div></div></div>
                <form method="POST" action="actions/payroll_actions.php" class="p-4 space-y-3">
                    <input type="hidden" name="action" value="save_payroll_settings">
                    <input type="hidden" name="_redirect" value="<?php echo $e($imBack); ?>">
                    <div>
                        <label class="ph-label">Normal hours a month</label>
                        <input type="number" step="0.5" min="100" max="300" name="payroll_hours_per_month" value="<?php echo $e($rates['hours']); ?>" class="field-input" <?php echo $canApprove ? '' : 'disabled'; ?>>
                        <p class="text-[11px] mt-1" style="color:var(--text-subtle)">Hourly rate = basic ÷ this. 225 matches a 52-hour week; 195 a 45-hour week.</p>
                    </div>
                    <div>
                        <label class="ph-label">Days a month (daily rate)</label>
                        <input type="number" step="1" min="20" max="31" name="payroll_days_per_month" value="<?php echo $e($rates['days']); ?>" class="field-input" <?php echo $canApprove ? '' : 'disabled'; ?>>
                        <p class="text-[11px] mt-1" style="color:var(--text-subtle)">Daily rate = basic ÷ this — for leave pay, notice pay, severance and absence.</p>
                    </div>
                    <?php if ($canApprove): ?><button class="btn-primary w-full">Save rates</button><?php endif; ?>
                </form>
            </div>
            <div class="ph-card p-4 text-[12px] space-y-2" style="color:var(--text-muted)">
                <div class="ph-card-t" style="margin-bottom:4px">How items are taxed</div>
                <p><b style="color:var(--text)">Taxable earnings</b> add to gross pay, so PAYE, NSSF, SHIF and the Housing Levy follow.</p>
                <p><b style="color:var(--text)">Reimbursements</b> (per diem, mileage) are paid in cash but not taxed.</p>
                <p><b style="color:var(--text)">Benefits in kind</b> are taxed but not paid — they show on the P9 and P10.</p>
                <p><b style="color:var(--text)">Pension</b> is allowed before tax with NSSF, up to KSh 30,000 a month (KSh 20,000 before Dec 2024).</p>
            </div>
        </div>
    </div>
</div>
