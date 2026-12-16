<?php
/**
 * Final dues — Primelink Management System
 *
 * What a leaver is owed, worked out and paid through the payroll of the month
 * chosen, so the statutory returns, the P9, the payslip and the ledger all
 * include it:
 *
 *   salary for the days worked in the final month   (pro rata, by the pay run)
 *   leave pay for leave earned and not taken        days × daily rate
 *   notice pay in lieu of notice                    days × daily rate
 *   severance pay on redundancy                     ≥ 15 days per completed year (s.40)
 *   gratuity or service pay where the contract has it
 *   anything else owed
 *   less loans and advances still owing, and company property not returned.
 *
 * The daily rate is monthly basic ÷ the days-per-month setting (30 by default).
 * Approving a settlement marks the employee as having left on the exit date.
 */

require_once __DIR__ . '/payroll_items.php';

const FINAL_EXIT_REASONS = [
    'Resignation', 'End of contract', 'Redundancy', 'Termination with notice', 'Summary dismissal',
    'Retirement', 'Mutual separation', 'Death',
];

/** A settlement with the employee's details. */
function finalDues(PDO $pdo, string $id): ?array {
    $st = $pdo->prepare("
        SELECT f.*, e.full_name, e.staff_no, e.salary, e.hire_date, e.department, e.role AS role_title,
               e.id_number, e.status AS employee_status, e.phone, e.email, e.employment_status, e.work_location,
               tp.kra_pin, tp.nssf_number
        FROM payroll_final_dues f
        JOIN employees e ON e.id = f.employee_id
        LEFT JOIN employee_tax_profile tp ON tp.employee_id = f.employee_id
        WHERE f.id = ?
    ");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Every settlement, newest first, with the payroll entry that paid it. */
function finalDuesList(PDO $pdo): array {
    try {
        $rows = $pdo->query("
            SELECT f.*, e.full_name, e.staff_no, e.salary, e.hire_date, e.department,
                   pe.id AS entry_id, pe.net_pay, pp.status AS period_status, pp.id AS period_id,
                   (SELECT COALESCE(SUM(p.amount), 0) FROM payroll_payments p WHERE p.entry_id = pe.id) AS paid
            FROM payroll_final_dues f
            JOIN employees e ON e.id = f.employee_id
            LEFT JOIN payroll_entries pe ON pe.final_dues_id = f.id
            LEFT JOIN payroll_periods pp ON pp.id = pe.period_id
            ORDER BY FIELD(f.status, 'Draft', 'Approved', 'Paid', 'Cancelled'), f.exit_date DESC
        ")->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
    foreach ($rows as &$r) $r['stage'] = finalDuesStage($r);
    return $rows;
}

/** Approved settlements paid with a month's payroll. */
function finalDuesForMonth(PDO $pdo, int $year, int $month): array {
    try {
        $st = $pdo->prepare("SELECT f.*, e.hire_date FROM payroll_final_dues f JOIN employees e ON e.id = f.employee_id
                             WHERE f.status IN ('Approved', 'Paid') AND f.pay_year = ? AND f.pay_month = ?");
        $st->execute([$year, $month]);
        return $st->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
}

/** Where a settlement has got to, in words, with a tone for its chip. */
function finalDuesStage(array $r): array {
    if ($r['status'] === 'Cancelled') return ['Cancelled', 'slate'];
    if ($r['status'] === 'Draft')     return ['Draft', 'slate'];
    if (empty($r['entry_id']))        return ['Approved — in ' . periodLabel((int)$r['pay_year'], (int)$r['pay_month']) . ' payroll', 'blue'];
    if (($r['period_status'] ?? '') !== 'Finalised') return ['In payroll, awaiting approval', 'orange'];
    if ((float)$r['paid'] >= (float)$r['net_pay'] - 0.009) return ['Paid', 'green'];
    return ['Approved — to pay', 'orange'];
}

/** Years of service between two dates. */
function finalDuesService(?string $hire, string $exit): array {
    if (!$hire) return ['years' => 0.0, 'completed' => 0, 'text' => 'Start date not recorded'];
    $a = new DateTime(substr($hire, 0, 10));
    $b = new DateTime(substr($exit, 0, 10));
    if ($b < $a) return ['years' => 0.0, 'completed' => 0, 'text' => '—'];
    $d = $a->diff($b);
    $parts = [];
    if ($d->y) $parts[] = $d->y . ' year' . ($d->y === 1 ? '' : 's');
    if ($d->m) $parts[] = $d->m . ' month' . ($d->m === 1 ? '' : 's');
    if (!$parts) $parts[] = $d->days . ' day' . ($d->days === 1 ? '' : 's');
    return ['years' => round($d->days / 365.25, 2), 'completed' => $d->y, 'text' => implode(' ', $parts)];
}

/** Monthly basic ÷ days a month. */
function finalDuesDailyRate(PDO $pdo, float $basic): float {
    return round($basic / payrollRateBases($pdo)['days'], 2);
}

/**
 * The settlement's own lines (beyond the final month's salary, which the pay
 * run works out), as pay item lines.
 */
function finalDuesLines(PDO $pdo, array $f, float $basic): array {
    $daily   = finalDuesDailyRate($pdo, $basic);
    $service = finalDuesService($f['hire_date'] ?? null, (string)$f['exit_date']);
    $years   = $service['completed'];
    $lines   = [];

    $line = function (string $code, string $fallback, string $kind, ?float $qty, ?float $rate, float $amount, string $label = '') use ($pdo, &$lines) {
        if ($amount <= 0.004) return;
        $item = payItemByCode($pdo, $code);
        $lines[] = [
            'item_id'       => $item['id'] ?? null,
            'code'          => $code,
            'name'          => $label !== '' ? $label : ($item['name'] ?? $fallback),
            'kind'          => $kind,
            'taxable'       => $kind === 'earning' ? 1 : 0,
            'tax_treatment' => 'none',
            'quantity'      => $qty,
            'rate'          => $rate,
            'amount'        => round($amount, 2),
        ];
    };

    $leave = (float)$f['leave_days'];
    $line('LEAVEPAY', 'Leave pay (untaken leave)', 'earning', $leave, $daily, $leave * $daily,
          'Leave pay — ' . rtrim(rtrim(number_format($leave, 1), '0'), '.') . ' days');
    $notice = (float)$f['notice_days'];
    $line('NOTICE', 'Notice pay in lieu', 'earning', $notice, $daily, $notice * $daily,
          'Notice pay in lieu — ' . rtrim(rtrim(number_format($notice, 1), '0'), '.') . ' days');
    $sev = (float)$f['severance_days'] * $years;
    $line('SEVER', 'Severance pay', 'earning', $sev, $daily, $sev * $daily,
          'Severance pay — ' . rtrim(rtrim(number_format((float)$f['severance_days'], 1), '0'), '.') . ' days × ' . $years . ' yr');
    $gra = (float)$f['gratuity_days'] * $years;
    $line('GRATUITY', 'Gratuity / service pay', 'earning', $gra, $daily, $gra * $daily,
          'Gratuity — ' . rtrim(rtrim(number_format((float)$f['gratuity_days'], 1), '0'), '.') . ' days × ' . $years . ' yr');
    $line('FINALOTH', 'Other terminal dues', 'earning', null, null, (float)$f['other_earnings'],
          trim((string)($f['other_earnings_note'] ?? '')) ?: '');
    $line('DAMAGE', 'Company property & damages', 'deduction', null, null, (float)$f['other_deductions'],
          trim((string)($f['other_deductions_note'] ?? '')) ?: '');
    return $lines;
}

/**
 * Everything still owing on an employee's loans and advances, recovered in
 * full from final dues (the pay run keeps the net from going below nil).
 */
function finalDuesRecoveries(PDO $pdo, string $employeeId, string $periodId): array {
    $out = ['loan' => 0.0, 'advance' => 0.0, 'items' => []];
    try {
        $st = $pdo->prepare("SELECT * FROM staff_loans WHERE employee_id = ? AND status IN ('Active', 'Suspended')
                             ORDER BY start_year, start_month, created_at");
        $st->execute([$employeeId]);
        foreach ($st->fetchAll() as $l) {
            $left = round((float)$l['total_repayable'] - loanRepaid($pdo, $l['id'], $periodId ?: null), 2);
            if ($left <= 0.009) continue;
            $out[$l['kind'] === 'advance' ? 'advance' : 'loan'] += $left;
            $out['items'][] = ['loan_id' => $l['id'], 'amount' => $left, 'kind' => $l['kind'],
                               'reference' => $l['reference'], 'type' => $l['loan_type']];
        }
    } catch (PDOException $e) {
        error_log('finalDuesRecoveries: ' . $e->getMessage());
    }
    return $out;
}

/** Leave days an employee still has this year, from the leave balances (annual leave). */
function finalDuesLeaveDays(PDO $pdo, string $employeeId, int $year): float {
    foreach (leaveSnapshot($pdo, $employeeId, $year) as $l) {
        if (stripos($l['name'], 'annual') !== false) return (float)$l['remaining'];
    }
    return 0.0;
}

/**
 * The final pay worked out as the pay run would, without saving anything:
 * the final month's salary, the settlement lines, statutory deductions and
 * loan recovery.
 */
function finalDuesPreview(PDO $pdo, array $f): ?array {
    $emp = payrollEmployee($pdo, (string)$f['employee_id']);
    if (!$emp) return null;
    $Y = (int)$f['pay_year'];
    $M = (int)$f['pay_month'];

    $periodId = '';
    try {
        $st = $pdo->prepare("SELECT id FROM payroll_periods WHERE period_year = ? AND period_month = ?");
        $st->execute([$Y, $M]);
        $periodId = (string)($st->fetchColumn() ?: '');
    } catch (PDOException $e) {}

    $ctx = payrollRunContext($pdo, $periodId, $Y, $M);
    $ctx['finals'][(string)$emp['id']] = $f + ['hire_date' => $emp['hire_date']];
    $r = payrollComposeEntry($pdo, $emp, $ctx);
    $r['daily_rate'] = finalDuesDailyRate($pdo, (float)$emp['salary']);
    $r['service']    = finalDuesService($emp['hire_date'] ?? null, (string)$f['exit_date']);
    return $r;
}

/** The payroll entry that paid a settlement, with what has been paid on it. */
function finalDuesEntry(PDO $pdo, string $id): ?array {
    try {
        $st = $pdo->prepare("
            SELECT pe.*, pp.status AS period_status, pp.period_year, pp.period_month,
                   (SELECT COALESCE(SUM(p.amount), 0) FROM payroll_payments p WHERE p.entry_id = pe.id) AS paid
            FROM payroll_entries pe JOIN payroll_periods pp ON pp.id = pe.period_id
            WHERE pe.final_dues_id = ? LIMIT 1");
        $st->execute([$id]);
        return $st->fetch() ?: null;
    } catch (PDOException $e) {
        return null;
    }
}
