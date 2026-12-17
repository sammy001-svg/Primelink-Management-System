<?php
/**
 * Payslips — Primelink Management System
 *
 * One set of figures behind the payslip on screen and the payslip PDF:
 * earnings, deductions, the PAYE working, employer contributions, year to
 * date, leave balances and what is left on loans and advances.
 */

require_once __DIR__ . '/payroll_extras.php';
require_once __DIR__ . '/pdf_writer.php';
require_once __DIR__ . '/settings.php';

/** Company details and logo (as a web path and a file path). */
function payslipCompany(PDO $pdo): array {
    $s = getSettings($pdo, ['company_name', 'company_address', 'company_phone', 'company_email', 'company_tagline', 'logo_url', 'kra_pin']);
    $logo = trim((string)($s['logo_url'] ?? ''));
    $web  = '';
    $file = '';
    if ($logo !== '' && !preg_match('#^(https?:)?//#i', $logo)) {
        $rel = ltrim($logo, '/');
        $php = dirname(__DIR__);
        if (is_file($php . '/' . $rel))               { $web = $rel;          $file = $php . '/' . $rel; }
        elseif (is_file(dirname($php) . '/' . $rel))  { $web = '../' . $rel;  $file = dirname($php) . '/' . $rel; }
    }
    $contact = array_filter([
        trim((string)($s['company_address'] ?? '')),
        !empty($s['company_phone']) ? 'Tel ' . $s['company_phone'] : '',
        (string)($s['company_email'] ?? ''),
    ]);
    return [
        'name'    => ($s['company_name'] ?? '') ?: 'Primelink Management System',
        'tagline' => trim((string)($s['company_tagline'] ?? '')),
        'contact' => implode('  ·  ', $contact),
        'pin'     => trim((string)($s['kra_pin'] ?? '')),
        'logo'    => $web,
        'logo_file' => $file,
    ];
}

