<?php
if (defined('PRIMELINK_PAYROLL_CALC_LOADED')) return;
define('PRIMELINK_PAYROLL_CALC_LOADED', true);

/**
 * Kenya Payroll Engine — Primelink Management System
 *
 * Statutory rules are applied by PAY PERIOD, so re-running an old month uses
 * the law that applied then, and a new phase takes effect on its own date.
 *
 *   PAYE (from Jul 2023)   10% to 24,000 · 25% to 32,333 · 30% to 500,000 ·
 *                          32.5% to 800,000 · 35% above.  Personal relief 2,400.
 *   NSSF Act 2013          6% employee + 6% employer, Tier I up to the lower
 *                          earnings limit, Tier II up to the upper limit:
 *                            Feb 2023  6,000 / 18,000     Feb 2024  7,000 / 36,000
 *                            Feb 2025  8,000 / 72,000     Feb 2026  9,000 / 108,000
 *   SHIF (from Oct 2024)   2.75% of gross pay, minimum KSh 300 (NHIF bands before)
 *   Housing Levy           1.5% employee + 1.5% employer
 *   Tax Laws (Amendment)   From Dec 2024 SHIF and the Housing Levy are deducted
 *   Act 2024               before PAYE (replacing the 15% housing relief and the
 *                          NHIF insurance relief); mortgage interest deductible
 *                          up to 30,000 a month (25,000 before).
 *   Insurance relief       15% of qualifying premiums, max 5,000 a month
 *   NITA levy              Employer, KSh 50 per employee a month
 *
 * Every figure the payslip shows is returned, so the payslip, the payroll
 * register, the P9 and the statutory returns all read the same numbers.
 */

const PAYE_BANDS = [
    ['limit' =>   24000, 'rate' => 0.10],
    ['limit' =>    8333, 'rate' => 0.25],   // 24,001 – 32,333
    ['limit' =>  467667, 'rate' => 0.30],   // 32,334 – 500,000
    ['limit' =>  300000, 'rate' => 0.325],  // 500,001 – 800,000
    ['limit' => PHP_INT_MAX, 'rate' => 0.35],
];

const PERSONAL_RELIEF      = 2400.00;
const MAX_INSURANCE_RELIEF = 5000.00;
const MAX_HOUSING_RELIEF   = 9000.00;
const NSSF_RATE            = 0.06;
const NSSF_OLD_FLAT        = 200.00;
const SHIF_RATE            = 0.0275;
const SHIF_MINIMUM         = 300.00;
const HOUSING_LEVY_RATE    = 0.015;
const NITA_LEVY            = 50.00;

/** NSSF lower and upper earnings limits by phase start ('YYYY-MM' => [LEL, UEL]), newest first. */
const NSSF_PHASES = [
    '2026-02' => [9000.0, 108000.0],
    '2025-02' => [8000.0,  72000.0],
    '2024-02' => [7000.0,  36000.0],
    '2023-02' => [6000.0,  18000.0],
];

/* ═══════════════════════════════════════════════════════════════════════
   THE RULES IN FORCE FOR A PERIOD
   ═══════════════════════════════════════════════════════════════════════ */

function payrollRules(int $year, int $month): array {
    $ym = sprintf('%04d-%02d', $year, $month);

    $limits = null;
    $phase  = null;
    foreach (NSSF_PHASES as $from => $l) {
        if ($ym >= $from) { $limits = $l; $phase = $from; break; }
    }
    $reform = $ym >= '2024-12';

    return [
        'ym'               => $ym,
        'nssf_lel'         => $limits[0] ?? 0.0,
        'nssf_uel'         => $limits[1] ?? 0.0,
        'nssf_phase'       => $phase,
        'shif'             => $ym >= '2024-10',
        'ahl'              => $ym >= '2023-07',
        'reform'           => $reform,              // SHIF & AHL deductible before PAYE
        'ahl_relief'       => !$reform && $ym >= '2023-07',
        'mortgage_cap'     => $reform ? 30000.0 : 25000.0,
        'pension_cap'      => $reform ? 30000.0 : 20000.0,   // NSSF + registered pension, a month
        'personal_relief'  => PERSONAL_RELIEF,
    ];
}

