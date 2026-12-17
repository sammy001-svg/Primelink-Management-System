<?php
/**
 * Employee pay record — Primelink Management System
 *
 * Everything about one person's pay: what they are paid and how, recurring
 * and one-off items, every payslip and whether it has been paid, loans and
 * advances, the year to date and, for leavers, final dues.
 */

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'staff']);
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/payroll_extras.php';
ensurePayrollExtras($pdo);

$empId = trim((string)($_GET['id'] ?? ''));
$emp   = $empId !== '' ? payrollEmployee($pdo, $empId) : null;
if (!$emp) { header('Location: payroll.php?tab=employees&error=' . urlencode('Employee not found.')); exit(); }

$e         = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$canEdit   = payrollCan($pdo, 'edit');
$canCreate = payrollCan($pdo, 'create');
$curYear   = (int)date('Y');
$curMonth  = (int)date('n');
$basic     = (float)$emp['salary'];
$allow     = ['House' => (float)$emp['house_allowance'], 'Transport' => (float)$emp['transport_allowance'],
              'Medical' => (float)$emp['medical_allowance'], 'Other' => (float)$emp['other_allowances']];
$pay       = employeePayDetails($pdo, [$empId])[$empId] ?? ['method' => '', 'label' => 'No payment details', 'ready' => false, 'auto' => true, 'phone' => ''];
$recurring = employeeRecurringItems($pdo, $empId);
$nowIdx    = ymIndex($curYear, $curMonth);
$running   = array_filter($recurring, fn($r) => $r['active'] && ymIndex((int)$r['start_year'], (int)$r['start_month']) <= $nowIdx
                                               && (!$r['end_year'] || ymIndex((int)$r['end_year'], (int)$r['end_month']) >= $nowIdx));

