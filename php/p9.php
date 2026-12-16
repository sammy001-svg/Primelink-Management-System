<?php
/**
 * P9A Tax Deduction Card — Primelink Management System
 *
 *   ?year=2026                     every employee paid in the year
 *   ?year=2026&employee_id=…       one employee
 *
 * Laid out in the columns of the current P9A: pay (A–D), the deductions
 * allowed before tax — pension/NSSF, Housing Levy, SHIF, mortgage interest
 * (E–I), chargeable pay (J), tax (K), reliefs (L–M) and PAYE (N). Built from
 * finalised payrolls only.
 */

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'staff']);
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/payroll_extras.php';
ensurePayrollExtras($pdo);

$year  = (int)($_GET['year'] ?? date('Y'));
$empId = trim((string)($_GET['employee_id'] ?? ''));

$companyName = getSetting($pdo, 'company_name', 'Primelink Management');
$companyAddr = getSetting($pdo, 'company_address', '');
$companyPin  = getSetting($pdo, 'kra_pin', '');

// Everyone with a finalised payroll in the year — including staff who have since left
$sql = "SELECT DISTINCT e.id, e.full_name, e.staff_no, e.role AS role_title, e.department, e.id_number,
               tp.kra_pin, tp.nssf_number, tp.shif_number
        FROM employees e
        JOIN payroll_entries pe ON pe.employee_id = e.id
        JOIN payroll_periods pp ON pp.id = pe.period_id AND pp.period_year = ? AND pp.status = 'Finalised'
        LEFT JOIN employee_tax_profile tp ON tp.employee_id = e.id"
     . ($empId !== '' ? " WHERE e.id = ?" : '') . " ORDER BY e.full_name";
$q = $pdo->prepare($sql);
$q->execute($empId !== '' ? [$year, $empId] : [$year]);
$employees = $q->fetchAll();

