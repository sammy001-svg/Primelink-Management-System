<?php
/**
 * Payroll & People — Primelink Management System
 *
 * One place for everything that moves staff pay:
 *   overview      the month at a glance, payroll periods, statutory calendar
 *   loans         staff loans and their repayment
 *   advances      salary advances: request, approve, recover
 *   commissions   commissions and bonuses paid through payroll
 *   leave         who is away, paid or unpaid, and leave balances
 *   statutory     PAYE, NSSF, SHIF, Housing Levy, NITA, HELB: amounts,
 *                 due dates, returns to download and what has been paid
 *   performance   appraisals against weighted KPIs
 */

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'staff']);
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/payroll_extras.php';
ensurePayrollExtras($pdo);

$tabs = [
    'overview'    => ['Overview',          'M3 3h7v9H3zM14 3h7v5h-7zM14 12h7v9h-7zM3 16h7v5H3z'],
    'loans'       => ['Staff loans',       'M12 1v22M17 5H9.5a3.5 3.5 0 0 0 0 7h5a3.5 3.5 0 0 1 0 7H6'],
    'advances'    => ['Salary advances',   'M13 2 3 14h9l-1 8 10-12h-9l1-8z'],
    'commissions' => ['Commissions',       'M19 5 5 19M6.5 6.5h.01M17.5 17.5h.01'],
    'leave'       => ['Leave & pay',       'M8 2v4M16 2v4M3 10h18M5 4h14a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z'],
    'statutory'   => ['Statutory & returns','M9 12l2 2 4-4M12 2l8 4v6c0 5-3.5 8.5-8 10-4.5-1.5-8-5-8-10V6z'],
    'performance' => ['Performance',       'M3 3v18h18M7 15l4-4 3 3 5-6'],
];
$tab = $_GET['tab'] ?? 'overview';
if (!isset($tabs[$tab])) $tab = 'overview';

$canEdit   = payrollCan($pdo, 'edit');
$canCreate = payrollCan($pdo, 'create');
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
$overdueRemits      = count(array_filter($latestStat, fn($s) => $s['status'] === 'Overdue'));
$badges = [
    'loans'       => $pendingLoans,
    'advances'    => $pendingAdvances,
    'commissions' => $pendingCommissions,
    'statutory'   => $overdueRemits,
    'performance' => $draftAppraisals,
];

$pageTitle = 'Payroll & People';
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/sidebar.php';
?>

