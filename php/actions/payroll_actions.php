<?php
/**
 * Payroll actions — Primelink Management System
 *
 * Periods        create_period · generate_payroll · update_entry · submit_period · approve_period (finalise_period)
 *                return_period · reopen_period · delete_period · post_period_gl
 * Pay items      save_pay_item · delete_pay_item · save_employee_item · end_employee_item · delete_employee_item
 *                save_variation · delete_variation
 * Paying staff   pay_salaries · record_salary_payment · undo_salary_batch · save_pay_profile
 * Tax profile    save_tax_profile
 * Loans/advances save_loan · disburse_loan · approve_loan · reject_loan · suspend_loan · resume_loan · write_off_loan
 *                record_loan_payment · delete_loan
 * Commissions    save_commission · approve_commission · reject_commission · approve_all_commissions · delete_commission
 * Remittances    record_remittance · clear_remittance
 * Final dues     save_final_dues · approve_final_dues · cancel_final_dues · delete_final_dues
 * Settings       save_payroll_settings
 * Performance    create_appraisal · save_appraisal · delete_appraisal
 */

require_once __DIR__ . '/../includes/auth.php';
requireRole(['admin', 'staff']);

require_once __DIR__ . '/../includes/payroll_extras.php';
require_once __DIR__ . '/../includes/audit.php';

ensurePayrollExtras($pdo);
ensureGlSchema($pdo);

$action = trim($_POST['action'] ?? '');

// ── helpers ─────────────────────────────────────────────────────────────────
function pd(string $k, $def = ''): string { return trim((string)($_POST[$k] ?? $def)); }
function pf(string $k, float $def = 0.0): float { return (float)($_POST[$k] ?? $def); }
/** A number from the form, or null when the field was left empty. */
function pn(string $k): ?float { $v = pd($k); return $v === '' ? null : (float)$v; }

/** Where to go back to: a page of this app, given relative to php/ (with or without "../"). */
function payrollBack(string $fallback = 'payroll.php'): string {
    $r = preg_replace('#^(\.\./)+#', '', trim((string)($_POST['_redirect'] ?? '')));
    if (!preg_match('/^[a-z0-9_]+\.php(\?[^\s<>"\'\\\\]*)?$/i', (string)$r)) $r = $fallback;
    return '../' . $r;
}

function flashRedirect(string $url, string $type, string $msg): void {
    $url = preg_replace('/([?&])(success|error)=[^&]*&?/', '$1', $url);
    $url = rtrim($url, '?&');
    $sep = str_contains($url, '?') ? '&' : '?';
    header("Location: {$url}{$sep}{$type}=" . urlencode($msg));
    exit();
}

/** Stop unless the user may change payroll. */
function needPayrollRight(PDO $pdo, string $action = 'edit'): void {
    if (!payrollCan($pdo, $action)) {
        flashRedirect(payrollBack(), 'error', $action === 'approve'
            ? 'Approving payroll needs the Payroll approve permission.'
            : 'You do not have permission to do that.');
    }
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

/** The period for a month, if one has been started. */
function periodForMonth(PDO $pdo, int $year, int $month): ?array {
    $st = $pdo->prepare("SELECT * FROM payroll_periods WHERE period_year = ? AND period_month = ?");
    $st->execute([$year, $month]);
    return $st->fetch() ?: null;
}

/** 'YYYY-MM' → [year, month], or null. */
function parseYm(string $ym): ?array {
    if (!preg_match('/^(\d{4})-(\d{2})$/', $ym, $m)) return null;
    $y = (int)$m[1]; $mo = (int)$m[2];
    return ($y >= 2020 && $y <= 2099 && $mo >= 1 && $mo <= 12) ? [$y, $mo] : null;
}

/** A Y-m-d date from the form, or the fallback. */
function pDate(string $k, ?string $fallback = null): ?string {
    $v = pd($k);
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) ? $v : $fallback;
}

/** A company account id from the form, if it is one. */
function pBankAccount(PDO $pdo, string $k = 'bank_account_id'): ?string {
    $id = pd($k);
    if ($id === '') return null;
    return getBankAccount($pdo, $id) ? $id : null;
}

