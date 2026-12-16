<?php
/**
 * Payroll & People — Primelink Management System
 *
 * One place for everything that moves staff pay.
 *
 * Pay run
 *   overview      the month at a glance, payroll runs, statutory calendar
 *   payments      net pay paid and owed, payment batches
 *   statutory     PAYE, NSSF, SHIF, Housing Levy, NITA, HELB: amounts,
 *                 due dates, returns to download and what has been paid
 *   reports       department cost, month-on-month changes, annual summary, journal
 * People & pay
 *   employees     who is paid what and how, and what is missing
 *   items         earnings and deductions: the catalogue, recurring items,
 *                 one-off items for a month
 *   loans         staff loans and their repayment
 *   advances      salary advances: request, approve, recover
 *   commissions   commissions and bonuses paid through payroll
 *   leave         who is away, paid or unpaid, and leave balances
 *   exits         final dues for leavers
 *   performance   appraisals against weighted KPIs
 */

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'staff']);
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/payroll_extras.php';
ensurePayrollExtras($pdo);

$tabGroups = [
    'Pay run' => [
        'overview'    => ['Overview',          'M3 3h7v9H3zM14 3h7v5h-7zM14 12h7v9h-7zM3 16h7v5H3z'],
        'payments'    => ['Payments',          'M2 7h20v12H2zM2 11h20M6 15h4'],
        'statutory'   => ['Statutory',         'M9 12l2 2 4-4M12 2l8 4v6c0 5-3.5 8.5-8 10-4.5-1.5-8-5-8-10V6z'],
        'reports'     => ['Reports',           'M3 3v18h18M7 15l4-4 3 3 5-6'],
    ],
    'People & pay' => [
        'employees'   => ['Employees',         'M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2M9 11a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM22 21v-2a4 4 0 0 0-3-3.87M16 3.13a4 4 0 0 1 0 7.75'],
        'items'       => ['Pay items',         'M12 5v14M5 12h14'],
        'loans'       => ['Loans',             'M12 1v22M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6'],
        'advances'    => ['Advances',          'M13 2 3 14h9l-1 8 10-12h-9l1-8z'],
        'commissions' => ['Commissions',       'M19 5 5 19M6.5 6.5h.01M17.5 17.5h.01'],
        'leave'       => ['Leave',             'M8 2v4M16 2v4M3 10h18M5 4h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z'],
        'exits'       => ['Final dues',        'M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4M16 17l5-5-5-5M21 12H9'],
        'performance' => ['Performance',       'M22 12h-4l-3 9L9 3l-3 9H2'],
    ],
];
$tabs = array_merge(...array_values($tabGroups));
$tab = $_GET['tab'] ?? 'overview';
if (!isset($tabs[$tab])) $tab = 'overview';

$canEdit    = payrollCan($pdo, 'edit');
$canCreate  = payrollCan($pdo, 'create');
$canApprove = payrollCan($pdo, 'approve');
$msg       = (string)($_GET['success'] ?? '');
$err       = (string)($_GET['error']   ?? '');
$curYear   = (int)date('Y');
$curMonth  = (int)date('n');
$e         = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