<style>
/* ── Payroll hub ─────────────────────────────────────────────────────── */
.ph-band { position:relative; overflow:hidden; border-radius:16px; padding:22px 24px 18px;
           background:radial-gradient(1200px 300px at 100% -40%, rgba(34,197,94,.28), transparent 60%),
                      linear-gradient(135deg, #0f172a 0%, #13233a 55%, #0d3b2a 100%);
           color:#e2e8f0; box-shadow:0 10px 30px -12px rgba(2,6,23,.45); }
.ph-band::after { content:""; position:absolute; right:-60px; bottom:-80px; width:260px; height:260px; border-radius:50%;
                  border:38px solid rgba(255,255,255,.035); pointer-events:none; }
.ph-kicker { font-size:10.5px; font-weight:700; letter-spacing:.16em; text-transform:uppercase; color:#86efac; }
.ph-title  { font-size:26px; font-weight:800; color:#fff; letter-spacing:-.01em; margin-top:2px; }
.ph-sub    { font-size:12.5px; color:#94a3b8; margin-top:2px; }
.ph-actions { display:flex; flex-wrap:wrap; gap:8px; }
.ph-act { display:inline-flex; align-items:center; gap:6px; padding:7px 12px; border-radius:9px; font-size:12px; font-weight:600;
          background:rgba(255,255,255,.08); color:#e2e8f0; border:1px solid rgba(255,255,255,.12); cursor:pointer; transition:all .15s; }
.ph-act:hover { background:rgba(255,255,255,.14); color:#fff; }
.ph-act.primary { background:#22c55e; border-color:#22c55e; color:#052e16; }
.ph-act.primary:hover { background:#4ade80; }
.ph-stats { display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:10px; margin-top:18px; position:relative; z-index:1; }
@media (min-width: 1024px) { .ph-stats { grid-template-columns:repeat(5, minmax(0,1fr)); } }
.ph-stat { background:rgba(255,255,255,.055); border:1px solid rgba(255,255,255,.09); border-radius:12px; padding:11px 13px; }
.ph-stat-l { font-size:10.5px; color:#94a3b8; font-weight:600; letter-spacing:.04em; text-transform:uppercase; }
.ph-stat-v { font-size:18px; font-weight:800; color:#fff; margin-top:2px; font-variant-numeric:tabular-nums; }
.ph-stat-s { font-size:11px; color:#64748b; margin-top:1px; }

.ph-tabs { display:flex; gap:4px; overflow-x:auto; padding:4px; border-radius:12px; background:var(--surface-hover); border:1px solid var(--border); }
.ph-tab { display:inline-flex; align-items:center; gap:7px; padding:8px 13px; border-radius:9px; font-size:12.5px; font-weight:600;
          color:var(--text-muted); white-space:nowrap; transition:all .15s; }
.ph-tab:hover { color:var(--text); }
.ph-tab.on { background:var(--surface); color:var(--text); box-shadow:var(--shadow-raised); }
.ph-tab .dot { min-width:18px; height:18px; padding:0 5px; border-radius:9px; background:#f59e0b; color:#fff; font-size:10px;
               font-weight:800; display:inline-flex; align-items:center; justify-content:center; }

.ph-card { background:var(--surface); border:1px solid var(--border); border-radius:14px; }
.ph-card-h { display:flex; align-items:center; justify-content:space-between; gap:10px; padding:14px 18px; border-bottom:1px solid var(--border); }
.ph-card-t { font-size:13.5px; font-weight:700; color:var(--text); }
.ph-card-s { font-size:11.5px; color:var(--text-subtle); }
.ph-tiles { display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:12px; }
@media (min-width: 1024px) { .ph-tiles { grid-template-columns:repeat(4, minmax(0,1fr)); } }
.ph-tile { background:var(--surface); border:1px solid var(--border); border-radius:14px; padding:14px 16px; position:relative; overflow:hidden; }
.ph-tile::before { content:""; position:absolute; left:0; top:0; bottom:0; width:3px; background:var(--tone, #16a34a); }
.ph-tile-l { font-size:11px; color:var(--text-muted); font-weight:600; }
.ph-tile-v { font-size:20px; font-weight:800; color:var(--text); margin-top:3px; font-variant-numeric:tabular-nums; }
.ph-tile-s { font-size:11px; color:var(--text-subtle); margin-top:1px; }

.ph-table { width:100%; border-collapse:collapse; font-size:12.5px; }
.ph-table th { text-align:left; font-size:10.5px; font-weight:700; letter-spacing:.05em; text-transform:uppercase; color:var(--text-subtle);
               padding:10px 14px; border-bottom:1px solid var(--border); background:var(--surface-sunk); white-space:nowrap; }
.ph-table td { padding:11px 14px; border-bottom:1px solid var(--border); color:var(--text); vertical-align:middle; }
.ph-table tr:last-child td { border-bottom:0; }
.ph-table tr:hover td { background:var(--surface-hover); }
.ph-table .num { text-align:right; font-variant-numeric:tabular-nums; white-space:nowrap; }
.ph-who b { display:block; font-weight:600; color:var(--text); }
.ph-who span { font-size:11px; color:var(--text-subtle); }

.ph-chip { display:inline-flex; align-items:center; gap:5px; padding:2px 9px; border-radius:999px; font-size:11px; font-weight:600; border:1px solid; white-space:nowrap; }
.ph-chip::before { content:""; width:6px; height:6px; border-radius:50%; background:currentColor; }
.chip-green  { color:#15803d; background:rgba(22,163,74,.09);  border-color:rgba(22,163,74,.22); }
.chip-orange { color:#b45309; background:rgba(217,119,6,.09);  border-color:rgba(217,119,6,.24); }
.chip-red    { color:#b91c1c; background:rgba(220,38,38,.08);  border-color:rgba(220,38,38,.22); }
.chip-blue   { color:#1d4ed8; background:rgba(37,99,235,.08);  border-color:rgba(37,99,235,.2); }
.chip-slate  { color:var(--text-muted); background:var(--surface-hover); border-color:var(--border); }
.chip-purple { color:#7e22ce; background:rgba(147,51,234,.08); border-color:rgba(147,51,234,.2); }
html.dark .chip-green { color:#4ade80; } html.dark .chip-orange { color:#fbbf24; } html.dark .chip-red { color:#f87171; }
html.dark .chip-blue { color:#93c5fd; } html.dark .chip-purple { color:#d8b4fe; }

.ph-bar { height:6px; border-radius:6px; background:var(--surface-hover); overflow:hidden; min-width:70px; }
.ph-bar i { display:block; height:100%; border-radius:6px; background:linear-gradient(90deg, #16a34a, #4ade80); }
.ph-mini { display:inline-flex; align-items:center; gap:4px; font-size:11.5px; font-weight:600; padding:4px 9px; border-radius:7px;
           border:1px solid var(--border); background:var(--surface); color:var(--text-muted); cursor:pointer; transition:all .15s; }
.ph-mini:hover { color:var(--text); border-color:var(--border-strong); }
.ph-mini.ok { color:#15803d; border-color:rgba(22,163,74,.3); }
.ph-mini.no { color:#b91c1c; border-color:rgba(220,38,38,.3); }
.ph-empty { padding:44px 20px; text-align:center; color:var(--text-muted); font-size:13px; }
.ph-empty b { display:block; color:var(--text); font-size:14px; margin-bottom:4px; }
.ph-flash { padding:11px 15px; border-radius:11px; font-size:13px; font-weight:600; }
.ph-flash.ok  { background:rgba(22,163,74,.09); color:var(--positive); border:1px solid rgba(22,163,74,.22); }
.ph-flash.bad { background:rgba(220,38,38,.08); color:var(--danger);   border:1px solid rgba(220,38,38,.22); }
.ph-label { display:block; font-size:11.5px; font-weight:600; color:var(--text-muted); margin-bottom:4px; }
.ph-grid2 { display:grid; grid-template-columns:repeat(2, minmax(0,1fr)); gap:12px; }
</style>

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
                    <span style="color:<?php echo $latest['status'] === 'Finalised' ? '#86efac' : '#fcd34d'; ?>"><?php echo $e($latest['status']); ?></span>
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
                <button class="ph-act" onclick="openModal('commissionModal')">Record commission</button>
                <button class="ph-act" onclick="openLoanModal('advance')">Salary advance</button>
                <button class="ph-act" onclick="openLoanModal('loan')">Staff loan</button>
                <button class="ph-act" onclick="openModal('appraisalModal')">Start review</button>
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
        <?php foreach ($tabs as $key => [$label, $icon]): ?>
        <a href="payroll.php?tab=<?php echo $key; ?>" class="ph-tab <?php echo $tab === $key ? 'on' : ''; ?>">
            <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="<?php echo $icon; ?>"/></svg>
            <?php echo $e($label); ?>
            <?php if (!empty($badges[$key])): ?><span class="dot"><?php echo (int)$badges[$key]; ?></span><?php endif; ?>
        </a>
        <?php endforeach; ?>
    </nav>

    <?php include __DIR__ . '/includes/payroll_hub/' . $tab . '.php'; ?>

</div>

<?php include __DIR__ . '/includes/payroll_hub/modals.php'; ?>
<?php include __DIR__ . '/includes/footer.php'; ?>
