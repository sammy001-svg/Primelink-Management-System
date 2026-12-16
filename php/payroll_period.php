<?php
/**
 * One payroll run — Primelink Management System
 *
 * Generate → review and adjust → finalise → payslips, statutory returns and
 * the net pay schedule. Loans, advances, commissions and unpaid leave come in
 * from their registers when the payroll is generated.
 */

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'staff']);
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/payroll_extras.php';
ensurePayrollExtras($pdo);

$periodId = trim($_GET['id'] ?? '');
if (!$periodId) { header('Location: payroll.php'); exit(); }

$st = $pdo->prepare("SELECT * FROM payroll_periods WHERE id = ?");
$st->execute([$periodId]);
$period = $st->fetch();
if (!$period) { header('Location: payroll.php?error=' . urlencode('Payroll period not found.')); exit(); }

$Y        = (int)$period['period_year'];
$M        = (int)$period['period_month'];
$label    = periodLabel($Y, $M);
$canEdit  = payrollCan($pdo, 'edit');
$isFinal  = $period['status'] === 'Finalised';
$msg      = (string)($_GET['success'] ?? '');
$err      = (string)($_GET['error'] ?? '');
$e        = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

$entries = $pdo->prepare("
    SELECT pe.*, e.full_name, e.staff_no, e.role AS role_title, e.department
    FROM payroll_entries pe
    JOIN employees e ON e.id = pe.employee_id
    WHERE pe.period_id = ?
    ORDER BY e.full_name
");
$entries->execute([$periodId]);
$entries = $entries->fetchAll();

$t        = periodTotals($pdo, $periodId);
$position = $entries ? statutoryPosition($pdo, $period) : [];

// What will come in when the payroll is (re)generated
$preview = [
    'commissions' => array_sum(approvedCommissions($pdo, $Y, $M)),
    'pendingComm' => 0,
    'unpaid'      => array_sum(unpaidLeaveDays($pdo, $Y, $M)),
    'recoveries'  => 0.0,
];
foreach (dueRecoveries($pdo, $periodId, $Y, $M) as $r) $preview['recoveries'] += $r['loan'] + $r['advance'];
try {
    $pc = $pdo->prepare("SELECT COUNT(*) FROM staff_commissions WHERE status = 'Pending' AND period_year = ? AND period_month = ?");
    $pc->execute([$Y, $M]);
    $preview['pendingComm'] = (int)$pc->fetchColumn();
} catch (PDOException $ex) {}

$steps = [
    ['Generate', !empty($entries)],
    ['Review',   !empty($entries)],
    ['Finalise', $isFinal],
    ['Remit',    $position && !array_filter($position, fn($s) => in_array($s['status'], ['Due', 'Overdue'], true))],
];

$pageTitle = "Payroll — {$label}";
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/sidebar.php';
?>

<style>
.pp-head { border-radius:16px; padding:20px 22px; color:#e2e8f0;
           background:linear-gradient(135deg, #0f172a 0%, #13233a 60%, #0d3b2a 100%); box-shadow:0 10px 30px -12px rgba(2,6,23,.45); }
.pp-steps { display:flex; gap:6px; flex-wrap:wrap; margin-top:14px; }
.pp-step { display:inline-flex; align-items:center; gap:7px; padding:5px 11px 5px 6px; border-radius:999px; font-size:11.5px; font-weight:600;
           background:rgba(255,255,255,.06); border:1px solid rgba(255,255,255,.1); color:#94a3b8; }
.pp-step i { width:18px; height:18px; border-radius:50%; display:inline-flex; align-items:center; justify-content:center; font-style:normal;
             font-size:10px; background:rgba(255,255,255,.1); color:#cbd5e1; }
.pp-step.done { color:#bbf7d0; border-color:rgba(74,222,128,.3); }
.pp-step.done i { background:#22c55e; color:#052e16; }
.pp-act { display:inline-flex; align-items:center; gap:6px; padding:8px 13px; border-radius:9px; font-size:12.5px; font-weight:700; cursor:pointer;
          border:1px solid rgba(255,255,255,.14); background:rgba(255,255,255,.08); color:#e2e8f0; }
.pp-act:hover { background:rgba(255,255,255,.14); }
.pp-act.go { background:#22c55e; border-color:#22c55e; color:#052e16; }
.pp-act.warn { color:#fecaca; border-color:rgba(248,113,113,.35); }
.pp-kpis { display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:12px; }
@media (min-width: 1024px) { .pp-kpis { grid-template-columns:repeat(6, minmax(0,1fr)); } }
.pp-kpi { background:var(--surface); border:1px solid var(--border); border-radius:13px; padding:12px 14px; }
.pp-kpi-l { font-size:11px; font-weight:600; color:var(--text-muted); }
.pp-kpi-v { font-size:17px; font-weight:800; color:var(--text); margin-top:2px; font-variant-numeric:tabular-nums; }
.pp-reg { width:100%; border-collapse:collapse; font-size:12px; }
.pp-reg th { position:sticky; top:0; background:var(--surface-sunk); text-align:right; font-size:10px; font-weight:700; letter-spacing:.05em;
             text-transform:uppercase; color:var(--text-subtle); padding:9px 10px; border-bottom:1px solid var(--border); white-space:nowrap; }
.pp-reg th:first-child, .pp-reg td:first-child { text-align:left; }
.pp-reg td { padding:9px 10px; border-bottom:1px solid var(--border); text-align:right; font-variant-numeric:tabular-nums; white-space:nowrap; color:var(--text); }
.pp-reg tr:hover td { background:var(--surface-hover); }
.pp-reg tfoot td { font-weight:800; background:var(--surface-sunk); border-top:2px solid var(--border-strong); }
.pp-reg .ded { color:#b45309; } .pp-reg .tax { color:#b91c1c; } .pp-reg .net { color:var(--positive); font-weight:800; }
html.dark .pp-reg .ded { color:#fbbf24; } html.dark .pp-reg .tax { color:#f87171; }
.pp-flag { display:inline-block; font-size:9.5px; font-weight:700; padding:1px 6px; border-radius:5px; margin-left:4px; vertical-align:1px; }
.pp-dl { display:flex; align-items:center; gap:10px; padding:10px 12px; border:1px solid var(--border); border-radius:11px; transition:all .15s; }
.pp-dl:hover { border-color:var(--border-strong); background:var(--surface-hover); }
.pp-dl span.f { width:38px; height:38px; border-radius:9px; display:inline-flex; align-items:center; justify-content:center; font-size:10px;
                font-weight:800; background:var(--surface-hover); color:var(--text); flex-shrink:0; }
</style>

<div class="space-y-5 animate-in">

    <?php if ($msg !== ''): ?><div class="p-3 rounded-xl text-sm font-semibold" style="background:rgba(22,163,74,.09);color:var(--positive);border:1px solid rgba(22,163,74,.22)"><?php echo $e($msg); ?></div><?php endif; ?>
    <?php if ($err !== ''): ?><div class="p-3 rounded-xl text-sm font-semibold" style="background:rgba(220,38,38,.08);color:var(--danger);border:1px solid rgba(220,38,38,.22)"><?php echo $e($err); ?></div><?php endif; ?>

    <!-- Header -->
    <div class="pp-head">
        <div class="flex flex-col lg:flex-row lg:items-end justify-between gap-4">
            <div>
                <a href="payroll.php" class="text-[11.5px] font-semibold" style="color:#86efac">← Payroll &amp; People</a>
                <div class="text-[26px] font-extrabold text-white mt-1"><?php echo $e($label); ?> payroll</div>
                <div class="text-[12.5px]" style="color:#94a3b8">
                    <?php echo $e($period['status']); ?>
                    <?php if ($isFinal && $period['processed_at']): ?> · finalised <?php echo $e(date('d M Y, H:i', strtotime($period['processed_at']))); ?><?php endif; ?>
                    <?php if (!empty($period['notes'])): ?> · <?php echo $e($period['notes']); ?><?php endif; ?>
                </div>
            </div>
            <?php if ($canEdit): ?>
            <div class="flex flex-wrap gap-2">
                <?php if (!$isFinal): ?>
                <form method="POST" action="actions/payroll_actions.php"
                      onsubmit="return confirm('<?php echo $entries ? 'Re-generate? Entries are recalculated and hand adjustments are replaced.' : 'Generate payroll for all active employees?'; ?>')">
                    <input type="hidden" name="action" value="generate_payroll">
                    <input type="hidden" name="period_id" value="<?php echo $e($periodId); ?>">
                    <button class="pp-act <?php echo $entries ? '' : 'go'; ?>"><?php echo $entries ? '↺ Re-generate' : '⚡ Generate payroll'; ?></button>
                </form>
                <?php endif; ?>
                <?php if ($period['status'] === 'Processing' && $entries): ?>
                <form method="POST" action="actions/payroll_actions.php" onsubmit="return confirm('Finalise <?php echo $e($label); ?>? Entries are locked, loan instalments count as repaid and commissions as paid.')">
                    <input type="hidden" name="action" value="finalise_period">
                    <input type="hidden" name="period_id" value="<?php echo $e($periodId); ?>">
                    <button class="pp-act go">✓ Finalise</button>
                </form>
                <?php endif; ?>
                <?php if ($isFinal): ?>
                <form method="POST" action="actions/payroll_actions.php" onsubmit="return confirm('Reopen this finalised payroll for changes?')">
                    <input type="hidden" name="action" value="reopen_period">
                    <input type="hidden" name="period_id" value="<?php echo $e($periodId); ?>">
                    <button class="pp-act">Reopen</button>
                </form>
                <?php else: ?>
                <form method="POST" action="actions/payroll_actions.php" onsubmit="return confirm('Delete this payroll and all its entries?')">
                    <input type="hidden" name="action" value="delete_period">
                    <input type="hidden" name="period_id" value="<?php echo $e($periodId); ?>">
                    <button class="pp-act warn">Delete</button>
                </form>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <div class="pp-steps">
            <?php foreach ($steps as $i => [$name, $done]): ?>
            <span class="pp-step <?php echo $done ? 'done' : ''; ?>"><i><?php echo $done ? '✓' : $i + 1; ?></i><?php echo $name; ?></span>
            <?php endforeach; ?>
        </div>
    </div>

    <?php if (!$isFinal): ?>
    <!-- What generating will bring in -->
    <div class="glass-card p-4 flex flex-wrap gap-x-6 gap-y-2 text-[12.5px]" style="color:var(--text-muted)">
        <span><b style="color:var(--text)">Brought in from registers:</b></span>
        <span>Approved commission <b style="color:var(--text)"><?php echo $e(ksh($preview['commissions'], 0)); ?></b><?php if ($preview['pendingComm']): ?> · <a href="payroll.php?tab=commissions&month=<?php echo sprintf('%04d-%02d', $Y, $M); ?>" style="color:#d97706;font-weight:600"><?php echo $preview['pendingComm']; ?> pending approval</a><?php endif; ?></span>
        <span>Loan &amp; advance instalments <b style="color:var(--text)"><?php echo $e(ksh($preview['recoveries'], 0)); ?></b></span>
        <span>Unpaid leave <b style="color:var(--text)"><?php echo (int)$preview['unpaid']; ?> day<?php echo (int)$preview['unpaid'] === 1 ? '' : 's'; ?></b></span>
        <?php if ($entries): ?><span style="color:var(--text-subtle)">Re-generate after changes to include them.</span><?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if (!$entries): ?>
    <div class="glass-card p-12 text-center" style="color:var(--text-muted)">
        <div class="text-[15px] font-bold mb-1" style="color:var(--text)">Not generated yet</div>
        Generating works out every active employee's pay with the statutory rates in force for <?php echo $e($label); ?>.
    </div>
    <?php else: ?>

    <!-- Totals -->
    <div class="pp-kpis">
        <?php foreach ([
            ['Employees',        number_format($t['employees'])],
            ['Gross pay',        ksh($t['gross_pay'], 0)],
            ['Statutory',        ksh($t['statutory_deductions'] ?: ($t['nssf_employee'] + $t['shif'] + $t['housing_levy'] + $t['paye']), 0)],
            ['Other deductions', ksh($t['helb'] + $t['loan_deduction'] + $t['advance_deduction'] + $t['other_deductions'], 0)],
            ['Net pay',          ksh($t['net_pay'], 0)],
            ['Cost to company',  ksh($t['employer_cost'] ?: $t['gross_pay'] + $t['nssf_employer'] + $t['housing_levy_employer'], 0)],
        ] as [$l, $v]): ?>
        <div class="pp-kpi"><div class="pp-kpi-l"><?php echo $e($l); ?></div><div class="pp-kpi-v"><?php echo $e($v); ?></div></div>
        <?php endforeach; ?>
    </div>

    <!-- Register -->
    <div class="glass-card overflow-hidden">
        <div class="px-5 py-3 flex items-center justify-between" style="border-bottom:1px solid var(--border)">
            <div>
                <div class="text-[13.5px] font-bold" style="color:var(--text)">Payroll register</div>
                <div class="text-[11.5px]" style="color:var(--text-subtle)">Statutory figures on <?php echo $e($label); ?> rules · amounts in KSh</div>
            </div>
            <a href="payroll_exports.php?period_id=<?php echo $e($periodId); ?>&type=register" class="btn-ghost">Download Excel</a>
        </div>
        <div class="overflow-x-auto" style="max-height:70vh">
            <table class="pp-reg">
                <thead>
                    <tr>
                        <th>Employee</th><th>Basic</th><th>Allowances</th><th>Commission</th><th>Gross</th>
                        <th>NSSF</th><th>SHIF</th><th>Housing</th><th>PAYE</th><th>Loans &amp; adv.</th><th>Other</th><th>Net pay</th><th></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($entries as $r):
                        $allow = (float)$r['house_allowance'] + (float)$r['transport_allowance'] + (float)$r['medical_allowance'] + (float)$r['other_allowances'];
                        $recov = (float)$r['loan_deduction'] + (float)$r['advance_deduction'];
                        $other = (float)$r['helb'] + (float)$r['other_deductions'];
                    ?>
                    <tr>
                        <td>
                            <b style="font-weight:600"><?php echo $e($r['full_name']); ?></b>
                            <?php if ((float)$r['unpaid_leave_days'] > 0): ?><span class="pp-flag" style="background:rgba(124,58,237,.1);color:#7c3aed"><?php echo $e(rtrim(rtrim((string)$r['unpaid_leave_days'], '0'), '.')); ?>d unpaid</span><?php endif; ?>
                            <?php if (!empty($r['notes'])): ?><span class="pp-flag" style="background:rgba(217,119,6,.1);color:#b45309" title="<?php echo $e($r['notes']); ?>">note</span><?php endif; ?>
                            <div style="font-size:10.5px;color:var(--text-subtle)"><?php echo $e(trim(($r['role_title'] ?? '') . ' · ' . ($r['staff_no'] ?? ''), ' ·')); ?></div>
                        </td>
                        <td>
                            <?php echo number_format((float)$r['basic_salary'], 0); ?>
                            <?php if ((float)$r['unpaid_leave_deduction'] > 0): ?><div style="font-size:10.5px;color:#7c3aed">−<?php echo number_format((float)$r['unpaid_leave_deduction'], 0); ?></div><?php endif; ?>
                        </td>
                        <td><?php echo $allow > 0 ? number_format($allow, 0) : '—'; ?></td>
                        <td><?php echo (float)$r['commission'] > 0 ? number_format((float)$r['commission'], 0) : '—'; ?></td>
                        <td style="font-weight:700"><?php echo number_format((float)$r['gross_pay'], 0); ?></td>
                        <td class="ded"><?php echo number_format((float)$r['nssf_employee'], 0); ?></td>
                        <td class="ded"><?php echo number_format((float)$r['shif'], 0); ?></td>
                        <td class="ded"><?php echo number_format((float)$r['housing_levy'], 0); ?></td>
                        <td class="tax"><?php echo number_format((float)$r['paye'], 0); ?></td>
                        <td><?php echo $recov > 0 ? number_format($recov, 0) : '—'; ?></td>
                        <td><?php echo $other > 0 ? number_format($other, 0) : '—'; ?></td>
                        <td class="net"><?php echo number_format((float)$r['net_pay'], 0); ?></td>
                        <td>
                            <div class="flex gap-1 justify-end">
                                <a href="payslip.php?entry_id=<?php echo $e($r['id']); ?>" target="_blank" class="ph-mini" style="font-size:11px;padding:3px 8px;border:1px solid var(--border);border-radius:6px">Payslip</a>
                                <?php if ($canEdit && !$isFinal): ?>
                                <button onclick='openEditEntry(<?php echo json_encode($r, JSON_HEX_APOS | JSON_HEX_QUOT); ?>)' style="font-size:11px;padding:3px 8px;border:1px solid var(--border);border-radius:6px;color:var(--text-muted)">Edit</button>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td>Totals · <?php echo count($entries); ?> staff</td>
                        <td><?php echo number_format($t['basic_salary'] - $t['unpaid_leave_deduction'], 0); ?></td>
                        <td><?php echo number_format($t['house_allowance'] + $t['transport_allowance'] + $t['medical_allowance'] + $t['other_allowances'], 0); ?></td>
                        <td><?php echo number_format($t['commission'], 0); ?></td>
                        <td><?php echo number_format($t['gross_pay'], 0); ?></td>
                        <td class="ded"><?php echo number_format($t['nssf_employee'], 0); ?></td>
                        <td class="ded"><?php echo number_format($t['shif'], 0); ?></td>
                        <td class="ded"><?php echo number_format($t['housing_levy'], 0); ?></td>
                        <td class="tax"><?php echo number_format($t['paye'], 0); ?></td>
                        <td><?php echo number_format($t['loan_deduction'] + $t['advance_deduction'], 0); ?></td>
                        <td><?php echo number_format($t['helb'] + $t['other_deductions'], 0); ?></td>
                        <td class="net"><?php echo number_format($t['net_pay'], 0); ?></td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

    <div class="grid grid-cols-1 xl:grid-cols-3 gap-5">
        <!-- Statutory -->
        <div class="xl:col-span-2 glass-card overflow-hidden">
            <div class="px-5 py-3 flex items-center justify-between" style="border-bottom:1px solid var(--border)">
                <div class="text-[13.5px] font-bold" style="color:var(--text)">Statutory remittances</div>
                <a href="payroll.php?tab=statutory&period_id=<?php echo $e($periodId); ?>" class="btn-ghost">Returns &amp; payments →</a>
            </div>
            <div class="overflow-x-auto">
                <table class="pp-reg">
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
                            $chip = ['Paid' => 'background:rgba(22,163,74,.1);color:#15803d', 'Due' => 'background:rgba(217,119,6,.1);color:#b45309',
                                     'Overdue' => 'background:rgba(220,38,38,.1);color:#b91c1c', 'Nil' => 'background:var(--surface-hover);color:var(--text-subtle)'][$s['status']];
                        ?>
                        <tr>
                            <td><b><?php echo $e($s['label']); ?></b><div style="font-size:10.5px;color:var(--text-subtle)"><?php echo $e($s['body']); ?></div></td>
                            <td><?php echo $split[$key][0] > 0 ? number_format($split[$key][0], 2) : '—'; ?></td>
                            <td><?php echo $split[$key][1] > 0 ? number_format($split[$key][1], 2) : '—'; ?></td>
                            <td style="font-weight:800"><?php echo number_format($s['amount'], 2); ?></td>
                            <td><?php echo $e(date('d M', strtotime($s['due_date']))); ?></td>
                            <td><span class="pp-flag" style="<?php echo $chip; ?>"><?php echo $e($s['status']); ?></span></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Downloads -->
        <div class="glass-card p-4 space-y-2.5">
            <div class="text-[13.5px] font-bold mb-1" style="color:var(--text)">Payslips &amp; returns</div>
            <?php foreach ([
                ['payslip.php?period_id=' . $periodId . '&format=pdf',              'PDF',  'All payslips',        'One PDF, a page per employee'],
                ['payroll_exports.php?period_id=' . $periodId . '&type=bank',       'XLSX', 'Net pay schedule',    'Bank and M-Pesa payment list'],
                ['payroll_exports.php?period_id=' . $periodId . '&type=paye',       'XLSX', 'PAYE (P10) schedule', 'For the iTax return'],
                ['payroll_exports.php?period_id=' . $periodId . '&type=nssf',       'XLSX', 'NSSF schedule',       'Tier I & II by member'],
                ['payroll_exports.php?period_id=' . $periodId . '&type=shif',       'XLSX', 'SHIF schedule',       'For the SHA portal'],
                ['payroll_exports.php?period_id=' . $periodId . '&type=ahl',        'XLSX', 'Housing Levy schedule','Employee + employer'],
                ['payroll_exports.php?period_id=' . $periodId . '&type=summary',    'PDF',  'Remittance summary',  'Sign-off cover sheet'],
            ] as [$href, $fmt, $title, $about]): ?>
            <a href="<?php echo $e($href); ?>" class="pp-dl">
                <span class="f"><?php echo $fmt; ?></span>
                <span><span class="block text-[12.5px] font-bold" style="color:var(--text)"><?php echo $e($title); ?></span><span class="block text-[11px]" style="color:var(--text-subtle)"><?php echo $e($about); ?></span></span>
            </a>
            <?php endforeach; ?>
            <?php if (!$isFinal): ?><p class="text-[11px] pt-1" style="color:#b45309">Not finalised — returns will change if the payroll is re-generated.</p><?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php if ($canEdit && !$isFinal && $entries): ?>
<!-- Adjust an entry -->
<div id="editEntryModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:620px">
        <h3 class="text-lg font-bold mb-1" style="color:var(--text)" id="editEntryTitle">Adjust entry</h3>
        <p class="text-xs mb-4" style="color:var(--text-muted)">Statutory deductions are recalculated on save. Loans, advances, commission and unpaid leave come from their registers — change them there and re-generate.</p>
        <form method="POST" action="actions/payroll_actions.php" class="space-y-4">
            <input type="hidden" name="action" value="update_entry">
            <input type="hidden" name="period_id" value="<?php echo $e($periodId); ?>">
            <input type="hidden" name="entry_id" id="edit_entry_id">
            <div class="text-[11px] font-bold uppercase tracking-wider" style="color:var(--text-subtle)">Earnings</div>
            <div class="grid grid-cols-2 sm:grid-cols-3 gap-3">
                <?php foreach ([['basic_salary', 'Basic salary'], ['house_allowance', 'House'], ['transport_allowance', 'Transport'],
                                ['medical_allowance', 'Medical'], ['other_allowances', 'Other allowances']] as [$f, $l]): ?>
                <div><label class="form-label"><?php echo $l; ?></label><input type="number" step="0.01" min="0" name="<?php echo $f; ?>" id="edit_<?php echo $f; ?>" class="field-input"></div>
                <?php endforeach; ?>
            </div>
            <div class="text-[11px] font-bold uppercase tracking-wider" style="color:var(--text-subtle)">Deductions &amp; reliefs</div>
            <div class="grid grid-cols-2 sm:grid-cols-4 gap-3">
                <?php foreach ([['helb', 'HELB'], ['other_deductions', 'Other'], ['insurance_premiums', 'Insurance premium'], ['mortgage_interest', 'Mortgage interest']] as [$f, $l]): ?>
                <div><label class="form-label"><?php echo $l; ?></label><input type="number" step="0.01" min="0" name="<?php echo $f; ?>" id="edit_<?php echo $f; ?>" class="field-input" value="0"></div>
                <?php endforeach; ?>
            </div>
            <div class="rounded-lg p-3 text-[12px]" style="background:var(--surface-sunk);color:var(--text-muted)" id="edit_fixed"></div>
            <div><label class="form-label">Note</label><textarea name="notes" id="edit_notes" rows="2" class="field-input"></textarea></div>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('editEntryModal')">Cancel</button>
                <button class="btn-primary">Save &amp; recalculate</button>
            </div>
        </form>
    </div>
</div>
<script>
function openEditEntry(e) {
    document.getElementById('editEntryTitle').textContent = 'Adjust — ' + e.full_name;
    document.getElementById('edit_entry_id').value = e.id;
    ['basic_salary', 'house_allowance', 'transport_allowance', 'medical_allowance', 'other_allowances', 'helb', 'other_deductions']
        .forEach(function (k) { document.getElementById('edit_' + k).value = e[k]; });
    document.getElementById('edit_mortgage_interest').value = e.mortgage_deduction || 0;
    document.getElementById('edit_insurance_premiums').value = e.insurance_relief > 0 ? (e.insurance_relief / 0.15).toFixed(2) : 0;
    document.getElementById('edit_notes').value = e.notes || '';
    var n = function (v) { return Number(v || 0).toLocaleString('en-KE', { minimumFractionDigits: 2 }); };
    document.getElementById('edit_fixed').innerHTML =
        'From registers: commission <b>' + n(e.commission) + '</b> · loans <b>' + n(e.loan_deduction) +
        '</b> · advances <b>' + n(e.advance_deduction) + '</b> · unpaid leave <b>' + Number(e.unpaid_leave_days || 0) + ' days</b>';
    openModal('editEntryModal');
}
</script>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