// ── Shared data ───────────────────────────────────────────────────────
$employees = $pdo->query("SELECT id, full_name, staff_no, department, salary FROM employees
                          WHERE status IN ('Active', 'On Leave') ORDER BY full_name")->fetchAll();

$periods = $pdo->query("
    SELECT pp.*, COUNT(pe.id) AS entry_count,
           COALESCE(SUM(pe.gross_pay), 0) AS total_gross, COALESCE(SUM(pe.net_pay), 0) AS total_net,
           COALESCE(SUM(pe.paye), 0) AS total_paye, COALESCE(SUM(pe.employer_cost), 0) AS total_cost
    FROM payroll_periods pp
    LEFT JOIN payroll_entries pe ON pe.period_id = pp.id
    GROUP BY pp.id
    ORDER BY pp.period_year DESC, pp.period_month DESC
")->fetchAll();

// The month to headline: the newest period that has been run
$latest = null;
foreach ($periods as $p) { if ((int)$p['entry_count'] > 0) { $latest = $p; break; } }
$latestTotals = $latest ? periodTotals($pdo, $latest['id']) : null;
$latestStat   = $latest ? statutoryPosition($pdo, $latest) : [];
$statDue      = 0.0;
foreach ($latestStat as $s) if ($s['status'] !== 'Paid') $statDue += $s['amount'];

// Counts for the tab badges and "needs attention"
$count = function (string $sql) use ($pdo): int {
    try { return (int)$pdo->query($sql)->fetchColumn(); } catch (PDOException $ex) { return 0; }
};
$pendingAdvances    = $count("SELECT COUNT(*) FROM staff_loans WHERE kind = 'advance' AND status = 'Pending'");
$pendingLoans       = $count("SELECT COUNT(*) FROM staff_loans WHERE kind = 'loan' AND status = 'Pending'");
$pendingCommissions = $count("SELECT COUNT(*) FROM staff_commissions WHERE status = 'Pending'");
$draftAppraisals    = $count("SELECT COUNT(*) FROM staff_appraisals WHERE status = 'Draft'");
$draftExits         = $count("SELECT COUNT(*) FROM payroll_final_dues WHERE status = 'Draft'");
$awaitingApproval   = $count("SELECT COUNT(*) FROM payroll_periods WHERE status = 'Submitted'");
$unpaidRuns         = 0;
foreach ($periods as $p) {
    if ($p['status'] === 'Finalised' && (int)$p['entry_count'] > 0 && periodPaymentSummary($pdo, $p['id'])['status'] !== 'Paid'
        && ymIndex((int)$p['period_year'], (int)$p['period_month']) >= ymIndex($curYear, $curMonth) - 3) $unpaidRuns++;
}
$overdueRemits      = count(array_filter($latestStat, fn($s) => $s['status'] === 'Overdue'));
$badges = [
    'loans'       => $pendingLoans,
    'advances'    => $pendingAdvances,
    'commissions' => $pendingCommissions,
    'statutory'   => $overdueRemits,
    'performance' => $draftAppraisals,
    'exits'       => $draftExits,
    'payments'    => $unpaidRuns,
    'overview'    => $awaitingApproval,
];

ensureGlSchema($pdo);
$pageTitle = 'Payroll & People';
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/sidebar.php';
?>

<?php include __DIR__ . '/includes/payroll_hub/styles.php'; ?>

<div class="space-y-5 animate-in">

    <?php if ($msg !== ''): ?><div class="ph-flash ok"><?php echo $e($msg); ?></div><?php endif; ?>
    <?php if ($err !== ''): ?><div class="ph-flash bad"><?php echo $e($err); ?></div><?php endif; ?>

    <!-- ── Band: the month at a glance ──────────────────────────────── -->
    <div class="ph-band">
        <div class="flex flex-col lg:flex-row lg:items-end justify-between gap-4 relative" style="z-index:1">
            <div>
                <div class="ph-kicker">Payroll &amp; People</div>
                <div class="ph-title">
                    <?php echo $latest ? $e(periodLabel((int)$latest['period_year'], (int)$latest['period_month'])) . ' payroll' : 'Payroll'; ?>
                </div>
                <div class="ph-sub">
                    <?php if ($latest): ?>
                    <?php echo (int)$latestTotals['employees']; ?> employees ·
                    <span style="color:<?php echo $latest['status'] === 'Finalised' ? '#86efac' : '#fcd34d'; ?>"><?php echo $e(['Draft' => 'Not generated', 'Processing' => 'Being prepared', 'Submitted' => 'Awaiting approval', 'Finalised' => 'Approved'][$latest['status']] ?? $latest['status']); ?></span>
                    · KRA, NSSF, SHA, AHL and NITA rules in force for the month
                    <?php else: ?>
                    Pay, statutory deductions, loans, advances, commissions, leave and performance in one place
                    <?php endif; ?>
                </div>
            </div>
            <div class="ph-actions">
                <?php if ($canCreate): ?>
                <button class="ph-act primary" onclick="openModal('createPeriodModal')">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 5v14M5 12h14"/></svg>
                    New payroll
                </button>
                <button class="ph-act" onclick="openVariation()">Overtime, bonus…</button>
                <button class="ph-act" onclick="openLoanModal('advance')">Salary advance</button>
                <button class="ph-act" onclick="openLoanModal('loan')">Staff loan</button>
                <button class="ph-act" onclick="openModal('commissionModal')">Commission</button>
                <button class="ph-act" onclick="openFinalDues()">Final dues</button>
                <?php endif; ?>
            </div>
        </div>

        <div class="ph-stats">
            <?php
            $bandStats = $latest ? [
                ['Net pay',         ksh($latestTotals['net_pay'], 0),       'paid to ' . $latestTotals['employees'] . ' staff'],
                ['Gross pay',       ksh($latestTotals['gross_pay'], 0),     'incl. ' . ksh($latestTotals['commission'], 0) . ' commission'],
                ['PAYE',            ksh($latestTotals['paye'], 0),          'to KRA by the 9th'],
                ['Statutory unpaid',ksh($statDue, 0),                       $overdueRemits ? $overdueRemits . ' overdue' : 'all on time'],
                ['Cost to company', ksh($latestTotals['employer_cost'], 0), 'gross + employer NSSF, AHL, NITA'],
            ] : [
                ['Staff on payroll', (string)count($employees), 'active employees'],
                ['Monthly basic',    ksh(array_sum(array_column($employees, 'salary')), 0), 'before allowances'],
                ['Pending advances', (string)$pendingAdvances, 'awaiting approval'],
                ['Pending commission', (string)$pendingCommissions, 'awaiting approval'],
                ['Reviews in draft', (string)$draftAppraisals, 'performance'],
            ];
            foreach ($bandStats as [$l, $v, $s]): ?>
            <div class="ph-stat">
                <div class="ph-stat-l"><?php echo $e($l); ?></div>
                <div class="ph-stat-v"><?php echo $e($v); ?></div>
                <div class="ph-stat-s"><?php echo $e($s); ?></div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>

    <!-- ── Tabs ───────────────────────────────────────────────────────── -->
    <nav class="ph-tabs" aria-label="Payroll sections">
        <?php foreach ($tabGroups as $group => $list): ?>
        <span class="ph-navgroup" role="group" aria-label="<?php echo $e($group); ?>">
            <span class="ph-navlabel"><?php echo $e($group); ?></span>
            <?php foreach ($list as $key => [$label, $icon]): ?>
            <a href="payroll.php?tab=<?php echo $key; ?>" class="ph-tab <?php echo $tab === $key ? 'on' : ''; ?>" <?php echo $tab === $key ? 'aria-current="page"' : ''; ?>>
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="<?php echo $icon; ?>"/></svg>
                <?php echo $e($label); ?>
                <?php if (!empty($badges[$key])): ?><span class="dot"><?php echo (int)$badges[$key]; ?></span><?php endif; ?>
            </a>
            <?php endforeach; ?>
        </span>
        <?php endforeach; ?>
    </nav>

    <?php include __DIR__ . '/includes/payroll_hub/' . $tab . '.php'; ?>

</div>

<?php include __DIR__ . '/includes/payroll_hub/modals.php'; ?>
<?php if ($canCreate) include __DIR__ . '/includes/payroll_hub/item_modals.php'; ?>
<?php if ($canCreate && !empty($_GET['final_for'])): ?>
<script>document.addEventListener('DOMContentLoaded', function () { openFinalDues(<?php echo json_encode((string)$_GET['final_for'], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>); });</script>
<?php endif; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
