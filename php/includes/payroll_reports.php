<?php
/**
 * Payroll reports — Primelink Management System
 *
 *   department   a payroll's cost by department: headcount, gross, deductions, net, employer cost
 *   variance     a payroll against the month before, person by person, with the reason
 *   annual       a year month by month, per employee: gross, PAYE or net
 *   journal      the journal a payroll posts (or would post) to the general ledger
 *
 * Each returns ['title', 'subtitle', 'columns' => [[label, kind]], 'rows' => [[...]], 'totals' => [...]]
 * so the screen and the Excel download show the same thing. kind: text | money | int | pct.
 */

require_once __DIR__ . '/payroll_extras.php';

const PAYROLL_REPORTS = [
    'department' => ['Cost by department', 'One payroll, department by department'],
    'variance'   => ['Changes on last month', 'Who is paid differently, and why'],
    'annual'     => ['Annual summary', 'A year month by month for each employee'],
    'journal'    => ['Payroll journal', 'How a payroll posts to the general ledger'],
];

function payrollReportPeriod(PDO $pdo, string $periodId): ?array {
    $st = $pdo->prepare("SELECT * FROM payroll_periods WHERE id = ?");
    $st->execute([$periodId]);
    return $st->fetch() ?: null;
}

/** A payroll's cost by department. */
function payrollReportDepartment(PDO $pdo, array $period): array {
    $st = $pdo->prepare("
        SELECT COALESCE(NULLIF(e.department, ''), 'No department') AS dept, COUNT(*) AS staff,
               SUM(pe.gross_pay) AS gross, SUM(pe.nontax_earnings) AS nontax,
               SUM(pe.nssf_employee + pe.shif + pe.housing_levy) AS statutory, SUM(pe.paye) AS paye,
               SUM(pe.helb + pe.loan_deduction + pe.advance_deduction + pe.other_deductions + pe.pension_employee + pe.item_deductions) AS other,
               SUM(pe.net_pay) AS net,
               SUM(pe.nssf_employer + pe.housing_levy_employer + pe.nita_employer + pe.pension_employer) AS employer,
               SUM(pe.employer_cost) AS cost
        FROM payroll_entries pe JOIN employees e ON e.id = pe.employee_id
        WHERE pe.period_id = ?
        GROUP BY dept ORDER BY cost DESC");
    $st->execute([$period['id']]);
    $rows = [];
    $tot  = array_fill(0, 10, 0.0);
    $all  = 0.0;
    $data = $st->fetchAll();
    foreach ($data as $r) $all += (float)$r['cost'];
    foreach ($data as $r) {
        $row = [$r['dept'], (int)$r['staff'], (float)$r['gross'], (float)$r['nontax'], (float)$r['statutory'], (float)$r['paye'],
                (float)$r['other'], (float)$r['net'], (float)$r['employer'], (float)$r['cost'], $all > 0 ? (float)$r['cost'] / $all * 100 : 0.0];
        $rows[] = $row;
        for ($i = 1; $i <= 9; $i++) $tot[$i] += $row[$i];
    }
    return [
        'title'    => 'Payroll cost by department',
        'subtitle' => periodLabel((int)$period['period_year'], (int)$period['period_month']) . ' · ' . $period['status'],
        'columns'  => [['Department', 'text'], ['Staff', 'int'], ['Gross pay', 'money'], ['Tax-free pay', 'money'], ['NSSF, SHIF, AHL', 'money'],
                       ['PAYE', 'money'], ['Other deductions', 'money'], ['Net pay', 'money'], ['Employer contributions', 'money'],
                       ['Cost to company', 'money'], ['Share', 'pct']],
        'rows'     => $rows,
        'totals'   => ['Total', (int)$tot[1], $tot[2], $tot[3], $tot[4], $tot[5], $tot[6], $tot[7], $tot[8], $tot[9], 100.0],
    ];
}

/** A payroll against the month before, with what explains each change. */
function payrollReportVariance(PDO $pdo, array $period): array {
    $Y = (int)$period['period_year']; $M = (int)$period['period_month'];
    [$py, $pm] = $M === 1 ? [$Y - 1, 12] : [$Y, $M - 1];
    $q = $pdo->prepare("SELECT pe.*, e.full_name FROM payroll_entries pe JOIN employees e ON e.id = pe.employee_id
                        JOIN payroll_periods pp ON pp.id = pe.period_id WHERE pp.period_year = ? AND pp.period_month = ?");
    $q->execute([$py, $pm]);
    $prev = [];
    foreach ($q->fetchAll() as $r) $prev[$r['employee_id']] = $r;
    $q->execute([$Y, $M]);
    $cur = [];
    foreach ($q->fetchAll() as $r) $cur[$r['employee_id']] = $r;

    $rows = [];
    $tot  = [0.0, 0.0, 0.0, 0.0];
    foreach (array_unique(array_merge(array_keys($prev), array_keys($cur))) as $id) {
        $a = $prev[$id] ?? null; $b = $cur[$id] ?? null;
        $ga = (float)($a['gross_pay'] ?? 0); $gb = (float)($b['gross_pay'] ?? 0);
        $na = (float)($a['net_pay'] ?? 0);   $nb = (float)($b['net_pay'] ?? 0);
        if (abs($gb - $ga) < 0.5 && abs($nb - $na) < 0.5) continue;
        $why = [];
        if (!$a) $why[] = 'New on the payroll';
        if (!$b) $why[] = 'Not on this payroll';
        if ($a && $b) {
            if (abs((float)$b['basic_salary'] - (float)$a['basic_salary']) > 0.5) $why[] = 'Basic ' . number_format((float)$a['basic_salary']) . ' → ' . number_format((float)$b['basic_salary']);
            if (abs((float)$b['prorata_deduction'] - (float)$a['prorata_deduction']) > 0.5) $why[] = 'Part month';
            if (abs((float)$b['unpaid_leave_deduction'] - (float)$a['unpaid_leave_deduction']) > 0.5) $why[] = 'Unpaid leave';
            if (abs((float)$b['extra_earnings'] + (float)$b['nontax_earnings'] - (float)$a['extra_earnings'] - (float)$a['nontax_earnings']) > 0.5) $why[] = 'Overtime / other earnings';
            if (abs((float)$b['commission'] - (float)$a['commission']) > 0.5) $why[] = 'Commission';
            if (abs((float)$b['loan_deduction'] + (float)$b['advance_deduction'] - (float)$a['loan_deduction'] - (float)$a['advance_deduction']) > 0.5) $why[] = 'Loan / advance recovery';
            if (abs((float)$b['pension_employee'] + (float)$b['item_deductions'] - (float)$a['pension_employee'] - (float)$a['item_deductions']) > 0.5) $why[] = 'Other deductions';
            if (($b['entry_type'] ?? '') === 'final') $why[] = 'Final dues';
        }
        $rows[] = [($b ?? $a)['full_name'], $ga, $gb, $gb - $ga, $na, $nb, $nb - $na, implode(' · ', $why) ?: 'Statutory rates'];
        $tot[0] += $ga; $tot[1] += $gb; $tot[2] += $na; $tot[3] += $nb;
    }
    usort($rows, fn($x, $y) => abs($y[6]) <=> abs($x[6]));
    return [
        'title'    => 'Changes on last month',
        'subtitle' => periodLabel($py, $pm) . ' → ' . periodLabel($Y, $M) . ' · only people whose pay changed',
        'columns'  => [['Employee', 'text'], [monthName($pm) . ' gross', 'money'], [monthName($M) . ' gross', 'money'], ['Change', 'money'],
                       [monthName($pm) . ' net', 'money'], [monthName($M) . ' net', 'money'], ['Change', 'money'], ['Why', 'text']],
        'rows'     => $rows,
        'totals'   => ['Total of those changed', $tot[0], $tot[1], $tot[1] - $tot[0], $tot[2], $tot[3], $tot[3] - $tot[2], ''],
    ];
}

/** A year month by month per employee. $metric: gross_pay | paye | net_pay | employer_cost */
function payrollReportAnnual(PDO $pdo, int $year, string $metric = 'gross_pay'): array {
    $labels = ['gross_pay' => 'Gross pay', 'paye' => 'PAYE', 'net_pay' => 'Net pay', 'employer_cost' => 'Cost to company'];
    if (!isset($labels[$metric])) $metric = 'gross_pay';
    $st = $pdo->prepare("SELECT pe.employee_id, e.full_name, pp.period_month, SUM(pe.`{$metric}`) AS v
                         FROM payroll_entries pe JOIN payroll_periods pp ON pp.id = pe.period_id JOIN employees e ON e.id = pe.employee_id
                         WHERE pp.period_year = ? AND pp.status = 'Finalised'
                         GROUP BY pe.employee_id, e.full_name, pp.period_month ORDER BY e.full_name");
    $st->execute([$year]);
    $by = [];
    foreach ($st->fetchAll() as $r) {
        $by[$r['employee_id']] ??= ['name' => $r['full_name'], 'm' => array_fill(1, 12, 0.0)];
        $by[$r['employee_id']]['m'][(int)$r['period_month']] = (float)$r['v'];
    }
    $rows = [];
    $tot  = array_fill(1, 12, 0.0);
    foreach ($by as $x) {
        $row = [$x['name']];
        foreach ($x['m'] as $m => $v) { $row[] = $v; $tot[$m] += $v; }
        $row[] = array_sum($x['m']);
        $rows[] = $row;
    }
    $cols = [['Employee', 'text']];
    for ($m = 1; $m <= 12; $m++) $cols[] = [date('M', mktime(0, 0, 0, $m, 1)), 'money'];
    $cols[] = ['Year', 'money'];
    return [
        'title'    => 'Annual summary — ' . $labels[$metric],
        'subtitle' => $year . ' · approved payrolls only',
        'columns'  => $cols,
        'rows'     => $rows,
        'totals'   => array_merge(['Total'], array_values($tot), [array_sum($tot)]),
        'metric'   => $metric,
        'metrics'  => $labels,
    ];
}

/** The journal a payroll posts, with account codes. */
function payrollReportJournal(PDO $pdo, array $period): array {
    ensureGlSchema($pdo);
    $plan = payrollGlPeriodPlan($pdo, (string)$period['id'], true);
    $rows = [];
    $dr = 0.0; $cr = 0.0;
    if ($plan) {
        $acct = [];
        foreach ($pdo->query("SELECT id, code, name FROM accounts")->fetchAll() as $a) $acct[$a['id']] = $a;
        foreach ($plan['lines'] as [$id, $d, $c, $desc]) {
            if (abs($d) < 0.005 && abs($c) < 0.005) continue;
            $rows[] = [$acct[$id]['code'] ?? '', $acct[$id]['name'] ?? '', $desc, $d, $c];
            $dr += $d; $cr += $c;
        }
    }
    $posted = payrollGlPosting($pdo, 'payroll', (string)$period['id']);
    return [
        'title'    => 'Payroll journal',
        'subtitle' => periodLabel((int)$period['period_year'], (int)$period['period_month'])
                    . ($posted ? ' · posted as ' . ($posted['reference'] ?? '') : ($period['status'] === 'Finalised' ? ' · not posted' : ' · posts when approved'))
                    . ($plan ? ' · dated ' . date('j M Y', strtotime($plan['date'])) : ''),
        'columns'  => [['Account', 'text'], ['Account name', 'text'], ['Narration', 'text'], ['Debit', 'money'], ['Credit', 'money']],
        'rows'     => $rows,
        'totals'   => ['Total', '', abs($dr - $cr) < 0.01 ? 'Balanced' : 'Out by ' . number_format($dr - $cr, 2), $dr, $cr],
    ];
}

/** Build a report from the request's parameters, or null. */
function payrollReportBuild(PDO $pdo, string $report, array $q): ?array {
    if ($report === 'annual') {
        return payrollReportAnnual($pdo, (int)($q['year'] ?? date('Y')) ?: (int)date('Y'), (string)($q['metric'] ?? 'gross_pay'));
    }
    $period = payrollReportPeriod($pdo, (string)($q['period_id'] ?? ''));
    if (!$period) return null;
    return match ($report) {
        'department' => payrollReportDepartment($pdo, $period),
        'variance'   => payrollReportVariance($pdo, $period),
        'journal'    => payrollReportJournal($pdo, $period),
        default      => null,
    };
}

/** A report as an Excel download. */
function payrollReportXlsx(array $rep, array $co): void {
    require_once __DIR__ . '/xlsx_writer.php';
    $n    = count($rep['columns']);
    $book = new XlsxWriter();
    $book->title   = $rep['title'];
    $book->creator = $co['name'];
    $sh = $book->addSheet(mb_substr(preg_replace('/[\\\\\/?*\[\]:]+/', '', $rep['title']), 0, 31));
    $sh->setup['landscape'] = $n > 7;
    $sh->setup['footer'] = $co['name'] . ' · ' . $rep['title'];
    $grid = ['border' => 'all', 'border_color' => 'C7CCD4'];

    $sh->set(1, 1, $co['name'], ['bold' => true, 'size' => 14]);
    $sh->merge(1, 1, 1, $n);
    $sh->set(2, 1, mb_strtoupper($rep['title']), ['bold' => true, 'size' => 11, 'color' => '15803D']);
    $sh->merge(2, 1, 2, $n);
    $sh->set(3, 1, $rep['subtitle'] . ' · generated ' . date('d/m/Y H:i'), ['size' => 9, 'color' => '4B5563']);
    $sh->merge(3, 1, 3, $n);

    $hr = 5;
    foreach ($rep['columns'] as $i => [$label, $kind]) {
        $sh->width($i + 1, $kind === 'text' ? ($i === 0 ? 28 : 34) : 14);
        $sh->set($hr, $i + 1, $label, ['bold' => true, 'size' => 9, 'fill' => 'E5E7EB', 'align' => 'center', 'wrap' => true] + $grid);
    }
    $r = $hr + 1;
    foreach ($rep['rows'] as $row) {
        foreach ($rep['columns'] as $i => [, $kind]) {
            $v = $row[$i] ?? '';
            $sh->set($r, $i + 1, in_array($kind, ['money', 'int', 'pct'], true) ? (float)$v : (string)$v,
                     ['size' => 9.5] + $grid + ($kind === 'money' ? ['numfmt' => 'money', 'align' => 'right'] : ($kind === 'text' ? [] : ['align' => 'right'])));
        }
        $r++;
    }
    $tot = ['bold' => true, 'size' => 9.5, 'fill' => 'F3F4F6', 'border' => ['top' => 'medium', 'bottom' => 'double', 'left' => 'thin', 'right' => 'thin'], 'border_color' => '374151'];
    foreach ($rep['columns'] as $i => [, $kind]) {
        $v = $rep['totals'][$i] ?? '';
        $sh->set($r, $i + 1, in_array($kind, ['money', 'int', 'pct'], true) && $v !== '' ? (float)$v : (string)$v,
                 $tot + ($kind === 'money' ? ['numfmt' => 'money', 'align' => 'right'] : []));
    }
    $sh->freeze($hr + 1, 2);
    $book->download(preg_replace('/[^A-Za-z0-9 _.()-]+/', '', $rep['title'] . ' ' . $rep['subtitle']) . '.xlsx');
}
