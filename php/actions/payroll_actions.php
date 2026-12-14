<?php
/**
 * Payroll actions — Primelink Management System
 *
 * Periods        create_period · generate_payroll · update_entry · finalise_period · reopen_period · delete_period
 * Tax profile    save_tax_profile
 * Loans/advances save_loan · approve_loan · reject_loan · suspend_loan · resume_loan · write_off_loan
 *                record_loan_payment · delete_loan
 * Commissions    save_commission · approve_commission · reject_commission · approve_all_commissions · delete_commission
 * Remittances    record_remittance · clear_remittance
 * Performance    create_appraisal · save_appraisal · delete_appraisal
 */

require_once __DIR__ . '/../includes/auth.php';
requireRole(['admin', 'staff']);

require_once __DIR__ . '/../includes/payroll_extras.php';
require_once __DIR__ . '/../includes/audit.php';

ensurePayrollExtras($pdo);

$action = trim($_POST['action'] ?? '');

// ── helpers ─────────────────────────────────────────────────────────────────
function pd(string $k, $def = ''): string { return trim((string)($_POST[$k] ?? $def)); }
function pf(string $k, float $def = 0.0): float { return (float)($_POST[$k] ?? $def); }

/** Where to go back to: a page of this app, given relative to php/ (with or without "../"). */
function payrollBack(string $fallback = 'payroll.php'): string {
    $r = preg_replace('#^(\.\./)+#', '', trim((string)($_POST['_redirect'] ?? '')));
    if (!preg_match('/^[a-z0-9_]+\.php(\?[^\s<>"\'\\\\]*)?$/i', (string)$r)) $r = $fallback;
    return '../' . $r;
}

function flashRedirect(string $url, string $type, string $msg): void {
    $sep = str_contains($url, '?') ? '&' : '?';
    header("Location: {$url}{$sep}{$type}=" . urlencode($msg));
    exit();
}

/** Stop unless the user may change payroll. */
function needPayrollRight(PDO $pdo, string $action = 'edit'): void {
    if (!payrollCan($pdo, $action)) flashRedirect(payrollBack(), 'error', 'You do not have permission to do that.');
}

function currentUserName(PDO $pdo): string {
    $u = getCurrentUser($pdo);
    return trim((string)($u['full_name'] ?? '')) ?: 'Administrator';
}