$rowsQ = $pdo->prepare("
    SELECT pp.period_month AS month, pe.*
    FROM payroll_entries pe
    JOIN payroll_periods pp ON pp.id = pe.period_id
    WHERE pe.employee_id = ? AND pp.period_year = ? AND pp.status = 'Finalised'
    ORDER BY pp.period_month
");

/** The P9 columns for one month's entry. */
function p9Columns(?array $r): array {
    if (!$r) return array_fill_keys(['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J', 'K', 'L', 'M', 'N'], null);
    $g   = (float)$r['gross_pay'];
    $bik = (float)($r['benefits_in_kind'] ?? 0);
    $all = (float)($r['allowable_deductions'] ?? 0);
    if ($all <= 0) $all = max(0.0, $g + $bik - (float)$r['taxable_pay']);
    $ret = (float)($r['pension_relief'] ?? 0);
    return [
        'A' => $g,                                       // basic salary and cash pay
        'B' => $bik,                                     // non-cash benefits
        'C' => 0.0,                                      // value of quarters
        'D' => $g + $bik,                                // total gross pay
        'E' => $ret > 0 ? $ret : (float)$r['nssf_employee'], // retirement contribution: NSSF and pension, as allowed
        'F' => (float)$r['housing_levy'],                // affordable housing levy
        'G' => (float)$r['shif'],                        // SHIF
        'H' => (float)($r['mortgage_deduction'] ?? 0),   // owner-occupied interest
        'I' => $all,                                     // total allowed before tax
        'J' => (float)$r['taxable_pay'],                 // chargeable pay
        'K' => (float)$r['paye_before_relief'],          // tax charged
        'L' => (float)$r['personal_relief'],             // personal relief
        'M' => (float)$r['insurance_relief'] + (float)($r['housing_relief'] ?? 0),
        'N' => (float)$r['paye'],                        // PAYE
    ];
}

$heads = [
    'A' => 'Basic & cash pay', 'B' => 'Non-cash benefits', 'C' => 'Value of quarters', 'D' => 'Total gross pay',
    'E' => 'Pension / NSSF', 'F' => 'Housing Levy', 'G' => 'SHIF', 'H' => 'Mortgage interest', 'I' => 'Total deductions',
    'J' => 'Chargeable pay', 'K' => 'Tax charged', 'L' => 'Personal relief', 'M' => 'Insurance relief', 'N' => 'PAYE tax',
];
$h = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>P9A Tax Deduction Cards — <?php echo $year; ?></title>
<style>
* { margin:0; padding:0; box-sizing:border-box; }
body { font-family:Arial, Helvetica, sans-serif; font-size:9.5px; color:#111; background:#e9edf2; }
.bar { text-align:center; margin:14px 0; }
.bar button, .bar a { font:inherit; font-size:12px; font-weight:700; padding:8px 16px; border-radius:8px; border:1px solid #cbd5e1; background:#fff;
                      color:#1f2937; text-decoration:none; cursor:pointer; margin:0 4px; }
.bar button { background:#16a34a; border-color:#16a34a; color:#fff; }
.page { width:297mm; min-height:200mm; margin:12px auto; background:#fff; padding:12mm 12mm 10mm; page-break-after:always;
        box-shadow:0 10px 30px -14px rgba(15,23,42,.4); }
.page:last-child { page-break-after:auto; }
.top { display:flex; justify-content:space-between; align-items:flex-start; border-bottom:2px solid #111; padding-bottom:8px; margin-bottom:10px; }
.top h1 { font-size:15px; letter-spacing:.04em; }
.top h2 { font-size:10.5px; font-weight:700; color:#15803d; margin-top:2px; }
.top .kra { text-align:right; font-size:9px; color:#374151; }
.info { display:grid; grid-template-columns:repeat(4, 1fr); border:1px solid #9ca3af; margin-bottom:10px; }
.info div { padding:5px 8px; border-right:1px solid #d1d5db; border-bottom:1px solid #d1d5db; }
.info label { display:block; font-size:7.5px; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:#6b7280; }
.info b { font-size:10px; }
table { width:100%; border-collapse:collapse; }
th { background:#111827; color:#fff; padding:5px 4px; font-size:7.8px; border:1px solid #374151; vertical-align:bottom; }
th small { display:block; color:#86efac; font-size:8.5px; margin-bottom:2px; }
td { border:1px solid #d1d5db; padding:4px 5px; text-align:right; font-variant-numeric:tabular-nums; }
td.m { text-align:left; font-weight:700; }
tr.empty td { color:#c0c4cc; }
tr.tot td { background:#f3f4f6; font-weight:800; border-top:2px solid #111; }
td.paye { color:#b91c1c; font-weight:700; }
.notes { display:grid; grid-template-columns:1.3fr 1fr; gap:16px; margin-top:10px; }
.notes p { font-size:8.5px; color:#4b5563; margin-bottom:3px; }
.sum div { display:flex; justify-content:space-between; padding:3px 0; border-bottom:1px solid #eee; font-size:9px; }
.sign { display:flex; justify-content:space-between; gap:20px; margin-top:18px; }
.sign div { flex:1; border-top:1px solid #111; padding-top:3px; font-size:8px; text-transform:uppercase; letter-spacing:.05em; color:#374151; }
@media print { body { background:#fff; } .bar { display:none; } .page { margin:0; box-shadow:none; width:auto; } @page { size:A4 landscape; margin:8mm; } }
</style>
</head>
<body>
<div class="bar">
    <button onclick="window.print()">Print / Save PDF</button>
    <a href="payroll.php?tab=statutory">← Payroll</a>
    <?php foreach ([$year - 1, $year, $year + 1] as $y): if ($y > (int)date('Y')) continue; ?>
    <a href="p9.php?year=<?php echo $y; ?><?php echo $empId !== '' ? '&employee_id=' . urlencode($empId) : ''; ?>" <?php echo $y === $year ? 'style="border-color:#16a34a"' : ''; ?>><?php echo $y; ?></a>
    <?php endforeach; ?>
</div>

<?php if (!$employees): ?>
<div class="page" style="min-height:auto;text-align:center;color:#6b7280;padding:40px">No finalised payroll in <?php echo $year; ?> yet. P9 cards are built from finalised months only.</div>
<?php endif; ?>

<?php foreach ($employees as $emp):
    $rowsQ->execute([$emp['id'], $year]);
    $months = [];
    foreach ($rowsQ->fetchAll() as $r) $months[(int)$r['month']] = $r;
    $tot = array_fill_keys(array_keys($heads), 0.0);
?>
<div class="page">
    <div class="top">
        <div>
            <h1>P9A — TAX DEDUCTION CARD</h1>
            <h2>Year of income <?php echo $year; ?></h2>
        </div>
        <div class="kra">
            <b>Kenya Revenue Authority — Domestic Taxes</b><br>
            Employer: <?php echo $h($companyName); ?><?php if ($companyAddr): ?> · <?php echo $h($companyAddr); ?><?php endif; ?><br>
            Employer PIN: <b><?php echo $h($companyPin ?: '—'); ?></b>
        </div>
    </div>

    <div class="info">
        <div><label>Employee</label><b><?php echo $h($emp['full_name']); ?></b></div>
        <div><label>Employee PIN</label><b><?php echo $h($emp['kra_pin'] ?: '—'); ?></b></div>
        <div><label>ID no.</label><b><?php echo $h($emp['id_number'] ?: '—'); ?></b></div>
        <div><label>Staff no.</label><b><?php echo $h($emp['staff_no'] ?: '—'); ?></b></div>
        <div><label>NSSF no.</label><b><?php echo $h($emp['nssf_number'] ?: '—'); ?></b></div>
        <div><label>SHIF no.</label><b><?php echo $h($emp['shif_number'] ?: '—'); ?></b></div>
        <div style="grid-column:span 2"><label>Designation</label><b><?php echo $h(trim(($emp['role_title'] ?? '') . ' · ' . ($emp['department'] ?? ''), ' ·') ?: '—'); ?></b></div>
    </div>

    <table>
        <thead>
            <tr>
                <th style="width:38px">Month</th>
                <?php foreach ($heads as $k => $l): ?><th><small><?php echo $k; ?></small><?php echo $h($l); ?></th><?php endforeach; ?>
            </tr>
        </thead>
        <tbody>
            <?php for ($m = 1; $m <= 12; $m++):
                $c = p9Columns($months[$m] ?? null);
                if (isset($months[$m])) foreach ($c as $k => $v) $tot[$k] += (float)$v;
            ?>
            <tr class="<?php echo isset($months[$m]) ? '' : 'empty'; ?>">
                <td class="m"><?php echo date('M', mktime(0, 0, 0, $m, 1)); ?></td>
                <?php foreach ($c as $k => $v): ?>
                <td class="<?php echo $k === 'N' ? 'paye' : ''; ?>"><?php echo $v === null ? '—' : number_format($v, 2); ?></td>
                <?php endforeach; ?>
            </tr>
            <?php endfor; ?>
        </tbody>
        <tfoot>
            <tr class="tot">
                <td class="m">Total</td>
                <?php foreach ($tot as $k => $v): ?><td class="<?php echo $k === 'N' ? 'paye' : ''; ?>"><?php echo number_format($v, 2); ?></td><?php endforeach; ?>
            </tr>
        </tfoot>
    </table>

    <div class="notes">
        <div>
            <p><b>How to read this card.</b> D = A + B + C. I = E + F + G + H, the amounts allowed before tax. J = D − I. N = K − L − M.</p>
            <p>From December 2024 the Housing Levy (F) and SHIF (G) are deducted before tax; for earlier months they appear for
               information and the housing relief is included under M. NSSF and other pension contributions are allowed up to
               KSh 30,000 a month, and mortgage interest up to KSh 30,000 a month.</p>
            <p>Months shown with a dash had no finalised payroll for this employee.</p>
        </div>
        <div class="sum">
            <div><span>Total gross pay (D)</span><b><?php echo number_format($tot['D'], 2); ?></b></div>
            <div><span>Total allowed before tax (I)</span><b><?php echo number_format($tot['I'], 2); ?></b></div>
            <div><span>Chargeable pay (J)</span><b><?php echo number_format($tot['J'], 2); ?></b></div>
            <div><span>Tax charged (K)</span><b><?php echo number_format($tot['K'], 2); ?></b></div>
            <div><span>Reliefs (L + M)</span><b><?php echo number_format($tot['L'] + $tot['M'], 2); ?></b></div>
            <div style="border-bottom:2px solid #111"><span><b>PAYE deducted (N)</b></span><b style="color:#b91c1c"><?php echo number_format($tot['N'], 2); ?></b></div>
        </div>
    </div>

    <div class="sign">
        <div>Employer's signature &amp; stamp</div>
        <div>Date</div>
        <div>Employee's acknowledgement</div>
    </div>
    <p style="font-size:7.5px;color:#9ca3af;margin-top:8px;text-align:center">
        Generated <?php echo date('d/m/Y H:i'); ?> by <?php echo $h($companyName); ?> payroll from finalised payroll records.
    </p>
</div>
<?php endforeach; ?>
</body>
</html>