/** Plain-language list of the rates a period was calculated on (shown beside payroll). */
function payrollRulesSummary(int $year, int $month): array {
    $r = payrollRules($year, $month);
    $out = [];
    $out[] = ['PAYE', '10% · 25% · 30% · 32.5% · 35% bands, personal relief KSh 2,400'];
    $out[] = $r['nssf_phase']
        ? ['NSSF', '6% + 6% · Tier I to KSh ' . number_format($r['nssf_lel']) . ' · Tier II to KSh ' . number_format($r['nssf_uel'])
                 . ' (max KSh ' . number_format($r['nssf_uel'] * NSSF_RATE, 2) . ' each)']
        : ['NSSF', 'KSh 200 flat (old scheme)'];
    $out[] = $r['shif']
        ? ['SHIF', '2.75% of gross, minimum KSh 300' . ($r['reform'] ? ' · deductible before PAYE' : '')]
        : ['NHIF', 'Graduated bands'];
    if ($r['ahl']) {
        $out[] = ['Housing Levy', '1.5% employee + 1.5% employer' . ($r['reform'] ? ' · deductible before PAYE' : ' · 15% relief')];
    }
    $out[] = ['NITA', 'KSh 50 per employee (employer)'];
    $out[] = ['Reliefs', 'Insurance 15% to KSh 5,000 · mortgage interest to KSh ' . number_format($r['mortgage_cap'])
                       . ' · NSSF + pension to KSh ' . number_format($r['pension_cap'])];
    return $out;
}

/** Monday–Friday days in a month. */
function workingDaysInMonth(int $year, int $month): int {
    $days = 0;
    $n    = (int)date('t', mktime(0, 0, 0, $month, 1, $year));
    for ($d = 1; $d <= $n; $d++) {
        if ((int)date('N', mktime(0, 0, 0, $month, $d, $year)) < 6) $days++;
    }
    return max(1, $days);
}

/* ═══════════════════════════════════════════════════════════════════════
   STATUTORY DEDUCTIONS
   ═══════════════════════════════════════════════════════════════════════ */

/** Old NHIF graduated bands (periods before October 2024). */
function oldNhifRate(float $gross): float {
    return match(true) {
        $gross <= 0     => 0,
        $gross < 6000   => 150,
        $gross < 8000   => 300,
        $gross < 12000  => 400,
        $gross < 15000  => 500,
        $gross < 20000  => 600,
        $gross < 25000  => 750,
        $gross < 30000  => 850,
        $gross < 35000  => 900,
        $gross < 40000  => 950,
        $gross < 45000  => 1000,
        $gross < 50000  => 1100,
        $gross < 60000  => 1200,
        $gross < 70000  => 1300,
        $gross < 80000  => 1400,
        $gross < 90000  => 1500,
        $gross < 100000 => 1600,
        default         => 1700,
    };
}

/** NSSF on pensionable pay. 'old' keeps the KSh 200 flat rate for anyone still on it. */
function calcNSSF(float $pay, ?array $rules = null, string $nssfType = 'new'): array {
    $rules ??= payrollRules((int)date('Y'), (int)date('n'));
    if ($nssfType === 'old' || !$rules['nssf_phase']) {
        $flat = $pay > 0 ? NSSF_OLD_FLAT : 0.0;
        return ['employee' => $flat, 'employer' => $flat, 'tier1' => $flat, 'tier2' => 0.0];
    }
    $tier1 = round(min(max(0.0, $pay), $rules['nssf_lel']) * NSSF_RATE, 2);
    $tier2 = round(max(0.0, min($pay, $rules['nssf_uel']) - $rules['nssf_lel']) * NSSF_RATE, 2);
    $total = round($tier1 + $tier2, 2);
    return ['employee' => $total, 'employer' => $total, 'tier1' => $tier1, 'tier2' => $tier2];
}

/**
 * SHIF 2.75% with the KSh 300 floor; NHIF bands for periods before October
 * 2024. The period decides — the old per-employee "use SHIF" switch is kept
 * only so existing profiles still load.
 */
