<?php
/**
 * Paying staff — Primelink Management System
 *
 * After a payroll is approved, net pay is paid to each person by bank
 * transfer, M-Pesa, cash or cheque, from one of the company's accounts.
 * Payments made together are a batch — one debit on the bank statement — so
 * the cash book and the bank reconciliation show them as one line.
 *
 * Also here: how each employee is paid, and the checks a payroll has to pass
 * before it is approved.
 */

require_once __DIR__ . '/payroll_items.php';

const SALARY_PAY_METHODS = ['Bank Transfer', 'M-Pesa', 'Cash', 'Cheque'];

/* ═══════════════════════════════════════════════════════════════════════
   HOW EACH EMPLOYEE IS PAID
   ═══════════════════════════════════════════════════════════════════════ */

/** 07xx / +2547xx / 2547xx → 2547xxxxxxxx, or '' when it is not a Kenyan mobile number. */
function payrollMsisdn(?string $phone): string {
    $p = preg_replace('/\D+/', '', (string)$phone);
    if (preg_match('/^0([17]\d{8})$/', $p, $m))    return '254' . $m[1];
    if (preg_match('/^254([17]\d{8})$/', $p, $m))  return '254' . $m[1];
    if (preg_match('/^([17]\d{8})$/', $p, $m))     return '254' . $m[1];
    return '';
}

/**
 * How and where each employee is paid, keyed by employee id.
 *
 * The method set on the employee's pay profile wins; on 'Auto' a primary
 * account that is mobile money means M-Pesa, any other account a bank
 * transfer, and nothing on file leaves the method open.
 *
 * @return array<string, array{method: string, bank: ?array, phone: string, ready: bool, label: string, auto: bool}>
 */
function employeePayDetails(PDO $pdo, ?array $employeeIds = null): array {
    $banks = [];
    try {
        foreach ($pdo->query("SELECT * FROM employee_bank_details ORDER BY is_primary DESC, created_at")->fetchAll() as $b) {
            $banks[$b['employee_id']] ??= $b;
        }
    } catch (PDOException $e) {}

    $sql  = "SELECT e.id, e.phone, COALESCE(tp.pay_method, 'Auto') AS pay_method, tp.mpesa_phone
             FROM employees e LEFT JOIN employee_tax_profile tp ON tp.employee_id = e.id";
    $args = [];
    if ($employeeIds !== null) {
        if (!$employeeIds) return [];
        $sql .= " WHERE e.id IN (" . implode(',', array_fill(0, count($employeeIds), '?')) . ")";
        $args = array_values($employeeIds);
    }
    $st = $pdo->prepare($sql);
    $st->execute($args);

    $out = [];
    foreach ($st->fetchAll() as $e) {
        $bank   = $banks[$e['id']] ?? null;
        $mobile = $bank && (stripos((string)$bank['account_type'], 'mobile') !== false
                            || preg_match('/m-?pesa|airtel|mobile money/i', (string)$bank['bank_name']));
        $method = (string)$e['pay_method'];
        $auto   = !in_array($method, SALARY_PAY_METHODS, true);
        if ($auto) $method = $mobile ? 'M-Pesa' : ($bank ? 'Bank Transfer' : '');

        $phone = payrollMsisdn($e['mpesa_phone'] ?? '') ?: ($mobile ? payrollMsisdn($bank['account_no']) : '') ?: payrollMsisdn($e['phone'] ?? '');
        $ready = match ($method) {
            'Bank Transfer' => $bank && !$mobile && trim((string)$bank['account_no']) !== '',
            'M-Pesa'        => $phone !== '',
            'Cash', 'Cheque'=> true,
            default         => false,
        };
        $label = match ($method) {
            'Bank Transfer' => $bank ? trim($bank['bank_name'] . ' · ' . $bank['account_no']) : 'Bank — no account on file',
            'M-Pesa'        => $phone !== '' ? 'M-Pesa · +' . $phone : 'M-Pesa — no number on file',
            'Cash'          => 'Cash',
            'Cheque'        => 'Cheque',
            default         => 'No payment details',
        };
        $out[$e['id']] = ['method' => $method, 'bank' => $bank && !$mobile ? $bank : null, 'phone' => $phone,
                          'ready' => $ready, 'label' => $label, 'auto' => $auto];
    }
    return $out;
}

