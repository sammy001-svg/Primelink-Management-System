<?php
/**
 * Payroll registers — Primelink Management System
 *
 * Everything that feeds a payroll run besides salary and the tax profile:
 *
 *   staff_loans / staff_loan_payments   staff loans and salary advances, one
 *                                       ledger: each payroll records the
 *                                       instalment it took, and the balance is
 *                                       what has not been repaid in a
 *                                       finalised payroll (or by hand)
 *   staff_commissions                   commissions and bonuses, approved
 *                                       before they are paid through payroll
 *   statutory_remittances               PAYE, NSSF, SHIF, Housing Levy, NITA
 *                                       and HELB paid over for each period
 *   staff_appraisals / _kpis            performance reviews against weighted KPIs
 *
 * plus the bridge from leave: approved unpaid leave is deducted from pay.
 */

require_once __DIR__ . '/payroll_calc.php';
require_once __DIR__ . '/hr_schema.php';
require_once __DIR__ . '/leave_lib.php';

const LOAN_TYPES       = ['Staff loan', 'Emergency loan', 'School fees loan', 'Asset / equipment loan', 'Other'];
const COMMISSION_TYPES = ['Letting commission', 'Rent collection', 'Sales commission', 'Referral', 'Performance bonus', 'Other'];

/** Statutory bodies, what they collect and when it falls due. */
const STATUTORY_AUTHORITIES = [
    'PAYE' => ['label' => 'PAYE',         'body' => 'Kenya Revenue Authority — iTax',          'due' => 9,  'working' => false],
    'NSSF' => ['label' => 'NSSF',         'body' => 'National Social Security Fund',           'due' => 9,  'working' => false],
    'SHIF' => ['label' => 'SHIF',         'body' => 'Social Health Authority',                 'due' => 9,  'working' => false],
    'AHL'  => ['label' => 'Housing Levy', 'body' => 'Kenya Revenue Authority — AHL',           'due' => 9,  'working' => true],
    'NITA' => ['label' => 'NITA',         'body' => 'National Industrial Training Authority',  'due' => 9,  'working' => false],
    'HELB' => ['label' => 'HELB',         'body' => 'Higher Education Loans Board',            'due' => 15, 'working' => false],
];

/** Performance rating ladder. */
const APPRAISAL_RATINGS = [
    5 => 'Outstanding',
    4 => 'Exceeds expectations',
    3 => 'Meets expectations',
    2 => 'Needs improvement',
    1 => 'Unsatisfactory',
];

/* ═══════════════════════════════════════════════════════════════════════
   SCHEMA
   ═══════════════════════════════════════════════════════════════════════ */

function ensurePayrollExtras(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;

    ensureHrSchema($pdo);          // employee columns the pay run reads (hire and leaving dates)
    ensurePayrollTables($pdo);
    if (empty($_SESSION['pl_payroll_extras_v1'])) ensurePayrollRegisters($pdo);
    ensurePayrollProSchema($pdo);  // pay items, payments, approval, final dues
}

