<?php
/**
 * Payroll in the general ledger — Primelink Management System
 *
 *   Payroll approved     Dr Salaries & Wages                gross pay + reimbursements
 *                        Dr Employer Payroll Contributions  NSSF, Housing Levy, NITA, pension, cover
 *                           Cr PAYE / NSSF / SHIF / Housing Levy / NITA / HELB / Pension Payable
 *                           Cr Staff Loans & Advances       instalments recovered
 *                           Cr Other Payroll Deductions     SACCO, welfare, union…
 *                           Cr Net Salaries Payable         what staff are owed
 *   Staff paid           Dr Net Salaries Payable            Cr the bank account paid from
 *   Remittance paid      Dr the authority's payable         Cr the bank account paid from
 *   Loan paid out        Dr Staff Loans & Advances (incl. interest)
 *                           Cr bank (amount lent)  Cr Other Income (flat interest)
 *   Loan repaid by hand  Dr bank                            Cr Staff Loans & Advances
 *   Loan written off     Dr Other Expenses                  Cr Staff Loans & Advances
 *
 * Each document keeps one live journal in gl_postings, exactly as invoices and
 * receipts do: when it changes the journal is reversed and posted again, and
 * when it is undone the journal is reversed.
 *
 * A payroll posts once approved. Payrolls finalised before this was in place
 * post only when someone chooses to (they may already have been journalled by
 * hand); payments and remittances post once their payroll has.
 */

require_once __DIR__ . '/gl_posting.php';
require_once __DIR__ . '/payroll_pay.php';

/** The ledger account a company bank account posts to. */
function payrollGlBank(PDO $pdo, ?string $bankAccountId): string {
    if ($bankAccountId) {
        $st = $pdo->prepare("SELECT ledger_account_id FROM bank_accounts WHERE id = ?");
        $st->execute([$bankAccountId]);
        if ($id = glValidAccount($pdo, $st->fetchColumn() ?: null)) return $id;
    }
    return glAccount($pdo, 'cash');
}

/**
 * Bring a document's journal in line with its plan — post, re-post or
 * reverse. A null plan means it should not be in the ledger.
 */