// One-off items this month and later
$upcoming = [];
try {
    $st = $pdo->prepare("SELECT v.*, pi.name, pi.kind, pi.calc, pi.default_rate, pi.default_amount FROM payroll_variations v
                         JOIN payroll_pay_items pi ON pi.id = v.item_id
                         WHERE v.employee_id = ? AND (v.period_year * 12 + v.period_month) >= ? ORDER BY v.period_year, v.period_month");
    $st->execute([$empId, $nowIdx - 1]);
    $upcoming = $st->fetchAll();
    foreach ($upcoming as &$u) {
        if ($u['calc'] !== 'fixed') {
            $u['amount'] = payItemAmount($pdo, $u, $u['quantity'] !== null ? (float)$u['quantity'] : null, $u['rate'] !== null ? (float)$u['rate'] : null,
                                         (float)$u['amount'], $basic, $basic);
        }
    }
    unset($u);
} catch (PDOException $ex) {}

// Payslips with what has been paid
$slips = [];
try {
    $st = $pdo->prepare("
        SELECT pe.id, pe.gross_pay, pe.paye, pe.housing_levy, pe.net_pay, pe.total_deductions, pe.entry_type, pp.period_year, pp.period_month, pp.status, pp.id AS period_id,
               (SELECT COALESCE(SUM(p.amount), 0) FROM payroll_payments p WHERE p.entry_id = pe.id) AS paid,
               (SELECT MAX(p.paid_on) FROM payroll_payments p WHERE p.entry_id = pe.id) AS paid_on
        FROM payroll_entries pe JOIN payroll_periods pp ON pp.id = pe.period_id
        WHERE pe.employee_id = ? ORDER BY pp.period_year DESC, pp.period_month DESC");
    $st->execute([$empId]);
    $slips = $st->fetchAll();
} catch (PDOException $ex) {}
$ytd = ['gross' => 0.0, 'paye' => 0.0, 'net' => 0.0];
foreach ($slips as $s) {
    if ((int)$s['period_year'] !== $curYear || $s['status'] !== 'Finalised') continue;
    $ytd['gross'] += (float)$s['gross_pay']; $ytd['paye'] += (float)$s['paye']; $ytd['net'] += (float)$s['net_pay'];
}

$loans = array_merge(staffLoans($pdo, 'loan', $empId), staffLoans($pdo, 'advance', $empId));
$owing = array_sum(array_map(fn($l) => in_array($l['status'], ['Active', 'Suspended'], true) ? $l['balance'] : 0, $loans));
$finals = array_values(array_filter(finalDuesList($pdo), fn($f) => $f['employee_id'] === $empId));

// Estimated monthly value of the recurring items running now
$itemsMonthly = ['earn' => 0.0, 'ded' => 0.0];
foreach ($running as $r) {
    $v = payItemAmount($pdo, $r, $r['quantity'] !== null ? (float)$r['quantity'] : null, $r['rate'] !== null ? (float)$r['rate'] : null,
                       $r['amount'] !== null ? (float)$r['amount'] : null, $basic, $basic);
    if (in_array($r['kind'], ['earning', 'benefit'], true)) $itemsMonthly['earn'] += $v;
    elseif ($r['kind'] === 'deduction') $itemsMonthly['ded'] += $v;
}

$employees = $pdo->query("SELECT id, full_name, staff_no, salary FROM employees WHERE status IN ('Active', 'On Leave') OR id = " . $pdo->quote($empId) . " ORDER BY full_name")->fetchAll();
$kindChip  = ['earning' => 'chip-green', 'benefit' => 'chip-purple', 'deduction' => 'chip-orange', 'employer' => 'chip-blue'];
$statusChip = ['Active' => 'chip-green', 'On Leave' => 'chip-blue', 'Terminated' => 'chip-slate'];
$service   = finalDuesService($emp['hire_date'] ?? null, $emp['termination_date'] ?: date('Y-m-d'));

$pageTitle = $emp['full_name'] . ' — Pay';
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/sidebar.php';
include __DIR__ . '/includes/payroll_hub/styles.php';
?>

<div class="space-y-5 animate-in">

    <div class="ph-head">
        <div class="flex flex-col lg:flex-row lg:items-end justify-between gap-4 relative" style="z-index:1">
            <div>
                <a href="payroll.php?tab=employees" class="back">← Employees</a>
                <h1><?php echo $e($emp['full_name']); ?></h1>
                <div class="meta">
                    <span class="ph-chip <?php echo $statusChip[$emp['status']] ?? 'chip-slate'; ?>" style="background:rgba(255,255,255,.08)"><?php echo $e($emp['status']); ?></span>
                    · <?php echo $e(trim(($emp['role_title'] ?? '') . ' · ' . ($emp['department'] ?? '') . ' · ' . ($emp['staff_no'] ?? ''), ' ·')); ?>
                    · <b><?php echo $e($service['text']); ?></b> service
                </div>
            </div>
            <div class="ph-actions">
                <?php if ($canCreate && $emp['status'] !== 'Terminated'): ?>
                <button class="ph-act primary" onclick="openVariation('<?php echo $e($empId); ?>')">+ Add to a month's pay</button>
                <button class="ph-act" onclick="openEmployeeItem({employee_id: '<?php echo $e($empId); ?>'})">Recurring item</button>
                <?php endif; ?>
                <a class="ph-act" href="p9.php?year=<?php echo $curYear; ?>&employee_id=<?php echo urlencode($empId); ?>" target="_blank">P9 <?php echo $curYear; ?></a>
                <a class="ph-act" href="hr_employee.php?id=<?php echo urlencode($empId); ?>&tab=payroll">HR record</a>
                <?php if ($canCreate && $emp['status'] !== 'Terminated' && !array_filter($finals, fn($f) => in_array($f['status'], ['Draft', 'Approved'], true))): ?>
                <a class="ph-act warn" href="payroll.php?tab=exits&final_for=<?php echo urlencode($empId); ?>">Final dues</a>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="ph-kpis">
        <?php foreach ([
            ['Basic salary',     ksh($basic, 0), 'a month'],
            ['Fixed allowances', ksh(array_sum($allow), 0), 'on the tax profile'],
            ['Recurring items',  ksh($itemsMonthly['earn'], 0), $itemsMonthly['ded'] > 0 ? 'less ' . ksh($itemsMonthly['ded'], 0) . ' deductions' : count($running) . ' running'],
            ['Gross ' . $curYear, ksh($ytd['gross'], 0), 'approved payrolls'],
            ['PAYE ' . $curYear,  ksh($ytd['paye'], 0), 'withheld'],
            ['Loans owing',      ksh($owing, 0), count(array_filter($loans, fn($l) => $l['status'] === 'Active')) . ' active'],
        ] as [$l, $v, $s]): ?>
        <div class="ph-kpi"><div class="ph-kpi-l"><?php echo $e($l); ?></div><div class="ph-kpi-v"><?php echo $e($v); ?></div><div class="ph-kpi-s"><?php echo $e($s); ?></div></div>
        <?php endforeach; ?>
    </div>

    <div class="grid grid-cols-1 xl:grid-cols-3 gap-5">
        <div class="xl:col-span-2 space-y-5">

            <!-- Recurring -->
            <div class="ph-card overflow-hidden">
                <div class="ph-card-h">
                    <div><div class="ph-card-t">Recurring items</div><div class="ph-card-s">Paid or deducted every month</div></div>
                    <?php if ($canCreate): ?><button class="btn-ghost" onclick="openEmployeeItem({employee_id: '<?php echo $e($empId); ?>'})">Set up item</button><?php endif; ?>
                </div>
                <?php if (!$recurring): ?>
                <div class="ph-empty" style="padding:26px 20px">No recurring items — pension, SACCO and standing allowances go here.</div>
                <?php else: ?>
                <table class="ph-table">
                    <thead><tr><th>Item</th><th>Amount</th><th>Period</th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($recurring as $rk => $r):
                        $isRunning = isset($running[$rk]);
                        $v = payItemAmount($pdo, $r, $r['quantity'] !== null ? (float)$r['quantity'] : null, $r['rate'] !== null ? (float)$r['rate'] : null,
                                           $r['amount'] !== null ? (float)$r['amount'] : null, $basic, $basic); ?>
                    <tr style="<?php echo $isRunning ? '' : 'opacity:.6'; ?>">
                        <td><b style="font-weight:600"><?php echo $e($r['name']); ?></b> <span class="ph-chip <?php echo $kindChip[$r['kind']] ?? 'chip-slate'; ?>"><?php echo $e(PAY_ITEM_KINDS[$r['kind']] ?? ''); ?></span>
                            <?php if (!empty($r['note'])): ?><div style="font-size:11px;color:var(--text-subtle)"><?php echo $e($r['note']); ?></div><?php endif; ?></td>
                        <td><?php echo $e($r['calc'] === 'fixed' ? ksh($v) : payItemCalcLabel($r, $r['rate'] !== null ? (float)$r['rate'] : null) . ' ≈ ' . ksh($v)); ?></td>
                        <td style="white-space:nowrap;color:var(--text-muted)"><?php echo $e(date('M Y', mktime(0, 0, 0, (int)$r['start_month'], 1, (int)$r['start_year']))); ?> – <?php echo $r['end_year'] ? $e(date('M Y', mktime(0, 0, 0, (int)$r['end_month'], 1, (int)$r['end_year']))) : 'ongoing'; ?></td>
                        <td class="num">
                            <?php if ($canEdit): ?>
                            <div class="flex gap-1 justify-end">
                                <button class="ph-mini" onclick='openEmployeeItem(<?php echo json_encode([
                                    "id" => $r["id"], "employee_id" => $r["employee_id"], "item_id" => $r["item_id"], "amount" => $r["amount"], "rate" => $r["rate"],
                                    "quantity" => $r["quantity"], "note" => $r["note"], "start" => sprintf('%04d-%02d', $r["start_year"], $r["start_month"]),
                                    "end" => $r["end_year"] ? sprintf('%04d-%02d', $r["end_year"], $r["end_month"]) : "",
                                ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP); ?>)'>Edit</button>
                                <?php if ($isRunning): ?>
                                <form method="POST" action="actions/payroll_actions.php" data-confirm="Stop <?php echo $e($r['name']); ?> after last month?" data-confirm-ok="Stop">
                                    <input type="hidden" name="action" value="end_employee_item">
                                    <input type="hidden" name="ei_id" value="<?php echo $e($r['id']); ?>">
                                    <input type="hidden" name="_redirect" value="payroll_employee.php?id=<?php echo $e($empId); ?>">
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
                <?php endif; ?>
                <?php if ($upcoming): ?>
                <div class="px-5 py-3" style="border-top:1px solid var(--border);background:var(--surface-sunk)">
                    <div class="ph-label" style="margin-bottom:6px">One-off items</div>
                    <?php foreach ($upcoming as $u): ?>
                    <div class="flex justify-between text-[12.5px] py-1">
                        <span style="color:var(--text)"><?php echo $e(date('M Y', mktime(0, 0, 0, (int)$u['period_month'], 1, (int)$u['period_year']))); ?> · <?php echo $e($u['name']); ?><?php if (!empty($u['note'])): ?> <span style="color:var(--text-subtle)">— <?php echo $e($u['note']); ?></span><?php endif; ?></span>
                        <b style="color:<?php echo $u['kind'] === 'deduction' ? '#b45309' : 'var(--text)'; ?>"><?php echo ($u['kind'] === 'deduction' ? '−' : '') . number_format((float)$u['amount'], 2); ?></b>
                    </div>
                    <?php endforeach; ?>
                </div>
                <?php endif; ?>
            </div>

            <!-- Payslips -->
            <div class="ph-card overflow-hidden">
                <div class="ph-card-h"><div><div class="ph-card-t">Payslips</div><div class="ph-card-s">Every payroll they were on, and whether the net pay has been paid</div></div></div>
                <?php if (!$slips): ?>
                <div class="ph-empty" style="padding:26px 20px">Not on a payroll yet.</div>
                <?php else: ?>
                <div class="overflow-x-auto">
                    <table class="ph-table">
                        <thead><tr><th>Month</th><th class="num">Gross</th><th class="num">PAYE</th><th class="num">Housing Levy</th><th class="num">All deductions</th><th class="num">Net pay</th><th>Paid</th><th></th></tr></thead>
                        <tbody>
                        <?php foreach ($slips as $s):
                            $left = round((float)$s['net_pay'] - (float)$s['paid'], 2); ?>
                        <tr>
                            <td><a href="payroll_period.php?id=<?php echo $e($s['period_id']); ?>" style="font-weight:600;color:var(--text)"><?php echo $e(periodLabel((int)$s['period_year'], (int)$s['period_month'])); ?></a>
                                <?php if ($s['entry_type'] === 'final'): ?><span class="ph-flag" style="background:rgba(37,99,235,.1);color:#1d4ed8">final dues</span><?php endif; ?>
                                <?php if ($s['status'] !== 'Finalised'): ?><span class="ph-flag" style="background:rgba(217,119,6,.1);color:#b45309"><?php echo $e(strtolower($s['status'])); ?></span><?php endif; ?></td>
                            <td class="num"><?php echo number_format((float)$s['gross_pay'], 2); ?></td>
                            <td class="num"><?php echo number_format((float)$s['paye'], 2); ?></td>
                            <td class="num"><?php echo number_format((float)$s['housing_levy'], 2); ?></td>
                            <td class="num"><?php echo number_format((float)$s['total_deductions'], 2); ?></td>
                            <td class="num" style="font-weight:700;color:var(--positive)"><?php echo number_format((float)$s['net_pay'], 2); ?></td>
                            <td>
                                <?php if ($s['status'] !== 'Finalised'): ?><span style="color:var(--text-subtle)">—</span>
                                <?php elseif ($left <= 0.009): ?><span class="ph-pay" style="color:#15803d"><i></i><?php echo $s['paid_on'] ? $e(date('j M Y', strtotime($s['paid_on']))) : 'Paid'; ?></span>
                                <?php elseif ((float)$s['paid'] > 0): ?><span class="ph-pay" style="color:#b45309"><i></i><?php echo number_format($left, 0); ?> left</span>
                                <?php else: ?><span class="ph-pay" style="color:var(--text-subtle)"><i></i>Unpaid</span><?php endif; ?>
                            </td>
                            <td class="num"><a class="ph-mini" href="payslip.php?entry_id=<?php echo $e($s['id']); ?>" target="_blank">Payslip</a></td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php endif; ?>
            </div>

            <!-- Loans -->
            <?php if ($loans): ?>
            <div class="ph-card overflow-hidden">
                <div class="ph-card-h"><div><div class="ph-card-t">Loans &amp; advances</div></div><a class="btn-ghost" href="payroll.php?tab=loans">All loans →</a></div>
                <table class="ph-table">
                    <thead><tr><th>Reference</th><th>Type</th><th class="num">Repayable</th><th>Repaid</th><th class="num">Balance</th><th>Status</th></tr></thead>
                    <tbody>
                    <?php foreach ($loans as $l): ?>
                    <tr>
                        <td style="font-family:var(--font-mono);font-size:12px;font-weight:700"><?php echo $e($l['reference'] ?: '—'); ?></td>
                        <td><?php echo $e($l['kind'] === 'advance' ? 'Salary advance' : $l['loan_type']); ?></td>
                        <td class="num"><?php echo number_format((float)$l['total_repayable'], 2); ?></td>
                        <td><div class="ph-bar"><i style="width:<?php echo (int)$l['progress']; ?>%"></i></div></td>
                        <td class="num" style="font-weight:700"><?php echo number_format($l['balance'], 2); ?></td>
                        <td><span class="ph-chip <?php echo ['Active' => 'chip-green', 'Pending' => 'chip-orange', 'Cleared' => 'chip-blue', 'Written Off' => 'chip-red'][$l['status']] ?? 'chip-slate'; ?>"><?php echo $e($l['status']); ?></span></td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <div class="space-y-5">
            <!-- How paid -->
            <div class="ph-card">
                <div class="ph-card-h">
                    <div><div class="ph-card-t">How they are paid</div><div class="ph-card-s"><?php echo $pay['auto'] ? 'From their primary account' : 'Set on their pay record'; ?></div></div>
                    <?php if ($canEdit): ?><button class="ph-mini" onclick="openModal('payProfileModal')">Change</button><?php endif; ?>
                </div>
                <div class="p-4">
                    <div class="text-[14px] font-bold" style="color:var(--text)"><?php echo $e($pay['method'] ?: 'Not set'); ?></div>
                    <div class="text-[12.5px] mt-0.5" style="color:<?php echo $pay['ready'] ? 'var(--text-muted)' : '#b45309'; ?>"><?php echo $e($pay['label']); ?></div>
                    <?php if (!$pay['ready']): ?><p class="text-[11.5px] mt-2" style="color:var(--text-subtle)">Add a bank account in the <a href="hr_employee.php?id=<?php echo urlencode($empId); ?>&tab=bank" style="color:var(--accent)">HR record</a>, or an M-Pesa number here.</p><?php endif; ?>
                </div>
            </div>

            <!-- Pay setup -->
            <div class="ph-card">
                <div class="ph-card-h">
                    <div><div class="ph-card-t">Pay &amp; statutory details</div></div>
                    <a class="ph-mini" href="hr_employee.php?id=<?php echo urlencode($empId); ?>&tab=payroll">Edit</a>
                </div>
                <dl class="ph-dlist">
                    <?php foreach ([
                        ['Basic salary', ksh($basic)],
                        ['Joined', $emp['hire_date'] ? date('j M Y', strtotime($emp['hire_date'])) : '—'],
                        ...array_map(fn($k, $v) => [$k . ' allowance', $v > 0 ? ksh($v) : '—'], array_keys($allow), $allow),
                        ['HELB', (float)$emp['helb_amount'] > 0 ? ksh((float)$emp['helb_amount']) : '—'],
                        ['NSSF scheme', $emp['nssf_type'] === 'old' ? 'Old (KSh 200)' : 'Tier I + II'],
                        ['Housing Levy', (int)($emp['housing_levy_applies'] ?? 1) === 1 ? '1.5% + 1.5% employer' : 'Not liable'],
                        ['KRA PIN', $emp['kra_pin'] ?: 'Not recorded'],
                        ['NSSF no.', $emp['nssf_number'] ?: 'Not recorded'],
                        ['SHIF no.', $emp['shif_number'] ?: 'Not recorded'],
                        ['ID no.', $emp['id_number'] ?: '—'],
                    ] as [$k, $v]): ?>
                    <div><dt><?php echo $e($k); ?></dt><dd style="<?php echo $v === 'Not recorded' ? 'color:#b45309' : ''; ?>"><?php echo $e($v); ?></dd></div>
                    <?php endforeach; ?>
                </dl>
            </div>

            <?php foreach ($finals as $f): [$stage, $tone] = $f['stage']; ?>
            <a href="payroll_final_dues.php?id=<?php echo $e($f['id']); ?>" class="ph-card p-4 block">
                <div class="flex items-center justify-between">
                    <div class="ph-card-t">Final dues</div>
                    <span class="ph-chip chip-<?php echo $tone; ?>"><?php echo $e($stage); ?></span>
                </div>
                <div class="text-[12.5px] mt-1" style="color:var(--text-muted)"><?php echo $e($f['exit_reason']); ?> · last day <?php echo $e(date('j M Y', strtotime($f['exit_date']))); ?></div>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