/** Entries of a period with the employee details the checks read. */
function periodEntriesForChecks(PDO $pdo, string $periodId): array {
    $st = $pdo->prepare("SELECT pe.*, e.full_name, tp.kra_pin, tp.nssf_number, tp.shif_number
                         FROM payroll_entries pe JOIN employees e ON e.id = pe.employee_id
                         LEFT JOIN employee_tax_profile tp ON tp.employee_id = pe.employee_id
                         WHERE pe.period_id = ?");
    $st->execute([$periodId]);
    return $st->fetchAll();
}

/** A month's items can change only while its payroll is still being prepared. */
function monthIsOpen(PDO $pdo, int $year, int $month): bool {
    $p = periodForMonth($pdo, $year, $month);
    return !$p || in_array($p['status'], ['Draft', 'Processing'], true);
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
    if ($row = periodForMonth($pdo, $year, $month)) {
        flashRedirect("../payroll_period.php?id={$row['id']}", 'success', periodLabel($year, $month) . ' already exists — opened it.');
    }
    $id = generateUUID();
    $pdo->prepare("INSERT INTO payroll_periods (id, period_year, period_month, notes, pay_date, created_by) VALUES (?, ?, ?, ?, ?, ?)")
        ->execute([$id, $year, $month, pd('notes') ?: null, pDate('pay_date'), $_SESSION['user_id']]);
    logAction($pdo, 'create', 'payroll', $id, 'Created payroll period ' . periodLabel($year, $month));
    flashRedirect("../payroll_period.php?id={$id}", 'success', 'Payroll period created. Generate it when the month\'s overtime, commissions, leave and advances are in.');
}

/**
 * Work out every employee's pay for the period: salary and allowances (part
 * months pro rata), recurring and one-off pay items, approved commissions,
 * unpaid leave, loan and advance instalments and final dues. Re-running
 * replaces the period's entries.
 */
if ($action === 'generate_payroll') {
    needPayrollRight($pdo, 'edit');
    $periodId = pd('period_id');
    $period   = loadPeriod($pdo, $periodId);
    if (!$period) flashRedirect('../payroll.php', 'error', 'Period not found.');
    if (!in_array($period['status'], ['Draft', 'Processing'], true)) {
        flashRedirect("../payroll_period.php?id={$periodId}", 'error', 'This payroll is ' . strtolower($period['status']) . '. Send it back or reopen it first.');
    }
    $label = periodLabel((int)$period['period_year'], (int)$period['period_month']);
    try {
        $res = payrollGenerate($pdo, $period);
    } catch (Throwable $ex) {
        error_log('generate_payroll: ' . $ex->getMessage());
        flashRedirect("../payroll_period.php?id={$periodId}", 'error', 'Payroll could not be generated: ' . $ex->getMessage());
    }
    logAction($pdo, 'generate', 'payroll', $periodId, "Generated {$label} payroll for {$res['count']} employees");
    flashRedirect("../payroll_period.php?id={$periodId}", 'success',
        "Payroll generated for {$res['count']} employees." . ($res['finals'] ? " Includes final dues for {$res['finals']}." : '')
        . ($res['limited'] ? " Recoveries were limited for {$res['limited']} to protect take-home pay." : ''));
}

/** Adjust one entry by hand. Item lines, recoveries, commission and part months are kept. */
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
    if ($old['period_status'] !== 'Processing') flashRedirect("../payroll_period.php?id={$periodId}", 'error', 'This payroll is locked for approval.');

    $tpRow = $pdo->prepare("SELECT nssf_type, use_shif, housing_levy_applies FROM employee_tax_profile WHERE employee_id = ?");
    $tpRow->execute([$old['employee_id']]);
    $prof = $tpRow->fetch() ?: [];

    // The fixed allowances are entered for the full month; the calculator pro-rates them
    $factor = ((float)$old['work_days'] > 0 && $old['employed_days'] !== null) ? (float)$old['employed_days'] / (float)$old['work_days'] : 1.0;
    $full   = fn(string $k) => $factor > 0 ? pf($k) / $factor : pf($k);
    payrollRecalcEntry($pdo, $old, $old, pf('basic_salary'), [
        'house_allowance'     => $full('house_allowance'),
        'transport_allowance' => $full('transport_allowance'),
        'medical_allowance'   => $full('medical_allowance'),
        'other_allowances'    => $full('other_allowances'),
        'helb_amount'         => pf('helb'),
        'other_deduction'     => pf('other_deductions'),
        'insurance_premiums'  => pf('insurance_premiums'),
        'mortgage_interest'   => pf('mortgage_interest'),
        'nssf_type'           => $prof['nssf_type'] ?? 'new',
        'use_shif'            => (bool)($prof['use_shif'] ?? 1),
        'housing_levy_applies' => (bool)($prof['housing_levy_applies'] ?? 1),
    ], pd('notes') ?: null);
    logAction($pdo, 'update', 'payroll', $entryId, 'Payroll entry adjusted by hand');
    flashRedirect("../payroll_period.php?id={$periodId}", 'success', 'Entry updated and recalculated.');
}

/** Hand the payroll over for approval. It is locked until approved or sent back. */
if ($action === 'submit_period') {
    needPayrollRight($pdo, 'edit');
    $periodId = pd('period_id');
    $period   = loadPeriod($pdo, $periodId);
    if (!$period || $period['status'] !== 'Processing') flashRedirect("../payroll_period.php?id={$periodId}", 'error', 'Only a generated payroll can be submitted.');
    $checks = payrollChecks($pdo, $period, periodEntriesForChecks($pdo, $periodId));
    if ($checks['errors']) flashRedirect("../payroll_period.php?id={$periodId}", 'error', "Fix the {$checks['errors']} problem(s) flagged in red before submitting.");

    $pdo->prepare("UPDATE payroll_periods SET status = 'Submitted', submitted_by = ?, submitted_at = NOW(), returned_note = NULL WHERE id = ?")
        ->execute([$_SESSION['user_id'] ?? null, $periodId]);
    logAction($pdo, 'submit', 'payroll', $periodId, 'Payroll submitted for approval');
    flashRedirect("../payroll_period.php?id={$periodId}", 'success', 'Submitted for approval. The payroll is locked until it is approved or sent back.');
}

/**
 * Approve: the payroll is final, payslips and returns are issued, loan
 * instalments count as repaid and the payroll journal is posted.
 */
