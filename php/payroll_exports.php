<?php
/**
 * Payroll by-products — Primelink Management System
 *
 *   ?period_id=…&type=register   payroll register (Excel)
 *                    bank        net pay schedule for the bank / M-Pesa (Excel)
 *                    paye        PAYE schedule in the shape of the iTax P10 (Excel)
 *                    nssf        NSSF contribution schedule (Excel)
 *                    shif        SHIF contribution schedule (Excel)
 *                    ahl         Affordable Housing Levy schedule (Excel)
 *                    nita        NITA levy schedule (Excel)
 *                    helb        HELB deductions schedule (Excel)
 *                    summary     statutory remittance summary to sign off (PDF)
 *                    eft         bank transfer file: one line per person paid by bank (CSV)
 *                    mpesa       M-Pesa bulk payment file (CSV)
 *                    advice      payment instruction letter to the bank (PDF)
 *
 * The schedules carry every figure a return needs, laid out to copy into the
 * authority's template or portal. Totals are live formulas.
 */

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'staff']);
require_once __DIR__ . '/includes/payroll_extras.php';
require_once __DIR__ . '/includes/xlsx_writer.php';
require_once __DIR__ . '/includes/pdf_writer.php';
require_once __DIR__ . '/includes/payslip_doc.php';
ensurePayrollExtras($pdo);

$periodId = trim((string)($_GET['period_id'] ?? ''));
$type     = (string)($_GET['type'] ?? 'register');

$st = $pdo->prepare("SELECT * FROM payroll_periods WHERE id = ?");
$st->execute([$periodId]);
$period = $st->fetch();
if (!$period) { header('Location: payroll.php?error=' . urlencode('Payroll period not found.')); exit(); }

$Y     = (int)$period['period_year'];
$M     = (int)$period['period_month'];
$label = periodLabel($Y, $M);
$co    = payslipCompany($pdo);
$nums  = getSettings($pdo, ['kra_pin', 'nssf_employer_no', 'shif_employer_no', 'nita_employer_no']);

