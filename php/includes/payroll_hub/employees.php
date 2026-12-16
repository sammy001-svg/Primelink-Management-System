<?php
/**
 * Payroll hub — Employees: who is on the payroll, what they are paid, how,
 * and what is missing before the returns and the bank file can be produced.
 * Expects payroll.php's variables.
 */

$emRows = $pdo->query("
    SELECT e.id, e.full_name, e.staff_no, e.department, e.role AS role_title, e.salary, e.status, e.hire_date,
           tp.kra_pin, tp.nssf_number, tp.shif_number,
           COALESCE(tp.house_allowance, 0) + COALESCE(tp.transport_allowance, 0) + COALESCE(tp.medical_allowance, 0) + COALESCE(tp.other_allowances, 0) AS allowances
    FROM employees e
    LEFT JOIN employee_tax_profile tp ON tp.employee_id = e.id
    WHERE e.status IN ('Active', 'On Leave')
    ORDER BY e.full_name
")->fetchAll();
$emPay   = employeePayDetails($pdo, array_column($emRows, 'id'));
$emItems = [];
foreach (employeeRecurringItems($pdo, null, $curYear, $curMonth) as $r) $emItems[$r['employee_id']][] = $r;

// Last approved net pay for each
$emLast = [];
try {
    foreach ($pdo->query("
        SELECT pe.employee_id, pe.net_pay, pe.gross_pay, pp.period_year, pp.period_month
        FROM payroll_entries pe JOIN payroll_periods pp ON pp.id = pe.period_id
        WHERE pp.status = 'Finalised'
        ORDER BY pp.period_year DESC, pp.period_month DESC
    ")->fetchAll() as $r) $emLast[$r['employee_id']] ??= $r;
} catch (PDOException $ex) {}

$emMissing = ['kra' => 0, 'pay' => 0, 'nssf' => 0, 'shif' => 0];
foreach ($emRows as $r) {
    if (trim((string)$r['kra_pin']) === '')      $emMissing['kra']++;
    if (trim((string)$r['nssf_number']) === '')  $emMissing['nssf']++;
    if (trim((string)$r['shif_number']) === '')  $emMissing['shif']++;
    if (!($emPay[$r['id']]['ready'] ?? false))   $emMissing['pay']++;
}
$emBasic = array_sum(array_column($emRows, 'salary'));
$emAllow = array_sum(array_column($emRows, 'allowances'));
?>

<div class="space-y-5">
    <div class="ph-tiles">
        <div class="ph-tile" style="--tone:#16a34a"><div class="ph-tile-l">On the payroll</div><div class="ph-tile-v"><?php echo count($emRows); ?></div><div class="ph-tile-s">active and on leave</div></div>
        <div class="ph-tile" style="--tone:#2563eb"><div class="ph-tile-l">Monthly basic</div><div class="ph-tile-v"><?php echo $e(ksh($emBasic, 0)); ?></div><div class="ph-tile-s">+ <?php echo $e(ksh($emAllow, 0)); ?> fixed allowances</div></div>
        <div class="ph-tile" style="--tone:#d97706"><div class="ph-tile-l">No way to pay</div><div class="ph-tile-v"><?php echo $emMissing['pay']; ?></div><div class="ph-tile-s">no bank account or M-Pesa number</div></div>
        <div class="ph-tile" style="--tone:#dc2626"><div class="ph-tile-l">Missing statutory numbers</div><div class="ph-tile-v"><?php echo max($emMissing['kra'], $emMissing['nssf'], $emMissing['shif']); ?></div>
            <div class="ph-tile-s"><?php echo $emMissing['kra']; ?> KRA PIN · <?php echo $emMissing['nssf']; ?> NSSF · <?php echo $emMissing['shif']; ?> SHIF</div></div>
    </div>

    <div class="ph-card overflow-hidden">
        <div class="ph-card-h">
            <div>
                <div class="ph-card-t">Employee pay</div>
                <div class="ph-card-s">Open an employee for their pay record: recurring items, payslips, loans, P9 and how they are paid.</div>
            </div>
            <a href="hr.php" class="btn-ghost">Add employee in HR →</a>
        </div>
        <?php if (!$emRows): ?>
        <div class="ph-empty"><b>No employees yet</b>Add staff in HR; they appear here with their pay.</div>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="ph-table">
                <thead><tr><th>Employee</th><th class="num">Basic</th><th class="num">Allowances</th><th>Recurring items</th><th>Paid by</th><th>Statutory</th><th class="num">Last net pay</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($emRows as $r):
                    $pay  = $emPay[$r['id']] ?? ['label' => 'No payment details', 'ready' => false];
                    $miss = array_keys(array_filter(['KRA PIN' => $r['kra_pin'], 'NSSF' => $r['nssf_number'], 'SHIF' => $r['shif_number']], fn($v) => trim((string)$v) === ''));
                    $last = $emLast[$r['id']] ?? null;
                    $its  = $emItems[$r['id']] ?? [];
                ?>
                <tr>
                    <td class="ph-who"><b><a href="payroll_employee.php?id=<?php echo $e($r['id']); ?>" style="color:inherit"><?php echo $e($r['full_name']); ?></a></b>
                        <span><?php echo $e(trim(($r['staff_no'] ?? '') . ' · ' . ($r['role_title'] ?? '') . ' · ' . ($r['department'] ?? ''), ' ·')); ?><?php echo $r['status'] === 'On Leave' ? ' · on leave' : ''; ?></span></td>
                    <td class="num"><?php echo number_format((float)$r['salary'], 0); ?></td>
                    <td class="num"><?php echo (float)$r['allowances'] > 0 ? number_format((float)$r['allowances'], 0) : '—'; ?></td>
                    <td style="max-width:220px">
                        <?php if (!$its): ?><span style="color:var(--text-subtle)">—</span><?php endif; ?>
                        <?php foreach (array_slice($its, 0, 3) as $it): ?><span class="ph-chip chip-slate" style="margin:1px 2px 1px 0"><?php echo $e($it['name']); ?></span><?php endforeach; ?>
                        <?php if (count($its) > 3): ?><span style="font-size:11px;color:var(--text-subtle)">+<?php echo count($its) - 3; ?></span><?php endif; ?>
                    </td>
                    <td><span class="ph-pay" style="color:<?php echo $pay['ready'] ? 'var(--text-muted)' : '#b45309'; ?>"><i style="color:<?php echo $pay['ready'] ? '#16a34a' : '#d97706'; ?>"></i><?php echo $e($pay['label']); ?></span></td>
                    <td><?php echo $miss ? '<span class="ph-chip chip-orange">No ' . $e(implode(', ', $miss)) . '</span>' : '<span class="ph-chip chip-green">Complete</span>'; ?></td>
                    <td class="num"><?php echo $last ? number_format((float)$last['net_pay'], 0) . '<div style="font-size:11px;color:var(--text-subtle)">' . $e(date('M Y', mktime(0, 0, 0, (int)$last['period_month'], 1, (int)$last['period_year']))) . '</div>' : '<span style="color:var(--text-subtle)">—</span>'; ?></td>
                    <td class="num"><a class="ph-mini" href="payroll_employee.php?id=<?php echo $e($r['id']); ?>">Pay record →</a></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</div>