function calcSHIF(float $gross, ?array $rules = null, bool $useShif = true): float {
    $rules ??= payrollRules((int)date('Y'), (int)date('n'));
    if ($gross <= 0) return 0.0;
    if ($rules['shif']) return max(SHIF_MINIMUM, round($gross * SHIF_RATE, 2));
    return (float)oldNhifRate($gross);
}

/**
 * Affordable Housing Levy: 1.5% of gross from the employee, matched by the
 * employer. $applies is false only for someone the Act does not cover (for
 * example a student on attachment), set on their tax profile.
 */
function calcHousingLevy(float $gross, ?array $rules = null, bool $applies = true): array {
    $rules ??= payrollRules((int)date('Y'), (int)date('n'));
    $amount = $rules['ahl'] && $applies ? round(max(0.0, $gross) * HOUSING_LEVY_RATE, 2) : 0.0;
    return ['employee' => $amount, 'employer' => $amount];
}

/**
 * PAYE on the period's rules.
 *
 * NSSF and contributions to a registered pension scheme are allowed together
 * up to the monthly cap; non-cash benefits are taxed but not paid in cash.
 *
 * @param array $in gross, nssf, shif, ahl, insurance_premiums, mortgage_interest, pension, benefits
 */
function calcPAYE(array $in, array $rules): array {
    $gross    = (float)$in['gross'] + max(0.0, (float)($in['benefits'] ?? 0));
    $nssf     = (float)$in['nssf'];
    $shif     = (float)$in['shif'];
    $ahl      = (float)$in['ahl'];
    $mortgage = min(max(0.0, (float)($in['mortgage_interest'] ?? 0)), $rules['mortgage_cap']);
    $pension  = max(0.0, (float)($in['pension'] ?? 0));
    $retire   = min($nssf + $pension, $rules['pension_cap'] ?? 20000.0);
    if ($pension <= 0) $retire = $nssf;   // NSSF alone is always allowed in full

    $allowable = $retire + $mortgage + ($rules['reform'] ? $shif + $ahl : 0.0);
    $taxable   = max(0.0, $gross - $allowable);

    $tax = 0.0;
    $rem = $taxable;
    foreach (PAYE_BANDS as $b) {
        if ($rem <= 0) break;
        $inBand = min($rem, (float)$b['limit']);
        $tax   += $inBand * $b['rate'];
        $rem   -= $inBand;
    }
    $tax = round($tax, 2);

    // Before the 2024 reform NHIF/SHIF counted toward insurance relief
    $premiums        = max(0.0, (float)($in['insurance_premiums'] ?? 0)) + ($rules['reform'] ? 0.0 : $shif);
    $personalRelief  = $taxable > 0 ? PERSONAL_RELIEF : 0.0;
    $insuranceRelief = min(round($premiums * 0.15, 2), MAX_INSURANCE_RELIEF);
    $housingRelief   = $rules['ahl_relief'] ? min(round($ahl * 0.15, 2), MAX_HOUSING_RELIEF) : 0.0;
    $relief          = $personalRelief + $insuranceRelief + $housingRelief;

    return [
        'allowable'          => round($allowable, 2),
        'retirement'         => round($retire, 2),
        'mortgage'           => round($mortgage, 2),
        'taxable'            => round($taxable, 2),
        'paye_before_relief' => $tax,
        'personal_relief'    => $personalRelief,
        'insurance_relief'   => $insuranceRelief,
        'housing_relief'     => $housingRelief,
        'total_relief'       => round($relief, 2),
        'paye'               => max(0.0, round($tax - $relief, 2)),
    ];
}