$q = $pdo->prepare("
    SELECT pe.*, e.full_name, e.staff_no, e.id_number, e.phone, e.role AS role_title, e.department,
           tp.kra_pin, tp.nssf_number, tp.shif_number
    FROM payroll_entries pe
    JOIN employees e ON e.id = pe.employee_id
    LEFT JOIN employee_tax_profile tp ON tp.employee_id = pe.employee_id
    WHERE pe.period_id = ?
    ORDER BY e.full_name
");
$q->execute([$periodId]);
$rows = $q->fetchAll();
if (!$rows) { header('Location: payroll_period.php?id=' . urlencode($periodId) . '&error=' . urlencode('Generate the payroll first.')); exit(); }

/** "John Kamau Mwangi" → ['Mwangi', 'John Kamau'] (surname last, as on Kenyan IDs). */
function splitName(string $name): array {
    $parts = preg_split('/\s+/', trim($name)) ?: [''];
    $last  = count($parts) > 1 ? array_pop($parts) : '';
    return [$last, implode(' ', $parts)];
}
$f = fn(array $r, string $k) => round((float)($r[$k] ?? 0), 2);

/* ═══════════════════════════════════════════════════════════════════════
   PAYING STAFF: BANK FILE, M-PESA FILE, PAYMENT INSTRUCTION
   ═══════════════════════════════════════════════════════════════════════ */

if (in_array($type, ['eft', 'mpesa', 'advice'], true)) {
    $how    = employeePayDetails($pdo, array_column($rows, 'employee_id'));
    $paidBy = periodPaidByEntry($pdo, $periodId);
    $want   = $type === 'mpesa' ? 'M-Pesa' : 'Bank Transfer';
    $ref    = 'SALARY ' . strtoupper(date('M Y', mktime(0, 0, 0, $M, 1, $Y)));

    // What is still to pay to each person paid this way; once all are paid, the full net pay
    $lines = [];
    foreach ($rows as $r) {
        $h = $how[$r['employee_id']] ?? null;
        if (!$h || $h['method'] !== $want || (float)$r['net_pay'] <= 0) continue;
        $lines[] = ['r' => $r, 'h' => $h, 'left' => round((float)$r['net_pay'] - ($paidBy[$r['id']]['paid'] ?? 0), 2), 'net' => (float)$r['net_pay']];
    }
    $owing = array_filter($lines, fn($l) => $l['left'] > 0.009);
    foreach ($lines as &$l) $l['amount'] = $owing ? $l['left'] : $l['net'];
    unset($l);
    if ($owing) $lines = array_values(array_filter($lines, fn($l) => $l['left'] > 0.009));

    // Spreadsheet formulas cannot be smuggled in through a name
    $cell = fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : (string)$v;

    if ($type === 'eft' || $type === 'mpesa') {
        $name = ($type === 'eft' ? 'Bank transfers ' : 'M-Pesa bulk ') . $label . '.csv';
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        if ($type === 'eft') {
            fputcsv($out, ['Beneficiary name', 'Bank', 'Branch', 'Account number', 'Amount', 'Reference', 'Staff no.']);
            foreach ($lines as $l) {
                $b = $l['h']['bank'];
                fputcsv($out, [$cell($b['account_name'] ?: $l['r']['full_name']), $cell($b['bank_name']), $cell($b['branch_name'] ?? ''),
                               $cell($b['account_no']), number_format($l['amount'], 2, '.', ''), $ref, $cell($l['r']['staff_no'] ?? '')]);
            }
        } else {
            // M-Pesa pays whole shillings
            fputcsv($out, ['Phone number', 'Amount', 'Name', 'Reference']);
            foreach ($lines as $l) {
                fputcsv($out, [$l['h']['phone'], (string)floor($l['amount']), $cell($l['r']['full_name']), $ref]);
            }
        }
        fclose($out);
        exit();
    }

    // ── The payment instruction letter ────────────────────────────────
    $acct  = getBankAccount($pdo, (string)($_GET['account'] ?? ''));
    if (!$acct) foreach (getBankAccounts($pdo) as $a) { if (($a['account_type'] ?? '') === 'Bank') { $acct = $a; break; } }
    $total = array_sum(array_column($lines, 'amount'));

    $pdf = new PdfWriter('A4', false);
    $pdf->title  = 'Salary payment instruction — ' . $label;
    $pdf->author = $co['name'];
    $pdf->addPage();
    $W = $pdf->pageWidth(); $H = $pdf->pageHeight(); $Mg = 48.0; $R = $W - $Mg;
    $INK = [0.07, 0.09, 0.15]; $MUT = [0.40, 0.44, 0.50]; $LINE = [0.86, 0.88, 0.91];

    $y = 56;
    if ($co['logo_file'] !== '') { $pdf->image($co['logo_file'], $Mg, $y - 22, 90, 40); $y += 26; }
    $pdf->text($Mg, $y, $co['name'], 14, 'B', 'L', $INK);
    $pdf->text($Mg, $y + 14, $pdf->fit($co['contact'], 320, 7.6), 7.6, 'R', 'L', $MUT);
    $pdf->text($R, $y, date('j F Y'), 9, 'R', 'R', $INK);
    $y += 50;
    $pdf->text($Mg, $y, 'The Branch Manager', 9.5, 'B', 'L', $INK);
    $pdf->text($Mg, $y + 13, $acct ? trim(($acct['bank_name'] ?: $acct['name']) . ($acct['branch'] ? ', ' . $acct['branch'] . ' branch' : '')) : '________________________', 9.5, 'R', 'L', $INK);
    $y += 44;
    $pdf->text($Mg, $y, 'RE: SALARY PAYMENT INSTRUCTION — ' . mb_strtoupper($label), 10.5, 'B', 'L', $INK);
    $pdf->line($Mg, $y + 5, $R, $y + 5, 0.8, $INK);
    $y += 24;
    $intro = 'Please debit our account ' . ($acct ? trim(($acct['account_name'] ?: $co['name']) . ', account number ' . ($acct['account_no'] ?: '________')) : 'number ________________')
           . ' with KSh ' . number_format($total, 2) . ' (' . count($lines) . ' payment' . (count($lines) === 1 ? '' : 's')
           . ') and credit the accounts below with the amounts shown, quoting the reference "' . $ref . '".';
    foreach ($pdf->wrap($intro, $R - $Mg, 9.5) as $ln) { $pdf->text($Mg, $y, $ln, 9.5, 'R', 'L', $INK); $y += 14; }
    $y += 10;

    $cols = [[$Mg, 'BENEFICIARY', 'L'], [$Mg + 170, 'BANK', 'L'], [$Mg + 290, 'BRANCH', 'L'], [$Mg + 380, 'ACCOUNT NO.', 'L'], [$R, 'AMOUNT (KSH)', 'R']];
    $head = function () use ($pdf, &$y, $cols, $Mg, $R, $INK) {
        $pdf->rect($Mg - 4, $y - 11, $R - $Mg + 8, 17, [0.94, 0.95, 0.96]);
        foreach ($cols as [$x, $t, $a]) $pdf->text($x, $y, $t, 6.8, 'B', $a, $INK);
        $y += 16;
    };
    $head();
    foreach ($lines as $i => $l) {
        if ($y > $H - 150) { $pdf->addPage(); $y = 60; $head(); }
        $b = $l['h']['bank'] ?? [];
        $pdf->text($cols[0][0], $y, $pdf->fit(($b['account_name'] ?? '') ?: $l['r']['full_name'], 160, 8.4), 8.4, 'R', 'L', $INK);
        $pdf->text($cols[1][0], $y, $pdf->fit((string)($b['bank_name'] ?? ''), 112, 8.4), 8.4, 'R', 'L', $INK);
        $pdf->text($cols[2][0], $y, $pdf->fit((string)($b['branch_name'] ?? ''), 84, 8.4), 8.4, 'R', 'L', $INK);
        $pdf->text($cols[3][0], $y, (string)($b['account_no'] ?? ''), 8.4, 'R', 'L', $INK);
        $pdf->text($R, $y, number_format($l['amount'], 2), 8.4, 'R', 'R', $INK);
        $pdf->line($Mg, $y + 5, $R, $y + 5, 0.3, $LINE);
        $y += 16;
    }
    if (!$lines) { $pdf->text($Mg, $y, 'No one on this payroll is paid by bank transfer.', 8.6, 'I', 'L', $MUT); $y += 16; }
    $pdf->rect($Mg - 4, $y - 10, $R - $Mg + 8, 19, [0.94, 0.95, 0.96]);
    $pdf->text($Mg, $y + 3, 'TOTAL', 8.6, 'B', 'L', $INK);
    $pdf->text($R, $y + 3, number_format($total, 2), 9.2, 'B', 'R', $INK);
    $y += 40;
    if ($y > $H - 130) { $pdf->addPage(); $y = 80; }
    $pdf->text($Mg, $y, 'Yours faithfully,', 9.5, 'R', 'L', $INK);
    $y += 54;
    $half = ($R - $Mg - 40) / 2;
    foreach (['Authorised signatory', 'Authorised signatory'] as $k => $who) {
        $sx = $Mg + $k * ($half + 40);
        $pdf->line($sx, $y, $sx + $half, $y, 0.6, $INK);
        $pdf->text($sx, $y + 11, mb_strtoupper($who) . ' · NAME & SIGNATURE', 6.6, 'B', 'L', $MUT);
    }
    $pdf->text($Mg, $H - 30, 'Generated ' . date('d/m/Y H:i') . ' from the ' . $label . ' payroll' . ($period['status'] === 'Finalised' ? '' : ' (not yet approved)'), 6.4, 'R', 'L', $MUT);
    $pdf->download('Salary payment instruction ' . $label . '.pdf');
    exit();
}

/* ═══════════════════════════════════════════════════════════════════════
   THE SUMMARY (PDF)
   ═══════════════════════════════════════════════════════════════════════ */

if ($type === 'summary') {
    $t   = periodTotals($pdo, $periodId);
    $pos = statutoryPosition($pdo, $period);

    $pdf = new PdfWriter('A4', false);
    $pdf->title  = 'Statutory remittance summary — ' . $label;
    $pdf->author = $co['name'];
    $pdf->addPage();
    $W = $pdf->pageWidth(); $Mg = 40.0; $R = $W - $Mg;
    $INK = [0.07, 0.09, 0.15]; $MUT = [0.40, 0.44, 0.50]; $LINE = [0.86, 0.88, 0.91];

    $pdf->rect(0, 0, $W, 86, [0.06, 0.09, 0.16]);
    $pdf->rect(0, 86, $W, 3, [0.09, 0.64, 0.29]);
    $pdf->text($Mg, 38, $co['name'], 15, 'B', 'L', [1, 1, 1]);
    $pdf->text($Mg, 54, $pdf->fit($co['contact'], 320, 7.2), 7.2, 'R', 'L', [0.70, 0.75, 0.82]);
    $pdf->text($R, 36, 'STATUTORY REMITTANCES', 13, 'B', 'R', [1, 1, 1]);
    $pdf->text($R, 52, $label . ' payroll · ' . $period['status'], 9.5, 'B', 'R', [0.53, 0.94, 0.67]);

    $y = 116;
    $ids = array_filter([
        'Employer KRA PIN' => $nums['kra_pin'] ?? '', 'NSSF employer no.' => $nums['nssf_employer_no'] ?? '',
        'SHA employer code' => $nums['shif_employer_no'] ?? '', 'NITA registration' => $nums['nita_employer_no'] ?? '',
    ]);
    $i = 0;
    foreach ($ids as $k => $v) {
        $x = $Mg + ($i % 4) * (($R - $Mg) / 4);
        $pdf->text($x, $y, mb_strtoupper($k), 6, 'B', 'L', $MUT);
        $pdf->text($x, $y + 11, $v, 9, 'B', 'L', $INK);
        $i++;
    }
    if ($ids) $y += 34;

    // Table
    $cols = [['Authority', 150, 'L'], ['Employee', 70, 'R'], ['Employer', 70, 'R'], ['To remit', 80, 'R'], ['Due', 60, 'R'], ['Status', 85, 'R']];
    $x = $Mg;
    $pdf->rect($Mg, $y, $R - $Mg, 20, [0.95, 0.96, 0.97]);
    foreach ($cols as [$h, $w, $a]) {
        $pdf->text($a === 'L' ? $x + 6 : $x + $w - 6, $y + 13, mb_strtoupper($h), 6.6, 'B', $a, $MUT);
        $x += $w;
    }
    $y += 20;
    $split = [
        'PAYE' => [$t['paye'], 0], 'NSSF' => [$t['nssf_employee'], $t['nssf_employer']], 'SHIF' => [$t['shif'], 0],
        'AHL'  => [$t['housing_levy'], $t['housing_levy_employer']], 'NITA' => [0, $pos['NITA']['amount']], 'HELB' => [$t['helb'], 0],
    ];
    $grand = 0.0;
    foreach ($pos as $key => $s) {
        $x = $Mg;
        $status = $s['status'] . ($s['remittance'] ? ' ' . date('d/m', strtotime($s['remittance']['paid_on'])) : '');
        $cells = [
            [$s['label'], 'B'], [$split[$key][0] > 0 ? number_format($split[$key][0], 2) : '—', 'R'],
            [$split[$key][1] > 0 ? number_format($split[$key][1], 2) : '—', 'R'], [number_format($s['amount'], 2), 'B'],
            [date('d M', strtotime($s['due_date'])), 'R'], [$status, 'R'],
        ];
        foreach ($cols as $ci => [$h, $w, $a]) {
            $pdf->text($a === 'L' ? $x + 6 : $x + $w - 6, $y + 14, $cells[$ci][0], 8.4, $cells[$ci][1], $a, $INK);
            $x += $w;
        }
        $pdf->text($Mg + 6, $y + 25, $s['body'] . (!empty($s['remittance']['reference']) ? ' · Ref ' . $s['remittance']['reference'] : ''), 6.4, 'R', 'L', $MUT);
        $pdf->line($Mg, $y + 31, $R, $y + 31, 0.4, $LINE);
        $grand += $s['amount'];
        $y += 31;
    }
    $pdf->rect($Mg, $y, $R - $Mg, 22, [0.92, 0.98, 0.94]);
    $pdf->text($Mg + 6, $y + 15, 'TOTAL TO REMIT', 8.6, 'B', 'L', $INK);
    $pdf->text($Mg + 150 + 70 + 70 + 80 - 6, $y + 15, number_format($grand, 2), 9.5, 'B', 'R', $INK);
    $y += 44;

    // Payroll in brief
    $pdf->text($Mg, $y, 'PAYROLL IN BRIEF', 7.2, 'B', 'L', $MUT);
    $y += 14;
    foreach ([
        ['Employees paid', (string)$t['employees']],
        ['Gross pay', number_format($t['gross_pay'], 2)],
        ['Taxable pay', number_format($t['taxable_pay'], 2)],
        ['Net pay to staff', number_format($t['net_pay'], 2)],
        ['Loans & advances recovered', number_format($t['loan_deduction'] + $t['advance_deduction'], 2)],
        ['Cost to company', number_format($t['employer_cost'] ?: $t['gross_pay'] + $t['nssf_employer'] + $t['housing_levy_employer'], 2)],
    ] as [$k, $v]) {
        $pdf->text($Mg, $y, $k, 8.4, 'R', 'L', $INK);
        $pdf->text($Mg + 260, $y, $v, 8.4, 'B', 'R', $INK);
        $pdf->line($Mg, $y + 5, $Mg + 260, $y + 5, 0.3, $LINE);
        $y += 15;
    }
    $y += 14;
    foreach ($pdf->wrap('PAYE and the Housing Levy are paid on iTax with a payment registration number (PRN); the Levy falls due on the ninth working day. '
        . 'NSSF is filed on the NSSF employer portal, SHIF on the Social Health Authority portal and NITA on the NITA portal. '
        . 'Late payment attracts penalties and interest, so record each payment reference in the system when it is made.', $R - $Mg, 7.6) as $l) {
        $pdf->text($Mg, $y, $l, 7.6, 'R', 'L', $MUT);
        $y += 11;
    }

    // Sign-off
    $y = max($y + 40, $pdf->pageHeight() - 120);
    $third = ($R - $Mg - 40) / 3;
    foreach (['Prepared by', 'Checked by', 'Approved by'] as $k => $who) {
        $sx = $Mg + $k * ($third + 20);
        $pdf->line($sx, $y, $sx + $third, $y, 0.6, $INK);
        $pdf->text($sx, $y + 11, mb_strtoupper($who) . ' · DATE', 6.4, 'B', 'L', $MUT);
    }
    $pdf->text($Mg, $pdf->pageHeight() - 30, 'Generated ' . date('d/m/Y H:i') . ' · ' . $co['name'] . ' payroll', 6.4, 'R', 'L', $MUT);
    $pdf->download('Statutory remittances ' . $label . '.pdf');
    exit();
}

/* ═══════════════════════════════════════════════════════════════════════
   THE SCHEDULES (EXCEL)
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * Columns: [heading, width, kind (text|money|int), value(row) callable, total?]
 */
$bank = [];
try {
    foreach ($pdo->query("SELECT * FROM employee_bank_details ORDER BY is_primary DESC, created_at")->fetchAll() as $b) {
        $bank[$b['employee_id']] ??= $b;
    }
} catch (PDOException $ex) {}

$payHow = employeePayDetails($pdo, array_column($rows, 'employee_id'));
$text = fn(string $k) => fn(array $r) => (string)($r[$k] ?? '');
$num  = fn(string $k) => fn(array $r) => round((float)($r[$k] ?? 0), 2);

$sheets = [
    'register' => ['Payroll register', '', $rows, [
        ['Staff no.', 10, 'text', $text('staff_no')],
        ['Employee', 26, 'text', $text('full_name')],
        ['KRA PIN', 13, 'text', $text('kra_pin')],
        ['Basic salary', 12, 'money', $num('basic_salary'), true],
        ['Part month', 11, 'money', fn($r) => -$f($r, 'prorata_deduction'), true],
        ['Unpaid leave', 11, 'money', fn($r) => -$f($r, 'unpaid_leave_deduction'), true],
        ['House allow.', 11, 'money', $num('house_allowance'), true],
        ['Transport', 11, 'money', $num('transport_allowance'), true],
        ['Medical', 10, 'money', $num('medical_allowance'), true],
        ['Other allow.', 10, 'money', $num('other_allowances'), true],
        ['Commission', 11, 'money', $num('commission'), true],
        ['Overtime & other', 11, 'money', $num('extra_earnings'), true],
        ['Gross pay', 12, 'money', $num('gross_pay'), true],
        ['Tax-free pay', 11, 'money', $num('nontax_earnings'), true],
        ['Benefits in kind', 11, 'money', $num('benefits_in_kind'), true],
        ['NSSF', 10, 'money', $num('nssf_employee'), true],
        ['SHIF', 10, 'money', $num('shif'), true],
        ['Housing levy', 11, 'money', $num('housing_levy'), true],
        ['Taxable pay', 12, 'money', $num('taxable_pay'), true],
        ['PAYE', 11, 'money', $num('paye'), true],
        ['HELB', 9, 'money', $num('helb'), true],
        ['Loan', 10, 'money', $num('loan_deduction'), true],
        ['Advance', 10, 'money', $num('advance_deduction'), true],
        ['Other ded.', 10, 'money', $num('other_deductions'), true],
        ['Pension', 10, 'money', $num('pension_employee'), true],
        ['SACCO & other', 11, 'money', $num('item_deductions'), true],
        ['Total ded.', 12, 'money', $num('total_deductions'), true],
        ['Net pay', 12, 'money', $num('net_pay'), true],
        ['NSSF (employer)', 11, 'money', $num('nssf_employer'), true],
        ['AHL (employer)', 11, 'money', $num('housing_levy_employer'), true],
        ['Pension etc. (employer)', 12, 'money', $num('pension_employer'), true],
        ['NITA', 8, 'money', fn($r) => (float)$r['nita_employer'] > 0 ? (float)$r['nita_employer'] : ((float)$r['gross_pay'] > 0 ? NITA_LEVY : 0.0), true],
        ['Cost to company', 13, 'money', fn($r) => (float)$r['employer_cost'] > 0 ? (float)$r['employer_cost']
            : (float)$r['gross_pay'] + (float)$r['nssf_employer'] + (float)$r['housing_levy_employer'], true],
    ]],

    'bank' => ['Net pay schedule', 'Pay each person the net amount to the account shown.', $rows, [
        ['Staff no.', 10, 'text', $text('staff_no')],
        ['Employee', 26, 'text', $text('full_name')],
        ['Bank', 18, 'text', fn($r) => (string)($bank[$r['employee_id']]['bank_name'] ?? '')],
        ['Branch', 16, 'text', fn($r) => (string)($bank[$r['employee_id']]['branch_name'] ?? '')],
        ['Account name', 24, 'text', fn($r) => (string)($bank[$r['employee_id']]['account_name'] ?? '')],
        ['Account no.', 18, 'text', fn($r) => (string)($bank[$r['employee_id']]['account_no'] ?? '')],
        ['Paid by', 13, 'text', fn($r) => (string)($payHow[$r['employee_id']]['method'] ?? '') ?: 'Not set'],
        ['Phone (M-Pesa)', 15, 'text', fn($r) => ($payHow[$r['employee_id']]['phone'] ?? '') !== '' ? '+' . $payHow[$r['employee_id']]['phone'] : (string)($r['phone'] ?? '')],
        ['Net pay', 14, 'money', $num('net_pay'), true],
        ['Note', 22, 'text', fn($r) => ($payHow[$r['employee_id']]['ready'] ?? false) ? '' : 'No payment details on file'],
    ]],

    'paye' => ['PAYE schedule (P10)', 'Employer PIN ' . (($nums['kra_pin'] ?? '') ?: '—') . ' · enter on the iTax P10 employee details sheet.', $rows, [
        ['Employee PIN', 14, 'text', $text('kra_pin')],
        ['Employee name', 26, 'text', $text('full_name')],
        ['Residential status', 12, 'text', fn() => 'Resident'],
        ['Type of employee', 15, 'text', fn() => 'Primary Employee'],
        ['Basic salary', 12, 'money', fn($r) => $f($r, 'basic_salary') - $f($r, 'unpaid_leave_deduction') - $f($r, 'prorata_deduction'), true],
        ['Housing allowance', 12, 'money', $num('house_allowance'), true],
        ['Transport allowance', 12, 'money', $num('transport_allowance'), true],
        ['Other allowance', 12, 'money', fn($r) => $f($r, 'medical_allowance') + $f($r, 'other_allowances') + $f($r, 'commission') + $f($r, 'extra_earnings'), true],
        ['Total cash pay', 12, 'money', $num('gross_pay'), true],
        ['Non-cash benefits', 11, 'money', $num('benefits_in_kind'), true],
        ['Total gross pay', 12, 'money', fn($r) => $f($r, 'gross_pay') + $f($r, 'benefits_in_kind'), true],
        ['Pension / NSSF', 11, 'money', fn($r) => $f($r, 'pension_relief') > 0 ? $f($r, 'pension_relief') : $f($r, 'nssf_employee'), true],
        ['Housing levy', 11, 'money', $num('housing_levy'), true],
        ['SHIF', 10, 'money', $num('shif'), true],
        ['Mortgage interest', 11, 'money', $num('mortgage_deduction'), true],
        ['Taxable pay', 12, 'money', $num('taxable_pay'), true],
        ['Tax payable', 12, 'money', $num('paye_before_relief'), true],
        ['Personal relief', 11, 'money', $num('personal_relief'), true],
        ['Insurance relief', 11, 'money', $num('insurance_relief'), true],
        ['PAYE tax', 12, 'money', $num('paye'), true],
    ]],

    'nssf' => ['NSSF contribution schedule', 'Employer no. ' . (($nums['nssf_employer_no'] ?? '') ?: '—') . ' · 6% + 6%, Tier I and Tier II.', $rows, [
        ['Payroll no.', 11, 'text', $text('staff_no')],
        ['Surname', 16, 'text', fn($r) => splitName($r['full_name'])[0]],
        ['Other names', 20, 'text', fn($r) => splitName($r['full_name'])[1]],
        ['ID no.', 12, 'text', $text('id_number')],
        ['KRA PIN', 13, 'text', $text('kra_pin')],
        ['NSSF no.', 13, 'text', $text('nssf_number')],
        ['Gross pay', 12, 'money', $num('gross_pay'), true],
        ['Tier I (employee)', 12, 'money', $num('nssf_tier1'), true],
        ['Tier II (employee)', 12, 'money', $num('nssf_tier2'), true],
        ['Employee total', 12, 'money', $num('nssf_employee'), true],
        ['Employer total', 12, 'money', $num('nssf_employer'), true],
        ['Total', 12, 'money', fn($r) => $f($r, 'nssf_employee') + $f($r, 'nssf_employer'), true],
    ]],

    'shif' => ['SHIF contribution schedule', 'Employer code ' . (($nums['shif_employer_no'] ?? '') ?: '—') . ' · 2.75% of gross, minimum KSh 300.', $rows, [
        ['Payroll no.', 11, 'text', $text('staff_no')],
        ['First name', 18, 'text', fn($r) => splitName($r['full_name'])[1]],
        ['Last name', 16, 'text', fn($r) => splitName($r['full_name'])[0]],
        ['ID no.', 12, 'text', $text('id_number')],
        ['KRA PIN', 13, 'text', $text('kra_pin')],
        ['SHIF no.', 14, 'text', $text('shif_number')],
        ['Phone', 14, 'text', $text('phone')],
        ['Gross pay', 12, 'money', $num('gross_pay'), true],
        ['Contribution', 12, 'money', $num('shif'), true],
    ]],

    'ahl' => ['Affordable Housing Levy schedule', 'Employer PIN ' . (($nums['kra_pin'] ?? '') ?: '—') . ' · 1.5% employee + 1.5% employer, due by the 9th working day.',
        array_values(array_filter($rows, fn($r) => (float)$r['housing_levy'] > 0 || (float)$r['housing_levy_employer'] > 0)), [   // those not liable are left out
        ['Employee PIN', 14, 'text', $text('kra_pin')],
        ['ID no.', 12, 'text', $text('id_number')],
        ['Employee name', 26, 'text', $text('full_name')],
        ['Gross pay', 12, 'money', $num('gross_pay'), true],
        ['Employee levy', 12, 'money', $num('housing_levy'), true],
        ['Employer levy', 12, 'money', $num('housing_levy_employer'), true],
        ['Total', 12, 'money', fn($r) => $f($r, 'housing_levy') + $f($r, 'housing_levy_employer'), true],
    ]],

    'nita' => ['NITA levy schedule', 'Registration ' . (($nums['nita_employer_no'] ?? '') ?: '—') . ' · KSh 50 per employee per month, paid by the employer.',
        array_values(array_filter($rows, fn($r) => (float)$r['gross_pay'] > 0)), [
        ['Staff no.', 11, 'text', $text('staff_no')],
        ['Employee', 26, 'text', $text('full_name')],
        ['ID no.', 12, 'text', $text('id_number')],
        ['Levy', 10, 'money', fn() => NITA_LEVY, true],
    ]],

    'helb' => ['HELB deductions schedule', 'Remit to HELB by the 15th of the following month.',
        array_values(array_filter($rows, fn($r) => (float)$r['helb'] > 0)), [
        ['Staff no.', 11, 'text', $text('staff_no')],
        ['Employee', 26, 'text', $text('full_name')],
        ['ID no.', 12, 'text', $text('id_number')],
        ['Amount', 12, 'money', $num('helb'), true],
    ]],
];

if (!isset($sheets[$type])) $type = 'register';
[$title, $note, $data, $cols] = $sheets[$type];
$n = count($cols);

$book          = new XlsxWriter();
$book->title   = $title . ' — ' . $label;
$book->creator = $co['name'];
$sh            = $book->addSheet($label);
$sh->setup['footer']    = $co['name'] . ' · ' . $title . ' · ' . $label;
$sh->setup['landscape'] = $n > 8;

$grid = ['border' => 'all', 'border_color' => 'C7CCD4'];
$sh->set(1, 1, $co['name'], ['bold' => true, 'size' => 14]);
$sh->merge(1, 1, 1, max(1, $n));
$sh->set(2, 1, mb_strtoupper($title) . ' — ' . mb_strtoupper($label), ['bold' => true, 'size' => 11, 'color' => '15803D']);
$sh->merge(2, 1, 2, max(1, $n));
$sh->set(3, 1, trim($note . ' ' . ($period['status'] === 'Finalised' ? '' : 'Payroll not finalised — figures may change.') . ' Generated ' . date('d/m/Y H:i') . '.'),
         ['size' => 9, 'color' => '4B5563']);
$sh->merge(3, 1, 3, max(1, $n));
$sh->height(1, 22);

$hr = 5;
foreach ($cols as $i => [$head, $width]) {
    $sh->width($i + 1, $width);
    $sh->set($hr, $i + 1, $head, ['bold' => true, 'size' => 9, 'fill' => 'E5E7EB', 'align' => 'center', 'wrap' => true] + $grid);
}
$sh->height($hr, 30);

$r = $hr + 1;
foreach ($data as $row) {
    foreach ($cols as $i => $c) {
        $val = ($c[3])($row);
        $sh->set($r, $i + 1, $c[2] === 'money' ? (float)$val : (string)$val,
                 ['size' => 9.5] + $grid + ($c[2] === 'money' ? ['numfmt' => 'money', 'align' => 'right'] : []));
    }
    $r++;
}
$last = $r - 1;

$tot = ['bold' => true, 'size' => 9.5, 'fill' => 'F3F4F6', 'border' => ['top' => 'medium', 'bottom' => 'double', 'left' => 'thin', 'right' => 'thin'], 'border_color' => '374151'];
$labelled = false;
foreach ($cols as $i => $c) {
    $colL = XlsxWriter::col($i + 1);
    if (!empty($c[4])) {
        $sum = 0.0;
        foreach ($data as $row) $sum += (float)($c[3])($row);
        $sh->set($r, $i + 1, $last > $hr ? ['f' => "SUM({$colL}" . ($hr + 1) . ":{$colL}{$last})", 'v' => round($sum, 2)] : 0.0,
                 $tot + ['numfmt' => 'money', 'align' => 'right']);
    } else {
        $sh->set($r, $i + 1, $labelled ? null : 'Total · ' . count($data) . ' employee' . (count($data) === 1 ? '' : 's'), $tot);
        $labelled = true;
    }
}

$sh->freeze($hr + 1, min(3, $n));
$sh->setup['title_rows'] = [$hr, $hr];

$book->download(preg_replace('/[^A-Za-z0-9 _.()-]+/', '', $title) . ' ' . $label . '.xlsx');