</div>

<?php if ($canEdit): ?>
<div id="payProfileModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:460px">
        <h3>How <?php echo $e($emp['full_name']); ?> is paid</h3>
        <p>“Automatic” follows their primary account in HR: mobile money means M-Pesa, a bank account means a transfer.</p>
        <form method="POST" action="actions/payroll_actions.php" class="space-y-4">
            <input type="hidden" name="action" value="save_pay_profile">
            <input type="hidden" name="employee_id" value="<?php echo $e($empId); ?>">
            <input type="hidden" name="_redirect" value="payroll_employee.php?id=<?php echo $e($empId); ?>">
            <div>
                <label class="ph-label">Method</label>
                <select name="pay_method" class="field-input">
                    <option value="Auto" <?php echo $pay['auto'] ? 'selected' : ''; ?>>Automatic</option>
                    <?php foreach (SALARY_PAY_METHODS as $m): ?><option <?php echo !$pay['auto'] && $pay['method'] === $m ? 'selected' : ''; ?>><?php echo $e($m); ?></option><?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="ph-label">M-Pesa number</label>
                <input name="mpesa_phone" class="field-input" value="<?php echo $e($emp['mpesa_phone'] ? '0' . substr((string)$emp['mpesa_phone'], 3) : ''); ?>" placeholder="07XX XXX XXX">
                <p class="text-[11px] mt-1" style="color:var(--text-subtle)">Leave blank to use their phone number (<?php echo $e($emp['phone'] ?: 'none on file'); ?>).</p>
            </div>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('payProfileModal')">Cancel</button>
                <button class="btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php
$imBack  = 'payroll_employee.php?id=' . $empId;
$imMonth = date('Y-m');
if ($canCreate) include __DIR__ . '/includes/payroll_hub/item_modals.php';
?>

<?php include __DIR__ . '/includes/footer.php'; ?>