function payrollGlApply(PDO $pdo, string $type, string $id, ?array $plan): bool {
    if (!glEnabled($pdo) || $id === '') return false;
    ensureGlSchema($pdo);

    if ($plan) {
        $plan['lines'] = array_values(array_filter($plan['lines'], fn($l) => abs($l[1]) > 0.004 || abs($l[2]) > 0.004));
        $plan['amount'] = round(array_sum(array_column($plan['lines'], 1)), 2);
        if ($plan['amount'] <= 0.004 || !glInScope($pdo, $plan['date'])) $plan = null;
    }
    $sig = $plan ? md5(json_encode(array_map(fn($l) => [$l[0], round($l[1], 2), round($l[2], 2)], $plan['lines']))) : '';

    return (bool)glTx($pdo, function () use ($pdo, $type, $id, $plan, $sig) {
        $st = $pdo->prepare("SELECT * FROM gl_postings WHERE source_type = ? AND source_id = ? FOR UPDATE");
        $st->execute([$type, $id]);
        $cur = $st->fetch() ?: null;

        if ($cur && $plan && $cur['k1'] === $sig && (string)$cur['entry_date'] === $plan['date']
            && abs((float)$cur['amount'] - $plan['amount']) < 0.005) {
            return false;
        }
        if (!$cur && !$plan) return false;
        if ($cur) glReverseJournal($pdo, (string)$cur['journal_entry_id'], $plan ? 'payroll figures changed' : 'payroll document undone');
        if (!$plan) {
            $pdo->prepare("DELETE FROM gl_postings WHERE id = ?")->execute([$cur['id']]);
            return true;
        }
        $jid = glPostJournal($pdo, $plan, $type, $id);
        if ($cur) {
            $pdo->prepare("UPDATE gl_postings SET journal_entry_id = ?, amount = ?, entry_date = ?, k1 = ?, posted_at = NOW() WHERE id = ?")
                ->execute([$jid, $plan['amount'], $plan['date'], $sig, $cur['id']]);
        } else {
            $pdo->prepare("INSERT INTO gl_postings (id, source_type, source_id, journal_entry_id, amount, entry_date, k1)
                           VALUES (?, ?, ?, ?, ?, ?, ?)")
                ->execute([generateUUID(), $type, $id, $jid, $plan['amount'], $plan['date'], $sig]);
        }
        return true;
    });
}

/** The live journal for a document, if any. */
function payrollGlPosting(PDO $pdo, string $type, string $id): ?array {
    try {
        $st = $pdo->prepare("SELECT g.*, j.reference FROM gl_postings g LEFT JOIN journal_entries j ON j.id = g.journal_entry_id
                             WHERE g.source_type = ? AND g.source_id = ?");
        $st->execute([$type, $id]);
        return $st->fetch() ?: null;
    } catch (PDOException $e) {
        return null;
    }
}

/* ═══════════════════════════════════════════════════════════════════════
   WHAT EACH DOCUMENT POSTS
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * The payroll journal for a period, or null when it should not be in the
 * ledger. With $preview, the journal it would post whatever its status.
 */
function payrollGlPeriodPlan(PDO $pdo, string $periodId, bool $preview = false): ?array {
    $st = $pdo->prepare("SELECT * FROM payroll_periods WHERE id = ?");
    $st->execute([$periodId]);
    $p = $st->fetch();
    if (!$p) return null;
    if (!$preview && ($p['status'] !== 'Finalised' || (int)($p['gl_post'] ?? 0) !== 1)) return null;

    $t = periodTotals($pdo, $periodId);
    if ($t['employees'] === 0) return null;

    // Employer items are owed to the pension scheme or, like medical cover, to someone else
    $employerOther = 0.0;
    $q = $pdo->prepare("SELECT code, name, SUM(amount) AS amount FROM payroll_entry_items
                        WHERE period_id = ? AND kind = 'employer' GROUP BY code, name");
    $q->execute([$periodId]);
    foreach ($q->fetchAll() as $i) {
        if ($i['code'] !== 'PENSIONER' && stripos((string)$i['name'], 'pension') === false) $employerOther += (float)$i['amount'];
    }
    $employerPension = max(0.0, $t['pension_employer'] - $employerOther);

    $Y = (int)$p['period_year'];
    $M = (int)$p['period_month'];
    $label = periodLabel($Y, $M);
    $nita  = $t['nita_employer'] > 0 ? $t['nita_employer'] : $t['paid_employees'] * NITA_LEVY;

    $dr = [
        [glAccount($pdo, 'pay_salaries'), round($t['gross_pay'] + $t['nontax_earnings'], 2), 0.0, "Gross pay — {$label}"],
        [glAccount($pdo, 'pay_employer'), round($t['nssf_employer'] + $t['housing_levy_employer'] + $nita + $t['pension_employer'], 2), 0.0,
         "Employer NSSF, Housing Levy, NITA and other contributions — {$label}"],
    ];
    $cr = [
        [glAccount($pdo, 'pay_paye'),    0.0, $t['paye'],                                       "PAYE withheld — {$label}"],
        [glAccount($pdo, 'pay_nssf'),    0.0, round($t['nssf_employee'] + $t['nssf_employer'], 2), "NSSF — {$label}"],
        [glAccount($pdo, 'pay_shif'),    0.0, $t['shif'],                                       "SHIF — {$label}"],
        [glAccount($pdo, 'pay_ahl'),     0.0, round($t['housing_levy'] + $t['housing_levy_employer'], 2), "Housing Levy — {$label}"],
        [glAccount($pdo, 'pay_nita'),    0.0, round($nita, 2),                                  "NITA levy — {$label}"],
        [glAccount($pdo, 'pay_helb'),    0.0, $t['helb'],                                       "HELB — {$label}"],
        [glAccount($pdo, 'pay_pension'), 0.0, round($t['pension_employee'] + $employerPension, 2), "Pension contributions — {$label}"],
        [glAccount($pdo, 'pay_loans'),   0.0, round($t['loan_deduction'] + $t['advance_deduction'], 2), "Loan and advance instalments recovered — {$label}"],
        [glAccount($pdo, 'pay_other'),   0.0, round($t['other_deductions'] + $t['item_deductions'] + $employerOther, 2),
         "SACCO, welfare and other deductions — {$label}"],
    ];
    $debits  = array_sum(array_column($dr, 1));
    $credits = array_sum(array_column($cr, 2));
    $net     = round($debits - $credits, 2);   // the balance is what staff are owed
    $cr[]    = [glAccount($pdo, 'pay_net'), 0.0, $net, "Net pay owed to staff — {$label}"];

    return [
        'date'      => date('Y-m-t', mktime(0, 0, 0, $M, 1, $Y)),
        'reference' => 'PAY-' . sprintf('%04d-%02d', $Y, $M),
        'amount'    => round($debits, 2),
        'narration' => "Payroll {$label} — {$t['employees']} staff, net pay " . ksh($t['net_pay']),
        'lines'     => array_merge($dr, $cr),
    ];
}

/** Is a period's payroll journal live? Payments and remittances post only then. */
function payrollGlPeriodPosted(PDO $pdo, string $periodId): bool {
    return payrollGlPosting($pdo, 'payroll', $periodId) !== null;
}

/** Net pay paid in one batch. */
function payrollGlBatchPlan(PDO $pdo, string $batchId): ?array {
    $st = $pdo->prepare("SELECT p.*, pp.period_year, pp.period_month FROM payroll_payments p
                         JOIN payroll_periods pp ON pp.id = p.period_id WHERE p.batch_id = ?");
    $st->execute([$batchId]);
    $rows = $st->fetchAll();
    if (!$rows || !payrollGlPeriodPosted($pdo, (string)$rows[0]['period_id'])) return null;

    $amount = round(array_sum(array_column($rows, 'amount')), 2);
    $first  = $rows[0];
    $label  = periodLabel((int)$first['period_year'], (int)$first['period_month']);
    $ref    = trim((string)$first['reference']);
    $what   = count($rows) === 1 ? '1 employee' : count($rows) . ' staff';
    return [
        'date'      => substr((string)$first['paid_on'], 0, 10),
        'reference' => 'SAL-' . sprintf('%04d%02d', (int)$first['period_year'], (int)$first['period_month']) . '-' . strtoupper(substr(str_replace('-', '', $batchId), 0, 4)),
        'amount'    => $amount,
        'narration' => "Net salaries paid — {$label}, {$what} by {$first['method']}" . ($ref !== '' ? " ({$ref})" : ''),
        'lines'     => [
            [glAccount($pdo, 'pay_net'), $amount, 0.0, "Net pay settled — {$label}"],
            [payrollGlBank($pdo, $first['bank_account_id'] ?? null), 0.0, $amount, "Salaries paid — {$label}"],
        ],
    ];
}

/** A statutory remittance. */
function payrollGlRemittancePlan(PDO $pdo, string $remittanceId): ?array {
    $st = $pdo->prepare("SELECT r.*, pp.period_year, pp.period_month FROM statutory_remittances r
                         JOIN payroll_periods pp ON pp.id = r.period_id WHERE r.id = ?");
    $st->execute([$remittanceId]);
    $r = $st->fetch();
    if (!$r || !payrollGlPeriodPosted($pdo, (string)$r['period_id'])) return null;

    $rule = ['PAYE' => 'pay_paye', 'NSSF' => 'pay_nssf', 'SHIF' => 'pay_shif', 'AHL' => 'pay_ahl', 'NITA' => 'pay_nita', 'HELB' => 'pay_helb'][$r['authority']] ?? 'pay_other';
    $label  = periodLabel((int)$r['period_year'], (int)$r['period_month']);
    $name   = STATUTORY_AUTHORITIES[$r['authority']]['label'] ?? $r['authority'];
    $amount = round((float)$r['amount'], 2);
    return [
        'date'      => substr((string)$r['paid_on'], 0, 10),
        'reference' => mb_substr('REM-' . $r['authority'] . '-' . sprintf('%04d%02d', (int)$r['period_year'], (int)$r['period_month']), 0, 50),
        'amount'    => $amount,
        'narration' => "{$name} remitted for {$label}" . (!empty($r['reference']) ? " ({$r['reference']})" : ''),
        'lines'     => [
            [glAccount($pdo, $rule), $amount, 0.0, "{$name} — {$label}"],
            [payrollGlBank($pdo, $r['bank_account_id'] ?? null), 0.0, $amount, "{$name} paid — {$label}"],
        ],
    ];
}

/** A staff loan or advance paid out. */
function payrollGlLoanPlan(PDO $pdo, string $loanId): ?array {
    $st = $pdo->prepare("SELECT l.*, e.full_name FROM staff_loans l JOIN employees e ON e.id = l.employee_id WHERE l.id = ?");
    $st->execute([$loanId]);
    $l = $st->fetch();
    if (!$l || empty($l['disbursed_on']) || in_array($l['status'], ['Pending', 'Rejected'], true)) return null;

    $principal = round((float)$l['principal'], 2);
    $total     = round(max((float)$l['total_repayable'], $principal), 2);
    $what      = $l['kind'] === 'advance' ? 'Salary advance' : (string)$l['loan_type'];
    $lines = [
        [glAccount($pdo, 'pay_loans'), $total, 0.0, "{$what} {$l['reference']} — {$l['full_name']}"],
        [payrollGlBank($pdo, $l['disburse_account_id'] ?? null), 0.0, $principal, "{$what} paid to {$l['full_name']}"],
    ];
    if ($total - $principal > 0.004) $lines[] = [glAccount($pdo, 'income_other'), 0.0, round($total - $principal, 2), "Interest on {$l['reference']}"];
    return [
        'date'      => substr((string)$l['disbursed_on'], 0, 10),
        'reference' => mb_substr((string)($l['reference'] ?: 'LOAN'), 0, 50),
        'amount'    => $total,
        'narration' => "{$what} {$l['reference']} paid to {$l['full_name']}" . (!empty($l['disburse_method']) ? " by {$l['disburse_method']}" : ''),
        'lines'     => $lines,
    ];
}

/** What is left on a written-off loan goes to expense. */
function payrollGlWriteOffPlan(PDO $pdo, string $loanId): ?array {
    $st = $pdo->prepare("SELECT l.*, e.full_name FROM staff_loans l JOIN employees e ON e.id = l.employee_id WHERE l.id = ?");
    $st->execute([$loanId]);
    $l = $st->fetch();
    if (!$l || $l['status'] !== 'Written Off' || !payrollGlPosting($pdo, 'loandisb', $loanId)) return null;
    $left = round((float)$l['total_repayable'] - loanRepaid($pdo, $loanId), 2);
    if ($left <= 0.004) return null;
    return [
        'date'      => date('Y-m-d'),
        'reference' => mb_substr('WO-' . ($l['reference'] ?: 'LOAN'), 0, 50),
        'amount'    => $left,
        'narration' => "Written off — {$l['reference']} owed by {$l['full_name']}",
        'lines'     => [
            [glAccount($pdo, 'pay_writeoff'), $left, 0.0, "Staff loan written off — {$l['full_name']}"],
            [glAccount($pdo, 'pay_loans'), 0.0, $left, "{$l['reference']} written off"],
        ],
    ];
}

/** A repayment made by hand (cash, M-Pesa, bank) rather than through payroll. */
function payrollGlRepaymentPlan(PDO $pdo, string $paymentId): ?array {
    $st = $pdo->prepare("SELECT p.*, l.reference AS loan_ref, l.kind, e.full_name FROM staff_loan_payments p
                         JOIN staff_loans l ON l.id = p.loan_id JOIN employees e ON e.id = l.employee_id
                         WHERE p.id = ? AND p.period_id IS NULL");
    $st->execute([$paymentId]);
    $p = $st->fetch();
    if (!$p || (float)$p['amount'] <= 0) return null;
    $amount = round((float)$p['amount'], 2);
    return [
        'date'      => substr((string)($p['paid_on'] ?: date('Y-m-d')), 0, 10),
        'reference' => mb_substr('RPY-' . ($p['loan_ref'] ?: 'LOAN'), 0, 50),
        'amount'    => $amount,
        'narration' => "Repayment on {$p['loan_ref']} by {$p['full_name']} ({$p['method']})",
        'lines'     => [
            [payrollGlBank($pdo, $p['bank_account_id'] ?? null), $amount, 0.0, "Received from {$p['full_name']}"],
            [glAccount($pdo, 'pay_loans'), 0.0, $amount, "Repayment on {$p['loan_ref']}"],
        ],
    ];
}

/* ═══════════════════════════════════════════════════════════════════════
   SYNC
   ═══════════════════════════════════════════════════════════════════════ */

/** Post or reverse a period's payroll journal and everything paid against it. */
function payrollGlSyncPeriod(PDO $pdo, string $periodId): void {
    if (!glEnabled($pdo)) return;
    try {
        payrollGlApply($pdo, 'payroll', $periodId, payrollGlPeriodPlan($pdo, $periodId));
        $st = $pdo->prepare("SELECT DISTINCT batch_id FROM payroll_payments WHERE period_id = ?");
        $st->execute([$periodId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $b) payrollGlApply($pdo, 'salarypay', (string)$b, payrollGlBatchPlan($pdo, (string)$b));
        $st = $pdo->prepare("SELECT id FROM statutory_remittances WHERE period_id = ?");
        $st->execute([$periodId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $r) payrollGlApply($pdo, 'statremit', (string)$r, payrollGlRemittancePlan($pdo, (string)$r));
    } catch (Throwable $e) {
        error_log('payroll ledger (period ' . $periodId . '): ' . $e->getMessage());
    }
}

/** Safe wrappers for the action handlers: a ledger problem never blocks payroll work. */
function payrollGlSync(PDO $pdo, string $type, string $id): void {
    if (!glEnabled($pdo) || $id === '') return;
    try {
        $plan = match ($type) {
            'salarypay' => payrollGlBatchPlan($pdo, $id),
            'statremit' => payrollGlRemittancePlan($pdo, $id),
            'loandisb'  => payrollGlLoanPlan($pdo, $id),
            'loanwo'    => payrollGlWriteOffPlan($pdo, $id),
            'loanrepay' => payrollGlRepaymentPlan($pdo, $id),
            default     => null,
        };
        payrollGlApply($pdo, $type, $id, $plan);
    } catch (Throwable $e) {
        error_log("payroll ledger ({$type} {$id}): " . $e->getMessage());
    }
}

/** How a source type reads on the journals page. */
function payrollGlSourceLabel(?string $type): ?string {
    return [
        'payroll'   => 'an approved payroll',
        'salarypay' => 'salaries paid',
        'statremit' => 'a statutory remittance',
        'loandisb'  => 'a staff loan paid out',
        'loanwo'    => 'a staff loan written off',
        'loanrepay' => 'a staff loan repayment',
    ][(string)$type] ?? null;
}
