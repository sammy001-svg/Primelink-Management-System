<?php
/**
 * Pay items & the pay run — Primelink Management System
 *
 * Everything an employee is paid or has deducted beyond basic salary and the
 * fixed allowances on the tax profile:
 *
 *   payroll_pay_items       the catalogue: overtime, bonus, arrears, per diem,
 *                           benefits in kind, pension, SACCO, welfare… each
 *                           saying how it is worked out and how it is taxed
 *   payroll_employee_items  items an employee gets every month (from a month,
 *                           optionally until a month): pension 5%, SACCO 3,000
 *   payroll_variations      one-off items for one month: 12 hours' overtime,
 *                           a bonus, arrears, an absence deduction
 *   payroll_entry_items     the lines each payslip was built from
 *
 * and the pay run itself: who is on the payroll for a month (joiners and
 * leavers are paid for the working days they were employed), what each person
 * earns and has deducted, and the loan and advance instalments recovered.
 */

require_once __DIR__ . '/payroll_calc.php';

/** What an item is. */
const PAY_ITEM_KINDS = [
    'earning'   => 'Earning',
    'benefit'   => 'Benefit in kind',
    'deduction' => 'Deduction',
    'employer'  => 'Employer contribution',
];

/** How an item's amount is worked out. */
const PAY_ITEM_CALCS = [
    'fixed'   => 'Fixed amount',
    'percent' => '% of basic pay',
    'hours'   => 'Hours × hourly rate × multiplier',
    'days'    => 'Days × daily rate',
];

/** How a deduction is treated for tax. */
const PAY_ITEM_TAX = [
    'none'      => 'After tax',
    'pension'   => 'Pension — allowed before tax',
    'insurance' => 'Insurance premium — 15% relief',
];

/**
 * The catalogue a new install starts with.
 * [code, name, kind, taxable, tax treatment, calc, default rate, prorate, system, description]
 */
const PAY_ITEM_DEFAULTS = [
    ['OT15',     'Overtime (1.5×)',                     'earning',   1, 'none',      'hours',   1.5,  0, 0, 'Hours worked beyond normal hours on working days'],
    ['OT20',     'Overtime — rest day & holiday (2×)',  'earning',   1, 'none',      'hours',   2.0,  0, 0, 'Hours worked on rest days and public holidays'],
    ['BONUS',    'Bonus',                               'earning',   1, 'none',      'fixed',   null, 0, 0, 'Performance, festive or 13th-month bonus'],
    ['ARREARS',  'Salary arrears',                      'earning',   1, 'none',      'fixed',   null, 0, 0, 'Pay owed from earlier months'],
    ['ACTING',   'Acting allowance',                    'earning',   1, 'none',      'fixed',   null, 1, 0, 'While acting in a higher post'],
    ['RESP',     'Responsibility allowance',            'earning',   1, 'none',      'fixed',   null, 1, 0, null],
    ['AIRTIME',  'Airtime & data allowance',            'earning',   1, 'none',      'fixed',   null, 0, 0, null],
    ['LEAVEALW', 'Leave allowance',                     'earning',   1, 'none',      'fixed',   null, 0, 0, 'Paid when annual leave is taken'],
    ['LEAVEPAY', 'Leave pay (untaken leave)',           'earning',   1, 'none',      'days',    null, 0, 1, 'Days × daily rate — on exit or when leave is bought out'],
    ['NOTICE',   'Notice pay in lieu',                  'earning',   1, 'none',      'days',    null, 0, 1, 'Days × daily rate'],
    ['SEVER',    'Severance pay',                       'earning',   1, 'none',      'fixed',   null, 0, 1, 'Redundancy: at least 15 days\' pay per completed year (Employment Act s.40)'],
    ['GRATUITY', 'Gratuity / service pay',              'earning',   1, 'none',      'fixed',   null, 0, 1, null],
    ['FINALOTH', 'Other terminal dues',                 'earning',   1, 'none',      'fixed',   null, 0, 1, 'Anything else due on leaving'],
    ['PERDIEM',  'Per diem',                            'earning',   0, 'none',      'days',    null, 0, 0, 'Subsistence on duty away from base — not taxable'],
    ['MILEAGE',  'Mileage & travel reimbursement',      'earning',   0, 'none',      'fixed',   null, 0, 0, 'Not taxable'],
    ['REIMB',    'Expense reimbursement',               'earning',   0, 'none',      'fixed',   null, 0, 0, 'Out-of-pocket costs refunded — not taxable'],
    ['CARBEN',   'Car benefit',                         'benefit',   1, 'none',      'fixed',   null, 1, 0, 'Taxable value of a company car used privately'],
    ['HOUSEBEN', 'Housing benefit',                     'benefit',   1, 'none',      'fixed',   null, 1, 0, 'Taxable value of housing provided'],
    ['OTHBEN',   'Other non-cash benefit',              'benefit',   1, 'none',      'fixed',   null, 0, 0, null],
    ['PENSION',  'Pension — employee',                  'deduction', 0, 'pension',   'percent', 5.0,  0, 0, 'Registered scheme; allowed before tax together with NSSF, up to the monthly cap'],
    ['SACCO',    'SACCO savings',                       'deduction', 0, 'none',      'fixed',   null, 0, 0, null],
    ['SACCOLN',  'SACCO loan repayment',                'deduction', 0, 'none',      'fixed',   null, 0, 0, null],
    ['WELFARE',  'Staff welfare',                       'deduction', 0, 'none',      'fixed',   null, 0, 0, null],
    ['UNION',    'Union dues',                          'deduction', 0, 'none',      'fixed',   null, 0, 0, null],
    ['INSURE',   'Insurance premium',                   'deduction', 0, 'insurance', 'fixed',   null, 0, 0, 'Life, education or health policy — earns 15% insurance relief'],
    ['ABSENT',   'Absence deduction',                   'deduction', 0, 'none',      'days',    null, 0, 0, 'Unauthorised absence: days × daily rate'],
    ['OVERPAY',  'Overpayment recovery',                'deduction', 0, 'none',      'fixed',   null, 0, 0, null],
    ['DAMAGE',   'Company property & damages',          'deduction', 0, 'none',      'fixed',   null, 0, 1, null],
    ['COURT',    'Court order / garnishee',             'deduction', 0, 'none',      'fixed',   null, 0, 0, null],
    ['PENSIONER','Pension — employer',                  'employer',  0, 'none',      'percent', 5.0,  0, 0, 'The company\'s contribution to the scheme'],
    ['MEDCOVER', 'Staff medical cover',                 'employer',  0, 'none',      'fixed',   null, 0, 0, 'Premium paid by the company'],
];