/* ═══════════════════════════════════════════════════════════════════════
   ONE EMPLOYEE'S PAY FOR A PERIOD
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * @param float $basicSalary contractual monthly basic
 * @param array $tp  allowances (house_allowance, transport_allowance, medical_allowance, other_allowances),
 *                   commission, unpaid_leave_days, helb_amount, loan_amount, advance_deduction,
 *                   other_deduction, insurance_premiums, mortgage_interest, nssf_type, use_shif,
 *                   housing_levy_applies (1 unless the employee is not liable for the levy),
 *                   and from the pay items:
 *                     employed_days     working days on the payroll this month (joiners and leavers);
 *                                       basic and the fixed allowances are paid for these days only
 *                     extra_earnings    taxable cash earnings (overtime, bonus, arrears, leave pay…)
 *                     nontax_earnings   cash paid that is not pay (per diem, mileage, reimbursements)
 *                     benefits_in_kind  taxable value of non-cash benefits (car, housing)
 *                     pension_employee  contribution to a registered scheme, allowed before tax
 *                     pension_employer  the employer's matching contribution (a cost, not a deduction)
 *                     item_deductions   deductions after tax (SACCO, welfare, union dues, insurance…)
 *                     item_insurance    of those, premiums that qualify for insurance relief
 */
function calculateFullPayroll(float $basicSalary, array $tp, ?int $year = null, ?int $month = null): array {
    $year  = $year  ?: (int)date('Y');
    $month = $month ?: (int)date('n');
    $rules = payrollRules($year, $month);

    // A part month is paid for the working days on the payroll; unpaid
    // leave comes off what is left. Both pro rata to the month's working days.
    $workDays   = workingDaysInMonth($year, $month);
    $employed   = max(0.0, min((float)$workDays, (float)($tp['employed_days'] ?? $workDays)));
    $factor     = $employed / $workDays;
    $prorata    = round($basicSalary * ($workDays - $employed) / $workDays, 2);
    $unpaidDays = max(0.0, min($employed, (float)($tp['unpaid_leave_days'] ?? 0)));
    $unpaid     = round($basicSalary * $unpaidDays / $workDays, 2);

    $part       = fn(string $k) => round((float)($tp[$k] ?? 0) * $factor, 2);
    $house      = $part('house_allowance');
    $transport  = $part('transport_allowance');
    $medical    = $part('medical_allowance');
    $other      = $part('other_allowances');
    $commission = (float)($tp['commission']       ?? 0);
    $extra      = (float)($tp['extra_earnings']   ?? 0);
    $nontax     = max(0.0, (float)($tp['nontax_earnings']  ?? 0));
    $benefits   = max(0.0, (float)($tp['benefits_in_kind'] ?? 0));
    $gross      = max(0.0, $basicSalary - $prorata - $unpaid + $house + $transport + $medical + $other + $commission + $extra);

    $pensionEe  = max(0.0, (float)($tp['pension_employee'] ?? 0));
    $pensionEr  = max(0.0, (float)($tp['pension_employer'] ?? 0));
    $itemDed    = max(0.0, (float)($tp['item_deductions']  ?? 0));

    $nssf    = calcNSSF($gross, $rules, (string)($tp['nssf_type'] ?? 'new'));
    $shif    = calcSHIF($gross, $rules, (bool)($tp['use_shif'] ?? true));
    $housing = calcHousingLevy($gross, $rules, (bool)($tp['housing_levy_applies'] ?? true));
    $tax     = calcPAYE([
        'gross'              => $gross,
        'benefits'           => $benefits,
        'nssf'               => $nssf['employee'],
        'pension'            => $pensionEe,
        'shif'               => $shif,
        'ahl'                => $housing['employee'],
        'insurance_premiums' => (float)($tp['insurance_premiums'] ?? 0) + max(0.0, (float)($tp['item_insurance'] ?? 0)),
        'mortgage_interest'  => (float)($tp['mortgage_interest']  ?? 0),
    ], $rules);

    $helb     = (float)($tp['helb_amount']       ?? 0);
    $loan     = (float)($tp['loan_amount']       ?? 0);
    $advance  = (float)($tp['advance_deduction'] ?? 0);
    $otherDed = (float)($tp['other_deduction']   ?? 0);

    $statutory = $nssf['employee'] + $shif + $housing['employee'] + $tax['paye'];
    $totalDed  = $statutory + $helb + $loan + $advance + $otherDed + $pensionEe + $itemDed;
    $nita      = $gross > 0 ? NITA_LEVY : 0.0;

    return [
        'basic_salary'           => round($basicSalary, 2),
        'work_days'              => $workDays,
        'employed_days'          => round($employed, 1),
        'prorata_deduction'      => $prorata,
        'unpaid_leave_days'      => round($unpaidDays, 1),
        'unpaid_leave_deduction' => $unpaid,
        'house_allowance'        => round($house, 2),
        'transport_allowance'    => round($transport, 2),
        'medical_allowance'      => round($medical, 2),
        'other_allowances'       => round($other, 2),
        'commission'             => round($commission, 2),
        'extra_earnings'         => round($extra, 2),
        'gross_pay'              => round($gross, 2),
        'nontax_earnings'        => round($nontax, 2),
        'benefits_in_kind'       => round($benefits, 2),
        'total_earnings'         => round($gross + $nontax, 2),
        'nssf_employee'          => $nssf['employee'],
        'nssf_employer'          => $nssf['employer'],
        'nssf_tier1'             => $nssf['tier1'],
        'nssf_tier2'             => $nssf['tier2'],
        'shif'                   => round($shif, 2),
        'housing_levy'           => $housing['employee'],
        'housing_levy_employer'  => $housing['employer'],
        'mortgage_deduction'     => $tax['mortgage'],
        'pension_relief'         => $tax['retirement'],
        'allowable_deductions'   => $tax['allowable'],
        'taxable_pay'            => $tax['taxable'],
        'paye_before_relief'     => $tax['paye_before_relief'],
        'personal_relief'        => $tax['personal_relief'],
        'insurance_relief'       => $tax['insurance_relief'],
        'housing_relief'         => $tax['housing_relief'],
        'paye'                   => $tax['paye'],
        'helb'                   => round($helb, 2),
        'loan_deduction'         => round($loan, 2),
        'advance_deduction'      => round($advance, 2),
        'other_deductions'       => round($otherDed, 2),
        'pension_employee'       => round($pensionEe, 2),
        'item_deductions'        => round($itemDed, 2),
        'statutory_deductions'   => round($statutory, 2),
        'total_deductions'       => round($totalDed, 2),
        'net_pay'                => round($gross + $nontax - $totalDed, 2),
        'pension_employer'       => round($pensionEr, 2),
        'nita_employer'          => $nita,
        'employer_cost'          => round($gross + $nontax + $nssf['employer'] + $housing['employer'] + $nita + $pensionEr, 2),
    ];
}