/** Everything on one employee's payslip. Null if the entry does not exist. */
function payslipData(PDO $pdo, string $entryId): ?array {
    $st = $pdo->prepare("
        SELECT pe.*, pp.period_year, pp.period_month, pp.status AS period_status, pp.id AS pid,
               e.full_name, e.staff_no, e.id_number, e.role AS role_title, e.department, e.email AS emp_email, e.hire_date,
               tp.kra_pin, tp.nssf_number, tp.shif_number
        FROM payroll_entries pe
        JOIN payroll_periods pp ON pp.id = pe.period_id
        JOIN employees e        ON e.id  = pe.employee_id
        LEFT JOIN employee_tax_profile tp ON tp.employee_id = pe.employee_id
        WHERE pe.id = ?
    ");
    $st->execute([$entryId]);
    $r = $st->fetch();
    if (!$r) return null;

    $Y   = (int)$r['period_year'];
    $M   = (int)$r['period_month'];
    $emp = (string)$r['employee_id'];
    $f   = fn($k) => (float)($r[$k] ?? 0);

    // ── Earnings and deductions, only the lines that apply ────────────
    $items = entryItems($pdo, (string)$r['id']);
    $earn = [['Basic salary', $f('basic_salary')]];
    if ($f('prorata_deduction') > 0) {
        $earn[] = ['Part month — ' . rtrim(rtrim(number_format($f('employed_days'), 1), '0'), '.') . ' of ' . (int)$f('work_days') . ' days', -$f('prorata_deduction')];
    }
    if ($f('unpaid_leave_deduction') > 0) {
        $days    = rtrim(rtrim(number_format($f('unpaid_leave_days'), 1), '0'), '.');
        $earn[]  = ['Less unpaid leave (' . $days . ' day' . ($days === '1' ? '' : 's') . ')', -$f('unpaid_leave_deduction')];
    }
    foreach ([['house_allowance', 'House allowance'], ['transport_allowance', 'Transport allowance'],
              ['medical_allowance', 'Medical allowance'], ['other_allowances', 'Other allowances'],
              ['commission', 'Commission & bonuses']] as [$k, $l]) {
        if ($f($k) > 0) $earn[] = [$l, $f($k)];
    }
    $qty = function (array $i): string {
        if ($i['quantity'] === null || (float)$i['quantity'] <= 0) return '';
        $q = rtrim(rtrim(number_format((float)$i['quantity'], 2), '0'), '.');
        return stripos($i['name'], 'overtime') !== false ? " ({$q} h)" : (preg_match('/days|leave pay|notice|per diem|absence/i', $i['name']) && !preg_match('/\d+ days/', $i['name']) ? " ({$q} days)" : '');
    };
    foreach ($items as $i) {
        if ($i['kind'] === 'earning') $earn[] = [$i['name'] . $qty($i) . ((int)$i['taxable'] === 1 ? '' : ' — not taxable'), (float)$i['amount']];
    }

    $ded = [
        ['PAYE (income tax)',         $f('paye')],
        ['NSSF (Tier I & II)',        $f('nssf_employee')],
        ['SHIF (2.75%)',              $f('shif')],
    ];
    if ($f('housing_levy') > 0) $ded[] = ['Affordable Housing Levy (1.5%)', $f('housing_levy')];   // not shown for anyone not liable
    foreach ([['helb', 'HELB repayment'], ['loan_deduction', 'Staff loan repayment'],
              ['advance_deduction', 'Salary advance recovery'], ['other_deductions', 'Other deductions']] as [$k, $l]) {
        if ($f($k) > 0) $ded[] = [$l, $f($k)];
    }
    foreach ($items as $i) {
        if ($i['kind'] === 'deduction') $ded[] = [$i['name'] . $qty($i), (float)$i['amount']];
    }
    // Hand adjustments to an entry are not itemised; show any difference as one line
    $itemDed = array_sum(array_map(fn($i) => $i['kind'] === 'deduction' ? (float)$i['amount'] : 0.0, $items));
    if ($f('pension_employee') + $f('item_deductions') - $itemDed > 0.009) $ded[] = ['Other deductions', round($f('pension_employee') + $f('item_deductions') - $itemDed, 2)];

    // ── PAYE working ──────────────────────────────────────────────────
    $tax = [['Gross pay', $f('gross_pay')]];
    if ($f('benefits_in_kind') > 0) {
        foreach ($items as $i) if ($i['kind'] === 'benefit') $tax[] = ['Add ' . $i['name'] . ' (not paid in cash)', (float)$i['amount']];
    }
    $allowable = $f('allowable_deductions') ?: $f('gross_pay') + $f('benefits_in_kind') - $f('taxable_pay');
    if ($f('pension_employee') > 0) $tax[] = ['Less NSSF + pension', -$f('pension_relief')];
    if ($allowable > 0 && $f('pension_employee') > 0) $allowable -= $f('pension_relief');
    if ($allowable > 0.004) $tax[] = ['Less ' . ($f('pension_employee') > 0 ? 'SHIF, AHL & other' : 'allowable deductions'), -$allowable];
    $tax[] = ['Taxable pay', $f('taxable_pay'), true];
    $tax[] = ['Tax charged', $f('paye_before_relief')];
    $tax[] = ['Less personal relief', -$f('personal_relief')];
    if ($f('insurance_relief') > 0) $tax[] = ['Less insurance relief', -$f('insurance_relief')];
    if ($f('housing_relief') > 0)   $tax[] = ['Less housing relief', -$f('housing_relief')];
    $tax[] = ['PAYE', $f('paye'), true];

    $employer = [
        ['NSSF (employer)',          $f('nssf_employer')],
        ...($f('housing_levy_employer') > 0 ? [['Housing Levy (employer 1.5%)', $f('housing_levy_employer')]] : []),
        ['NITA levy',                $f('nita_employer') ?: ($f('gross_pay') > 0 ? NITA_LEVY : 0)],
    ];
    foreach ($items as $i) if ($i['kind'] === 'employer') $employer[] = [$i['name'], (float)$i['amount']];

    // ── Year to date: finalised months of the year, plus this one ─────
    $ytd = ['gross_pay' => 0, 'taxable_pay' => 0, 'paye' => 0, 'nssf_employee' => 0, 'shif' => 0, 'housing_levy' => 0, 'net_pay' => 0];
    try {
        $q = $pdo->prepare("
            SELECT COALESCE(SUM(pe.gross_pay),0) gross_pay, COALESCE(SUM(pe.taxable_pay),0) taxable_pay, COALESCE(SUM(pe.paye),0) paye,
                   COALESCE(SUM(pe.nssf_employee),0) nssf_employee, COALESCE(SUM(pe.shif),0) shif,
                   COALESCE(SUM(pe.housing_levy),0) housing_levy, COALESCE(SUM(pe.net_pay),0) net_pay
            FROM payroll_entries pe JOIN payroll_periods pp ON pp.id = pe.period_id
            WHERE pe.employee_id = ? AND pp.period_year = ? AND pp.period_month <= ?
              AND (pp.status = 'Finalised' OR pp.id = ?)
        ");
        $q->execute([$emp, $Y, $M, $r['pid']]);
        $ytd = array_map('floatval', $q->fetch() ?: $ytd);
    } catch (PDOException $e) {}

    // ── Loans and advances still owing after this payslip ────────────
    $owing = [];
    foreach (['loan', 'advance'] as $kind) {
        foreach (staffLoans($pdo, $kind, $emp) as $l) {
            if (!in_array($l['status'], ['Active', 'Suspended', 'Cleared'], true)) continue;
            $thisMonth = 0.0;
            if ($r['period_status'] !== 'Finalised') {
                $p = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM staff_loan_payments WHERE loan_id = ? AND period_id = ?");
                $p->execute([$l['id'], $r['pid']]);
                $thisMonth = (float)$p->fetchColumn();
            }
            $left = max(0.0, $l['balance'] - $thisMonth);
            if ($left <= 0.009 && $thisMonth <= 0.009 && $l['status'] === 'Cleared') continue;
            $owing[] = [($kind === 'advance' ? 'Advance ' : '') . ($l['reference'] ?: $l['loan_type']), (float)$l['total_repayable'], $left];
        }
    }

    // ── Where the pay goes ────────────────────────────────────────────
    $bank = null;
    try {
        $b = $pdo->prepare("SELECT * FROM employee_bank_details WHERE employee_id = ? ORDER BY is_primary DESC, created_at LIMIT 1");
        $b->execute([$emp]);
        $bank = $b->fetch() ?: null;
    } catch (PDOException $e) {}

    // ── Paid? ─────────────────────────────────────────────────────────
    $paid = null;
    try {
        $pq = $pdo->prepare("SELECT SUM(amount) AS amount, MAX(paid_on) AS paid_on, MAX(method) AS method FROM payroll_payments WHERE entry_id = ?");
        $pq->execute([$r['id']]);
        $p = $pq->fetch();
        if ($p && (float)$p['amount'] > 0) $paid = ['amount' => (float)$p['amount'], 'on' => $p['paid_on'], 'method' => $p['method']];
    } catch (PDOException $e) {}
    $how    = employeePayDetails($pdo, [$emp])[$emp] ?? null;
    $payTo  = $bank ? trim($bank['bank_name'] . ' · ' . ($bank['branch_name'] ? $bank['branch_name'] . ' · ' : '') . 'A/c ' . $bank['account_no']) : 'Bank details not on file';
    if ($how && $how['ready']) $payTo = $how['label'];
    if ($paid) {
        $payTo = ($paid['amount'] >= $f('net_pay') - 0.009 ? 'Paid ' : 'Part paid (' . number_format($paid['amount'], 2) . ') ')
               . date('j M Y', strtotime($paid['on'])) . ' by ' . $paid['method'] . ($how && $how['ready'] ? ' · ' . $how['label'] : '');
    }
    $earnTotal = $f('gross_pay') + $f('nontax_earnings');

    return [
        'entry'    => $r,
        'earn_total' => $earnTotal,
        'earn_label' => $f('nontax_earnings') > 0 ? 'Total earnings' : 'Gross pay',
        'paid'     => $paid,
        'period'   => periodLabel($Y, $M),
        'year'     => $Y,
        'month'    => $M,
        'final'    => $r['period_status'] === 'Finalised',
        'ref'      => 'PS-' . sprintf('%04d%02d', $Y, $M) . '-' . strtoupper(substr(str_replace('-', '', (string)$r['employee_id']), 0, 6)),
        'earnings' => $earn,
        'deductions' => $ded,
        'tax'      => $tax,
        'employer' => $employer,
        'ytd'      => $ytd,
        'leave'    => leaveSnapshot($pdo, $emp, $Y),
        'owing'    => $owing,
        'bank'     => $bank,
        'pay_to'   => $payTo,
        'details'  => [
            ['Employee',    $r['full_name']],
            ['Staff no.',   $r['staff_no'] ?: '—'],
            ['Job title',   $r['role_title'] ?: '—'],
            ['Department',  $r['department'] ?: '—'],
            ['KRA PIN',     $r['kra_pin'] ?: '—'],
            ['NSSF no.',    $r['nssf_number'] ?: '—'],
            ['SHIF no.',    $r['shif_number'] ?: '—'],
            ['ID no.',      $r['id_number'] ?: '—'],
        ],
    ];
}

/* ═══════════════════════════════════════════════════════════════════════
   PDF
   ═══════════════════════════════════════════════════════════════════════ */

/** Draw one payslip on a new A4 page. */
function payslipPdfPage(PdfWriter $pdf, array $d, array $co): void {
    $INK   = [0.07, 0.09, 0.15];
    $MUTED = [0.40, 0.44, 0.50];
    $LINE  = [0.86, 0.88, 0.91];
    $GREEN = [0.09, 0.64, 0.29];
    $BAND  = [0.06, 0.09, 0.16];
    $fmt   = fn(float $v) => $v < 0 ? '(' . number_format(-$v, 2) . ')' : number_format($v, 2);

    $pdf->addPage();
    $W = $pdf->pageWidth();
    $M = 34.0;
    $R = $W - $M;

    // ── Header band ───────────────────────────────────────────────────
    $pdf->rect(0, 0, $W, 92, $BAND);
    $pdf->rect(0, 92, $W, 3, $GREEN);
    $x = $M;
    if ($co['logo_file'] !== '') {
        $pdf->rect($M - 4, 18, 62, 52, [1, 1, 1]);
        $dims = $pdf->image($co['logo_file'], $M, 22, 54, 44);
        $x = $dims ? $M + 70 : $M;
    }
    $pdf->text($x, 42, $co['name'], 15, 'B', 'L', [1, 1, 1]);
    if ($co['tagline'] !== '') $pdf->text($x, 55, $pdf->fit(mb_strtoupper($co['tagline']), 300, 6.6, 'B'), 6.6, 'B', 'L', [0.53, 0.94, 0.67]);
    $pdf->text($x, 68, $pdf->fit($co['contact'], 300, 7, 'R'), 7, 'R', 'L', [0.70, 0.75, 0.82]);
    $pdf->text($R, 40, 'PAYSLIP', 20, 'B', 'R', [1, 1, 1]);
    $pdf->text($R, 56, $d['period'], 10.5, 'B', 'R', [0.53, 0.94, 0.67]);
    $pdf->text($R, 69, $d['ref'] . ($d['final'] ? '' : '  ·  DRAFT'), 7, 'R', 'R', [0.70, 0.75, 0.82]);

    // ── Employee details ──────────────────────────────────────────────
    $y  = 112;
    $cw = ($R - $M) / 4;
    foreach ($d['details'] as $i => [$label, $value]) {
        $cx = $M + ($i % 4) * $cw;
        $cy = $y + intdiv($i, 4) * 30;
        $pdf->text($cx, $cy, mb_strtoupper($label), 6, 'B', 'L', $MUTED);
        $pdf->text($cx, $cy + 12, $pdf->fit((string)$value, $cw - 8, 9, 'B'), 9, 'B', 'L', $INK);
    }
    $y += 62;
    $pdf->line($M, $y, $R, $y, 0.6, $LINE);
    $y += 18;

    // ── Earnings | Deductions ─────────────────────────────────────────
    $colW = ($R - $M - 20) / 2;
    $table = function (float $x, float $y, string $title, array $rows, string $totalLabel, float $total) use ($pdf, $colW, $INK, $MUTED, $LINE, $fmt): float {
        $pdf->text($x, $y, mb_strtoupper($title), 7.2, 'B', 'L', $MUTED);
        $pdf->text($x + $colW, $y, 'KSH', 7.2, 'B', 'R', $MUTED);
        $y += 6;
        $pdf->line($x, $y, $x + $colW, $y, 0.9, $INK);
        $y += 13;
        foreach ($rows as [$label, $amount]) {
            $pdf->text($x, $y, $pdf->fit($label, $colW - 80, 8.6), 8.6, 'R', 'L', $INK);
            $pdf->text($x + $colW, $y, $fmt((float)$amount), 8.6, 'R', 'R', $amount < 0 ? [0.49, 0.23, 0.93] : $INK);
            $pdf->line($x, $y + 5, $x + $colW, $y + 5, 0.3, $LINE);
            $y += 16;
        }
        $pdf->rect($x, $y - 9, $colW, 18, [0.96, 0.97, 0.98]);
        $pdf->text($x + 4, $y + 3, $totalLabel, 9, 'B', 'L', $INK);
        $pdf->text($x + $colW - 4, $y + 3, number_format($total, 2), 9, 'B', 'R', $INK);
        return $y + 18;
    };
    $e  = $d['entry'];
    $y1 = $table($M, $y, 'Earnings', $d['earnings'], $d['earn_label'], (float)$d['earn_total']);
    $y2 = $table($M + $colW + 20, $y, 'Deductions', $d['deductions'], 'Total deductions', (float)$e['total_deductions']);
    $y  = max($y1, $y2) + 8;

    // ── Net pay ───────────────────────────────────────────────────────
    $pdf->rect($M, $y, $R - $M, 46, [0.92, 0.98, 0.94], [0.73, 0.90, 0.78], 0.8);
    $pdf->rect($M, $y, 5, 46, $GREEN);
    $pdf->text($M + 16, $y + 19, 'NET PAY', 8, 'B', 'L', [0.09, 0.40, 0.20]);
    $pdf->text($M + 16, $y + 33, $pdf->fit(($d['paid'] ? '' : 'Paid to ') . $d['pay_to'], 320, 7.6), 7.6, 'R', 'L', [0.25, 0.35, 0.30]);
    $pdf->text($R - 14, $y + 30, 'KSh ' . number_format((float)$e['net_pay'], 2), 18, 'B', 'R', [0.05, 0.33, 0.16]);
    $y += 64;

    // ── PAYE working | Employer | Year to date ────────────────────────
    $w3 = ($R - $M - 28) / 3;
    $small = function (float $x, float $y, string $title, array $rows) use ($pdf, $w3, $INK, $MUTED, $LINE, $fmt): float {
        $pdf->text($x, $y, mb_strtoupper($title), 6.8, 'B', 'L', $MUTED);
        $y += 5;
        $pdf->line($x, $y, $x + $w3, $y, 0.7, $INK);
        $y += 12;
        foreach ($rows as $row) {
            [$label, $amount] = $row;
            $bold = !empty($row[2]);
            $pdf->text($x, $y, $pdf->fit($label, $w3 - 62, 7.6, $bold ? 'B' : 'R'), 7.6, $bold ? 'B' : 'R', 'L', $INK);
            $pdf->text($x + $w3, $y, $fmt((float)$amount), 7.6, $bold ? 'B' : 'R', 'R', $INK);
            $pdf->line($x, $y + 4, $x + $w3, $y + 4, 0.25, $LINE);
            $y += 13;
        }
        return $y;
    };
    $ytd = $d['ytd'];
    $yA = $small($M, $y, 'How PAYE was worked out', $d['tax']);
    $yB = $small($M + $w3 + 14, $y, 'Employer contributions', $d['employer']);
    $yC = $small($M + 2 * ($w3 + 14), $y, 'Year to date · ' . $d['year'], [
        ['Gross pay',     $ytd['gross_pay']],
        ['Taxable pay',   $ytd['taxable_pay']],
        ['PAYE',          $ytd['paye']],
        ['NSSF',          $ytd['nssf_employee']],
        ['SHIF',          $ytd['shif']],
        ['Housing Levy',  $ytd['housing_levy']],
        ['Net pay',       $ytd['net_pay'], true],
    ]);
    $y = max($yA, $yB, $yC) + 10;

    // ── Leave and loans ───────────────────────────────────────────────
    if ($d['leave'] || $d['owing']) {
        $half = ($R - $M - 20) / 2;
        $ly = $y;
        $pdf->text($M, $ly, 'LEAVE BALANCES · ' . $d['year'], 6.8, 'B', 'L', $MUTED);
        $ly += 13;
        if (!$d['leave']) { $pdf->text($M, $ly, 'No leave recorded', 7.6, 'I', 'L', $MUTED); $ly += 12; }
        foreach (array_slice($d['leave'], 0, 6) as $lv) {
            $pdf->text($M, $ly, $lv['name'], 7.6, 'R', 'L', $INK);
            $pdf->text($M + $half, $ly, $lv['remaining'] . ' of ' . $lv['entitlement'] . ' days left', 7.6, 'B', 'R', $INK);
            $ly += 12;
        }
        $oy = $y;
        $ox = $M + $half + 20;
        $pdf->text($ox, $oy, 'LOANS & ADVANCES', 6.8, 'B', 'L', $MUTED);
        $oy += 13;
        if (!$d['owing']) { $pdf->text($ox, $oy, 'Nothing owing', 7.6, 'I', 'L', $MUTED); $oy += 12; }
        foreach (array_slice($d['owing'], 0, 6) as [$name, $total, $left]) {
            $pdf->text($ox, $oy, $pdf->fit($name, $half - 120, 7.6), 7.6, 'R', 'L', $INK);
            $pdf->text($ox + $half, $oy, number_format($left, 2) . ' of ' . number_format($total, 2) . ' left', 7.6, 'B', 'R', $INK);
            $oy += 12;
        }
        $y = max($ly, $oy) + 6;
    }

    if (!empty($e['notes'])) {
        foreach ($pdf->wrap('Note: ' . $e['notes'], $R - $M, 7.4) as $l) { $pdf->text($M, $y, $l, 7.4, 'I', 'L', $MUTED); $y += 10; }
    }

    // ── Footer ────────────────────────────────────────────────────────
    $fy = $pdf->pageHeight() - 30;
    $pdf->line($M, $fy - 12, $R, $fy - 12, 0.4, $LINE);
    $pdf->text($M, $fy, 'Computer-generated payslip. Statutory deductions are remitted to KRA, NSSF, the Social Health Authority and the Housing Fund.', 6.4, 'R', 'L', $MUTED);
    $pdf->text($R, $fy, ($co['pin'] !== '' ? 'Employer PIN ' . $co['pin'] . '  ·  ' : '') . 'Confidential', 6.4, 'B', 'R', $MUTED);
}