/** Loans, commissions, remittances and appraisals. */
function ensurePayrollRegisters(PDO $pdo): void {

    $sqls = [
        "CREATE TABLE IF NOT EXISTS staff_loans (
            id              VARCHAR(36)   PRIMARY KEY,
            employee_id     VARCHAR(36)   NOT NULL,
            kind            VARCHAR(10)   NOT NULL DEFAULT 'loan',
            reference       VARCHAR(30)   NULL,
            loan_type       VARCHAR(60)   NOT NULL DEFAULT 'Staff loan',
            principal       DECIMAL(15,2) NOT NULL,
            interest_rate   DECIMAL(6,2)  NOT NULL DEFAULT 0,
            total_repayable DECIMAL(15,2) NOT NULL,
            installments    INT           NOT NULL DEFAULT 1,
            installment     DECIMAL(15,2) NOT NULL,
            start_year      SMALLINT      NOT NULL,
            start_month     TINYINT       NOT NULL,
            purpose         TEXT          NULL,
            status          VARCHAR(20)   NOT NULL DEFAULT 'Active',
            requested_on    DATE          NULL,
            approved_by     VARCHAR(255)  NULL,
            approved_at     DATETIME      NULL,
            created_by      VARCHAR(36)   NULL,
            created_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_sl_emp (employee_id),
            INDEX idx_sl_status (status),
            FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS staff_loan_payments (
            id         VARCHAR(36)   PRIMARY KEY,
            loan_id    VARCHAR(36)   NOT NULL,
            period_id  VARCHAR(36)   NULL,
            amount     DECIMAL(15,2) NOT NULL,
            paid_on    DATE          NULL,
            method     VARCHAR(30)   NOT NULL DEFAULT 'Payroll',
            note       VARCHAR(255)  NULL,
            created_at TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_slp_loan (loan_id),
            INDEX idx_slp_period (period_id),
            FOREIGN KEY (loan_id) REFERENCES staff_loans(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS staff_commissions (
            id              VARCHAR(36)   PRIMARY KEY,
            employee_id     VARCHAR(36)   NOT NULL,
            period_year     SMALLINT      NOT NULL,
            period_month    TINYINT       NOT NULL,
            commission_type VARCHAR(60)   NOT NULL DEFAULT 'Letting commission',
            description     VARCHAR(255)  NULL,
            basis_amount    DECIMAL(15,2) NULL,
            rate            DECIMAL(6,2)  NULL,
            amount          DECIMAL(15,2) NOT NULL,
            reference       VARCHAR(100)  NULL,
            status          VARCHAR(20)   NOT NULL DEFAULT 'Pending',
            created_by      VARCHAR(36)   NULL,
            approved_by     VARCHAR(255)  NULL,
            approved_at     DATETIME      NULL,
            created_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_sc_period (period_year, period_month),
            INDEX idx_sc_emp (employee_id),
            FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS statutory_remittances (
            id          VARCHAR(36)   PRIMARY KEY,
            period_id   VARCHAR(36)   NOT NULL,
            authority   VARCHAR(10)   NOT NULL,
            amount      DECIMAL(15,2) NOT NULL,
            paid_on     DATE          NOT NULL,
            reference   VARCHAR(100)  NULL,
            recorded_by VARCHAR(36)   NULL,
            created_at  TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_remit (period_id, authority),
            FOREIGN KEY (period_id) REFERENCES payroll_periods(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS staff_appraisals (
            id               VARCHAR(36)  PRIMARY KEY,
            employee_id      VARCHAR(36)  NOT NULL,
            title            VARCHAR(120) NOT NULL,
            period_start     DATE         NULL,
            period_end       DATE         NULL,
            reviewer         VARCHAR(255) NULL,
            status           VARCHAR(20)  NOT NULL DEFAULT 'Draft',
            score            DECIMAL(5,2) NULL,
            rating           TINYINT      NULL,
            strengths        TEXT         NULL,
            improvements     TEXT         NULL,
            goals            TEXT         NULL,
            reviewer_comment TEXT         NULL,
            employee_comment TEXT         NULL,
            created_by       VARCHAR(36)  NULL,
            created_at       TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            updated_at       TIMESTAMP    NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_sa_emp (employee_id),
            FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS staff_appraisal_kpis (
            id           VARCHAR(36)  PRIMARY KEY,
            appraisal_id VARCHAR(36)  NOT NULL,
            category     VARCHAR(60)  NULL,
            kpi          VARCHAR(255) NOT NULL,
            weight       DECIMAL(5,2) NOT NULL DEFAULT 10,
            target       VARCHAR(120) NULL,
            actual       VARCHAR(120) NULL,
            score        TINYINT      NULL,
            comment      TEXT         NULL,
            sort_order   INT          NOT NULL DEFAULT 0,
            INDEX idx_sak_app (appraisal_id),
            FOREIGN KEY (appraisal_id) REFERENCES staff_appraisals(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    foreach ($sqls as $sql) {
        try { $pdo->exec($sql); } catch (PDOException $e) { error_log('payroll extras: ' . $e->getMessage()); }
    }

    // Leave types say whether they are paid; "Unpaid Leave" starts as unpaid
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.columns
                             WHERE table_schema = DATABASE() AND table_name = 'leave_types' AND column_name = 'is_paid'");
        $st->execute();
        if ((int)$st->fetchColumn() === 0) {
            $pdo->exec("ALTER TABLE leave_types ADD COLUMN is_paid TINYINT(1) NOT NULL DEFAULT 1");
            $pdo->exec("UPDATE leave_types SET is_paid = 0 WHERE LOWER(name) LIKE '%unpaid%'");
        }
    } catch (PDOException $e) {
        // No leave module yet: nothing to link
    }

    $_SESSION['pl_payroll_extras_v1'] = 1;
}

/* ═══════════════════════════════════════════════════════════════════════
   SMALL HELPERS
   ═══════════════════════════════════════════════════════════════════════ */

/** Admins may do anything; staff need the payroll permission. */
function payrollCan(PDO $pdo, string $action = 'edit'): bool {
    $role = $_SESSION['role'] ?? '';
    if ($role === 'admin') return true;
    if ($role !== 'staff') return false;
    require_once __DIR__ . '/permissions.php';
    return canDo($pdo, 'payroll', $action);
}

function ksh(float $v, int $dp = 2): string {
    return 'KSh ' . number_format($v, $dp);
}

/** 10 → "10%", 12.5 → "12.5%". */
function payrollPct(float $v): string {
    return rtrim(rtrim(number_format($v, 2), '0'), '.') . '%';
}

/** Month index, so periods compare as numbers: 2026*12 + 8. */
function ymIndex(int $year, int $month): int {
    return $year * 12 + $month;
}

function periodLabel(int $year, int $month): string {
    return monthName($month) . ' ' . $year;
}

/** The next calendar month after a period. */
function nextMonth(int $year, int $month): array {
    return $month === 12 ? [$year + 1, 1] : [$year, $month + 1];
}

/* ═══════════════════════════════════════════════════════════════════════
   LOANS & ADVANCES
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * Loans (kind 'loan') or advances (kind 'advance') with what has been repaid
 * and what is left. A payroll instalment counts once its period is finalised.
 */
function staffLoans(PDO $pdo, string $kind, ?string $employeeId = null): array {
    try {
        $sql = "
            SELECT l.*, e.full_name, e.staff_no, e.department,
                   COALESCE(paid.amount, 0) AS paid
            FROM staff_loans l
            JOIN employees e ON e.id = l.employee_id
            LEFT JOIN (
                SELECT p.loan_id, SUM(p.amount) AS amount
                FROM staff_loan_payments p
                LEFT JOIN payroll_periods pp ON pp.id = p.period_id
                WHERE p.period_id IS NULL OR pp.status = 'Finalised'
                GROUP BY p.loan_id
            ) paid ON paid.loan_id = l.id
            WHERE l.kind = ?" . ($employeeId ? " AND l.employee_id = ?" : "") . "
            ORDER BY FIELD(l.status, 'Pending', 'Active', 'Suspended', 'Cleared', 'Rejected', 'Written Off'), l.created_at DESC";
        $st = $pdo->prepare($sql);
        $st->execute($employeeId ? [$kind, $employeeId] : [$kind]);
        $rows = $st->fetchAll();
    } catch (PDOException $e) {
        error_log('staffLoans: ' . $e->getMessage());
        return [];
    }
    foreach ($rows as &$r) {
        $r['paid']     = round((float)$r['paid'], 2);
        $r['balance']  = round(max(0.0, (float)$r['total_repayable'] - $r['paid']), 2);
        $r['progress'] = (float)$r['total_repayable'] > 0 ? min(100, round($r['paid'] / (float)$r['total_repayable'] * 100)) : 0;
    }
    return $rows;
}

/** Repaid on a loan, leaving out one (draft) period so a re-run does not count itself. */
function loanRepaid(PDO $pdo, string $loanId, ?string $excludePeriod = null): float {
    $sql = "SELECT COALESCE(SUM(p.amount), 0)
            FROM staff_loan_payments p
            LEFT JOIN payroll_periods pp ON pp.id = p.period_id
            WHERE p.loan_id = ? AND (p.period_id IS NULL OR pp.status = 'Finalised')";
    $args = [$loanId];
    if ($excludePeriod) { $sql .= " AND (p.period_id IS NULL OR p.period_id <> ?)"; $args[] = $excludePeriod; }
    $st = $pdo->prepare($sql);
    $st->execute($args);
    return round((float)$st->fetchColumn(), 2);
}

/**
 * What each employee repays in a period: the instalment on every active loan
 * and advance that has started, never more than is left on it.
 *
 * @return array<string, array{loan: float, advance: float, items: array}>
 */
function dueRecoveries(PDO $pdo, string $periodId, int $year, int $month): array {
    $out = [];
    try {
        $st = $pdo->prepare("SELECT * FROM staff_loans
                             WHERE status = 'Active' AND (start_year * 12 + start_month) <= ?
                             ORDER BY start_year, start_month, created_at");
        $st->execute([ymIndex($year, $month)]);
        foreach ($st->fetchAll() as $l) {
            $left = round((float)$l['total_repayable'] - loanRepaid($pdo, $l['id'], $periodId), 2);
            if ($left <= 0.009) continue;
            $amount = round(min((float)$l['installment'], $left), 2);
            $emp    = (string)$l['employee_id'];
            $out[$emp] ??= ['loan' => 0.0, 'advance' => 0.0, 'items' => []];
            $out[$emp][$l['kind'] === 'advance' ? 'advance' : 'loan'] += $amount;
            $out[$emp]['items'][] = ['loan_id' => $l['id'], 'amount' => $amount, 'kind' => $l['kind'],
                                     'reference' => $l['reference'], 'type' => $l['loan_type']];
        }
    } catch (PDOException $e) {
        error_log('dueRecoveries: ' . $e->getMessage());
    }
    return $out;
}

/** A short, readable reference: LN-2608-3F2A / ADV-2608-3F2A. */
function loanReference(string $kind, string $id, int $year, int $month): string {
    return ($kind === 'advance' ? 'ADV' : 'LN') . '-' . substr((string)$year, 2) . str_pad((string)$month, 2, '0', STR_PAD_LEFT)
         . '-' . strtoupper(substr(str_replace('-', '', $id), 0, 4));
}

/** Loans that have been repaid in full are closed when a payroll is finalised. */
function closeRepaidLoans(PDO $pdo): int {
    $n = 0;
    try {
        foreach ($pdo->query("SELECT id, total_repayable FROM staff_loans WHERE status = 'Active'")->fetchAll() as $l) {
            if (loanRepaid($pdo, $l['id']) >= (float)$l['total_repayable'] - 0.009) {
                $pdo->prepare("UPDATE staff_loans SET status = 'Cleared' WHERE id = ?")->execute([$l['id']]);
                $n++;
            }
        }
    } catch (PDOException $e) {}
    return $n;
}

/* ═══════════════════════════════════════════════════════════════════════
   COMMISSIONS
   ═══════════════════════════════════════════════════════════════════════ */

/** Approved commission per employee for a period. */
function approvedCommissions(PDO $pdo, int $year, int $month): array {
    try {
        $st = $pdo->prepare("SELECT employee_id, SUM(amount) AS total FROM staff_commissions
                             WHERE status = 'Approved' AND period_year = ? AND period_month = ?
                             GROUP BY employee_id");
        $st->execute([$year, $month]);
        return array_map('floatval', array_column($st->fetchAll(), 'total', 'employee_id'));
    } catch (PDOException $e) {
        return [];
    }
}

/** Commission lines, with whether each has been paid through a finalised payroll. */
function staffCommissions(PDO $pdo, ?int $year = null, ?int $month = null, ?string $employeeId = null): array {
    $where = [];
    $args  = [];
    if ($year)       { $where[] = 'c.period_year = ?';  $args[] = $year; }
    if ($month)      { $where[] = 'c.period_month = ?'; $args[] = $month; }
    if ($employeeId) { $where[] = 'c.employee_id = ?';  $args[] = $employeeId; }
    try {
        $st = $pdo->prepare("
            SELECT c.*, e.full_name, e.staff_no, pp.status AS period_status
            FROM staff_commissions c
            JOIN employees e ON e.id = c.employee_id
            LEFT JOIN payroll_periods pp ON pp.period_year = c.period_year AND pp.period_month = c.period_month
            " . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . "
            ORDER BY c.period_year DESC, c.period_month DESC, FIELD(c.status, 'Pending', 'Approved', 'Rejected'), c.created_at DESC
        ");
        $st->execute($args);
        $rows = $st->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
    foreach ($rows as &$r) {
        $r['paid'] = $r['status'] === 'Approved' && ($r['period_status'] ?? '') === 'Finalised';
    }
    return $rows;
}

/* ═══════════════════════════════════════════════════════════════════════
   LEAVE → PAY
   ═══════════════════════════════════════════════════════════════════════ */

/** Monday–Friday days in [from, to]. */
function payrollWorkingDays(string $from, string $to): int {
    $d = strtotime($from);
    $e = strtotime($to);
    $n = 0;
    while ($d !== false && $d <= $e) {
        if ((int)date('N', $d) < 6) $n++;
        $d = strtotime('+1 day', $d);
    }
    return $n;
}

/**
 * Approved leave overlapping a month, each with the working days that fall
 * inside it and whether the leave is paid.
 */
function leaveInMonth(PDO $pdo, int $year, int $month): array {
    $start = sprintf('%04d-%02d-01', $year, $month);
    $end   = date('Y-m-t', strtotime($start));
    try {
        $st = $pdo->prepare("
            SELECT la.*, lt.name AS leave_type, lt.color, COALESCE(lt.is_paid, 1) AS is_paid,
                   e.full_name, e.staff_no
            FROM leave_applications la
            JOIN leave_types lt ON lt.id = la.leave_type_id
            JOIN employees e    ON e.id  = la.employee_id
            WHERE la.status = 'Approved' AND la.start_date <= ? AND la.end_date >= ?
            ORDER BY la.start_date
        ");
        $st->execute([$end, $start]);
        $rows = $st->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
    foreach ($rows as &$r) {
        $from = max($start, (string)$r['start_date']);
        $to   = min($end, (string)$r['end_date']);
        $r['days_in_month'] = leaveWorkingDays($pdo, $from, $to);   // public holidays are paid
        $r['is_paid']       = (int)$r['is_paid'] === 1;
    }
    return $rows;
}

/** Unpaid leave working days per employee in a month. */
function unpaidLeaveDays(PDO $pdo, int $year, int $month): array {
    $out = [];
    foreach (leaveInMonth($pdo, $year, $month) as $r) {
        if ($r['is_paid']) continue;
        $out[$r['employee_id']] = ($out[$r['employee_id']] ?? 0) + $r['days_in_month'];
    }
    return $out;
}

/** Leave balances for one employee and year, for the payslip. */
function leaveSnapshot(PDO $pdo, string $employeeId, int $year): array {
    try {
        $st = $pdo->prepare("
            SELECT lt.name, lt.days_per_year, COALESCE(lt.is_paid, 1) AS is_paid,
                   COALESCE(lb.entitlement, lt.days_per_year) AS entitlement, COALESCE(lb.used, 0) AS used
            FROM leave_types lt
            LEFT JOIN leave_balances lb ON lb.leave_type_id = lt.id AND lb.employee_id = ? AND lb.year = ?
            ORDER BY lt.sort_order, lt.name
        ");
        $st->execute([$employeeId, $year]);
        $rows = [];
        foreach ($st->fetchAll() as $r) {
            if ((int)$r['entitlement'] <= 0 && (int)$r['used'] <= 0) continue;
            $rows[] = [
                'name'        => (string)$r['name'],
                'entitlement' => (int)$r['entitlement'],
                'used'        => (int)$r['used'],
                'remaining'   => max(0, (int)$r['entitlement'] - (int)$r['used']),
                'is_paid'     => (int)$r['is_paid'] === 1,
            ];
        }
        return $rows;
    } catch (PDOException $e) {
        return [];
    }
}

/** Every active employee's leave balances for a year, by leave type. */
function leaveMatrix(PDO $pdo, int $year): array {
    try {
        $types = $pdo->query("SELECT id, name, days_per_year, color, COALESCE(is_paid, 1) AS is_paid
                              FROM leave_types ORDER BY sort_order, name")->fetchAll();
        $emps  = $pdo->query("SELECT id, full_name, staff_no, department FROM employees
                              WHERE status <> 'Terminated' ORDER BY full_name")->fetchAll();
        $st    = $pdo->prepare("SELECT employee_id, leave_type_id, entitlement, used FROM leave_balances WHERE year = ?");
        $st->execute([$year]);
        $bal = [];
        foreach ($st->fetchAll() as $b) $bal[$b['employee_id']][$b['leave_type_id']] = $b;
        return ['types' => $types, 'employees' => $emps, 'balances' => $bal];
    } catch (PDOException $e) {
        return ['types' => [], 'employees' => [], 'balances' => []];
    }
}

/* ═══════════════════════════════════════════════════════════════════════
   STATUTORY REMITTANCES
   ═══════════════════════════════════════════════════════════════════════ */

/** Totals of every money column on a period's entries. */
function periodTotals(PDO $pdo, string $periodId): array {
    $cols = array_values(array_filter(payrollEntryColumns(), fn($c) => !in_array($c, PAYROLL_COUNT_COLUMNS, true)));
    $sel  = implode(', ', array_map(fn($c) => "COALESCE(SUM(`$c`), 0) AS `$c`", $cols));
    try {
        $st = $pdo->prepare("SELECT COUNT(*) AS employees, SUM(gross_pay > 0) AS paid_employees, $sel
                             FROM payroll_entries WHERE period_id = ?");
        $st->execute([$periodId]);
        $t = $st->fetch() ?: [];
    } catch (PDOException $e) {
        $t = [];
    }
    $out = ['employees' => (int)($t['employees'] ?? 0), 'paid_employees' => (int)($t['paid_employees'] ?? 0)];
    foreach ($cols as $c) $out[$c] = round((float)($t[$c] ?? 0), 2);
    return $out;
}

/** The date a remittance falls due: the 9th of the next month, or the 9th working day for the Housing Levy. */
function remittanceDueDate(string $authority, int $year, int $month): string {
    [$y, $m] = nextMonth($year, $month);
    $rule    = STATUTORY_AUTHORITIES[$authority] ?? ['due' => 9, 'working' => false];
    if (!$rule['working']) return sprintf('%04d-%02d-%02d', $y, $m, $rule['due']);

    $d = strtotime(sprintf('%04d-%02d-01', $y, $m));
    $n = 0;
    while (true) {
        if ((int)date('N', $d) < 6 && ++$n === $rule['due']) return date('Y-m-d', $d);
        $d = strtotime('+1 day', $d);
    }
}

/**
 * What a period owes each authority, when it is due, and whether it has
 * been paid. Status: Paid | Due | Overdue | Nil.
 */
function statutoryPosition(PDO $pdo, array $period): array {
    $t = periodTotals($pdo, $period['id']);
    $amounts = [
        'PAYE' => $t['paye'],
        'NSSF' => $t['nssf_employee'] + $t['nssf_employer'],
        'SHIF' => $t['shif'],
        'AHL'  => $t['housing_levy'] + $t['housing_levy_employer'],
        'NITA' => $t['nita_employer'] > 0 ? $t['nita_employer'] : $t['paid_employees'] * NITA_LEVY,
        'HELB' => $t['helb'],
    ];

    $paid = [];
    try {
        $st = $pdo->prepare("SELECT * FROM statutory_remittances WHERE period_id = ?");
        $st->execute([$period['id']]);
        foreach ($st->fetchAll() as $r) $paid[$r['authority']] = $r;
    } catch (PDOException $e) {}

    $out = [];
    foreach (STATUTORY_AUTHORITIES as $key => $a) {
        $amount = round($amounts[$key], 2);
        $due    = remittanceDueDate($key, (int)$period['period_year'], (int)$period['period_month']);
        $rec    = $paid[$key] ?? null;
        $status = $rec ? 'Paid' : ($amount <= 0.009 ? 'Nil' : (date('Y-m-d') > $due ? 'Overdue' : 'Due'));
        $out[$key] = $a + ['key' => $key, 'amount' => $amount, 'due_date' => $due, 'remittance' => $rec, 'status' => $status];
    }
    return $out;
}

/* ═══════════════════════════════════════════════════════════════════════
   PERFORMANCE
   ═══════════════════════════════════════════════════════════════════════ */

/** Weighted score out of 100 from KPI scores of 1–5. */
function appraisalScore(array $kpis): ?float {
    $w = 0.0;
    $s = 0.0;
    foreach ($kpis as $k) {
        if (($k['score'] ?? null) === null || $k['score'] === '') continue;
        $weight = max(0.0, (float)$k['weight']);
        $w += $weight;
        $s += $weight * max(1, min(5, (int)$k['score'])) / 5;
    }
    return $w > 0 ? round($s / $w * 100, 1) : null;
}

/** 1–5 rating from a score out of 100. */
function appraisalRating(?float $score): ?int {
    if ($score === null) return null;
    return match (true) {
        $score >= 90 => 5,
        $score >= 75 => 4,
        $score >= 60 => 3,
        $score >= 45 => 2,
        default      => 1,
    };
}

/** A starting set of KPIs for a property-management team; reviewers edit them. */
function defaultAppraisalKpis(): array {
    return [
        ['Results',     'Rent collection rate',                 25, '95% of rent billed'],
        ['Results',     'Arrears recovered',                    15, 'Arrears down 20%'],
        ['Results',     'Occupancy of assigned units',          15, '95% occupied'],
        ['Service',     'Maintenance requests closed on time',  15, 'Within 72 hours'],
        ['Service',     'Tenant and landlord satisfaction',     10, 'No unresolved complaints'],
        ['Conduct',     'Attendance and punctuality',           10, 'No unexcused absence'],
        ['Conduct',     'Teamwork and initiative',              10, 'Supervisor assessment'],
    ];
}

function staffAppraisals(PDO $pdo, ?string $employeeId = null): array {
    try {
        $st = $pdo->prepare("
            SELECT a.*, e.full_name, e.staff_no, e.department, e.role AS role_title,
                   (SELECT COUNT(*) FROM staff_appraisal_kpis k WHERE k.appraisal_id = a.id) AS kpi_count
            FROM staff_appraisals a
            JOIN employees e ON e.id = a.employee_id
            " . ($employeeId ? 'WHERE a.employee_id = ?' : '') . "
            ORDER BY COALESCE(a.period_end, a.created_at) DESC, a.created_at DESC
        ");
        $st->execute($employeeId ? [$employeeId] : []);
        return $st->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
}

/** Tone for a 1–5 rating, used for chips and bars. */
function ratingTone(?int $rating): string {
    return match ($rating) {
        5       => 'green',
        4       => 'blue',
        3       => 'slate',
        2       => 'orange',
        1       => 'red',
        default => 'slate',
    };
}

/* The rest of the payroll module: pay items and the pay run, final dues,
   paying staff and the general ledger. */
require_once __DIR__ . '/payroll_items.php';
require_once __DIR__ . '/payroll_exit.php';
require_once __DIR__ . '/payroll_pay.php';
require_once __DIR__ . '/payroll_gl.php';