/* ═══════════════════════════════════════════════════════════════════════
   SCHEMA
   ═══════════════════════════════════════════════════════════════════════ */

/** Tables and columns for pay items, payments, approval and final dues. */
function ensurePayrollProSchema(PDO $pdo): void {
    static $done = false;
    if ($done || $pdo->inTransaction()) return;
    $done = true;
    if (!empty($_SESSION['pl_payroll_pro_v1'])) return;

    $sqls = [
        "CREATE TABLE IF NOT EXISTS payroll_pay_items (
            id             VARCHAR(36)   NOT NULL PRIMARY KEY,
            code           VARCHAR(20)   NOT NULL,
            name           VARCHAR(100)  NOT NULL,
            kind           VARCHAR(12)   NOT NULL DEFAULT 'earning',
            taxable        TINYINT(1)    NOT NULL DEFAULT 1,
            tax_treatment  VARCHAR(12)   NOT NULL DEFAULT 'none',
            calc           VARCHAR(12)   NOT NULL DEFAULT 'fixed',
            default_rate   DECIMAL(12,4) NULL,
            default_amount DECIMAL(15,2) NULL,
            prorate        TINYINT(1)    NOT NULL DEFAULT 0,
            is_system      TINYINT(1)    NOT NULL DEFAULT 0,
            active         TINYINT(1)    NOT NULL DEFAULT 1,
            description    VARCHAR(255)  NULL,
            sort_order     INT           NOT NULL DEFAULT 100,
            created_at     TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_pay_item_code (code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS payroll_employee_items (
            id          VARCHAR(36)   NOT NULL PRIMARY KEY,
            employee_id VARCHAR(36)   NOT NULL,
            item_id     VARCHAR(36)   NOT NULL,
            amount      DECIMAL(15,2) NULL,
            rate        DECIMAL(12,4) NULL,
            quantity    DECIMAL(10,2) NULL,
            start_year  SMALLINT      NOT NULL,
            start_month TINYINT       NOT NULL,
            end_year    SMALLINT      NULL,
            end_month   TINYINT       NULL,
            note        VARCHAR(255)  NULL,
            active      TINYINT(1)    NOT NULL DEFAULT 1,
            created_by  VARCHAR(36)   NULL,
            created_at  TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_pei_emp (employee_id),
            FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
            FOREIGN KEY (item_id) REFERENCES payroll_pay_items(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS payroll_variations (
            id           VARCHAR(36)   NOT NULL PRIMARY KEY,
            period_year  SMALLINT      NOT NULL,
            period_month TINYINT       NOT NULL,
            employee_id  VARCHAR(36)   NOT NULL,
            item_id      VARCHAR(36)   NOT NULL,
            quantity     DECIMAL(10,2) NULL,
            rate         DECIMAL(12,4) NULL,
            amount       DECIMAL(15,2) NOT NULL DEFAULT 0,
            note         VARCHAR(255)  NULL,
            created_by   VARCHAR(36)   NULL,
            created_at   TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_pv_period (period_year, period_month),
            INDEX idx_pv_emp (employee_id),
            FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE,
            FOREIGN KEY (item_id) REFERENCES payroll_pay_items(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS payroll_entry_items (
            id            VARCHAR(36)   NOT NULL PRIMARY KEY,
            entry_id      VARCHAR(36)   NOT NULL,
            period_id     VARCHAR(36)   NOT NULL,
            employee_id   VARCHAR(36)   NOT NULL,
            item_id       VARCHAR(36)   NULL,
            code          VARCHAR(20)   NULL,
            name          VARCHAR(100)  NOT NULL,
            kind          VARCHAR(12)   NOT NULL,
            taxable       TINYINT(1)    NOT NULL DEFAULT 1,
            tax_treatment VARCHAR(12)   NOT NULL DEFAULT 'none',
            quantity      DECIMAL(10,2) NULL,
            rate          DECIMAL(12,4) NULL,
            amount        DECIMAL(15,2) NOT NULL,
            source        VARCHAR(12)   NOT NULL DEFAULT 'recurring',
            sort_order    INT           NOT NULL DEFAULT 0,
            INDEX idx_pxi_entry (entry_id),
            INDEX idx_pxi_period (period_id),
            FOREIGN KEY (entry_id) REFERENCES payroll_entries(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS payroll_payments (
            id              VARCHAR(36)   NOT NULL PRIMARY KEY,
            batch_id        VARCHAR(36)   NOT NULL,
            period_id       VARCHAR(36)   NOT NULL,
            entry_id        VARCHAR(36)   NOT NULL,
            employee_id     VARCHAR(36)   NOT NULL,
            amount          DECIMAL(15,2) NOT NULL,
            method          VARCHAR(20)   NOT NULL DEFAULT 'Bank Transfer',
            bank_account_id VARCHAR(36)   NULL,
            reference       VARCHAR(100)  NULL,
            paid_on         DATE          NOT NULL,
            note            VARCHAR(255)  NULL,
            recorded_by     VARCHAR(36)   NULL,
            created_at      TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_pp_period (period_id),
            INDEX idx_pp_entry (entry_id),
            INDEX idx_pp_batch (batch_id),
            FOREIGN KEY (period_id) REFERENCES payroll_periods(id) ON DELETE CASCADE,
            FOREIGN KEY (entry_id) REFERENCES payroll_entries(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS payroll_final_dues (
            id                     VARCHAR(36)   NOT NULL PRIMARY KEY,
            employee_id            VARCHAR(36)   NOT NULL,
            exit_date              DATE          NOT NULL,
            exit_reason            VARCHAR(40)   NOT NULL,
            notice_days            DECIMAL(6,1)  NOT NULL DEFAULT 0,
            leave_days             DECIMAL(6,1)  NOT NULL DEFAULT 0,
            severance_days         DECIMAL(5,1)  NOT NULL DEFAULT 0,
            gratuity_days          DECIMAL(5,1)  NOT NULL DEFAULT 0,
            other_earnings         DECIMAL(15,2) NOT NULL DEFAULT 0,
            other_earnings_note    VARCHAR(255)  NULL,
            other_deductions       DECIMAL(15,2) NOT NULL DEFAULT 0,
            other_deductions_note  VARCHAR(255)  NULL,
            recover_loans          TINYINT(1)    NOT NULL DEFAULT 1,
            pay_year               SMALLINT      NOT NULL,
            pay_month              TINYINT       NOT NULL,
            status                 VARCHAR(20)   NOT NULL DEFAULT 'Draft',
            notes                  TEXT          NULL,
            created_by             VARCHAR(36)   NULL,
            created_at             TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
            approved_by            VARCHAR(36)   NULL,
            approved_at            DATETIME      NULL,
            INDEX idx_pfd_emp (employee_id),
            INDEX idx_pfd_pay (pay_year, pay_month),
            FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    foreach ($sqls as $sql) {
        try { $pdo->exec($sql); } catch (PDOException $e) { error_log('payroll pro schema: ' . $e->getMessage()); }
    }

    // Where loans were paid out from, and which account repayments and
    // remittances went through — for the cash book and the ledger
    foreach ([
        ['staff_loans',           'disbursed_on',       'DATE NULL'],
        ['staff_loans',           'disburse_method',    'VARCHAR(20) NULL'],
        ['staff_loans',           'disburse_account_id','VARCHAR(36) NULL'],
        ['staff_loans',           'disburse_ref',       'VARCHAR(100) NULL'],
        ['staff_loan_payments',   'bank_account_id',    'VARCHAR(36) NULL'],
        ['statutory_remittances', 'bank_account_id',    'VARCHAR(36) NULL'],
        ['statutory_remittances', 'method',             'VARCHAR(20) NULL'],
        ['payroll_periods',       'gl_post',            'TINYINT(1) NOT NULL DEFAULT 0'],
    ] as [$t, $c, $d]) {
        payrollEnsureColumn($pdo, $t, $c, $d);
    }

    payrollSeedItems($pdo);
    $_SESSION['pl_payroll_pro_v1'] = 1;
}

/** Fill an empty catalogue with the standard items. */
function payrollSeedItems(PDO $pdo): void {
    try {
        if ((int)$pdo->query("SELECT COUNT(*) FROM payroll_pay_items")->fetchColumn() > 0) return;
        $ins = $pdo->prepare("INSERT IGNORE INTO payroll_pay_items
                (id, code, name, kind, taxable, tax_treatment, calc, default_rate, prorate, is_system, description, sort_order)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        foreach (PAY_ITEM_DEFAULTS as $i => [$code, $name, $kind, $tax, $treat, $calc, $rate, $pro, $sys, $desc]) {
            $ins->execute([generateUUID(), $code, $name, $kind, $tax, $treat, $calc, $rate, $pro, $sys, $desc, ($i + 1) * 10]);
        }
    } catch (PDOException $e) {
        error_log('payroll items seed: ' . $e->getMessage());
    }
}

/* ═══════════════════════════════════════════════════════════════════════
   THE CATALOGUE
   ═══════════════════════════════════════════════════════════════════════ */

/** Pay items, earnings first. */
function payItems(PDO $pdo, bool $activeOnly = false): array {
    try {
        return $pdo->query("SELECT * FROM payroll_pay_items" . ($activeOnly ? " WHERE active = 1" : '') . "
                            ORDER BY FIELD(kind, 'earning', 'benefit', 'deduction', 'employer'), sort_order, name")->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
}

function payItem(PDO $pdo, string $id): ?array {
    $st = $pdo->prepare("SELECT * FROM payroll_pay_items WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function payItemByCode(PDO $pdo, string $code): ?array {
    static $cache = [];
    if (array_key_exists($code, $cache)) return $cache[$code];
    try {
        $st = $pdo->prepare("SELECT * FROM payroll_pay_items WHERE code = ?");
        $st->execute([$code]);
        return $cache[$code] = ($st->fetch() ?: null);
    } catch (PDOException $e) {
        return $cache[$code] = null;
    }
}

/** Hourly rate base and daily rate base, from settings. */
function payrollRateBases(PDO $pdo): array {
    static $r = null;
    if ($r !== null) return $r;
    $hours = (float)getSetting($pdo, 'payroll_hours_per_month', '225');
    $days  = (float)getSetting($pdo, 'payroll_days_per_month', '30');
    return $r = ['hours' => $hours > 0 ? $hours : 225.0, 'days' => $days > 0 ? $days : 30.0];
}

/** One word for the way an item is taxed, for chips and lists. */
function payItemTaxLabel(array $item): string {
    return match ($item['kind']) {
        'earning'   => (int)$item['taxable'] === 1 ? 'Taxable' : 'Not taxable',
        'benefit'   => 'Taxable, not paid in cash',
        'deduction' => PAY_ITEM_TAX[$item['tax_treatment']] ?? 'After tax',
        'employer'  => 'Company cost',
        default     => '',
    };
}

/** How an item is worked out, in a few words with its default. */
function payItemCalcLabel(array $item, ?float $rate = null): string {
    $rate ??= $item['default_rate'] !== null ? (float)$item['default_rate'] : null;
    return match ($item['calc']) {
        'percent' => ($rate !== null ? payrollPct($rate) : '%') . ' of basic',
        'hours'   => 'Hours × ' . ($rate !== null ? rtrim(rtrim(number_format($rate, 2), '0'), '.') : '1') . ' hourly rate',
        'days'    => 'Days × ' . ($rate !== null && $rate > 0 ? 'KSh ' . number_format($rate, 0) : 'daily rate'),
        default   => 'Fixed amount',
    };
}

/**
 * An item's amount for a month.
 *
 * @param float $basicPaid basic actually paid this month (after part month and unpaid leave)
 * @param float $basic     contractual monthly basic (the base for hourly and daily rates)
 */
function payItemAmount(PDO $pdo, array $item, ?float $qty, ?float $rate, ?float $amount, float $basicPaid, float $basic): float {
    $b = payrollRateBases($pdo);
    $defRate = $item['default_rate'] !== null ? (float)$item['default_rate'] : null;
    $v = match ($item['calc']) {
        'percent' => $basicPaid * (($rate ?? $defRate ?? 0.0) / 100),
        'hours'   => (float)$qty * ($basic / $b['hours']) * ($rate ?? $defRate ?? 1.0),
        'days'    => (float)$qty * (($rate !== null && $rate > 0) ? $rate : (($defRate !== null && $defRate > 0) ? $defRate : $basic / $b['days'])),
        default   => (float)($amount ?? $item['default_amount'] ?? 0),
    };
    return round(max(0.0, $v), 2);
}

/* ═══════════════════════════════════════════════════════════════════════
   RECURRING ITEMS & MONTHLY VARIATIONS
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * Recurring items, with the item's details. With a month, only those in
 * force that month.
 */
function employeeRecurringItems(PDO $pdo, ?string $employeeId = null, ?int $year = null, ?int $month = null): array {
    $where = ['1 = 1'];
    $args  = [];
    if ($employeeId) { $where[] = 'ei.employee_id = ?'; $args[] = $employeeId; }
    if ($year && $month) {
        $ym = ymIndex($year, $month);
        $where[] = 'ei.active = 1 AND pi.active = 1 AND (ei.start_year * 12 + ei.start_month) <= ?
                    AND (ei.end_year IS NULL OR (ei.end_year * 12 + ei.end_month) >= ?)';
        $args[] = $ym; $args[] = $ym;
    }
    try {
        $st = $pdo->prepare("
            SELECT ei.*, pi.code, pi.name, pi.kind, pi.taxable, pi.tax_treatment, pi.calc, pi.default_rate,
                   pi.default_amount, pi.prorate, e.full_name, e.staff_no, e.salary
            FROM payroll_employee_items ei
            JOIN payroll_pay_items pi ON pi.id = ei.item_id
            JOIN employees e ON e.id = ei.employee_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY e.full_name, FIELD(pi.kind, 'earning', 'benefit', 'deduction', 'employer'), pi.sort_order");
        $st->execute($args);
        return $st->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
}

/** One-off items for a month. */
function monthVariations(PDO $pdo, int $year, int $month, ?string $employeeId = null): array {
    try {
        $st = $pdo->prepare("
            SELECT v.*, pi.code, pi.name, pi.kind, pi.taxable, pi.tax_treatment, pi.calc, pi.default_rate,
                   pi.default_amount, e.full_name, e.staff_no, e.salary
            FROM payroll_variations v
            JOIN payroll_pay_items pi ON pi.id = v.item_id
            JOIN employees e ON e.id = v.employee_id
            WHERE v.period_year = ? AND v.period_month = ?" . ($employeeId ? ' AND v.employee_id = ?' : '') . "
            ORDER BY e.full_name, FIELD(pi.kind, 'earning', 'benefit', 'deduction', 'employer'), pi.sort_order, v.created_at");
        $st->execute($employeeId ? [$year, $month, $employeeId] : [$year, $month]);
        return $st->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
}

/** The lines a payslip was built from. */
function entryItems(PDO $pdo, string $entryId): array {
    try {
        $st = $pdo->prepare("SELECT * FROM payroll_entry_items WHERE entry_id = ?
                             ORDER BY FIELD(kind, 'earning', 'benefit', 'deduction', 'employer'), sort_order");
        $st->execute([$entryId]);
        return $st->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
}

/** Item lines summed into the figures the calculator takes. */
function payItemTotals(array $lines): array {
    $t = ['extra_earnings' => 0.0, 'nontax_earnings' => 0.0, 'benefits_in_kind' => 0.0,
          'pension_employee' => 0.0, 'pension_employer' => 0.0, 'item_deductions' => 0.0, 'item_insurance' => 0.0];
    foreach ($lines as $l) {
        $a = (float)$l['amount'];
        switch ($l['kind']) {
            case 'earning':   $t[(int)$l['taxable'] === 1 ? 'extra_earnings' : 'nontax_earnings'] += $a; break;
            case 'benefit':   $t['benefits_in_kind'] += $a; break;
            case 'employer':  $t['pension_employer'] += $a; break;
            case 'deduction':
                if ($l['tax_treatment'] === 'pension') { $t['pension_employee'] += $a; break; }
                $t['item_deductions'] += $a;
                if ($l['tax_treatment'] === 'insurance') $t['item_insurance'] += $a;
                break;
        }
    }
    return array_map(fn($v) => round($v, 2), $t);
}

/* ═══════════════════════════════════════════════════════════════════════
   WHO IS ON A MONTH'S PAYROLL
   ═══════════════════════════════════════════════════════════════════════ */

/** Monday–Friday days in a month that someone was employed. */
function payrollEmployedDays(?string $hire, ?string $exit, int $year, int $month): int {
    $start = sprintf('%04d-%02d-01', $year, $month);
    $end   = date('Y-m-t', strtotime($start));
    $from  = ($hire && $hire > $start) ? substr($hire, 0, 10) : $start;
    $to    = ($exit && $exit < $end) ? substr($exit, 0, 10) : $end;
    return $from > $to ? 0 : payrollWorkingDays($from, $to);
}

/**
 * Employees paid in a month: everyone active or on leave who had started by
 * the month's end, anyone who left during the month, and anyone whose final
 * dues are paid with it.
 */
function payrollEmployeesForMonth(PDO $pdo, int $year, int $month): array {
    $start = sprintf('%04d-%02d-01', $year, $month);
    $end   = date('Y-m-t', strtotime($start));
    $st = $pdo->prepare(payrollEmployeeSql() . "
        WHERE (e.hire_date IS NULL OR e.hire_date <= ?)
          AND (   e.status IN ('Active', 'On Leave')
               OR (e.termination_date IS NOT NULL AND e.termination_date >= ?)
               OR e.id IN (SELECT employee_id FROM payroll_final_dues
                           WHERE status IN ('Approved', 'Paid') AND pay_year = ? AND pay_month = ?))
        ORDER BY e.full_name
    ");
    $st->execute([$end, $start, $year, $month]);
    return $st->fetchAll();
}

/** One employee with their pay profile, whatever their status. */
function payrollEmployee(PDO $pdo, string $id): ?array {
    $st = $pdo->prepare(payrollEmployeeSql() . " WHERE e.id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** An employee with the pay profile the calculator reads. */
function payrollEmployeeSql(): string {
    return "
        SELECT e.id, e.full_name, e.staff_no, e.salary, e.status, e.hire_date, e.termination_date, e.department,
               e.role AS role_title, e.phone, e.email, e.id_number,
               COALESCE(tp.house_allowance, 0)     AS house_allowance,
               COALESCE(tp.transport_allowance, 0) AS transport_allowance,
               COALESCE(tp.medical_allowance, 0)   AS medical_allowance,
               COALESCE(tp.other_allowances, 0)    AS other_allowances,
               COALESCE(tp.helb_amount, 0)         AS helb_amount,
               COALESCE(tp.loan_amount, 0)         AS loan_amount,
               COALESCE(tp.insurance_premiums, 0)  AS insurance_premiums,
               COALESCE(tp.mortgage_interest, 0)   AS mortgage_interest,
               COALESCE(tp.nssf_type, 'new')       AS nssf_type,
               COALESCE(tp.use_shif, 1)            AS use_shif,
               COALESCE(tp.housing_levy_applies, 1) AS housing_levy_applies,
               tp.kra_pin, tp.nssf_number, tp.shif_number,
               COALESCE(tp.pay_method, 'Auto')     AS pay_method, tp.mpesa_phone
        FROM employees e
        LEFT JOIN employee_tax_profile tp ON tp.employee_id = e.id";
}

/* ═══════════════════════════════════════════════════════════════════════
   ONE PERSON'S PAY
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * Everything the run needs that is the same for every employee in a month.
 */
function payrollRunContext(PDO $pdo, string $periodId, int $year, int $month): array {
    $recurring = [];
    foreach (employeeRecurringItems($pdo, null, $year, $month) as $r) $recurring[$r['employee_id']][] = $r;
    $variations = [];
    foreach (monthVariations($pdo, $year, $month) as $v) $variations[$v['employee_id']][] = $v;
    $finals = [];
    if (function_exists('finalDuesForMonth')) {
        foreach (finalDuesForMonth($pdo, $year, $month) as $f) $finals[$f['employee_id']] = $f;
    }
    return [
        'period_id'   => $periodId,
        'year'        => $year,
        'month'       => $month,
        'commissions' => approvedCommissions($pdo, $year, $month),
        'unpaid'      => unpaidLeaveDays($pdo, $year, $month),
        'recoveries'  => dueRecoveries($pdo, $periodId, $year, $month),
        'on_register' => array_flip($pdo->query("SELECT DISTINCT employee_id FROM staff_loans WHERE kind = 'loan'")->fetchAll(PDO::FETCH_COLUMN)),
        'recurring'   => $recurring,
        'variations'  => $variations,
        'finals'      => $finals,
    ];
}

/**
 * Work out one employee's pay for the month.
 *
 * @return array{calc: array, lines: array, recover: array, notes: string[], type: string, final_id: ?string}
 */
function payrollComposeEntry(PDO $pdo, array $e, array $ctx): array {
    $Y      = $ctx['year'];
    $M      = $ctx['month'];
    $empId  = (string)$e['id'];
    $basic  = (float)$e['salary'];
    $final  = $ctx['finals'][$empId] ?? null;
    $exit   = $final ? (string)$final['exit_date'] : ($e['termination_date'] ?: null);
    $work   = workingDaysInMonth($Y, $M);
    $days   = payrollEmployedDays($e['hire_date'] ?? null, $exit, $Y, $M);
    $unpaid = min((float)$days, (float)($ctx['unpaid'][$empId] ?? 0));
    $notes  = [];
    $basicPaid = $basic * max(0.0, $days - $unpaid) / $work;
    $factor    = $days / $work;

    if ($days < $work) {
        $start = sprintf('%04d-%02d-01', $Y, $M);
        if (!empty($e['hire_date']) && $e['hire_date'] > $start) $notes[] = 'Joined ' . date('j M Y', strtotime($e['hire_date']));
        if ($exit && $exit <= date('Y-m-t', strtotime($start))) $notes[] = 'Left ' . date('j M Y', strtotime($exit));
        $notes[] = "Paid for {$days} of {$work} working days";
    }

    // ── Item lines ────────────────────────────────────────────────────
    $lines = [];
    $add = function (array $src, float $amount, ?float $qty, ?float $rate, string $source) use (&$lines) {
        if ($amount <= 0.004) return;
        $lines[] = [
            'item_id' => $src['item_id'] ?? null, 'code' => $src['code'] ?? null, 'name' => (string)$src['name'],
            'kind' => (string)$src['kind'], 'taxable' => (int)($src['taxable'] ?? 1), 'tax_treatment' => (string)($src['tax_treatment'] ?? 'none'),
            'quantity' => $qty, 'rate' => $rate, 'amount' => round($amount, 2), 'source' => $source,
        ];
    };
    foreach ($ctx['recurring'][$empId] ?? [] as $r) {
        $qty  = $r['quantity'] !== null ? (float)$r['quantity'] : null;
        $rate = $r['rate'] !== null ? (float)$r['rate'] : null;
        $amt  = payItemAmount($pdo, $r, $qty, $rate, $r['amount'] !== null ? (float)$r['amount'] : null, $basicPaid, $basic);
        if ((int)$r['prorate'] === 1 && $r['calc'] !== 'percent') $amt = round($amt * $factor, 2);
        $add($r, $amt, $qty, $rate ?? ($r['default_rate'] !== null ? (float)$r['default_rate'] : null), 'recurring');
    }
    foreach ($ctx['variations'][$empId] ?? [] as $v) {
        $qty  = $v['quantity'] !== null ? (float)$v['quantity'] : null;
        $rate = $v['rate'] !== null ? (float)$v['rate'] : null;
        $amt  = $v['calc'] === 'fixed' ? (float)$v['amount'] : payItemAmount($pdo, $v, $qty, $rate, (float)$v['amount'], $basicPaid, $basic);
        $add($v, $amt, $qty, $rate ?? ($v['default_rate'] !== null ? (float)$v['default_rate'] : null), 'variation');
    }
    if ($final) {
        foreach (finalDuesLines($pdo, $final, $basic) as $l) $add($l, (float)$l['amount'], $l['quantity'], $l['rate'], 'final');
        $notes[] = 'Final dues — ' . $final['exit_reason'];
    }
    $totals = payItemTotals($lines);

    // ── Recoveries ────────────────────────────────────────────────────
    $rec = $ctx['recoveries'][$empId] ?? ['loan' => 0.0, 'advance' => 0.0, 'items' => []];
    if ($final && (int)$final['recover_loans'] === 1) {
        $rec = finalDuesRecoveries($pdo, $empId, $ctx['period_id']);
    }
    $fixedLoan = isset($ctx['on_register'][$empId]) ? 0.0 : (float)$e['loan_amount'];

    $tp = $e;
    $tp['commission']        = $ctx['commissions'][$empId] ?? 0.0;
    $tp['unpaid_leave_days'] = $unpaid;
    $tp['employed_days']     = $days;
    $tp['loan_amount']       = $rec['loan'] + $fixedLoan;
    $tp['advance_deduction'] = $rec['advance'];
    $tp += $totals;
    foreach ($totals as $k => $v) $tp[$k] = $v;

    $c = calculateFullPayroll($basic, $tp, $Y, $M);

    // Keep take-home at a third of gross (Employment Act s.19); on exit, only
    // keep it from going below nil. Advances give way first, then loans.
    $floor = $final ? 0.0 : round($c['gross_pay'] / 3, 2);
    if ($rec['items'] && $c['net_pay'] < $floor) {
        $room  = max(0.0, $c['net_pay'] + $rec['loan'] + $rec['advance'] - $floor);
        $items = $rec['items'];
        usort($items, fn($a, $b) => ($b['kind'] === 'loan') <=> ($a['kind'] === 'loan'));
        $kept  = ['loan' => 0.0, 'advance' => 0.0];
        $owed  = 0.0;
        foreach ($items as $i => $it) {
            $take = round(min($it['amount'], $room), 2);
            $room = round($room - $take, 2);
            $owed += $it['amount'] - $take;
            $items[$i]['amount'] = $take;
            $kept[$it['kind'] === 'advance' ? 'advance' : 'loan'] += $take;
        }
        $rec['items']            = array_values(array_filter($items, fn($it) => $it['amount'] > 0));
        $tp['loan_amount']       = $kept['loan'] + $fixedLoan;
        $tp['advance_deduction'] = $kept['advance'];
        $c = calculateFullPayroll($basic, $tp, $Y, $M);
        $notes[] = $final
            ? 'Loans and advances recovered up to the dues available; ' . ksh($owed) . ' still owed.'
            : 'Loan/advance recovery limited so take-home stays at one third of gross (Employment Act s.19).';
    }

    return ['calc' => $c, 'lines' => $lines, 'recover' => $rec['items'], 'notes' => $notes,
            'type' => $final ? 'final' : 'regular', 'final_id' => $final['id'] ?? null];
}

/** Insert or update a payroll entry from a calculation. */
function payrollWriteEntry(PDO $pdo, ?string $entryId, string $periodId, string $employeeId, array $c, ?string $notes,
                           string $type = 'regular', ?string $finalId = null): string {
    $cols = payrollEntryColumns();
    if ($entryId) {
        $set = implode(', ', array_map(fn($k) => "`$k` = ?", $cols));
        $pdo->prepare("UPDATE payroll_entries SET $set, notes = ? WHERE id = ?")
            ->execute(array_merge(array_map(fn($k) => $c[$k] ?? 0, $cols), [$notes, $entryId]));
        return $entryId;
    }
    $id = generateUUID();
    $pdo->prepare("INSERT INTO payroll_entries (id, period_id, employee_id, " . implode(', ', array_map(fn($k) => "`$k`", $cols)) . ", notes, entry_type, final_dues_id)
                   VALUES (?, ?, ?, " . implode(', ', array_fill(0, count($cols), '?')) . ", ?, ?, ?)")
        ->execute(array_merge([$id, $periodId, $employeeId], array_map(fn($k) => $c[$k] ?? 0, $cols), [$notes, $type, $finalId]));
    return $id;
}

/**
 * Generate (or re-generate) a month's payroll: every employee on it, their
 * item lines, and the loan and advance instalments it recovers.
 *
 * @return array{count: int, limited: int, finals: int}
 */
function payrollGenerate(PDO $pdo, array $period): array {
    $periodId = (string)$period['id'];
    $Y        = (int)$period['period_year'];
    $M        = (int)$period['period_month'];
    $label    = periodLabel($Y, $M);
    $payDate  = $period['pay_date'] ?: date('Y-m-t', mktime(0, 0, 0, $M, 1, $Y));
    $emps     = payrollEmployeesForMonth($pdo, $Y, $M);
    $ctx      = payrollRunContext($pdo, $periodId, $Y, $M);
    $out      = ['count' => 0, 'limited' => 0, 'finals' => 0];

    $pdo->beginTransaction();
    try {
        $pdo->prepare("DELETE FROM staff_loan_payments WHERE period_id = ?")->execute([$periodId]);
        $pdo->prepare("DELETE FROM payroll_entries WHERE period_id = ?")->execute([$periodId]);

        $pay  = $pdo->prepare("INSERT INTO staff_loan_payments (id, loan_id, period_id, amount, paid_on, method, note)
                               VALUES (?, ?, ?, ?, ?, 'Payroll', ?)");
        $line = $pdo->prepare("INSERT INTO payroll_entry_items
                (id, entry_id, period_id, employee_id, item_id, code, name, kind, taxable, tax_treatment, quantity, rate, amount, source, sort_order)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

        foreach ($emps as $e) {
            $r = payrollComposeEntry($pdo, $e, $ctx);
            // Someone who left before the month with nothing due is not on it
            if ($r['type'] === 'regular' && $r['calc']['employed_days'] <= 0 && !$r['lines']) continue;

            $entryId = payrollWriteEntry($pdo, null, $periodId, (string)$e['id'], $r['calc'],
                                         $r['notes'] ? implode(' · ', $r['notes']) : null, $r['type'], $r['final_id']);
            foreach ($r['lines'] as $i => $l) {
                $line->execute([generateUUID(), $entryId, $periodId, $e['id'], $l['item_id'], $l['code'], mb_substr($l['name'], 0, 100),
                                $l['kind'], $l['taxable'], $l['tax_treatment'], $l['quantity'], $l['rate'], $l['amount'], $l['source'], $i]);
            }
            foreach ($r['recover'] as $it) {
                $pay->execute([generateUUID(), $it['loan_id'], $periodId, $it['amount'], $payDate,
                               'Payroll ' . $label . ($it['reference'] ? ' · ' . $it['reference'] : '')]);
            }
            if (str_contains(implode(' ', $r['notes']), 'recovery limited') || str_contains(implode(' ', $r['notes']), 'still owed')) $out['limited']++;
            if ($r['type'] === 'final') $out['finals']++;
            $out['count']++;
        }

        $pdo->prepare("UPDATE payroll_periods SET status = 'Processing', generated_by = ?, generated_at = NOW(), returned_note = NULL
                       WHERE id = ?")->execute([$_SESSION['user_id'] ?? null, $periodId]);
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }
    return $out;
}

/**
 * Recalculate one entry after a hand adjustment, keeping its item lines,
 * recoveries, commission, part month and unpaid leave.
 */
function payrollRecalcEntry(PDO $pdo, array $entry, array $period, float $basic, array $tp, ?string $notes): void {
    $lines = entryItems($pdo, (string)$entry['id']);
    $tp += payItemTotals($lines);
    foreach (payItemTotals($lines) as $k => $v) $tp[$k] = $v;
    $tp['commission']        = (float)$entry['commission'];
    $tp['unpaid_leave_days'] = (float)$entry['unpaid_leave_days'];
    $tp['employed_days']     = $entry['employed_days'] !== null ? (float)$entry['employed_days'] : null;
    if ($tp['employed_days'] === null) unset($tp['employed_days']);
    $tp['loan_amount']       = (float)$entry['loan_deduction'];
    $tp['advance_deduction'] = (float)$entry['advance_deduction'];
    $c = calculateFullPayroll($basic, $tp, (int)$period['period_year'], (int)$period['period_month']);
    payrollWriteEntry($pdo, (string)$entry['id'], (string)$entry['period_id'], (string)$entry['employee_id'], $c, $notes);
}