/* ═══════════════════════════════════════════════════════════════════════
   TABLES
   ═══════════════════════════════════════════════════════════════════════ */

function payrollEnsureColumn(PDO $pdo, string $table, string $column, string $definition): void {
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.columns
                             WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?");
        $st->execute([$table, $column]);
        if ((int)$st->fetchColumn() > 0) return;
        $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN `{$column}` {$definition}");
    } catch (PDOException $e) {}
}

function ensurePayrollTables(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;

    $sqls = [
        "CREATE TABLE IF NOT EXISTS employee_tax_profile (
            employee_id         VARCHAR(36) NOT NULL PRIMARY KEY,
            kra_pin             VARCHAR(20)  NULL,
            nssf_number         VARCHAR(30)  NULL,
            shif_number         VARCHAR(30)  NULL,
            house_allowance     DECIMAL(15,2) NOT NULL DEFAULT 0,
            transport_allowance DECIMAL(15,2) NOT NULL DEFAULT 0,
            medical_allowance   DECIMAL(15,2) NOT NULL DEFAULT 0,
            other_allowances    DECIMAL(15,2) NOT NULL DEFAULT 0,
            helb_amount         DECIMAL(15,2) NOT NULL DEFAULT 0,
            loan_amount         DECIMAL(15,2) NOT NULL DEFAULT 0,
            insurance_premiums  DECIMAL(15,2) NOT NULL DEFAULT 0,
            mortgage_interest   DECIMAL(15,2) NOT NULL DEFAULT 0,
            nssf_type           VARCHAR(10)  NOT NULL DEFAULT 'new',
            use_shif            TINYINT(1)   NOT NULL DEFAULT 1,
            FOREIGN KEY (employee_id) REFERENCES employees(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS payroll_periods (
            id           VARCHAR(36)  NOT NULL PRIMARY KEY,
            period_year  SMALLINT     NOT NULL,
            period_month TINYINT      NOT NULL,
            status       VARCHAR(20)  NOT NULL DEFAULT 'Draft',
            notes        TEXT         NULL,
            created_by   VARCHAR(36)  NULL,
            processed_at TIMESTAMP    NULL,
            created_at   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_period (period_year, period_month)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS payroll_entries (
            id                   VARCHAR(36)   NOT NULL PRIMARY KEY,
            period_id            VARCHAR(36)   NOT NULL,
            employee_id          VARCHAR(36)   NOT NULL,
            basic_salary         DECIMAL(15,2) NOT NULL DEFAULT 0,
            house_allowance      DECIMAL(15,2) NOT NULL DEFAULT 0,
            transport_allowance  DECIMAL(15,2) NOT NULL DEFAULT 0,
            medical_allowance    DECIMAL(15,2) NOT NULL DEFAULT 0,
            other_allowances     DECIMAL(15,2) NOT NULL DEFAULT 0,
            gross_pay            DECIMAL(15,2) NOT NULL DEFAULT 0,
            nssf_employee        DECIMAL(15,2) NOT NULL DEFAULT 0,
            nssf_employer        DECIMAL(15,2) NOT NULL DEFAULT 0,
            shif                 DECIMAL(15,2) NOT NULL DEFAULT 0,
            housing_levy         DECIMAL(15,2) NOT NULL DEFAULT 0,
            housing_levy_employer DECIMAL(15,2) NOT NULL DEFAULT 0,
            paye                 DECIMAL(15,2) NOT NULL DEFAULT 0,
            taxable_pay          DECIMAL(15,2) NOT NULL DEFAULT 0,
            paye_before_relief   DECIMAL(15,2) NOT NULL DEFAULT 0,
            personal_relief      DECIMAL(15,2) NOT NULL DEFAULT 0,
            insurance_relief     DECIMAL(15,2) NOT NULL DEFAULT 0,
            helb                 DECIMAL(15,2) NOT NULL DEFAULT 0,
            loan_deduction       DECIMAL(15,2) NOT NULL DEFAULT 0,
            advance_deduction    DECIMAL(15,2) NOT NULL DEFAULT 0,
            other_deductions     DECIMAL(15,2) NOT NULL DEFAULT 0,
            total_deductions     DECIMAL(15,2) NOT NULL DEFAULT 0,
            net_pay              DECIMAL(15,2) NOT NULL DEFAULT 0,
            notes                TEXT          NULL,
            created_at           TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uniq_entry (period_id, employee_id),
            FOREIGN KEY (period_id)   REFERENCES payroll_periods(id) ON DELETE CASCADE,
            FOREIGN KEY (employee_id) REFERENCES employees(id)        ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    foreach ($sqls as $sql) { try { $pdo->exec($sql); } catch (PDOException $e) {} }

    // Columns added with commissions, unpaid leave and the 2024 tax reform,
    // then with pay items, part months, approval and final dues
    $cacheKey = 'pl_payroll_schema_v4';
    if (!empty($_SESSION[$cacheKey])) return;
    foreach ([
        'work_days'              => 'TINYINT NOT NULL DEFAULT 0',
        'employed_days'          => 'DECIMAL(5,1) NULL',
        'prorata_deduction'      => 'DECIMAL(15,2) NOT NULL DEFAULT 0',
        'extra_earnings'         => 'DECIMAL(15,2) NOT NULL DEFAULT 0',
        'nontax_earnings'        => 'DECIMAL(15,2) NOT NULL DEFAULT 0',
        'benefits_in_kind'       => 'DECIMAL(15,2) NOT NULL DEFAULT 0',
        'total_earnings'         => 'DECIMAL(15,2) NOT NULL DEFAULT 0',
        'pension_relief'         => 'DECIMAL(15,2) NOT NULL DEFAULT 0',
        'pension_employee'       => 'DECIMAL(15,2) NOT NULL DEFAULT 0',
        'item_deductions'        => 'DECIMAL(15,2) NOT NULL DEFAULT 0',
        'pension_employer'       => 'DECIMAL(15,2) NOT NULL DEFAULT 0',
        'entry_type'             => "VARCHAR(10) NOT NULL DEFAULT 'regular'",
        'final_dues_id'          => 'VARCHAR(36) NULL',
    ] as $col => $def) {
        payrollEnsureColumn($pdo, 'payroll_entries', $col, $def);
    }
    foreach ([
        'pay_date'       => 'DATE NULL',
        'submitted_by'   => 'VARCHAR(36) NULL',
        'submitted_at'   => 'DATETIME NULL',
        'approved_by'    => 'VARCHAR(36) NULL',
        'approved_at'    => 'DATETIME NULL',
        'returned_note'  => 'VARCHAR(255) NULL',
        'generated_by'   => 'VARCHAR(36) NULL',
        'generated_at'   => 'DATETIME NULL',
    ] as $col => $def) {
        payrollEnsureColumn($pdo, 'payroll_periods', $col, $def);
    }
    foreach ([
        'pay_method'  => "VARCHAR(12) NOT NULL DEFAULT 'Auto'",
        'mpesa_phone' => 'VARCHAR(20) NULL',
        'housing_levy_applies' => 'TINYINT(1) NOT NULL DEFAULT 1',   // the Affordable Housing Levy is deducted
    ] as $col => $def) {
        payrollEnsureColumn($pdo, 'employee_tax_profile', $col, $def);
    }
    foreach ([
        'unpaid_leave_days'      => 'DECIMAL(5,1) NOT NULL DEFAULT 0',
        'unpaid_leave_deduction' => 'DECIMAL(15,2) NOT NULL DEFAULT 0',
        'commission'             => 'DECIMAL(15,2) NOT NULL DEFAULT 0',
        'nssf_tier1'             => 'DECIMAL(15,2) NOT NULL DEFAULT 0',
        'nssf_tier2'             => 'DECIMAL(15,2) NOT NULL DEFAULT 0',
        'mortgage_deduction'     => 'DECIMAL(15,2) NOT NULL DEFAULT 0',
        'allowable_deductions'   => 'DECIMAL(15,2) NOT NULL DEFAULT 0',
        'housing_relief'         => 'DECIMAL(15,2) NOT NULL DEFAULT 0',
        'statutory_deductions'   => 'DECIMAL(15,2) NOT NULL DEFAULT 0',
        'nita_employer'          => 'DECIMAL(15,2) NOT NULL DEFAULT 0',
        'employer_cost'          => 'DECIMAL(15,2) NOT NULL DEFAULT 0',
    ] as $col => $def) {
        payrollEnsureColumn($pdo, 'payroll_entries', $col, $def);
    }
    $_SESSION[$cacheKey] = 1;
}

/** The columns calculateFullPayroll() returns that are stored on an entry, in order. */
function payrollEntryColumns(): array {
    return [
        'basic_salary', 'work_days', 'employed_days', 'prorata_deduction', 'unpaid_leave_days', 'unpaid_leave_deduction',
        'house_allowance', 'transport_allowance', 'medical_allowance', 'other_allowances', 'commission', 'extra_earnings',
        'gross_pay', 'nontax_earnings', 'benefits_in_kind', 'total_earnings',
        'nssf_employee', 'nssf_employer', 'nssf_tier1', 'nssf_tier2',
        'shif', 'housing_levy', 'housing_levy_employer',
        'mortgage_deduction', 'pension_relief', 'allowable_deductions', 'taxable_pay', 'paye_before_relief',
        'personal_relief', 'insurance_relief', 'housing_relief', 'paye',
        'helb', 'loan_deduction', 'advance_deduction', 'other_deductions', 'pension_employee', 'item_deductions',
        'statutory_deductions', 'total_deductions', 'net_pay', 'pension_employer', 'nita_employer', 'employer_cost',
    ];
}

/** Entry columns that are counts, not money, so are left out of totals. */
const PAYROLL_COUNT_COLUMNS = ['unpaid_leave_days', 'work_days', 'employed_days'];

function monthName(int $m): string {
    return date('F', mktime(0, 0, 0, $m, 1));
}