if (in_array($action, ['approve_period', 'finalise_period'], true)) {
    needPayrollRight($pdo, 'approve');
    $periodId = pd('period_id');
    $period   = loadPeriod($pdo, $periodId);
    if (!$period || !in_array($period['status'], ['Processing', 'Submitted'], true)) {
        flashRedirect("../payroll_period.php?id={$periodId}", 'error', 'There is nothing to approve.');
    }
    $checks = payrollChecks($pdo, $period, periodEntriesForChecks($pdo, $periodId));
    if ($checks['errors']) flashRedirect("../payroll_period.php?id={$periodId}", 'error', "Fix the {$checks['errors']} problem(s) flagged in red before approving.");

    $pdo->prepare("UPDATE payroll_periods SET status = 'Finalised', processed_at = NOW(), approved_by = ?, approved_at = NOW(), gl_post = 1,
                          submitted_by = COALESCE(submitted_by, ?), submitted_at = COALESCE(submitted_at, NOW())
                   WHERE id = ?")
        ->execute([$_SESSION['user_id'] ?? null, $_SESSION['user_id'] ?? null, $periodId]);
    $cleared = closeRepaidLoans($pdo);
    payrollGlSyncPeriod($pdo, $periodId);
    $posted = payrollGlPeriodPosted($pdo, $periodId);
    logAction($pdo, 'approve', 'payroll', $periodId, 'Payroll approved' . ($cleared ? "; {$cleared} loan(s) cleared" : ''));
    flashRedirect("../payroll_period.php?id={$periodId}", 'success',
        'Payroll approved. Payslips and statutory returns are ready' . ($posted ? ' and the payroll journal is posted' : '') . '. Next: pay staff.'
        . ($cleared ? " {$cleared} loan(s) fully repaid." : ''));
}

/** Send a submitted payroll back to be corrected. */
if ($action === 'return_period') {
    needPayrollRight($pdo, 'approve');
    $periodId = pd('period_id');
    $note     = mb_substr(pd('note'), 0, 255);
    $pdo->prepare("UPDATE payroll_periods SET status = 'Processing', returned_note = ? WHERE id = ? AND status = 'Submitted'")
        ->execute([$note !== '' ? $note : 'Sent back for changes', $periodId]);
    logAction($pdo, 'return', 'payroll', $periodId, 'Payroll sent back' . ($note !== '' ? ": {$note}" : ''));
    flashRedirect("../payroll_period.php?id={$periodId}", 'success', 'Sent back for changes.');
}

if ($action === 'reopen_period') {
    needPayrollRight($pdo, 'approve');
    $periodId = pd('period_id');
    $paid = $pdo->prepare("SELECT COUNT(*) FROM payroll_payments WHERE period_id = ?");
    $paid->execute([$periodId]);
    if ((int)$paid->fetchColumn() > 0) {
        flashRedirect("../payroll_period.php?id={$periodId}", 'error', 'Staff have already been paid from this payroll. Undo the payments first, or correct it in next month\'s payroll.');
    }
    $pdo->prepare("UPDATE payroll_periods SET status = 'Processing', processed_at = NULL, approved_by = NULL, approved_at = NULL WHERE id = ?")->execute([$periodId]);
    // A loan closed by this payroll is open again until it is re-approved
    $pdo->prepare("UPDATE staff_loans SET status = 'Active'
                   WHERE status = 'Cleared' AND id IN (SELECT loan_id FROM staff_loan_payments WHERE period_id = ?)")
        ->execute([$periodId]);
    payrollGlSyncPeriod($pdo, $periodId);   // reverses the payroll journal
    logAction($pdo, 'reopen', 'payroll', $periodId, 'Payroll period reopened');
    flashRedirect("../payroll_period.php?id={$periodId}", 'success', 'Payroll reopened for changes; its journal has been reversed.');
}

if ($action === 'delete_period') {
    needPayrollRight($pdo, 'edit');
    $periodId = pd('period_id');
    $period   = loadPeriod($pdo, $periodId);
    if ($period && in_array($period['status'], ['Draft', 'Processing'], true)) {
        $pdo->prepare("DELETE FROM staff_loan_payments WHERE period_id = ?")->execute([$periodId]);
        $pdo->prepare("DELETE FROM payroll_periods WHERE id = ?")->execute([$periodId]);
        logAction($pdo, 'delete', 'payroll', $periodId, 'Deleted payroll period ' . periodLabel((int)$period['period_year'], (int)$period['period_month']));
        flashRedirect('../payroll.php', 'success', 'Period deleted.');
    }
    flashRedirect("../payroll_period.php?id={$periodId}", 'error', 'Only a payroll that has not been submitted can be deleted.');
}

/** Post a payroll approved before automatic posting (it may have been journalled by hand). */
if ($action === 'post_period_gl') {
    needPayrollRight($pdo, 'approve');
    $periodId = pd('period_id');
    $period   = loadPeriod($pdo, $periodId);
    if (!$period || $period['status'] !== 'Finalised') flashRedirect("../payroll_period.php?id={$periodId}", 'error', 'Only an approved payroll is posted.');
    if (!glEnabled($pdo)) flashRedirect("../payroll_period.php?id={$periodId}", 'error', 'Automatic posting is switched off in the chart of accounts settings.');
    $pdo->prepare("UPDATE payroll_periods SET gl_post = 1 WHERE id = ?")->execute([$periodId]);
    payrollGlSyncPeriod($pdo, $periodId);
    $ok = payrollGlPeriodPosted($pdo, $periodId);
    logAction($pdo, 'update', 'payroll', $periodId, 'Payroll posted to the general ledger');
    flashRedirect("../payroll_period.php?id={$periodId}", $ok ? 'success' : 'error',
        $ok ? 'Payroll journal posted, with its salary payments and remittances.' : 'Nothing was posted — the payroll is dated before the ledger cut-over.');
}

/* ═══════════════════════════════════════════════════════════════════════
   PAY ITEMS
   ═══════════════════════════════════════════════════════════════════════ */

if ($action === 'save_pay_item') {
    needPayrollRight($pdo, 'edit');
    $id   = pd('item_id');
    $code = strtoupper(preg_replace('/[^A-Za-z0-9_]/', '', pd('code')));
    $name = mb_substr(pd('name'), 0, 100);
    $kind = array_key_exists(pd('kind'), PAY_ITEM_KINDS) ? pd('kind') : 'earning';
    $calc = array_key_exists(pd('calc'), PAY_ITEM_CALCS) ? pd('calc') : 'fixed';
    $treat = $kind === 'deduction' && array_key_exists(pd('tax_treatment'), PAY_ITEM_TAX) ? pd('tax_treatment') : 'none';
    $taxable = $kind === 'benefit' ? 1 : ($kind === 'earning' ? (pd('taxable', '1') === '1' ? 1 : 0) : 0);
    $back = payrollBack('payroll.php?tab=items');
    if ($code === '' || $name === '') flashRedirect($back, 'error', 'Give the item a code and a name.');

    $dup = $pdo->prepare("SELECT id FROM payroll_pay_items WHERE code = ? AND id <> ?");
    $dup->execute([$code, $id]);
    if ($dup->fetchColumn()) flashRedirect($back, 'error', "The code {$code} is already used.");

    $vals = [$code, $name, $kind, $taxable, $treat, $calc, pn('default_rate'), pn('default_amount'),
             pd('prorate') === '1' ? 1 : 0, pd('active', '1') === '1' ? 1 : 0, mb_substr(pd('description'), 0, 255) ?: null];
    if ($id !== '' && payItem($pdo, $id)) {
        $pdo->prepare("UPDATE payroll_pay_items SET code = ?, name = ?, kind = ?, taxable = ?, tax_treatment = ?, calc = ?, default_rate = ?,
                              default_amount = ?, prorate = ?, active = ?, description = ? WHERE id = ?")
            ->execute(array_merge($vals, [$id]));
    } else {
        $id = generateUUID();
        $pdo->prepare("INSERT INTO payroll_pay_items (code, name, kind, taxable, tax_treatment, calc, default_rate, default_amount, prorate, active, description, id, sort_order)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 500)")
            ->execute(array_merge($vals, [$id]));
    }
    logAction($pdo, 'update', 'payroll', $id, "Pay item {$code} — {$name} saved");
    flashRedirect($back, 'success', "{$name} saved.");
}

if ($action === 'delete_pay_item') {
    needPayrollRight($pdo, 'edit');
    $item = payItem($pdo, pd('item_id'));
    $back = payrollBack('payroll.php?tab=items');
    if (!$item) flashRedirect($back, 'error', 'Item not found.');
    $used = 0;
    foreach (['payroll_employee_items', 'payroll_variations', 'payroll_entry_items'] as $t) {
        $st = $pdo->prepare("SELECT COUNT(*) FROM {$t} WHERE item_id = ?");
        $st->execute([$item['id']]);
        $used += (int)$st->fetchColumn();
    }
    if ($used || (int)$item['is_system'] === 1) {
        $pdo->prepare("UPDATE payroll_pay_items SET active = 0 WHERE id = ?")->execute([$item['id']]);
        flashRedirect($back, 'success', "{$item['name']} has been used, so it is switched off rather than deleted.");
    }
    $pdo->prepare("DELETE FROM payroll_pay_items WHERE id = ?")->execute([$item['id']]);
    logAction($pdo, 'delete', 'payroll', $item['id'], "Pay item {$item['code']} deleted");
    flashRedirect($back, 'success', "{$item['name']} deleted.");
}

/** An item an employee gets every month, from a month and optionally until one. */
if ($action === 'save_employee_item') {
    needPayrollRight($pdo, 'create');
    $back  = payrollBack('payroll.php?tab=items');
    $id    = pd('ei_id');
    $empId = pd('employee_id');
    $item  = payItem($pdo, pd('item_id'));
    $start = parseYm(pd('start_month'));
    $end   = pd('end_month') !== '' ? parseYm(pd('end_month')) : null;
    $emp   = payrollEmployee($pdo, $empId);
    if (!$emp || !$item || !$start) flashRedirect($back, 'error', 'Choose the employee, the item and the month it starts.');
    if ($end && ymIndex($end[0], $end[1]) < ymIndex($start[0], $start[1])) flashRedirect($back, 'error', 'The last month is before the first.');
    $amount = pn('amount'); $rate = pn('rate'); $qty = pn('quantity');
    if ($item['calc'] === 'fixed' && ($amount ?? 0) <= 0) flashRedirect($back, 'error', 'Enter the monthly amount.');

    $vals = [$empId, $item['id'], $amount, $rate, $qty, $start[0], $start[1], $end[0] ?? null, $end[1] ?? null, mb_substr(pd('note'), 0, 255) ?: null];
    if ($id !== '') {
        $pdo->prepare("UPDATE payroll_employee_items SET employee_id = ?, item_id = ?, amount = ?, rate = ?, quantity = ?, start_year = ?, start_month = ?,
                              end_year = ?, end_month = ?, note = ?, active = 1 WHERE id = ?")->execute(array_merge($vals, [$id]));
    } else {
        $id = generateUUID();
        $pdo->prepare("INSERT INTO payroll_employee_items (employee_id, item_id, amount, rate, quantity, start_year, start_month, end_year, end_month, note, id, created_by)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")->execute(array_merge($vals, [$id, $_SESSION['user_id'] ?? null]));
    }
    logAction($pdo, 'update', 'payroll', $id, "{$item['name']} set up for {$emp['full_name']}");
    flashRedirect($back, 'success', "{$item['name']} set up for {$emp['full_name']} from " . periodLabel($start[0], $start[1]) . '.');
}

if (in_array($action, ['end_employee_item', 'delete_employee_item'], true)) {
    needPayrollRight($pdo, 'edit');
    $back = payrollBack('payroll.php?tab=items');
    $st = $pdo->prepare("SELECT * FROM payroll_employee_items WHERE id = ?");
    $st->execute([pd('ei_id')]);
    $ei = $st->fetch();
    if (!$ei) flashRedirect($back, 'error', 'Not found.');
    if ($action === 'delete_employee_item') {
        $pdo->prepare("DELETE FROM payroll_employee_items WHERE id = ?")->execute([$ei['id']]);
        flashRedirect($back, 'success', 'Recurring item removed. Payrolls already generated keep it until re-generated.');
    }
    // End it with the month before this one, or with the month chosen
    $end = parseYm(pd('end_month')) ?: (function () { $t = strtotime('first day of last month'); return [(int)date('Y', $t), (int)date('n', $t)]; })();
    if (ymIndex($end[0], $end[1]) < ymIndex((int)$ei['start_year'], (int)$ei['start_month'])) {
        $pdo->prepare("DELETE FROM payroll_employee_items WHERE id = ?")->execute([$ei['id']]);
    } else {
        $pdo->prepare("UPDATE payroll_employee_items SET end_year = ?, end_month = ? WHERE id = ?")->execute([$end[0], $end[1], $ei['id']]);
    }
    flashRedirect($back, 'success', 'Stopped after ' . periodLabel($end[0], $end[1]) . '.');
}

/** A one-off item for a month: overtime hours, a bonus, arrears, an absence deduction. */
if ($action === 'save_variation') {
    needPayrollRight($pdo, 'create');
    $back   = payrollBack('payroll.php?tab=items');
    $period = parseYm(pd('period'));
    $item   = payItem($pdo, pd('item_id'));
    if (!$period || !$item) flashRedirect($back, 'error', 'Choose the month and the item.');
    if (!monthIsOpen($pdo, $period[0], $period[1])) {
        flashRedirect($back, 'error', periodLabel($period[0], $period[1]) . ' payroll is submitted or approved — add it to a later month.');
    }
    $qty = pn('quantity'); $rate = pn('rate'); $amount = pn('amount');
    if ($item['calc'] === 'fixed' && ($amount ?? 0) <= 0) flashRedirect($back, 'error', 'Enter the amount.');
    if (in_array($item['calc'], ['hours', 'days'], true) && ($qty ?? 0) <= 0) flashRedirect($back, 'error', 'Enter the number of ' . $item['calc'] . '.');

    $ids = pd('employee_id') === '__all__'
        ? $pdo->query("SELECT id FROM employees WHERE status IN ('Active', 'On Leave')")->fetchAll(PDO::FETCH_COLUMN)
        : [pd('employee_id')];
    $ins = $pdo->prepare("INSERT INTO payroll_variations (id, period_year, period_month, employee_id, item_id, quantity, rate, amount, note, created_by)
                          VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $n = 0; $total = 0.0;
    foreach ($ids as $empId) {
        $emp = payrollEmployee($pdo, (string)$empId);
        if (!$emp) continue;
        $basic = (float)$emp['salary'];
        $value = $item['calc'] === 'fixed' ? round((float)$amount, 2) : payItemAmount($pdo, $item, $qty, $rate, $amount, $basic, $basic);
        $ins->execute([generateUUID(), $period[0], $period[1], $emp['id'], $item['id'], $qty, $rate, $value,
                       mb_substr(pd('note'), 0, 255) ?: null, $_SESSION['user_id'] ?? null]);
        $n++; $total += $value;
    }
    if (!$n) flashRedirect($back, 'error', 'Choose an employee.');
    logAction($pdo, 'create', 'payroll', $item['id'], "{$item['name']} for {$n} employee(s), " . periodLabel($period[0], $period[1]));
    $p = periodForMonth($pdo, $period[0], $period[1]);
    flashRedirect($back, 'success', "{$item['name']} of " . ksh($total) . ' added to ' . periodLabel($period[0], $period[1])
        . ($n > 1 ? " for {$n} staff" : '') . ($p && $p['status'] === 'Processing' ? ' — re-generate the payroll to include it.' : '.'));
}

if ($action === 'delete_variation') {
    needPayrollRight($pdo, 'edit');
    $back = payrollBack('payroll.php?tab=items');
    $st = $pdo->prepare("SELECT * FROM payroll_variations WHERE id = ?");
    $st->execute([pd('variation_id')]);
    $v = $st->fetch();
    if (!$v) flashRedirect($back, 'error', 'Not found.');
    if (!monthIsOpen($pdo, (int)$v['period_year'], (int)$v['period_month'])) flashRedirect($back, 'error', 'That month\'s payroll is submitted or approved.');
    $pdo->prepare("DELETE FROM payroll_variations WHERE id = ?")->execute([$v['id']]);
    flashRedirect($back, 'success', 'Removed.');
}

/* ═══════════════════════════════════════════════════════════════════════
   PAYING STAFF
   ═══════════════════════════════════════════════════════════════════════ */

/** Insert one batch of net pay payments and post it. */
function recordSalaryBatch(PDO $pdo, string $periodId, array $lines, string $method, ?string $account, string $paidOn, string $ref, ?string $note): string {
    $batch = generateUUID();
    $ins = $pdo->prepare("INSERT INTO payroll_payments (id, batch_id, period_id, entry_id, employee_id, amount, method, bank_account_id, reference, paid_on, note, recorded_by)
                          VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $pdo->beginTransaction();
    try {
        foreach ($lines as $l) {
            $ins->execute([generateUUID(), $batch, $periodId, $l['entry_id'], $l['employee_id'], $l['amount'], $method, $account,
                           $ref !== '' ? mb_substr($ref, 0, 100) : null, $paidOn, $note, $_SESSION['user_id'] ?? null]);
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $ex;
    }
    payrollGlSync($pdo, 'salarypay', $batch);
    return $batch;
}

/**
 * Pay net salaries for the entries ticked. "Each employee's usual method"
 * makes one batch per method, as each is a separate debit at the bank.
 */
if ($action === 'pay_salaries') {
    needPayrollRight($pdo, 'edit');
    $periodId = pd('period_id');
    $period   = loadPeriod($pdo, $periodId);
    $back     = "../payroll_period.php?id={$periodId}";
    if (!$period || $period['status'] !== 'Finalised') flashRedirect($back, 'error', 'Approve the payroll before paying staff.');

    $ids     = array_values(array_filter(array_map('strval', (array)($_POST['entry_ids'] ?? []))));
    $method  = pd('method', 'auto');
    $account = pBankAccount($pdo);
    $paidOn  = pDate('paid_on', date('Y-m-d'));
    if (!$ids) flashRedirect($back, 'error', 'Tick the staff to pay.');
    if ($method !== 'auto' && !in_array($method, SALARY_PAY_METHODS, true)) $method = 'Bank Transfer';

    $paid = periodPaidByEntry($pdo, $periodId);
    $st   = $pdo->prepare("SELECT id, employee_id, net_pay FROM payroll_entries WHERE period_id = ? AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
    $st->execute(array_merge([$periodId], $ids));
    $entries = $st->fetchAll();
    $how     = employeePayDetails($pdo, array_column($entries, 'employee_id'));

    $groups = [];
    foreach ($entries as $en) {
        $left = round((float)$en['net_pay'] - ($paid[$en['id']]['paid'] ?? 0), 2);
        if ($left <= 0.004) continue;
        $m = $method === 'auto' ? (($how[$en['employee_id']]['method'] ?? '') ?: 'Bank Transfer') : $method;
        $groups[$m][] = ['entry_id' => $en['id'], 'employee_id' => $en['employee_id'], 'amount' => $left];
    }
    if (!$groups) flashRedirect($back, 'error', 'Everyone ticked has already been paid.');

    $n = 0; $total = 0.0;
    try {
        foreach ($groups as $m => $lines) {
            recordSalaryBatch($pdo, $periodId, $lines, $m, $account, $paidOn, pd('reference'), pd('note') ?: null);
            $n += count($lines); $total += array_sum(array_column($lines, 'amount'));
        }
    } catch (Throwable $ex) {
        flashRedirect($back, 'error', 'Payments could not be saved: ' . $ex->getMessage());
    }
    logAction($pdo, 'pay', 'payroll', $periodId, "Net pay of {$total} paid to {$n} staff");
    flashRedirect($back, 'success', 'Recorded ' . ksh($total) . " paid to {$n} staff" . (count($groups) > 1 ? ' in ' . count($groups) . ' batches (one per method)' : '') . '.');
}

/** One payment to one person — part of their pay, or a correction. */
if ($action === 'record_salary_payment') {
    needPayrollRight($pdo, 'edit');
    $periodId = pd('period_id');
    $back     = "../payroll_period.php?id={$periodId}";
    $st = $pdo->prepare("SELECT pe.*, pp.status AS period_status FROM payroll_entries pe JOIN payroll_periods pp ON pp.id = pe.period_id
                         WHERE pe.id = ? AND pe.period_id = ?");
    $st->execute([pd('entry_id'), $periodId]);
    $en = $st->fetch();
    if (!$en || $en['period_status'] !== 'Finalised') flashRedirect($back, 'error', 'Approve the payroll before paying staff.');
    $left   = round((float)$en['net_pay'] - (periodPaidByEntry($pdo, $periodId)[$en['id']]['paid'] ?? 0), 2);
    $amount = round(pf('amount'), 2);
    if ($amount <= 0 || $amount > $left + 0.009) flashRedirect($back, 'error', 'Enter an amount up to the ' . ksh($left) . ' still owed.');
    $method = in_array(pd('method'), SALARY_PAY_METHODS, true) ? pd('method') : 'Bank Transfer';
    recordSalaryBatch($pdo, $periodId, [['entry_id' => $en['id'], 'employee_id' => $en['employee_id'], 'amount' => $amount]],
                      $method, pBankAccount($pdo), pDate('paid_on', date('Y-m-d')), pd('reference'), pd('note') ?: null);
    flashRedirect($back, 'success', 'Payment of ' . ksh($amount) . ' recorded.');
}

if ($action === 'undo_salary_batch') {
    needPayrollRight($pdo, 'edit');
    $batch = pd('batch_id');
    $st = $pdo->prepare("SELECT period_id, SUM(amount) AS amount, COUNT(*) AS n FROM payroll_payments WHERE batch_id = ? GROUP BY period_id");
    $st->execute([$batch]);
    $b = $st->fetch();
    $back = payrollBack($b ? "payroll_period.php?id={$b['period_id']}" : 'payroll.php?tab=payments');
    if (!$b) flashRedirect($back, 'error', 'Payment not found.');
    if (salaryBatchCleared($pdo, $batch)) flashRedirect($back, 'error', 'This payment is already ticked off on a completed bank reconciliation.');
    $pdo->prepare("DELETE FROM payroll_payments WHERE batch_id = ?")->execute([$batch]);
    payrollGlSync($pdo, 'salarypay', $batch);   // reverses its journal
    logAction($pdo, 'delete', 'payroll', $b['period_id'], "Salary payment of {$b['amount']} undone");
    flashRedirect($back, 'success', 'Payment of ' . ksh((float)$b['amount']) . ' undone.');
}

/** How an employee is paid: their own choice of method and M-Pesa number. */
if ($action === 'save_pay_profile') {
    needPayrollRight($pdo, 'edit');
    $empId  = pd('employee_id');
    $method = in_array(pd('pay_method'), SALARY_PAY_METHODS, true) ? pd('pay_method') : 'Auto';
    $phone  = pd('mpesa_phone');
    if ($phone !== '' && payrollMsisdn($phone) === '') flashRedirect(payrollBack("payroll_employee.php?id={$empId}"), 'error', 'That M-Pesa number does not look right — use 07XX XXX XXX.');
    $pdo->prepare("INSERT INTO employee_tax_profile (employee_id, pay_method, mpesa_phone) VALUES (?, ?, ?)
                   ON DUPLICATE KEY UPDATE pay_method = VALUES(pay_method), mpesa_phone = VALUES(mpesa_phone)")
        ->execute([$empId, $method, $phone !== '' ? payrollMsisdn($phone) : null]);
    flashRedirect(payrollBack("payroll_employee.php?id={$empId}"), 'success', 'Payment details saved.');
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
             nssf_type, use_shif, housing_levy_applies)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
         ON DUPLICATE KEY UPDATE
            kra_pin=VALUES(kra_pin), nssf_number=VALUES(nssf_number), shif_number=VALUES(shif_number),
            house_allowance=VALUES(house_allowance), transport_allowance=VALUES(transport_allowance),
            medical_allowance=VALUES(medical_allowance), other_allowances=VALUES(other_allowances),
            helb_amount=VALUES(helb_amount), loan_amount=VALUES(loan_amount),
            insurance_premiums=VALUES(insurance_premiums), mortgage_interest=VALUES(mortgage_interest),
            nssf_type=VALUES(nssf_type), use_shif=VALUES(use_shif), housing_levy_applies=VALUES(housing_levy_applies)"
    )->execute([
        $empId, strtoupper(pd('kra_pin')), pd('nssf_number'), pd('shif_number'),
        pf('house_allowance'), pf('transport_allowance'), pf('medical_allowance'), pf('other_allowances'),
        pf('helb_amount'), pf('loan_amount'), pf('insurance_premiums'), pf('mortgage_interest'),
        pd('nssf_type', 'new') === 'old' ? 'old' : 'new', pd('use_shif', '1') === '1' ? 1 : 0,
        pd('housing_levy_applies', '1') === '0' ? 0 : 1,
    ]);
    logAction($pdo, 'update', 'hr', $empId, 'Tax profile updated' . (pd('housing_levy_applies', '1') === '0' ? ' — not liable for the Housing Levy' : ''));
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

    // Paid out now? Then it leaves the account chosen and the receivable is set up
    $paidOut = $approveNow && pd('disburse_now') === '1';
    if ($paidOut) {
        $method = in_array(pd('disburse_method'), SALARY_PAY_METHODS, true) ? pd('disburse_method') : 'Bank Transfer';
        $pdo->prepare("UPDATE staff_loans SET disbursed_on = ?, disburse_method = ?, disburse_account_id = ?, disburse_ref = ? WHERE id = ?")
            ->execute([pDate('disbursed_on', date('Y-m-d')), $method, pBankAccount($pdo, 'disburse_account_id'), pd('disburse_ref') ?: null, $id]);
        payrollGlSync($pdo, 'loandisb', $id);
    }

    $what = $kind === 'advance' ? 'Salary advance' : 'Loan';
    flashRedirect(payrollBack("payroll.php?tab={$tab}"), 'success',
        "{$what} recorded for {$employee['full_name']}: " . ksh($total) . " over {$n} month" . ($n > 1 ? 's' : '')
        . ($approveNow ? ', recovered from ' . periodLabel($start[0], $start[1]) . ' payroll' . ($paidOut ? ' — paid out and posted.' : '. Record when it is paid out.') : ', awaiting approval.'));
}

/** Record that an approved loan or advance has been paid to the employee. */
if ($action === 'disburse_loan') {
    needPayrollRight($pdo, 'edit');
    $loan = loadLoan($pdo, pd('loan_id'));
    $tab  = ($loan['kind'] ?? '') === 'advance' ? 'advances' : 'loans';
    if (!$loan || in_array($loan['status'], ['Pending', 'Rejected'], true)) {
        flashRedirect(payrollBack("payroll.php?tab={$tab}"), 'error', 'Approve it before paying it out.');
    }
    $method = in_array(pd('disburse_method'), SALARY_PAY_METHODS, true) ? pd('disburse_method') : 'Bank Transfer';
    $pdo->prepare("UPDATE staff_loans SET disbursed_on = ?, disburse_method = ?, disburse_account_id = ?, disburse_ref = ? WHERE id = ?")
        ->execute([pDate('disbursed_on', date('Y-m-d')), $method, pBankAccount($pdo, 'disburse_account_id'), pd('disburse_ref') ?: null, $loan['id']]);
    payrollGlSync($pdo, 'loandisb', $loan['id']);
    logAction($pdo, 'update', 'payroll', $loan['id'], ($loan['reference'] ?: 'Loan') . " paid out by {$method}");
    flashRedirect(payrollBack("payroll.php?tab={$tab}"), 'success', ($loan['reference'] ?: 'Loan') . ' recorded as paid out.');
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
    if ($action === 'write_off_loan') payrollGlSync($pdo, 'loanwo', $loan['id']);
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
    $payId  = generateUUID();
    $pdo->prepare("INSERT INTO staff_loan_payments (id, loan_id, period_id, amount, paid_on, method, note, bank_account_id) VALUES (?, ?, NULL, ?, ?, ?, ?, ?)")
        ->execute([$payId, $loan['id'], $amount, pDate('paid_on', date('Y-m-d')), $method, pd('note') ?: null, pBankAccount($pdo)]);
    if ($amount >= $left - 0.009) $pdo->prepare("UPDATE staff_loans SET status = 'Cleared' WHERE id = ?")->execute([$loan['id']]);
    payrollGlSync($pdo, 'loanrepay', $payId);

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
        payrollGlSync($pdo, 'loandisb', $loan['id']);   // reverses a payout posting, if any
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
    $pdo->prepare("INSERT INTO statutory_remittances (id, period_id, authority, amount, paid_on, reference, recorded_by, bank_account_id, method)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                   ON DUPLICATE KEY UPDATE amount = VALUES(amount), paid_on = VALUES(paid_on), reference = VALUES(reference),
                                           recorded_by = VALUES(recorded_by), bank_account_id = VALUES(bank_account_id), method = VALUES(method)")
        ->execute([generateUUID(), $periodId, $authority, round(pf('amount'), 2), pDate('paid_on', date('Y-m-d')),
                   pd('reference') ?: null, $_SESSION['user_id'] ?? null, pBankAccount($pdo),
                   in_array(pd('method'), SALARY_PAY_METHODS, true) ? pd('method') : null]);
    $rid = $pdo->prepare("SELECT id FROM statutory_remittances WHERE period_id = ? AND authority = ?");
    $rid->execute([$periodId, $authority]);
    payrollGlSync($pdo, 'statremit', (string)$rid->fetchColumn());
    logAction($pdo, 'update', 'payroll', $periodId, STATUTORY_AUTHORITIES[$authority]['label'] . ' remittance recorded (' . pd('reference') . ')');
    flashRedirect(payrollBack('payroll.php?tab=statutory'), 'success', STATUTORY_AUTHORITIES[$authority]['label'] . ' remittance recorded.');
}

if ($action === 'clear_remittance') {
    needPayrollRight($pdo, 'edit');
    $rid = $pdo->prepare("SELECT id FROM statutory_remittances WHERE period_id = ? AND authority = ?");
    $rid->execute([pd('period_id'), strtoupper(pd('authority'))]);
    $remId = (string)$rid->fetchColumn();
    $pdo->prepare("DELETE FROM statutory_remittances WHERE period_id = ? AND authority = ?")
        ->execute([pd('period_id'), strtoupper(pd('authority'))]);
    if ($remId !== '') payrollGlSync($pdo, 'statremit', $remId);   // reverses its journal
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

/* ═══════════════════════════════════════════════════════════════════════
   FINAL DUES
   ═══════════════════════════════════════════════════════════════════════ */

if ($action === 'save_final_dues') {
    needPayrollRight($pdo, 'create');
    $id    = pd('final_id');
    $empId = pd('employee_id');
    $emp   = payrollEmployee($pdo, $empId);
    $exit  = pDate('exit_date');
    $pay   = parseYm(pd('pay_month'));
    $back  = payrollBack('payroll.php?tab=exits');
    if (!$emp || !$exit || !$pay) flashRedirect($back, 'error', 'Choose the employee, the last day of work and the payroll month to pay it in.');
    if (!monthIsOpen($pdo, $pay[0], $pay[1])) flashRedirect($back, 'error', periodLabel($pay[0], $pay[1]) . ' payroll is already submitted or approved — pay the final dues in a later month.');
    if (ymIndex($pay[0], $pay[1]) < ymIndex((int)date('Y', strtotime($exit)), (int)date('n', strtotime($exit)))) {
        flashRedirect($back, 'error', 'Final dues are paid in the month of leaving or later.');
    }
    $reason = in_array(pd('exit_reason'), FINAL_EXIT_REASONS, true) ? pd('exit_reason') : 'Resignation';
    $vals = [
        $empId, $exit, $reason, max(0.0, pf('notice_days')), max(0.0, pf('leave_days')),
        max(0.0, pf('severance_days')), max(0.0, pf('gratuity_days')),
        max(0.0, round(pf('other_earnings'), 2)), mb_substr(pd('other_earnings_note'), 0, 255) ?: null,
        max(0.0, round(pf('other_deductions'), 2)), mb_substr(pd('other_deductions_note'), 0, 255) ?: null,
        pd('recover_loans', '1') === '1' ? 1 : 0, $pay[0], $pay[1], pd('notes') ?: null,
    ];
    if ($id !== '') {
        $f = finalDues($pdo, $id);
        if (!$f || $f['status'] !== 'Draft') flashRedirect($back, 'error', 'Only a draft settlement can be changed.');
        $pdo->prepare("UPDATE payroll_final_dues SET employee_id = ?, exit_date = ?, exit_reason = ?, notice_days = ?, leave_days = ?,
                              severance_days = ?, gratuity_days = ?, other_earnings = ?, other_earnings_note = ?, other_deductions = ?,
                              other_deductions_note = ?, recover_loans = ?, pay_year = ?, pay_month = ?, notes = ? WHERE id = ?")
            ->execute(array_merge($vals, [$id]));
    } else {
        $open = $pdo->prepare("SELECT id FROM payroll_final_dues WHERE employee_id = ? AND status IN ('Draft', 'Approved')");
        $open->execute([$empId]);
        if ($x = $open->fetchColumn()) flashRedirect("../payroll_final_dues.php?id={$x}", 'error', "{$emp['full_name']} already has a settlement in progress.");
        $id = generateUUID();
        $pdo->prepare("INSERT INTO payroll_final_dues (employee_id, exit_date, exit_reason, notice_days, leave_days, severance_days, gratuity_days,
                              other_earnings, other_earnings_note, other_deductions, other_deductions_note, recover_loans, pay_year, pay_month, notes,
                              id, created_by)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute(array_merge($vals, [$id, $_SESSION['user_id'] ?? null]));
    }
    logAction($pdo, 'update', 'payroll', $id, "Final dues drafted for {$emp['full_name']} ({$reason})");
    flashRedirect("../payroll_final_dues.php?id={$id}", 'success', 'Settlement saved as a draft. Check the figures, then approve it.');
}

/**
 * Approve: the employee leaves on the exit date and the settlement is paid
 * with the chosen month's payroll.
 */
if ($action === 'approve_final_dues') {
    needPayrollRight($pdo, 'approve');
    $f = finalDues($pdo, pd('final_id'));
    if (!$f || $f['status'] !== 'Draft') flashRedirect(payrollBack('payroll.php?tab=exits'), 'error', 'Only a draft settlement can be approved.');
    $back = "../payroll_final_dues.php?id={$f['id']}";
    if (!monthIsOpen($pdo, (int)$f['pay_year'], (int)$f['pay_month'])) {
        flashRedirect($back, 'error', periodLabel((int)$f['pay_year'], (int)$f['pay_month']) . ' payroll is already submitted or approved — choose a later month.');
    }
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE payroll_final_dues SET status = 'Approved', approved_by = ?, approved_at = NOW() WHERE id = ?")
            ->execute([$_SESSION['user_id'] ?? null, $f['id']]);
        $pdo->prepare("UPDATE employees SET status = 'Terminated', termination_date = ?, termination_reason = COALESCE(NULLIF(termination_reason, ''), ?) WHERE id = ?")
            ->execute([$f['exit_date'], $f['exit_reason'], $f['employee_id']]);
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        flashRedirect($back, 'error', 'Could not approve: ' . $ex->getMessage());
    }
    logAction($pdo, 'approve', 'payroll', $f['id'], "Final dues approved for {$f['full_name']}");
    $p = periodForMonth($pdo, (int)$f['pay_year'], (int)$f['pay_month']);
    flashRedirect($back, 'success', 'Approved. ' . $f['full_name'] . ' is marked as having left on ' . date('j M Y', strtotime($f['exit_date']))
        . '; the dues are paid with ' . periodLabel((int)$f['pay_year'], (int)$f['pay_month']) . ' payroll'
        . ($p && $p['status'] === 'Processing' ? ' — re-generate it to include them.' : '.'));
}

if (in_array($action, ['cancel_final_dues', 'delete_final_dues'], true)) {
    needPayrollRight($pdo, $action === 'cancel_final_dues' ? 'approve' : 'edit');
    $f = finalDues($pdo, pd('final_id'));
    $back = payrollBack('payroll.php?tab=exits');
    if (!$f) flashRedirect($back, 'error', 'Settlement not found.');
    $entry = finalDuesEntry($pdo, $f['id']);
    if ($entry && in_array($entry['period_status'], ['Submitted', 'Finalised'], true)) {
        flashRedirect("../payroll_final_dues.php?id={$f['id']}", 'error', 'It is in a payroll that has been submitted or approved.');
    }
    if ($action === 'delete_final_dues') {
        if ($f['status'] !== 'Draft') flashRedirect("../payroll_final_dues.php?id={$f['id']}", 'error', 'Only a draft can be deleted — cancel an approved settlement instead.');
        $pdo->prepare("DELETE FROM payroll_final_dues WHERE id = ?")->execute([$f['id']]);
        flashRedirect('../payroll.php?tab=exits', 'success', 'Draft deleted.');
    }
    $pdo->prepare("UPDATE payroll_final_dues SET status = 'Cancelled' WHERE id = ?")->execute([$f['id']]);
    logAction($pdo, 'update', 'payroll', $f['id'], "Final dues cancelled for {$f['full_name']}");
    flashRedirect("../payroll_final_dues.php?id={$f['id']}", 'success', 'Settlement cancelled' . ($entry ? ' — re-generate the payroll to take it out.' : '.')
        . ' The employee record is unchanged; reinstate them in HR if they are staying.');
}

/* ═══════════════════════════════════════════════════════════════════════
   SETTINGS
   ═══════════════════════════════════════════════════════════════════════ */

if ($action === 'save_payroll_settings') {
    needPayrollRight($pdo, 'approve');
    $hours = max(100.0, min(300.0, pf('payroll_hours_per_month', 225)));
    $days  = max(20.0, min(31.0, pf('payroll_days_per_month', 30)));
    setSetting($pdo, 'payroll_hours_per_month', (string)$hours);
    setSetting($pdo, 'payroll_days_per_month', (string)$days);
    flashRedirect(payrollBack('payroll.php?tab=items'), 'success', 'Payroll rates saved.');
}

flashRedirect(payrollBack(), 'error', 'Unknown action.');