/* ═══════════════════════════════════════════════════════════════════════
   NET PAY PAYMENTS
   ═══════════════════════════════════════════════════════════════════════ */

/** What has been paid on each entry of a period, keyed by entry id. */
function periodPaidByEntry(PDO $pdo, string $periodId): array {
    try {
        $st = $pdo->prepare("SELECT entry_id, SUM(amount) AS paid, MAX(paid_on) AS last_paid, COUNT(*) AS n
                             FROM payroll_payments WHERE period_id = ? GROUP BY entry_id");
        $st->execute([$periodId]);
        $out = [];
        foreach ($st->fetchAll() as $r) $out[$r['entry_id']] = ['paid' => round((float)$r['paid'], 2), 'last' => $r['last_paid'], 'n' => (int)$r['n']];
        return $out;
    } catch (PDOException $e) {
        return [];
    }
}

/** Net pay paid so far for a period, and where that leaves it. */
function periodPaymentSummary(PDO $pdo, string $periodId): array {
    $net = 0.0; $paid = 0.0; $staff = 0; $done = 0;
    try {
        $st = $pdo->prepare("
            SELECT pe.id, pe.net_pay, COALESCE(SUM(p.amount), 0) AS paid
            FROM payroll_entries pe LEFT JOIN payroll_payments p ON p.entry_id = pe.id
            WHERE pe.period_id = ? GROUP BY pe.id, pe.net_pay");
        $st->execute([$periodId]);
        foreach ($st->fetchAll() as $r) {
            if ((float)$r['net_pay'] <= 0.004) continue;
            $staff++;
            $net  += (float)$r['net_pay'];
            $paid += min((float)$r['paid'], (float)$r['net_pay']);
            if ((float)$r['paid'] >= (float)$r['net_pay'] - 0.009) $done++;
        }
    } catch (PDOException $e) {}
    $status = $staff === 0 ? 'Nil' : ($done === $staff ? 'Paid' : ($paid > 0.004 ? 'Part paid' : 'Unpaid'));
    return ['net' => round($net, 2), 'paid' => round($paid, 2), 'unpaid' => round($net - $paid, 2),
            'staff' => $staff, 'paid_staff' => $done, 'status' => $status];
}

/**
 * Payment batches, newest first: one line per batch with its total, staff
 * count and the account it was paid from.
 */
function salaryBatches(PDO $pdo, ?string $periodId = null, int $limit = 200): array {
    try {
        $st = $pdo->prepare("
            SELECT p.batch_id, p.period_id, MIN(p.paid_on) AS paid_on, MAX(p.method) AS method, MAX(p.reference) AS reference,
                   MAX(p.bank_account_id) AS bank_account_id, SUM(p.amount) AS amount, COUNT(*) AS staff, MAX(p.created_at) AS created_at,
                   MAX(p.recorded_by) AS recorded_by, pp.period_year, pp.period_month,
                   ba.name AS account_name, ba.bank_name AS account_bank, ba.account_no AS account_no
            FROM payroll_payments p
            JOIN payroll_periods pp ON pp.id = p.period_id
            LEFT JOIN bank_accounts ba ON ba.id = p.bank_account_id
            " . ($periodId ? 'WHERE p.period_id = ?' : '') . "
            GROUP BY p.batch_id, p.period_id, pp.period_year, pp.period_month, ba.name, ba.bank_name, ba.account_no
            ORDER BY MAX(p.created_at) DESC
            LIMIT " . max(1, $limit));
        $st->execute($periodId ? [$periodId] : []);
        return $st->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
}

/** Has the bank reconciliation already cleared a salary batch? */
function salaryBatchCleared(PDO $pdo, string $batchId): bool {
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM bank_cleared WHERE source_type = 'salary' AND source_id = ?");
        $st->execute([$batchId]);
        return (int)$st->fetchColumn() > 0;
    } catch (PDOException $e) {
        return false;
    }
}

/* ═══════════════════════════════════════════════════════════════════════
   CHECKS BEFORE APPROVAL
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * What to look at before a payroll is approved.
 *
 *   error    stops approval      net pay below nil, take-home under a third of gross
 *   warning  should be fixed     no KRA PIN, no payment details, no NSSF or SHIF number
 *   info     worth a look        joiners, leavers, final dues, big changes on last month
 *
 * @return array{items: array, errors: int, warnings: int, info: int, by_entry: array}
 */
function payrollChecks(PDO $pdo, array $period, array $entries): array {
    $out = ['items' => [], 'errors' => 0, 'warnings' => 0, 'info' => 0, 'by_entry' => []];
    if (!$entries) return $out;

    // Last month's net pay, to spot big changes
    $prev = [];
    [$py, $pm] = (int)$period['period_month'] === 1 ? [(int)$period['period_year'] - 1, 12] : [(int)$period['period_year'], (int)$period['period_month'] - 1];
    try {
        $st = $pdo->prepare("SELECT pe.employee_id, pe.net_pay, pe.gross_pay FROM payroll_entries pe
                             JOIN payroll_periods pp ON pp.id = pe.period_id WHERE pp.period_year = ? AND pp.period_month = ?");
        $st->execute([$py, $pm]);
        foreach ($st->fetchAll() as $r) $prev[$r['employee_id']] = $r;
    } catch (PDOException $e) {}

    $pay = employeePayDetails($pdo, array_column($entries, 'employee_id'));

    $add = function (string $level, array $r, string $text) use (&$out) {
        $out['items'][] = ['level' => $level, 'entry_id' => $r['id'], 'employee_id' => $r['employee_id'], 'name' => $r['full_name'], 'text' => $text];
        $out[$level === 'error' ? 'errors' : ($level === 'warning' ? 'warnings' : 'info')]++;
        $out['by_entry'][$r['id']][] = $level;
    };

    foreach ($entries as $r) {
        $gross = (float)$r['gross_pay'];
        $net   = (float)$r['net_pay'];
        if ($net < -0.004) $add('error', $r, 'Deductions exceed pay — net pay is ' . ksh($net) . '.');
        elseif ($gross > 0 && $net < round($gross / 3, 2) - 0.009 && ($r['entry_type'] ?? 'regular') !== 'final') {
            $add('error', $r, 'Take-home ' . ksh($net, 0) . ' is under a third of gross (' . ksh($gross / 3, 0) . ') — Employment Act s.19.');
        }
        if ((float)$r['basic_salary'] <= 0) $add('warning', $r, 'No basic salary on the employee record.');
        if (trim((string)($r['kra_pin'] ?? '')) === '') $add('warning', $r, 'No KRA PIN — needed for the P10 return.');
        elseif (!preg_match('/^[AP]\d{9}[A-Z]$/i', trim((string)$r['kra_pin']))) $add('warning', $r, 'KRA PIN ' . $r['kra_pin'] . ' does not look valid.');
        if (trim((string)($r['nssf_number'] ?? '')) === '') $add('warning', $r, 'No NSSF number.');
        if (trim((string)($r['shif_number'] ?? '')) === '') $add('warning', $r, 'No SHIF number.');
        $p = $pay[$r['employee_id']] ?? null;
        if ($net > 0 && (!$p || !$p['ready'])) $add('warning', $r, 'No way to pay: ' . ($p['label'] ?? 'no payment details') . '.');

        if (($r['entry_type'] ?? '') === 'final') $add('info', $r, 'Final dues are paid in this payroll.');
        elseif ($r['employed_days'] !== null && (float)$r['employed_days'] < (float)$r['work_days']) {
            $add('info', $r, 'Part month: paid for ' . rtrim(rtrim((string)$r['employed_days'], '0'), '.') . ' of ' . (int)$r['work_days'] . ' working days.');
        }
        if (isset($prev[$r['employee_id']])) {
            $was = (float)$prev[$r['employee_id']]['net_pay'];
            if ($was > 0 && abs($net - $was) / $was > 0.15) {
                $add('info', $r, 'Net pay ' . ($net > $was ? 'up' : 'down') . ' ' . round(abs($net - $was) / $was * 100) . '% on last month (' . ksh($was, 0) . ' → ' . ksh($net, 0) . ').');
            }
        } elseif ($prev && ($r['entry_type'] ?? '') !== 'final') {
            $add('info', $r, 'Not on last month\'s payroll.');
        }
    }
    // Final dues that have been cancelled since the payroll was generated
    $finalIds = array_filter(array_column($entries, 'final_dues_id'));
    if ($finalIds) {
        try {
            $st = $pdo->prepare("SELECT id FROM payroll_final_dues WHERE status = 'Cancelled' AND id IN (" . implode(',', array_fill(0, count($finalIds), '?')) . ")");
            $st->execute(array_values($finalIds));
            $cancelled = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
            foreach ($entries as $r) {
                if (!empty($r['final_dues_id']) && isset($cancelled[$r['final_dues_id']])) {
                    $add('error', $r, 'Their final dues were cancelled after this payroll was generated — re-generate it.');
                }
            }
        } catch (PDOException $e) {}
    }

    // Anything that changes pay recorded after the payroll was generated
    if (!empty($period['generated_at'])) {
        $Y = (int)$period['period_year']; $M = (int)$period['period_month'];
        $since = [];
        $probe = [
            ['one-off item',    "SELECT COUNT(*) FROM payroll_variations WHERE period_year = ? AND period_month = ? AND created_at > ?", [$Y, $M]],
            ['recurring item',  "SELECT COUNT(*) FROM payroll_employee_items WHERE (start_year * 12 + start_month) <= ? AND created_at > ?", [ymIndex($Y, $M)]],
            ['commission',      "SELECT COUNT(*) FROM staff_commissions WHERE period_year = ? AND period_month = ? AND status = 'Approved' AND approved_at > ?", [$Y, $M]],
            ['final dues',      "SELECT COUNT(*) FROM payroll_final_dues WHERE pay_year = ? AND pay_month = ? AND status = 'Approved' AND approved_at > ?", [$Y, $M]],
        ];
        foreach ($probe as [$what, $sql, $args]) {
            try {
                $st = $pdo->prepare($sql);
                $st->execute(array_merge($args, [$period['generated_at']]));
                if (($n = (int)$st->fetchColumn()) > 0) $since[] = $n . ' ' . $what . ($n === 1 ? '' : 's');
            } catch (PDOException $e) {}
        }
        if ($since) {
            $out['items'][] = ['level' => 'warning', 'entry_id' => '', 'employee_id' => '', 'name' => 'Payroll',
                               'text' => implode(', ', $since) . ' added since it was generated — re-generate to include ' . (count($since) === 1 && str_starts_with($since[0], '1 ') ? 'it' : 'them') . '.'];
            $out['warnings']++;
        }
    }

    $order = ['error' => 0, 'warning' => 1, 'info' => 2];
    usort($out['items'], fn($a, $b) => [$order[$a['level']], $a['name']] <=> [$order[$b['level']], $b['name']]);
    return $out;
}

/** User names by id, for "prepared by / approved by". */
function payrollUserNames(PDO $pdo, array $ids): array {
    $ids = array_values(array_unique(array_filter($ids)));
    if (!$ids) return [];
    try {
        $st = $pdo->prepare("SELECT u.id, COALESCE(NULLIF(p.full_name, ''), u.email) AS name
                             FROM users u LEFT JOIN profiles p ON p.id = u.id
                             WHERE u.id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
        $st->execute($ids);
        return array_column($st->fetchAll(), 'name', 'id');
    } catch (PDOException $e) {
        return [];
    }
}