function loadPeriod(PDO $pdo, string $id): ?array {
    $st = $pdo->prepare("SELECT * FROM payroll_periods WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** 'YYYY-MM' → [year, month], or null. */
function parseYm(string $ym): ?array {
    if (!preg_match('/^(\d{4})-(\d{2})$/', $ym, $m)) return null;
    $y = (int)$m[1]; $mo = (int)$m[2];
    return ($y >= 2020 && $y <= 2099 && $mo >= 1 && $mo <= 12) ? [$y, $mo] : null;
}

/** Insert or update a payroll entry from a calculation. */
function writeEntry(PDO $pdo, ?string $entryId, string $periodId, string $employeeId, array $c, ?string $notes): string {
    $cols = payrollEntryColumns();
    if ($entryId) {
        $set = implode(', ', array_map(fn($k) => "`$k` = ?", $cols));
        $pdo->prepare("UPDATE payroll_entries SET $set, notes = ? WHERE id = ?")
            ->execute(array_merge(array_map(fn($k) => $c[$k], $cols), [$notes, $entryId]));
        return $entryId;
    }
    $id = generateUUID();
    $pdo->prepare("INSERT INTO payroll_entries (id, period_id, employee_id, " . implode(', ', array_map(fn($k) => "`$k`", $cols)) . ", notes)
                   VALUES (?, ?, ?, " . implode(', ', array_fill(0, count($cols), '?')) . ", ?)")
        ->execute(array_merge([$id, $periodId, $employeeId], array_map(fn($k) => $c[$k], $cols), [$notes]));
    return $id;
}

/* ═══════════════════════════════════════════════════════════════════════
   PERIODS
   ═══════════════════════════════════════════════════════════════════════ */

if ($action === 'create_period') {
    needPayrollRight($pdo, 'create');
    $year  = (int)pd('period_year');
    $month = (int)pd('period_month');
    if ($year < 2020 || $year > 2099 || $month < 1 || $month > 12) {
        flashRedirect(payrollBack(), 'error', 'Choose a valid month and year.');
    }
    $existing = $pdo->prepare("SELECT id FROM payroll_periods WHERE period_year = ? AND period_month = ?");
    $existing->execute([$year, $month]);
    if ($row = $existing->fetch()) {
        flashRedirect("../payroll_period.php?id={$row['id']}", 'success', periodLabel($year, $month) . ' already exists — opened it.');
    }
    $id = generateUUID();
    $pdo->prepare("INSERT INTO payroll_periods (id, period_year, period_month, notes, created_by) VALUES (?, ?, ?, ?, ?)")
        ->execute([$id, $year, $month, pd('notes') ?: null, $_SESSION['user_id']]);
    logAction($pdo, 'create', 'payroll', $id, 'Created payroll period ' . periodLabel($year, $month));
    flashRedirect("../payroll_period.php?id={$id}", 'success', 'Payroll period created. Generate it when the month\'s commissions, leave and advances are in.');
}

/**
 * Work out every active employee's pay for the period, from salary and tax
 * profile plus the month's approved commissions, unpaid leave and loan and
 * advance instalments. Re-running replaces the period's entries.
 *
 * Recoveries are trimmed so take-home pay stays at least a third of gross
 * (Employment Act s.19): advances give way first, then loans.
 */
if ($action === 'generate_payroll') {
    needPayrollRight($pdo, 'edit');
    $periodId = pd('period_id');
    $period   = loadPeriod($pdo, $periodId);
    if (!$period) flashRedirect('../payroll.php', 'error', 'Period not found.');
    if ($period['status'] === 'Finalised') flashRedirect("../payroll_period.php?id={$periodId}", 'error', 'This period is finalised. Reopen it first.');

    $Y = (int)$period['period_year'];
    $M = (int)$period['period_month'];

    $emps = $pdo->query("
        SELECT e.id, e.full_name, e.salary,
               COALESCE(tp.house_allowance, 0)     AS house_allowance,
               COALESCE(tp.transport_allowance, 0) AS transport_allowance,
               COALESCE(tp.medical_allowance, 0)   AS medical_allowance,
               COALESCE(tp.other_allowances, 0)    AS other_allowances,
               COALESCE(tp.helb_amount, 0)         AS helb_amount,
               COALESCE(tp.loan_amount, 0)         AS loan_amount,
               COALESCE(tp.insurance_premiums, 0)  AS insurance_premiums,
               COALESCE(tp.mortgage_interest, 0)   AS mortgage_interest,
               COALESCE(tp.nssf_type, 'new')       AS nssf_type,
               COALESCE(tp.use_shif, 1)            AS use_shif
        FROM employees e
        LEFT JOIN employee_tax_profile tp ON tp.employee_id = e.id
        WHERE e.status IN ('Active', 'On Leave')
        ORDER BY e.full_name
    ")->fetchAll();

    $commissions = approvedCommissions($pdo, $Y, $M);
    $unpaid      = unpaidLeaveDays($pdo, $Y, $M);
    $recoveries  = dueRecoveries($pdo, $periodId, $Y, $M);
    $onRegister  = array_flip($pdo->query("SELECT DISTINCT employee_id FROM staff_loans WHERE kind = 'loan'")->fetchAll(PDO::FETCH_COLUMN));
    $payDate     = date('Y-m-t', mktime(0, 0, 0, $M, 1, $Y));
    $label       = periodLabel($Y, $M);

    $count   = 0;
    $limited = 0;
    try {
        $pdo->beginTransaction();
        $pdo->prepare("DELETE FROM staff_loan_payments WHERE period_id = ?")->execute([$periodId]);
        $pdo->prepare("DELETE FROM payroll_entries WHERE period_id = ?")->execute([$periodId]);

        $pay = $pdo->prepare("INSERT INTO staff_loan_payments (id, loan_id, period_id, amount, paid_on, method, note)
                              VALUES (?, ?, ?, ?, ?, 'Payroll', ?)");

        foreach ($emps as $e) {
            $empId = (string)$e['id'];
            $rec   = $recoveries[$empId] ?? ['loan' => 0.0, 'advance' => 0.0, 'items' => []];

            $tp = $e;
            $tp['commission']        = $commissions[$empId] ?? 0.0;
            $tp['unpaid_leave_days'] = $unpaid[$empId] ?? 0;
            // A loan in the register replaces the old fixed "loan repayment" on the tax profile
            $tp['loan_amount']       = $rec['loan'] + (isset($onRegister[$empId]) ? 0.0 : (float)$e['loan_amount']);
            $tp['advance_deduction'] = $rec['advance'];

            $c     = calculateFullPayroll((float)$e['salary'], $tp, $Y, $M);
            $notes = null;

            // Keep at least a third of gross as take-home
            $floor = round($c['gross_pay'] / 3, 2);
            if ($rec['items'] && $c['net_pay'] < $floor) {
                $room    = max(0.0, $c['net_pay'] + $rec['loan'] + $rec['advance'] - $floor);
                $items   = $rec['items'];
                usort($items, fn($a, $b) => ($a['kind'] === 'loan') <=> ($b['kind'] === 'loan'));   // loans keep priority
                $items   = array_reverse($items);
                $kept    = ['loan' => 0.0, 'advance' => 0.0];
                foreach ($items as $i => $it) {
                    $take = round(min($it['amount'], $room), 2);
                    $room = round($room - $take, 2);
                    $items[$i]['amount'] = $take;
                    $kept[$it['kind'] === 'advance' ? 'advance' : 'loan'] += $take;
                }
                $rec['items']            = array_values(array_filter($items, fn($it) => $it['amount'] > 0));
                $tp['loan_amount']       = $kept['loan'] + (isset($onRegister[$empId]) ? 0.0 : (float)$e['loan_amount']);
                $tp['advance_deduction'] = $kept['advance'];
                $c     = calculateFullPayroll((float)$e['salary'], $tp, $Y, $M);
                $notes = 'Loan/advance recovery limited so take-home stays at one third of gross (Employment Act s.19).';
                $limited++;
            }

            writeEntry($pdo, null, $periodId, $empId, $c, $notes);
            foreach ($rec['items'] as $it) {
                $pay->execute([generateUUID(), $it['loan_id'], $periodId, $it['amount'], $payDate,
                               'Payroll ' . $label . ($it['reference'] ? ' · ' . $it['reference'] : '')]);
            }
            $count++;
        }

        $pdo->prepare("UPDATE payroll_periods SET status = 'Processing' WHERE id = ? AND status = 'Draft'")->execute([$periodId]);
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('generate_payroll: ' . $ex->getMessage());
        flashRedirect("../payroll_period.php?id={$periodId}", 'error', 'Payroll could not be generated: ' . $ex->getMessage());
    }

    logAction($pdo, 'generate', 'payroll', $periodId, "Generated {$label} payroll for {$count} employees");
    flashRedirect("../payroll_period.php?id={$periodId}", 'success',
        "Payroll generated for {$count} employees." . ($limited ? " Recoveries were limited for {$limited} to protect take-home pay." : ''));
}

/** Adjust one entry by hand. Loans, advances, commission and unpaid leave come from their registers and are kept. */
if ($action === 'update_entry') {
    needPayrollRight($pdo, 'edit');
    $entryId  = pd('entry_id');
    $periodId = pd('period_id');

    $st = $pdo->prepare("SELECT pe.*, pp.period_year, pp.period_month, pp.status AS period_status
                         FROM payroll_entries pe JOIN payroll_periods pp ON pp.id = pe.period_id
                         WHERE pe.id = ? AND pe.period_id = ?");
    $st->execute([$entryId, $periodId]);
    $old = $st->fetch();
    if (!$old) flashRedirect("../payroll_period.php?id={$periodId}", 'error', 'Entry not found.');
    if ($old['period_status'] === 'Finalised') flashRedirect("../payroll_period.php?id={$periodId}", 'error', 'This period is finalised.');

    $tpRow = $pdo->prepare("SELECT nssf_type, use_shif FROM employee_tax_profile WHERE employee_id = ?");
    $tpRow->execute([$old['employee_id']]);
    $prof = $tpRow->fetch() ?: [];

    $tp = [
        'house_allowance'     => pf('house_allowance'),
        'transport_allowance' => pf('transport_allowance'),
        'medical_allowance'   => pf('medical_allowance'),
        'other_allowances'    => pf('other_allowances'),
        'commission'          => (float)$old['commission'],
        'unpaid_leave_days'   => (float)$old['unpaid_leave_days'],
        'helb_amount'         => pf('helb'),
        'loan_amount'         => (float)$old['loan_deduction'],
        'advance_deduction'   => (float)$old['advance_deduction'],
        'other_deduction'     => pf('other_deductions'),
        'insurance_premiums'  => pf('insurance_premiums'),
        'mortgage_interest'   => pf('mortgage_interest'),
        'nssf_type'           => $prof['nssf_type'] ?? 'new',
        'use_shif'            => (bool)($prof['use_shif'] ?? 1),
    ];
    $c = calculateFullPayroll(pf('basic_salary'), $tp, (int)$old['period_year'], (int)$old['period_month']);
    writeEntry($pdo, $entryId, $periodId, (string)$old['employee_id'], $c, pd('notes') ?: null);
    logAction($pdo, 'update', 'payroll', $entryId, 'Payroll entry adjusted by hand');
    flashRedirect("../payroll_period.php?id={$periodId}", 'success', 'Entry updated and recalculated.');
}

if ($action === 'finalise_period') {
    needPayrollRight($pdo, 'edit');
    $periodId = pd('period_id');
    $pdo->prepare("UPDATE payroll_periods SET status = 'Finalised', processed_at = NOW() WHERE id = ? AND status = 'Processing'")
        ->execute([$periodId]);
    $cleared = closeRepaidLoans($pdo);
    logAction($pdo, 'finalise', 'payroll', $periodId, 'Payroll period finalised' . ($cleared ? "; {$cleared} loan(s) cleared" : ''));
    flashRedirect("../payroll_period.php?id={$periodId}", 'success',
        'Payroll finalised. Payslips and statutory returns are ready.' . ($cleared ? " {$cleared} loan(s) fully repaid." : ''));
}

if ($action === 'reopen_period') {
    needPayrollRight($pdo, 'edit');
    $periodId = pd('period_id');
    $pdo->prepare("UPDATE payroll_periods SET status = 'Processing', processed_at = NULL WHERE id = ?")->execute([$periodId]);
    // A loan closed by this payroll is open again until it is re-finalised
    $pdo->prepare("UPDATE staff_loans SET status = 'Active'
                   WHERE status = 'Cleared' AND id IN (SELECT loan_id FROM staff_loan_payments WHERE period_id = ?)")
        ->execute([$periodId]);
    logAction($pdo, 'reopen', 'payroll', $periodId, 'Payroll period reopened');
    flashRedirect("../payroll_period.php?id={$periodId}", 'success', 'Period reopened for changes.');
}

if ($action === 'delete_period') {
    needPayrollRight($pdo, 'edit');
    $periodId = pd('period_id');
    $period   = loadPeriod($pdo, $periodId);
    if ($period && $period['status'] !== 'Finalised') {
        $pdo->prepare("DELETE FROM staff_loan_payments WHERE period_id = ?")->execute([$periodId]);
        $pdo->prepare("DELETE FROM payroll_periods WHERE id = ?")->execute([$periodId]);
        logAction($pdo, 'delete', 'payroll', $periodId, 'Deleted payroll period ' . periodLabel((int)$period['period_year'], (int)$period['period_month']));
    }
    flashRedirect('../payroll.php', 'success', 'Period deleted.');
}

/* ═══════════════════════════════════════════════════════════════════════
   TAX PROFILE
   ═══════════════════════════════════════════════════════════════════════ */

if ($action === 'save_tax_profile') {
    needPayrollRight($pdo, 'edit');
    $empId = pd('employee_id');
    $pdo->prepare(
        "INSERT INTO employee_tax_profile
            (employee_id, kra_pin, nssf_number, shif_number,
             house_allowance, transport_allowance, medical_allowance, other_allowances,
             helb_amount, loan_amount, insurance_premiums, mortgage_interest,
             nssf_type, use_shif)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE
            kra_pin=VALUES(kra_pin), nssf_number=VALUES(nssf_number), shif_number=VALUES(shif_number),
            house_allowance=VALUES(house_allowance), transport_allowance=VALUES(transport_allowance),
            medical_allowance=VALUES(medical_allowance), other_allowances=VALUES(other_allowances),
            helb_amount=VALUES(helb_amount), loan_amount=VALUES(loan_amount),
            insurance_premiums=VALUES(insurance_premiums), mortgage_interest=VALUES(mortgage_interest),
            nssf_type=VALUES(nssf_type), use_shif=VALUES(use_shif)"
    )->execute([
        $empId, strtoupper(pd('kra_pin')), pd('nssf_number'), pd('shif_number'),
        pf('house_allowance'), pf('transport_allowance'), pf('medical_allowance'), pf('other_allowances'),
        pf('helb_amount'), pf('loan_amount'), pf('insurance_premiums'), pf('mortgage_interest'),
        pd('nssf_type', 'new') === 'old' ? 'old' : 'new', pd('use_shif', '1') === '1' ? 1 : 0,
    ]);
    logAction($pdo, 'update', 'hr', $empId, 'Tax profile updated');
    flashRedirect(payrollBack('hr.php'), 'success', 'Tax profile saved');
}

/* ═══════════════════════════════════════════════════════════════════════
   LOANS & ADVANCES
   ═══════════════════════════════════════════════════════════════════════ */

function loadLoan(PDO $pdo, string $id): ?array {
    $st = $pdo->prepare("SELECT * FROM staff_loans WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

if ($action === 'save_loan') {
    needPayrollRight($pdo, 'create');
    $kind      = pd('kind') === 'advance' ? 'advance' : 'loan';
    $empId     = pd('employee_id');
    $principal = round(pf('principal'), 2);
    $rate      = $kind === 'advance' ? 0.0 : max(0.0, min(100.0, pf('interest_rate')));
    $n         = max(1, min(120, (int)pd('installments', '1')));
    $start     = parseYm(pd('start_month'));
    $tab       = $kind === 'advance' ? 'advances' : 'loans';

    $emp = $pdo->prepare("SELECT id, full_name, salary FROM employees WHERE id = ?");
    $emp->execute([$empId]);
    $employee = $emp->fetch();
    if (!$employee)       flashRedirect(payrollBack("payroll.php?tab={$tab}"), 'error', 'Choose an employee.');
    if ($principal <= 0)  flashRedirect(payrollBack("payroll.php?tab={$tab}"), 'error', 'Enter the amount.');
    if (!$start)          flashRedirect(payrollBack("payroll.php?tab={$tab}"), 'error', 'Choose the month recovery starts.');

    $total       = round($principal * (1 + $rate / 100), 2);
    $installment = ceil($total / $n * 100) / 100;   // round up to the cent; the last instalment takes what is left
    $approveNow  = $kind === 'loan' || pd('approve_now') === '1';
    $id          = generateUUID();

    $pdo->prepare("INSERT INTO staff_loans
            (id, employee_id, kind, reference, loan_type, principal, interest_rate, total_repayable, installments, installment,
             start_year, start_month, purpose, status, requested_on, approved_by, approved_at, created_by)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([
            $id, $empId, $kind, loanReference($kind, $id, $start[0], $start[1]),
            $kind === 'advance' ? 'Salary advance' : (in_array(pd('loan_type'), LOAN_TYPES, true) ? pd('loan_type') : 'Staff loan'),
            $principal, $rate, $total, $n, $installment, $start[0], $start[1], pd('purpose') ?: null,
            $approveNow ? 'Active' : 'Pending', pd('requested_on') ?: date('Y-m-d'),
            $approveNow ? currentUserName($pdo) : null, $approveNow ? date('Y-m-d H:i:s') : null, $_SESSION['user_id'] ?? null,
        ]);
    logAction($pdo, 'create', 'payroll', $id, ucfirst($kind) . " of {$principal} for {$employee['full_name']}");

    $what = $kind === 'advance' ? 'Salary advance' : 'Loan';
    flashRedirect(payrollBack("payroll.php?tab={$tab}"), 'success',
        "{$what} recorded for {$employee['full_name']}: " . ksh($total) . " over {$n} month" . ($n > 1 ? 's' : '')
        . ($approveNow ? ', recovered from ' . periodLabel($start[0], $start[1]) . ' payroll.' : ', awaiting approval.'));
}

$loanTransitions = [
    'approve_loan'   => ['Pending',   'Active',      'approved'],
    'reject_loan'    => ['Pending',   'Rejected',    'rejected'],
    'suspend_loan'   => ['Active',    'Suspended',   'suspended — no deductions until resumed'],
    'resume_loan'    => ['Suspended', 'Active',      'resumed'],
    'write_off_loan' => ['Active',    'Written Off', 'written off'],
];
if (isset($loanTransitions[$action])) {
    needPayrollRight($pdo, 'edit');
    [$from, $to, $word] = $loanTransitions[$action];
    $loan = loadLoan($pdo, pd('loan_id'));
    $tab  = ($loan['kind'] ?? '') === 'advance' ? 'advances' : 'loans';
    if (!$loan || !in_array($loan['status'], (array)$from, true)) {
        flashRedirect(payrollBack("payroll.php?tab={$tab}"), 'error', 'That change is not possible in the loan\'s current state.');
    }
    if ($to === 'Active' && $from === 'Pending') {
        $pdo->prepare("UPDATE staff_loans SET status = 'Active', approved_by = ?, approved_at = NOW() WHERE id = ?")
            ->execute([currentUserName($pdo), $loan['id']]);
    } else {
        $pdo->prepare("UPDATE staff_loans SET status = ? WHERE id = ?")->execute([$to, $loan['id']]);
    }
    logAction($pdo, 'update', 'payroll', $loan['id'], ($loan['reference'] ?: 'Loan') . " {$word}");
    flashRedirect(payrollBack("payroll.php?tab={$tab}"), 'success', ($loan['reference'] ?: 'Loan') . " {$word}.");
}

if ($action === 'record_loan_payment') {
    needPayrollRight($pdo, 'edit');
    $loan   = loadLoan($pdo, pd('loan_id'));
    $amount = round(pf('amount'), 2);
    $tab    = ($loan['kind'] ?? '') === 'advance' ? 'advances' : 'loans';
    if (!$loan || $amount <= 0) flashRedirect(payrollBack("payroll.php?tab={$tab}"), 'error', 'Enter the amount repaid.');

    $left = round((float)$loan['total_repayable'] - loanRepaid($pdo, $loan['id']), 2);
    if ($amount > $left + 0.009) flashRedirect(payrollBack("payroll.php?tab={$tab}"), 'error', 'That is more than the ' . ksh($left) . ' outstanding.');

    $method = in_array(pd('method'), ['Cash', 'M-Pesa', 'Bank'], true) ? pd('method') : 'Cash';
    $pdo->prepare("INSERT INTO staff_loan_payments (id, loan_id, period_id, amount, paid_on, method, note) VALUES (?, ?, NULL, ?, ?, ?, ?)")
        ->execute([generateUUID(), $loan['id'], $amount, pd('paid_on') ?: date('Y-m-d'), $method, pd('note') ?: null]);
    if ($amount >= $left - 0.009) $pdo->prepare("UPDATE staff_loans SET status = 'Cleared' WHERE id = ?")->execute([$loan['id']]);

    logAction($pdo, 'update', 'payroll', $loan['id'], "Repayment of {$amount} recorded ({$method})");
    flashRedirect(payrollBack("payroll.php?tab={$tab}"), 'success', 'Repayment of ' . ksh($amount) . ' recorded.');
}

if ($action === 'delete_loan') {
    needPayrollRight($pdo, 'edit');
    $loan = loadLoan($pdo, pd('loan_id'));
    $tab  = ($loan['kind'] ?? '') === 'advance' ? 'advances' : 'loans';
    if ($loan) {
        $has = $pdo->prepare("SELECT COUNT(*) FROM staff_loan_payments WHERE loan_id = ?");
        $has->execute([$loan['id']]);
        if ((int)$has->fetchColumn() > 0) {
            flashRedirect(payrollBack("payroll.php?tab={$tab}"), 'error', 'Repayments have been made on this; write it off instead of deleting.');
        }
        $pdo->prepare("DELETE FROM staff_loans WHERE id = ?")->execute([$loan['id']]);
        logAction($pdo, 'delete', 'payroll', $loan['id'], 'Deleted ' . ($loan['reference'] ?: 'loan'));
    }
    flashRedirect(payrollBack("payroll.php?tab={$tab}"), 'success', 'Deleted.');
}

/* ═══════════════════════════════════════════════════════════════════════
   COMMISSIONS
   ═══════════════════════════════════════════════════════════════════════ */

if ($action === 'save_commission') {
    needPayrollRight($pdo, 'create');
    $empId  = pd('employee_id');
    $period = parseYm(pd('period'));
    $basis  = pd('basis_amount') !== '' ? round(pf('basis_amount'), 2) : null;
    $rate   = pd('rate') !== '' ? round(pf('rate'), 2) : null;
    $amount = pd('amount') !== '' ? round(pf('amount'), 2) : ($basis !== null && $rate !== null ? round($basis * $rate / 100, 2) : 0.0);
    $type   = in_array(pd('commission_type'), COMMISSION_TYPES, true) ? pd('commission_type') : 'Other';

    $emp = $pdo->prepare("SELECT full_name FROM employees WHERE id = ?");
    $emp->execute([$empId]);
    $name = $emp->fetchColumn();
    if (!$name || !$period || $amount <= 0) {
        flashRedirect(payrollBack('payroll.php?tab=commissions'), 'error', 'Choose the employee and month, and enter an amount (or a basis and rate).');
    }

    $approveNow = pd('approve_now') === '1';
    $id = generateUUID();
    $pdo->prepare("INSERT INTO staff_commissions
            (id, employee_id, period_year, period_month, commission_type, description, basis_amount, rate, amount, reference,
             status, created_by, approved_by, approved_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([$id, $empId, $period[0], $period[1], $type, pd('description') ?: null, $basis, $rate, $amount,
                   pd('reference') ?: null, $approveNow ? 'Approved' : 'Pending', $_SESSION['user_id'] ?? null,
                   $approveNow ? currentUserName($pdo) : null, $approveNow ? date('Y-m-d H:i:s') : null]);
    logAction($pdo, 'create', 'payroll', $id, "{$type} of {$amount} for {$name} (" . periodLabel($period[0], $period[1]) . ')');
    flashRedirect(payrollBack('payroll.php?tab=commissions'), 'success',
        "{$type} of " . ksh($amount) . " recorded for {$name}" . ($approveNow ? ' and approved.' : ' — awaiting approval.'));
}

if (in_array($action, ['approve_commission', 'reject_commission'], true)) {
    needPayrollRight($pdo, 'edit');
    $to = $action === 'approve_commission' ? 'Approved' : 'Rejected';
    $pdo->prepare("UPDATE staff_commissions SET status = ?, approved_by = ?, approved_at = NOW() WHERE id = ? AND status = 'Pending'")
        ->execute([$to, currentUserName($pdo), pd('commission_id')]);
    logAction($pdo, 'update', 'payroll', pd('commission_id'), "Commission {$to}");
    flashRedirect(payrollBack('payroll.php?tab=commissions'), 'success', "Commission " . strtolower($to) . '.');
}

if ($action === 'approve_all_commissions') {
    needPayrollRight($pdo, 'edit');
    $period = parseYm(pd('period'));
    if (!$period) flashRedirect(payrollBack('payroll.php?tab=commissions'), 'error', 'Choose a month.');
    $st = $pdo->prepare("UPDATE staff_commissions SET status = 'Approved', approved_by = ?, approved_at = NOW()
                         WHERE status = 'Pending' AND period_year = ? AND period_month = ?");
    $st->execute([currentUserName($pdo), $period[0], $period[1]]);
    $n = $st->rowCount();
    logAction($pdo, 'update', 'payroll', pd('period'), "Approved {$n} commission(s)");
    flashRedirect(payrollBack('payroll.php?tab=commissions'), 'success', "{$n} commission(s) approved for " . periodLabel($period[0], $period[1]) . '.');
}

if ($action === 'delete_commission') {
    needPayrollRight($pdo, 'edit');
    $st = $pdo->prepare("SELECT c.*, pp.status AS period_status FROM staff_commissions c
                         LEFT JOIN payroll_periods pp ON pp.period_year = c.period_year AND pp.period_month = c.period_month
                         WHERE c.id = ?");
    $st->execute([pd('commission_id')]);
    $c = $st->fetch();
    if ($c && $c['status'] === 'Approved' && ($c['period_status'] ?? '') === 'Finalised') {
        flashRedirect(payrollBack('payroll.php?tab=commissions'), 'error', 'This commission has been paid in a finalised payroll.');
    }
    $pdo->prepare("DELETE FROM staff_commissions WHERE id = ?")->execute([pd('commission_id')]);
    flashRedirect(payrollBack('payroll.php?tab=commissions'), 'success', 'Commission removed.');
}

/* ═══════════════════════════════════════════════════════════════════════
   STATUTORY REMITTANCES
   ═══════════════════════════════════════════════════════════════════════ */

if ($action === 'record_remittance') {
    needPayrollRight($pdo, 'edit');
    $periodId  = pd('period_id');
    $authority = strtoupper(pd('authority'));
    if (!isset(STATUTORY_AUTHORITIES[$authority]) || !loadPeriod($pdo, $periodId)) {
        flashRedirect(payrollBack('payroll.php?tab=statutory'), 'error', 'Unknown remittance.');
    }
    $pdo->prepare("INSERT INTO statutory_remittances (id, period_id, authority, amount, paid_on, reference, recorded_by)
                   VALUES (?, ?, ?, ?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE amount = VALUES(amount), paid_on = VALUES(paid_on),
                                           reference = VALUES(reference), recorded_by = VALUES(recorded_by)")
        ->execute([generateUUID(), $periodId, $authority, round(pf('amount'), 2), pd('paid_on') ?: date('Y-m-d'),
                   pd('reference') ?: null, $_SESSION['user_id'] ?? null]);
    logAction($pdo, 'update', 'payroll', $periodId, STATUTORY_AUTHORITIES[$authority]['label'] . ' remittance recorded (' . pd('reference') . ')');
    flashRedirect(payrollBack('payroll.php?tab=statutory'), 'success', STATUTORY_AUTHORITIES[$authority]['label'] . ' remittance recorded.');
}

if ($action === 'clear_remittance') {
    needPayrollRight($pdo, 'edit');
    $pdo->prepare("DELETE FROM statutory_remittances WHERE period_id = ? AND authority = ?")
        ->execute([pd('period_id'), strtoupper(pd('authority'))]);
    flashRedirect(payrollBack('payroll.php?tab=statutory'), 'success', 'Remittance record removed.');
}

/* ═══════════════════════════════════════════════════════════════════════
   PERFORMANCE
   ═══════════════════════════════════════════════════════════════════════ */

if ($action === 'create_appraisal') {
    needPayrollRight($pdo, 'create');
    $empId = pd('employee_id');
    $emp   = $pdo->prepare("SELECT full_name FROM employees WHERE id = ?");
    $emp->execute([$empId]);
    $name  = $emp->fetchColumn();
    if (!$name || pd('title') === '') flashRedirect(payrollBack('payroll.php?tab=performance'), 'error', 'Choose the employee and name the review.');

    $id = generateUUID();
    $pdo->prepare("INSERT INTO staff_appraisals (id, employee_id, title, period_start, period_end, reviewer, status, created_by)
                   VALUES (?, ?, ?, ?, ?, ?, 'Draft', ?)")
        ->execute([$id, $empId, pd('title'), pd('period_start') ?: null, pd('period_end') ?: null,
                   pd('reviewer') ?: currentUserName($pdo), $_SESSION['user_id'] ?? null]);

    $ins = $pdo->prepare("INSERT INTO staff_appraisal_kpis (id, appraisal_id, category, kpi, weight, target, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?)");
    foreach (defaultAppraisalKpis() as $i => [$cat, $kpi, $weight, $target]) {
        $ins->execute([generateUUID(), $id, $cat, $kpi, $weight, $target, $i]);
    }
    logAction($pdo, 'create', 'payroll', $id, "Appraisal '" . pd('title') . "' opened for {$name}");
    flashRedirect("../appraisal.php?id={$id}", 'success', 'Review opened with a starting set of KPIs — adjust them to the role.');
}

if ($action === 'save_appraisal') {
    needPayrollRight($pdo, 'edit');
    $id = pd('appraisal_id');
    $st = $pdo->prepare("SELECT * FROM staff_appraisals WHERE id = ?");
    $st->execute([$id]);
    $app = $st->fetch();
    if (!$app) flashRedirect('../payroll.php?tab=performance', 'error', 'Review not found.');

    $kpis = [];
    $names = (array)($_POST['kpi'] ?? []);
    foreach ($names as $i => $name) {
        $name = trim((string)$name);
        if ($name === '') continue;
        $score = trim((string)($_POST['score'][$i] ?? ''));
        $kpis[] = [
            'category' => trim((string)($_POST['category'][$i] ?? '')) ?: null,
            'kpi'      => mb_substr($name, 0, 255),
            'weight'   => max(0.0, min(100.0, (float)($_POST['weight'][$i] ?? 0))),
            'target'   => trim((string)($_POST['target'][$i] ?? '')) ?: null,
            'actual'   => trim((string)($_POST['actual'][$i] ?? '')) ?: null,
            'score'    => $score === '' ? null : max(1, min(5, (int)$score)),
            'comment'  => trim((string)($_POST['comment'][$i] ?? '')) ?: null,
        ];
    }
    $score  = appraisalScore($kpis);
    $rating = appraisalRating($score);
    $status = in_array(pd('status'), ['Draft', 'Submitted', 'Acknowledged'], true) ? pd('status') : $app['status'];

    try {
        $pdo->beginTransaction();
        $pdo->prepare("DELETE FROM staff_appraisal_kpis WHERE appraisal_id = ?")->execute([$id]);
        $ins = $pdo->prepare("INSERT INTO staff_appraisal_kpis (id, appraisal_id, category, kpi, weight, target, actual, score, comment, sort_order)
                              VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        foreach ($kpis as $i => $k) {
            $ins->execute([generateUUID(), $id, $k['category'], $k['kpi'], $k['weight'], $k['target'], $k['actual'], $k['score'], $k['comment'], $i]);
        }
        $pdo->prepare("UPDATE staff_appraisals SET title = ?, period_start = ?, period_end = ?, reviewer = ?, status = ?,
                              score = ?, rating = ?, strengths = ?, improvements = ?, goals = ?,
                              reviewer_comment = ?, employee_comment = ?
                       WHERE id = ?")
            ->execute([pd('title') ?: $app['title'], pd('period_start') ?: null, pd('period_end') ?: null, pd('reviewer') ?: null,
                       $status, $score, $rating, pd('strengths') ?: null, pd('improvements') ?: null, pd('goals') ?: null,
                       pd('reviewer_comment') ?: null, pd('employee_comment') ?: null, $id]);
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flashRedirect("../appraisal.php?id={$id}", 'error', 'The review could not be saved.');
    }
    logAction($pdo, 'update', 'payroll', $id, 'Appraisal saved' . ($score !== null ? " — score {$score}%" : ''));
    flashRedirect("../appraisal.php?id={$id}", 'success', 'Review saved' . ($score !== null ? ' — overall ' . $score . '% (' . APPRAISAL_RATINGS[$rating] . ').' : '.'));
}

if ($action === 'delete_appraisal') {
    needPayrollRight($pdo, 'edit');
    $pdo->prepare("DELETE FROM staff_appraisals WHERE id = ? AND status = 'Draft'")->execute([pd('appraisal_id')]);
    flashRedirect('../payroll.php?tab=performance', 'success', 'Draft review deleted.');
}

flashRedirect(payrollBack(), 'error', 'Unknown action.');
