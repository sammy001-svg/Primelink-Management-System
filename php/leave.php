<?php
/**
 * Leave management — Primelink Management System
 *
 *   requests   the approval queue and every request for the year
 *   calendar   who is away today, who is going, and the month at a glance
 *   balances   every employee's entitlement, taken and left, by leave type
 *   types      leave types and public holidays (approvers)
 */

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'staff']);
require_once __DIR__ . '/includes/audit.php';
require_once __DIR__ . '/actions/leave_actions.php';   // tables and leave functions

$e          = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$canApprove = leaveCanApprove($pdo);
$myEmp      = leaveMyEmployeeId($pdo);
$today      = date('Y-m-d');
$curYear    = (int)date('Y');

$tabs = ['requests' => 'Requests', 'calendar' => "Who's away", 'balances' => 'Balances'];
if ($canApprove) $tabs['types'] = 'Leave types & holidays';
$tab = $_GET['tab'] ?? 'requests';
if (!isset($tabs[$tab])) $tab = 'requests';

$year         = (int)($_GET['year'] ?? $curYear) ?: $curYear;
$empFilter    = trim((string)($_GET['employee_id'] ?? ''));
$statusFilter = in_array($_GET['status'] ?? '', LEAVE_STATUSES, true) ? (string)$_GET['status'] : '';
$typeFilter   = trim((string)($_GET['type_id'] ?? ''));

$leaveTypes = $pdo->query("SELECT lt.*, (SELECT COUNT(*) FROM leave_applications la WHERE la.leave_type_id = lt.id) AS uses
                           FROM leave_types lt ORDER BY sort_order, name")->fetchAll();
$typeById   = array_column($leaveTypes, null, 'id');
$employees  = $pdo->query("SELECT id, full_name, staff_no, department FROM employees WHERE status IN ('Active', 'On Leave') ORDER BY full_name")->fetchAll();
$empName    = array_column($employees, 'full_name', 'id');

// ── Headline figures ──────────────────────────────────────────────────
$q = fn(string $sql, array $a = []) => (function () use ($pdo, $sql, $a) { $st = $pdo->prepare($sql); $st->execute($a); return $st->fetchColumn(); })();
$pendingCount = (int)$q("SELECT COUNT(*) FROM leave_applications WHERE status = 'Pending'");
$awayToday    = (int)$q("SELECT COUNT(DISTINCT employee_id) FROM leave_applications WHERE status = 'Approved' AND start_date <= ? AND end_date >= ?", [$today, $today]);
$upcoming30   = (int)$q("SELECT COUNT(*) FROM leave_applications WHERE status = 'Approved' AND start_date > ? AND start_date <= ?", [$today, date('Y-m-d', strtotime('+30 days'))]);
$daysTaken    = (int)$q("SELECT COALESCE(SUM(days_requested), 0) FROM leave_applications WHERE status = 'Approved' AND YEAR(start_date) = ?", [$year]);

// ── Requests ──────────────────────────────────────────────────────────
$listSql = "SELECT la.*, e.full_name, e.staff_no, e.department, lt.name AS lt_name, lt.color AS lt_color, lt.days_per_year, lt.is_paid,
                   r.full_name AS relief_name
            FROM leave_applications la
            JOIN employees e ON e.id = la.employee_id
            JOIN leave_types lt ON lt.id = la.leave_type_id
            LEFT JOIN employees r ON r.id = la.relief_employee_id";
$pending = [];
if ($canApprove) {
    $pending = $pdo->query($listSql . " WHERE la.status = 'Pending' ORDER BY la.start_date, la.applied_at")->fetchAll();
    foreach ($pending as &$p) {
        $p['bal']   = (int)$p['days_per_year'] > 0 ? leaveBalance($pdo, $p['employee_id'], $p['leave_type_id'], (int)substr($p['start_date'], 0, 4), $p['id']) : null;
        $p['clash'] = leaveOverlap($pdo, $p['employee_id'], $p['start_date'], $p['end_date'], $p['id']);
    }
    unset($p);
}
$where = ['YEAR(la.start_date) = ?']; $args = [$year];
if ($empFilter !== '')    { $where[] = 'la.employee_id = ?';   $args[] = $empFilter; }
if ($statusFilter !== '') { $where[] = 'la.status = ?';        $args[] = $statusFilter; }
if ($typeFilter !== '')   { $where[] = 'la.leave_type_id = ?'; $args[] = $typeFilter; }
$st = $pdo->prepare($listSql . ' WHERE ' . implode(' AND ', $where) . ' ORDER BY la.start_date DESC, la.applied_at DESC');
$st->execute($args);
$applications = $st->fetchAll();

// ── Calendar ──────────────────────────────────────────────────────────
$calYm = preg_match('/^\d{4}-\d{2}$/', (string)($_GET['month'] ?? '')) ? (string)$_GET['month'] : date('Y-m');
$calStart = $calYm . '-01';
$calEnd   = date('Y-m-t', strtotime($calStart));
$calDays  = (int)date('t', strtotime($calStart));
$calHols  = leavePublicHolidays($pdo, (int)substr($calYm, 0, 4));
$st = $pdo->prepare($listSql . " WHERE la.status IN ('Approved', 'Pending') AND la.start_date <= ? AND la.end_date >= ? ORDER BY e.full_name, la.start_date");
$st->execute([$calEnd, $calStart]);
$calRows = [];
foreach ($st->fetchAll() as $a) $calRows[$a['employee_id']]['name'] = $a['full_name'];
$st->execute([$calEnd, $calStart]);
foreach ($st->fetchAll() as $a) $calRows[$a['employee_id']]['apps'][] = $a;
$st = $pdo->prepare($listSql . " WHERE la.status = 'Approved' AND la.end_date >= ? AND la.start_date <= ? ORDER BY la.start_date");
$st->execute([$today, date('Y-m-d', strtotime('+30 days'))]);
$soon = $st->fetchAll();

// ── Balances ──────────────────────────────────────────────────────────
$balTypes = array_values(array_filter($leaveTypes, fn($t) => (int)$t['days_per_year'] > 0));
$balances = [];
if ($tab === 'balances' || $tab === 'requests') {
    foreach ($employees as $emp) seedBalances($pdo, $emp['id'], $tab === 'balances' ? $year : $curYear);
}
$st = $pdo->prepare("SELECT employee_id, leave_type_id, entitlement, used FROM leave_balances WHERE year = ?");
$st->execute([$tab === 'balances' ? $year : $curYear]);
foreach ($st->fetchAll() as $b) $balances[$b['employee_id']][$b['leave_type_id']] = $b;
$pendByEmpType = [];
$st = $pdo->prepare("SELECT employee_id, leave_type_id, SUM(days_requested) AS d FROM leave_applications WHERE status = 'Pending' AND YEAR(start_date) = ? GROUP BY employee_id, leave_type_id");
$st->execute([$tab === 'balances' ? $year : $curYear]);
foreach ($st->fetchAll() as $r) $pendByEmpType[$r['employee_id']][$r['leave_type_id']] = (int)$r['d'];

// For the apply pop-up: what each person has free this year, and the holidays
$freeJson = [];
foreach ($employees as $emp) {
    foreach ($balTypes as $t) {
        $b = $balances[$emp['id']][$t['id']] ?? null;
        if ($b) $freeJson[$emp['id']][$t['id']] = (int)$b['entitlement'] - (int)$b['used'] - ($pendByEmpType[$emp['id']][$t['id']] ?? 0);
    }
}
$holJson = array_keys(leavePublicHolidays($pdo, $curYear) + leavePublicHolidays($pdo, $curYear + 1));

$statusChip = ['Pending' => 'chip-orange', 'Approved' => 'chip-green', 'Rejected' => 'chip-red', 'Cancelled' => 'chip-slate'];
$fmtRange = fn($a, $b) => substr($a, 0, 7) === substr($b, 0, 7)
    ? ($a === $b ? date('j M Y', strtotime($a)) : date('j', strtotime($a)) . '–' . date('j M Y', strtotime($b)))
    : date('j M', strtotime($a)) . ' – ' . date('j M Y', strtotime($b));
$tabUrl = fn(string $t, array $extra = []) => 'leave.php?' . http_build_query(['tab' => $t] + $extra);

$pageTitle = 'Leave Management';
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/sidebar.php';
include __DIR__ . '/includes/payroll_hub/styles.php';
?>
<style>
.lv-cal { border-collapse:separate; border-spacing:0; font-size:11px; width:100%; }
.lv-cal th, .lv-cal td { padding:0; height:30px; text-align:center; border-bottom:1px solid var(--border); }
.lv-cal th { font-size:10px; font-weight:700; color:var(--text-subtle); position:sticky; top:0; background:var(--surface); z-index:1; }
.lv-cal th small { display:block; font-weight:600; font-size:9px; opacity:.7; }
.lv-cal td.who { text-align:left; padding:0 12px; white-space:nowrap; font-weight:600; color:var(--text); position:sticky; left:0; background:var(--surface); z-index:1; min-width:170px; }
.lv-cal .we { background:var(--surface-sunk); }
.lv-cal .hol { background:repeating-linear-gradient(45deg, rgba(220,38,38,.06), rgba(220,38,38,.06) 4px, transparent 4px, transparent 8px); }
.lv-cal .today { box-shadow:inset 1px 0 0 #059669, inset -1px 0 0 #059669; }
.lv-cal .on { display:block; height:18px; margin:0 1px; border-radius:4px; }
.lv-cal .on.pend { opacity:.45; background-image:repeating-linear-gradient(45deg, rgba(255,255,255,.5), rgba(255,255,255,.5) 3px, transparent 3px, transparent 6px); }
.lv-req { display:grid; grid-template-columns:1fr auto; gap:14px; padding:16px 18px; border-bottom:1px solid var(--border); }
.lv-req:last-child { border-bottom:0; }
.lv-meta { display:flex; flex-wrap:wrap; gap:4px 16px; font-size:12px; color:var(--text-muted); margin-top:6px; }
.lv-meta b { color:var(--text); font-weight:600; }
.lv-quote { margin-top:8px; padding:8px 12px; border-left:3px solid var(--border-strong); background:var(--surface-sunk); border-radius:0 8px 8px 0; font-size:12.5px; color:var(--text-muted); }
.lv-bal { min-width:110px; }
.lv-bal b { display:block; font-size:13px; color:var(--text); font-variant-numeric:tabular-nums; }
.lv-bal span { font-size:10.5px; color:var(--text-subtle); }
.lv-sum { display:grid; grid-template-columns:repeat(3, 1fr); gap:10px; }
.lv-sum div { background:var(--surface-sunk); border-radius:10px; padding:10px 12px; }
.lv-sum small { display:block; font-size:10.5px; color:var(--text-subtle); font-weight:600; }
.lv-sum b { font-size:16px; color:var(--text); font-variant-numeric:tabular-nums; }
</style>

<div class="space-y-5 animate-in">

    <!-- ── Band ─────────────────────────────────────────────────────── -->
    <div class="ph-band">
        <div class="flex flex-col lg:flex-row lg:items-end justify-between gap-4 relative" style="z-index:1">
            <div>
                <div class="ph-kicker">People</div>
                <div class="ph-title">Leave management</div>
                <div class="ph-sub">Requests, approvals, balances and who is away · working days exclude weekends and public holidays</div>
            </div>
            <div class="ph-actions">
                <?php if ($canApprove || $myEmp): ?>
                <button class="ph-act primary" onclick="openApply()">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 5v14M5 12h14"/></svg>
                    <?php echo $canApprove ? 'Record leave' : 'Apply for leave'; ?>
                </button>
                <?php endif; ?>
                <?php if ($canApprove): ?>
                <a class="ph-act" href="<?php echo $e($tabUrl('types')); ?>">Leave types</a>
                <?php endif; ?>
                <a class="ph-act" href="payroll.php?tab=leave">Leave &amp; pay</a>
            </div>
        </div>
        <div class="ph-stats" style="grid-template-columns:repeat(2,minmax(0,1fr))">
            <?php foreach ([
                ['Waiting for approval', (string)$pendingCount, $pendingCount ? 'oldest first below' : 'nothing waiting'],
                ['Away today',           (string)$awayToday, date('l j M')],
                ['Starting soon',        (string)$upcoming30, 'approved, next 30 days'],
                ['Days taken ' . $year,  number_format($daysTaken), 'approved leave'],
            ] as [$l, $v, $s]): ?>
            <div class="ph-stat"><div class="ph-stat-l"><?php echo $e($l); ?></div><div class="ph-stat-v"><?php echo $e($v); ?></div><div class="ph-stat-s"><?php echo $e($s); ?></div></div>
            <?php endforeach; ?>
        </div>
    </div>
    <style>@media (min-width:1024px){ .ph-band .ph-stats { grid-template-columns:repeat(4,minmax(0,1fr)) !important; } }</style>

    <?php if (!$canApprove && !$myEmp): ?>
    <div class="ph-flash" style="background:rgba(217,119,6,.08);color:#b45309;border:1px solid rgba(217,119,6,.22)">
        Your login is not linked to an employee record, so you cannot apply for leave here. HR links them by using the same email address on both.
    </div>
    <?php endif; ?>

    <nav class="ph-tabs" aria-label="Leave sections">
        <?php foreach ($tabs as $key => $label): ?>
        <a href="<?php echo $e($tabUrl($key)); ?>" class="ph-tab <?php echo $tab === $key ? 'on' : ''; ?>">
            <?php echo $e($label); ?>
            <?php if ($key === 'requests' && $pendingCount && $canApprove): ?><span class="dot"><?php echo $pendingCount; ?></span><?php endif; ?>
        </a>
        <?php endforeach; ?>
    </nav>

<?php if ($tab === 'requests'): ?>

    <?php if ($canApprove && $pending): ?>
    <!-- ── Approval queue ───────────────────────────────────────────── -->
    <div class="ph-card overflow-hidden">
        <div class="ph-card-h">
            <div>
                <div class="ph-card-t">Waiting for approval</div>
                <div class="ph-card-s">Each request shows what would be left after approving it.</div>
            </div>
            <span class="ph-chip chip-orange"><?php echo count($pending); ?> to review</span>
        </div>
        <?php foreach ($pending as $p):
            $after = $p['bal'] ? $p['bal']['remaining'] - (int)$p['days_requested'] : null;
            $json  = ['id' => $p['id'], 'name' => $p['full_name'], 'type' => $p['lt_name'], 'range' => $fmtRange($p['start_date'], $p['end_date']),
                      'days' => (int)$p['days_requested'], 'left' => $p['bal'] ? $p['bal']['remaining'] : null, 'after' => $after,
                      'paid' => (int)$p['is_paid'] === 1, 'clash' => $p['clash'] ? $p['clash']['lt_name'] . ' (' . $p['clash']['status'] . ')' : null];
        ?>
        <div class="lv-req">
            <div>
                <div class="flex flex-wrap items-center gap-2">
                    <b style="font-size:14px;color:var(--text)"><?php echo $e($p['full_name']); ?></b>
                    <span class="ph-chip" style="<?php echo leaveChipStyle($p['lt_color']); ?>"><?php echo $e($p['lt_name']); ?></span>
                    <?php if (!(int)$p['is_paid']): ?><span class="ph-chip chip-red">Unpaid — comes off pay</span><?php endif; ?>
                    <?php if ($p['clash']): ?><span class="ph-chip chip-red">Overlaps <?php echo $e($p['clash']['lt_name']); ?></span><?php endif; ?>
                </div>
                <div class="lv-meta">
                    <span><b><?php echo $e($fmtRange($p['start_date'], $p['end_date'])); ?></b></span>
                    <span><b><?php echo (int)$p['days_requested']; ?></b> working day<?php echo (int)$p['days_requested'] === 1 ? '' : 's'; ?></span>
                    <span>Back on <b><?php echo $e(date('D j M', strtotime(leaveNextWorkingDay($pdo, $p['end_date'])))); ?></b></span>
                    <?php if ($p['relief_name']): ?><span>Relief: <b><?php echo $e($p['relief_name']); ?></b></span><?php endif; ?>
                    <span>Asked <?php echo $e(date('j M', strtotime($p['applied_at']))); ?></span>
                </div>
                <?php if (!empty($p['reason'])): ?><div class="lv-quote"><?php echo nl2br($e($p['reason'])); ?></div><?php endif; ?>
            </div>
            <div class="flex flex-col items-end gap-2">
                <?php if ($p['bal']): ?>
                <div class="lv-bal text-right">
                    <b style="<?php echo $after < 0 ? 'color:#b91c1c' : ''; ?>"><?php echo $after; ?> left after</b>
                    <span>of <?php echo $p['bal']['entitlement']; ?> · <?php echo $p['bal']['used']; ?> taken<?php echo $p['bal']['pending'] ? ' · ' . $p['bal']['pending'] . ' other pending' : ''; ?></span>
                </div>
                <?php else: ?>
                <div class="lv-bal text-right"><b>No fixed allowance</b><span>not counted against a balance</span></div>
                <?php endif; ?>
                <div class="flex gap-1.5">
                    <button class="ph-mini ok" onclick='openApprove(<?php echo json_encode($json, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP); ?>)'>Approve</button>
                    <button class="ph-mini no" onclick='openReject(<?php echo json_encode($json, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP); ?>)'>Reject</button>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- ── Register ─────────────────────────────────────────────────── -->
    <div class="ph-card overflow-hidden">
        <div class="ph-card-h flex-wrap">
            <div>
                <div class="ph-card-t">Leave register · <?php echo $year; ?></div>
                <div class="ph-card-s"><?php echo count($applications); ?> request<?php echo count($applications) === 1 ? '' : 's'; ?><?php echo ($empFilter || $statusFilter || $typeFilter) ? ' matching the filters' : ''; ?></div>
            </div>
            <form method="GET" class="flex flex-wrap items-center gap-2">
                <input type="hidden" name="tab" value="requests">
                <select name="year" class="field-input" style="width:96px" onchange="this.form.submit()">
                    <?php for ($y = $curYear + 1; $y >= $curYear - 4; $y--): ?><option <?php echo $y === $year ? 'selected' : ''; ?>><?php echo $y; ?></option><?php endfor; ?>
                </select>
                <select name="employee_id" class="field-input" style="width:170px" onchange="this.form.submit()">
                    <option value="">Everyone</option>
                    <?php foreach ($employees as $emp): ?><option value="<?php echo $e($emp['id']); ?>" <?php echo $empFilter === $emp['id'] ? 'selected' : ''; ?>><?php echo $e($emp['full_name']); ?></option><?php endforeach; ?>
                </select>
                <select name="type_id" class="field-input" style="width:160px" onchange="this.form.submit()">
                    <option value="">All leave types</option>
                    <?php foreach ($leaveTypes as $t): ?><option value="<?php echo $e($t['id']); ?>" <?php echo $typeFilter === $t['id'] ? 'selected' : ''; ?>><?php echo $e($t['name']); ?></option><?php endforeach; ?>
                </select>
                <select name="status" class="field-input" style="width:130px" onchange="this.form.submit()">
                    <option value="">Any status</option>
                    <?php foreach (LEAVE_STATUSES as $s): ?><option <?php echo $statusFilter === $s ? 'selected' : ''; ?>><?php echo $s; ?></option><?php endforeach; ?>
                </select>
                <?php if ($empFilter || $statusFilter || $typeFilter): ?><a href="<?php echo $e($tabUrl('requests', ['year' => $year])); ?>" class="ph-mini">Clear</a><?php endif; ?>
            </form>
        </div>
        <?php if (!$applications): ?>
        <div class="ph-empty"><b>No leave on record</b><?php echo ($empFilter || $statusFilter || $typeFilter) ? 'Nothing matches the filters.' : 'Requests for ' . $year . ' appear here.'; ?></div>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="ph-table">
                <thead><tr><th>Employee</th><th>Leave</th><th>Dates</th><th class="num">Days</th><th>Status</th><th>Decided</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($applications as $a):
                    $mine = $a['employee_id'] === $myEmp;
                    $detail = ['name' => $a['full_name'], 'type' => $a['lt_name'], 'range' => $fmtRange($a['start_date'], $a['end_date']), 'days' => (int)$a['days_requested'],
                               'status' => $a['status'], 'reason' => (string)$a['reason'], 'notes' => (string)$a['review_notes'], 'by' => (string)$a['reviewed_by'],
                               'at' => $a['reviewed_at'] ? date('j M Y, H:i', strtotime($a['reviewed_at'])) : '', 'applied' => date('j M Y, H:i', strtotime($a['applied_at'])),
                               'relief' => (string)$a['relief_name'], 'contact' => (string)($a['contact_while_away'] ?? ''), 'paid' => (int)$a['is_paid'] === 1];
                ?>
                <tr>
                    <td class="ph-who"><b><?php echo $e($a['full_name']); ?></b><span><?php echo $e(trim(($a['staff_no'] ?? '') . ' · ' . ($a['department'] ?? ''), ' ·')); ?></span></td>
                    <td><span class="ph-chip" style="<?php echo leaveChipStyle($a['lt_color']); ?>"><?php echo $e($a['lt_name']); ?></span></td>
                    <td style="white-space:nowrap"><?php echo $e($fmtRange($a['start_date'], $a['end_date'])); ?>
                        <?php if ($a['status'] === 'Approved' && $a['start_date'] <= $today && $a['end_date'] >= $today): ?><div style="font-size:11px;color:#15803d;font-weight:600">Away now</div><?php endif; ?></td>
                    <td class="num" style="font-weight:700"><?php echo (int)$a['days_requested']; ?></td>
                    <td><span class="ph-chip <?php echo $statusChip[$a['status']] ?? 'chip-slate'; ?>"><?php echo $e($a['status']); ?></span></td>
                    <td style="color:var(--text-muted);font-size:12px"><?php echo $a['reviewed_by'] ? $e($a['reviewed_by']) . '<div style="font-size:11px;color:var(--text-subtle)">' . $e($a['reviewed_at'] ? date('j M', strtotime($a['reviewed_at'])) : '') . '</div>' : '—'; ?></td>
                    <td class="num">
                        <div class="flex gap-1 justify-end">
                            <button class="ph-mini" onclick='openDetail(<?php echo json_encode($detail, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP); ?>)'>View</button>
                            <?php if ($a['status'] === 'Pending' && $canApprove): ?>
                            <button class="ph-mini ok" onclick='openApprove(<?php echo json_encode(['id' => $a['id'], 'name' => $a['full_name'], 'type' => $a['lt_name'], 'range' => $fmtRange($a['start_date'], $a['end_date']), 'days' => (int)$a['days_requested'], 'left' => null, 'after' => null, 'paid' => (int)$a['is_paid'] === 1, 'clash' => null], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP); ?>)'>Approve</button>
                            <?php endif; ?>
                            <?php if (in_array($a['status'], ['Pending', 'Approved'], true) && ($canApprove || $mine) && $a['end_date'] >= $today): ?>
                            <form method="POST" action="actions/leave_actions.php" data-confirm="<?php echo $a['status'] === 'Approved' ? 'The days go back to the balance.' : 'The request is withdrawn.'; ?>" data-confirm-title="Cancel <?php echo $e($a['full_name']); ?>'s <?php echo $e($a['lt_name']); ?>?" data-confirm-ok="Yes, cancel">
                                <input type="hidden" name="action" value="cancel_leave">
                                <input type="hidden" name="application_id" value="<?php echo $e($a['id']); ?>">
                                <input type="hidden" name="_redirect" value="<?php echo $e($tabUrl('requests', ['year' => $year])); ?>">
                                <button class="ph-mini no">Cancel</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>

<?php elseif ($tab === 'calendar'):
    [$cy, $cm] = array_map('intval', explode('-', $calYm));
    $prevYm = date('Y-m', strtotime($calStart . ' -1 month'));
    $nextYm = date('Y-m', strtotime($calStart . ' +1 month'));
    $monthHols = array_filter($calHols, fn($d) => substr($d, 0, 7) === $calYm, ARRAY_FILTER_USE_KEY);
?>
    <div class="grid grid-cols-1 xl:grid-cols-3 gap-5">
        <div class="ph-card overflow-hidden">
            <div class="ph-card-h"><div><div class="ph-card-t">Away today</div><div class="ph-card-s"><?php echo $e(date('l j F')); ?></div></div></div>
            <div class="p-4 space-y-2">
                <?php $todayList = array_filter($soon, fn($a) => $a['start_date'] <= $today); ?>
                <?php if (!$todayList): ?><p class="text-[12.5px]" style="color:var(--text-muted)">Everyone is in today.</p><?php endif; ?>
                <?php foreach ($todayList as $a): ?>
                <div class="flex items-center justify-between gap-3 py-1.5" style="border-bottom:1px dashed var(--border)">
                    <div><div class="text-[13px] font-semibold" style="color:var(--text)"><?php echo $e($a['full_name']); ?></div>
                        <div class="text-[11px]" style="color:var(--text-subtle)">Back <?php echo $e(date('D j M', strtotime(leaveNextWorkingDay($pdo, $a['end_date'])))); ?><?php echo $a['relief_name'] ? ' · relief ' . $e($a['relief_name']) : ''; ?></div></div>
                    <span class="ph-chip" style="<?php echo leaveChipStyle($a['lt_color']); ?>"><?php echo $e($a['lt_name']); ?></span>
                </div>
                <?php endforeach; ?>
            </div>
        </div>
        <div class="xl:col-span-2 ph-card overflow-hidden">
            <div class="ph-card-h"><div><div class="ph-card-t">Coming up</div><div class="ph-card-s">Approved leave starting in the next 30 days</div></div></div>
            <?php $later = array_values(array_filter($soon, fn($a) => $a['start_date'] > $today)); ?>
            <?php if (!$later): ?><div class="ph-empty" style="padding:26px">No approved leave starting in the next 30 days.</div><?php else: ?>
            <table class="ph-table">
                <thead><tr><th>Employee</th><th>Leave</th><th>Dates</th><th class="num">Days</th><th>Relief</th></tr></thead>
                <tbody>
                <?php foreach ($later as $a): ?>
                <tr>
                    <td><b style="font-weight:600"><?php echo $e($a['full_name']); ?></b></td>
                    <td><span class="ph-chip" style="<?php echo leaveChipStyle($a['lt_color']); ?>"><?php echo $e($a['lt_name']); ?></span></td>
                    <td><?php echo $e($fmtRange($a['start_date'], $a['end_date'])); ?> <span style="font-size:11px;color:var(--text-subtle)">· in <?php echo (int)round((strtotime($a['start_date']) - strtotime($today)) / 86400); ?> days</span></td>
                    <td class="num"><?php echo (int)$a['days_requested']; ?></td>
                    <td style="color:var(--text-muted)"><?php echo $e($a['relief_name'] ?: '—'); ?></td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <?php endif; ?>
        </div>
    </div>

    <div class="ph-card overflow-hidden">
        <div class="ph-card-h flex-wrap">
            <div>
                <div class="ph-card-t"><?php echo $e(date('F Y', strtotime($calStart))); ?></div>
                <div class="ph-card-s">Solid bars are approved; faded ones are waiting for approval. Shaded columns are weekends; striped are public holidays.</div>
            </div>
            <div class="flex items-center gap-1.5">
                <a class="ph-mini" href="<?php echo $e($tabUrl('calendar', ['month' => $prevYm])); ?>">← <?php echo $e(date('M', strtotime($prevYm . '-01'))); ?></a>
                <a class="ph-mini" href="<?php echo $e($tabUrl('calendar')); ?>">This month</a>
                <a class="ph-mini" href="<?php echo $e($tabUrl('calendar', ['month' => $nextYm])); ?>"><?php echo $e(date('M', strtotime($nextYm . '-01'))); ?> →</a>
            </div>
        </div>
        <?php if (!$calRows): ?>
        <div class="ph-empty"><b>No leave this month</b>Approved and pending leave shows here day by day.</div>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="lv-cal">
                <thead><tr>
                    <th style="text-align:left;padding-left:12px;left:0;z-index:2">Employee</th>
                    <?php for ($d = 1; $d <= $calDays; $d++): $ds = sprintf('%s-%02d', $calYm, $d); $dow = (int)date('N', strtotime($ds)); ?>
                    <th class="<?php echo $dow >= 6 ? 'we' : ''; ?> <?php echo isset($calHols[$ds]) ? 'hol' : ''; ?> <?php echo $ds === $today ? 'today' : ''; ?>" title="<?php echo $e($calHols[$ds] ?? ''); ?>"><?php echo $d; ?><small><?php echo substr(date('D', strtotime($ds)), 0, 2); ?></small></th>
                    <?php endfor; ?>
                </tr></thead>
                <tbody>
                <?php foreach ($calRows as $row): ?>
                <tr>
                    <td class="who"><?php echo $e($row['name']); ?></td>
                    <?php for ($d = 1; $d <= $calDays; $d++):
                        $ds = sprintf('%s-%02d', $calYm, $d); $dow = (int)date('N', strtotime($ds));
                        $hit = null;
                        foreach ($row['apps'] as $a) if ($a['start_date'] <= $ds && $a['end_date'] >= $ds) { $hit = $a; break; }
                        $working = $dow < 6 && !isset($calHols[$ds]);
                    ?>
                    <td class="<?php echo $dow >= 6 ? 'we' : ''; ?> <?php echo isset($calHols[$ds]) ? 'hol' : ''; ?> <?php echo $ds === $today ? 'today' : ''; ?>">
                        <?php if ($hit && $working): ?><span class="on <?php echo $hit['status'] === 'Pending' ? 'pend' : ''; ?>" style="background-color:<?php echo $e((LEAVE_COLORS[$hit['lt_color']] ?? LEAVE_COLORS['slate'])[2]); ?>" title="<?php echo $e($hit['lt_name'] . ' · ' . $hit['status']); ?>"></span><?php endif; ?>
                    </td>
                    <?php endfor; ?>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
        <?php if ($monthHols): ?>
        <div class="px-5 py-3 text-[12px] flex flex-wrap gap-x-5 gap-y-1" style="border-top:1px solid var(--border);color:var(--text-muted)">
            <b style="color:var(--text)">Public holidays:</b>
            <?php foreach ($monthHols as $d => $n): ?><span><?php echo $e(date('D j', strtotime($d))); ?> — <?php echo $e($n); ?></span><?php endforeach; ?>
        </div>
        <?php endif; ?>
    </div>

<?php elseif ($tab === 'balances'): ?>
    <div class="ph-card overflow-hidden">
        <div class="ph-card-h flex-wrap">
            <div>
                <div class="ph-card-t">Leave balances · <?php echo $year; ?></div>
                <div class="ph-card-s">Days left of each person's entitlement. Leave that carries forward starts the year with what was left of the last.<?php echo $canApprove ? ' Click a figure to change the entitlement.' : ''; ?></div>
            </div>
            <form method="GET" class="flex items-center gap-2">
                <input type="hidden" name="tab" value="balances">
                <select name="year" class="field-input" style="width:96px" onchange="this.form.submit()">
                    <?php for ($y = $curYear + 1; $y >= $curYear - 4; $y--): ?><option <?php echo $y === $year ? 'selected' : ''; ?>><?php echo $y; ?></option><?php endfor; ?>
                </select>
            </form>
        </div>
        <?php if (!$employees || !$balTypes): ?>
        <div class="ph-empty"><b>Nothing to show</b>Balances appear for active staff and leave types with a yearly entitlement.</div>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="ph-table">
                <thead><tr><th>Employee</th><?php foreach ($balTypes as $t): ?><th class="num" style="min-width:120px"><span class="ph-chip" style="<?php echo leaveChipStyle($t['color']); ?>"><?php echo $e($t['name']); ?></span></th><?php endforeach; ?></tr></thead>
                <tbody>
                <?php foreach ($employees as $emp): ?>
                <tr>
                    <td class="ph-who"><b><?php echo $e($emp['full_name']); ?></b><span><?php echo $e(trim(($emp['staff_no'] ?? '') . ' · ' . ($emp['department'] ?? ''), ' ·')); ?></span></td>
                    <?php foreach ($balTypes as $t):
                        $b = $balances[$emp['id']][$t['id']] ?? ['entitlement' => 0, 'used' => 0];
                        $ent = (int)$b['entitlement']; $used = (int)$b['used']; $pend = $pendByEmpType[$emp['id']][$t['id']] ?? 0;
                        $left = $ent - $used;
                        $pct = $ent > 0 ? max(0, min(100, round($left / $ent * 100))) : 0;
                    ?>
                    <td class="num">
                        <<?php echo $canApprove ? 'button type="button"' : 'div'; ?> class="text-right w-full" style="background:none;border:0;padding:0;cursor:<?php echo $canApprove ? 'pointer' : 'default'; ?>"
                            <?php if ($canApprove): ?>onclick='openAdjust(<?php echo json_encode(["emp" => $emp["id"], "name" => $emp["full_name"], "type" => $t["id"], "typeName" => $t["name"], "ent" => $ent, "used" => $used], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP); ?>)' title="Change entitlement"<?php endif; ?>>
                            <b style="font-size:13px;color:<?php echo $left < 0 ? '#b91c1c' : 'var(--text)'; ?>"><?php echo $left; ?></b> <span style="font-size:11px;color:var(--text-subtle)">/ <?php echo $ent; ?></span>
                            <div class="ph-bar" style="margin:4px 0 0 auto;width:90px"><i style="width:<?php echo $pct; ?>%"></i></div>
                            <?php if ($pend): ?><div style="font-size:10.5px;color:#b45309"><?php echo $pend; ?> pending</div><?php endif; ?>
                        </<?php echo $canApprove ? 'button' : 'div'; ?>>
                    </td>
                    <?php endforeach; ?>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>

<?php elseif ($tab === 'types' && $canApprove):
    $holYear = (int)($_GET['hyear'] ?? $curYear) ?: $curYear;
    $holidays = leavePublicHolidays($pdo, $holYear);
?>
    <div class="grid grid-cols-1 xl:grid-cols-3 gap-5">
        <div class="xl:col-span-2 ph-card overflow-hidden">
            <div class="ph-card-h">
                <div><div class="ph-card-t">Leave types</div><div class="ph-card-s">Entitlements, pay and approval for each kind of leave.</div></div>
                <button class="btn-primary" onclick="openType()">Add leave type</button>
            </div>
            <table class="ph-table">
                <thead><tr><th>Leave type</th><th class="num">Days a year</th><th>Pay</th><th>Rules</th><th class="num">Requests</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($leaveTypes as $t): ?>
                <tr>
                    <td><span class="ph-chip" style="<?php echo leaveChipStyle($t['color']); ?>"><?php echo $e($t['name']); ?></span>
                        <?php if (!empty($t['description'])): ?><div style="font-size:11px;color:var(--text-subtle);margin-top:3px;max-width:320px"><?php echo $e($t['description']); ?></div><?php endif; ?></td>
                    <td class="num" style="font-weight:700"><?php echo (int)$t['days_per_year'] > 0 ? (int)$t['days_per_year'] : '<span style="color:var(--text-subtle);font-weight:400">No limit</span>'; ?></td>
                    <td><?php echo (int)($t['is_paid'] ?? 1) ? '<span class="ph-chip chip-green">Paid</span>' : '<span class="ph-chip chip-red">Unpaid</span>'; ?></td>
                    <td style="font-size:12px;color:var(--text-muted)"><?php echo $e(implode(' · ', array_filter([(int)$t['requires_approval'] ? 'Needs approval' : 'Approved automatically', (int)$t['carry_forward'] ? 'Carries forward' : '']))); ?></td>
                    <td class="num"><?php echo (int)$t['uses']; ?></td>
                    <td class="num">
                        <div class="flex gap-1 justify-end">
                            <button class="ph-mini" onclick='openType(<?php echo json_encode($t, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP); ?>)'>Edit</button>
                            <?php if (!(int)$t['uses']): ?>
                            <form method="POST" action="actions/leave_actions.php" data-confirm="It has no requests, so nothing else changes." data-confirm-title="Delete <?php echo $e($t['name']); ?>?" data-confirm-ok="Delete">
                                <input type="hidden" name="action" value="delete_leave_type">
                                <input type="hidden" name="type_id" value="<?php echo $e($t['id']); ?>">
                                <input type="hidden" name="_redirect" value="leave.php?tab=types">
                                <button class="ph-mini no">Delete</button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </td>
                </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="ph-card overflow-hidden">
            <div class="ph-card-h">
                <div><div class="ph-card-t">Public holidays · <?php echo $holYear; ?></div><div class="ph-card-s">Not counted as leave days</div></div>
                <div class="flex gap-1">
                    <a class="ph-mini" href="leave.php?tab=types&hyear=<?php echo $holYear - 1; ?>">←</a>
                    <a class="ph-mini" href="leave.php?tab=types&hyear=<?php echo $holYear + 1; ?>">→</a>
                </div>
            </div>
            <div class="p-4 space-y-1.5">
                <?php foreach ($holidays as $d => $n): ?>
                <div class="flex justify-between text-[12.5px] py-1" style="border-bottom:1px dashed var(--border)">
                    <span style="color:var(--text)"><?php echo $e($n); ?></span>
                    <span style="color:var(--text-muted)"><?php echo $e(date('D j M', strtotime($d))); ?></span>
                </div>
                <?php endforeach; ?>
            </div>
            <form method="POST" action="actions/leave_actions.php" class="p-4 space-y-2" style="border-top:1px solid var(--border)">
                <input type="hidden" name="action" value="save_holidays">
                <input type="hidden" name="_redirect" value="leave.php?tab=types&hyear=<?php echo $holYear; ?>">
                <label class="ph-label">Other holidays — the Idd holidays and any day declared, one a line</label>
                <textarea name="holidays" rows="4" class="field-input" style="font-family:var(--font-mono);font-size:12px" placeholder="2026-03-20 Idd-ul-Fitr"><?php echo $e(getSetting($pdo, 'leave_extra_holidays', '')); ?></textarea>
                <button class="btn-ghost w-full">Save holidays</button>
            </form>
        </div>
    </div>
<?php endif; ?>
</div>

<!-- ── Apply / record leave ─────────────────────────────────────────── -->
<?php if ($canApprove || $myEmp): ?>
<div id="applyLeaveModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:580px">
        <h3><?php echo $canApprove ? 'Record leave' : 'Apply for leave'; ?></h3>
        <p>Days are counted Monday to Friday, leaving out public holidays.<?php echo $canApprove ? ' Leave that needs approval waits in the queue.' : ' Your request goes to HR for approval.'; ?></p>
        <form method="POST" action="actions/leave_actions.php" class="space-y-4" oninput="lvCalc()" onchange="lvCalc()">
            <input type="hidden" name="action" value="apply_leave">
            <input type="hidden" name="_redirect" value="<?php echo $e($tabUrl('requests', ['year' => $year])); ?>">
            <div class="ph-grid2">
                <div>
                    <label class="ph-label">Employee</label>
                    <?php if ($canApprove): ?>
                    <select name="employee_id" id="lv_emp" class="field-input" required>
                        <option value="">Choose…</option>
                        <?php foreach ($employees as $emp): ?><option value="<?php echo $e($emp['id']); ?>" <?php echo $emp['id'] === $myEmp ? 'data-me="1"' : ''; ?>><?php echo $e($emp['full_name']); ?></option><?php endforeach; ?>
                    </select>
                    <?php else: ?>
                    <input type="hidden" name="employee_id" id="lv_emp" value="<?php echo $e($myEmp); ?>">
                    <div class="field-input" style="display:flex;align-items:center;background:var(--surface-sunk)"><?php echo $e($empName[$myEmp] ?? 'You'); ?></div>
                    <?php endif; ?>
                </div>
                <div>
                    <label class="ph-label">Type of leave</label>
                    <select name="leave_type_id" id="lv_type" class="field-input" required>
                        <option value="">Choose…</option>
                        <?php foreach ($leaveTypes as $t): ?>
                        <option value="<?php echo $e($t['id']); ?>" data-days="<?php echo (int)$t['days_per_year']; ?>" data-paid="<?php echo (int)($t['is_paid'] ?? 1); ?>" data-approval="<?php echo (int)$t['requires_approval']; ?>"><?php echo $e($t['name']); ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            <div class="ph-grid2">
                <div><label class="ph-label">First day</label><input type="date" name="start_date" id="lv_from" class="field-input" required value="<?php echo $e(date('Y-m-d', strtotime('+1 weekday'))); ?>"></div>
                <div><label class="ph-label">Last day</label><input type="date" name="end_date" id="lv_to" class="field-input" required value="<?php echo $e(date('Y-m-d', strtotime('+1 weekday'))); ?>"></div>
            </div>
            <div class="lv-sum">
                <div><small>Working days</small><b id="lv_days">—</b></div>
                <div><small>Free to book</small><b id="lv_free">—</b></div>
                <div><small>Back at work</small><b id="lv_back" style="font-size:13.5px">—</b></div>
            </div>
            <div id="lv_warn" class="text-[12px] font-semibold" style="color:#b91c1c;display:none"></div>
            <div class="ph-grid2">
                <div>
                    <label class="ph-label">Relief while away (optional)</label>
                    <select name="relief_employee_id" class="field-input"><option value="">No one named</option><?php foreach ($employees as $emp): ?><option value="<?php echo $e($emp['id']); ?>"><?php echo $e($emp['full_name']); ?></option><?php endforeach; ?></select>
                </div>
                <div><label class="ph-label">Contact while away (optional)</label><input name="contact_while_away" class="field-input" maxlength="120" placeholder="Phone or email"></div>
            </div>
            <div><label class="ph-label">Reason</label><textarea name="reason" rows="2" class="field-input" placeholder="A short note for the approver"></textarea></div>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('applyLeaveModal')">Cancel</button>
                <button class="btn-primary" id="lv_submit"><?php echo $canApprove ? 'Save leave' : 'Send request'; ?></button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if ($canApprove): ?>
<!-- ── Approve ──────────────────────────────────────────────────────── -->
<div id="approveLeaveModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:480px">
        <h3 id="ap_title">Approve leave</h3>
        <p id="ap_sub">The days come off the balance once approved.</p>
        <form method="POST" action="actions/leave_actions.php" class="space-y-4">
            <input type="hidden" name="action" value="approve_leave">
            <input type="hidden" name="_redirect" value="<?php echo $e($tabUrl('requests', ['year' => $year])); ?>">
            <input type="hidden" name="application_id" id="ap_id">
            <div class="lv-sum">
                <div><small>Days</small><b id="ap_days">—</b></div>
                <div><small>Left now</small><b id="ap_left">—</b></div>
                <div><small>Left after</small><b id="ap_after">—</b></div>
            </div>
            <div id="ap_warn" class="text-[12px] font-semibold" style="color:#b91c1c;display:none"></div>
            <div><label class="ph-label">Note to the employee (optional)</label><textarea name="review_notes" rows="2" class="field-input" placeholder="e.g. Please hand over the Westlands inspections to Brian"></textarea></div>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('approveLeaveModal')">Cancel</button>
                <button class="btn-primary">Approve leave</button>
            </div>
        </form>
    </div>
</div>

<!-- ── Reject ───────────────────────────────────────────────────────── -->
<div id="rejectLeaveModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:460px">
        <h3 id="rj_title">Reject request</h3>
        <p id="rj_sub">The employee sees the reason you give.</p>
        <form method="POST" action="actions/leave_actions.php" class="space-y-4">
            <input type="hidden" name="action" value="reject_leave">
            <input type="hidden" name="_redirect" value="<?php echo $e($tabUrl('requests', ['year' => $year])); ?>">
            <input type="hidden" name="application_id" id="rj_id">
            <div><label class="ph-label">Reason</label><textarea name="review_notes" rows="3" class="field-input" required placeholder="e.g. Month-end rent collection — please choose dates after the 10th"></textarea></div>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('rejectLeaveModal')">Cancel</button>
                <button class="btn-danger">Reject request</button>
            </div>
        </form>
    </div>
</div>

<!-- ── Entitlement ──────────────────────────────────────────────────── -->
<div id="adjustModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:420px">
        <h3 id="adj_title">Change entitlement</h3>
        <p id="adj_sub">The number of days allowed this year. Days already taken are kept.</p>
        <form method="POST" action="actions/leave_actions.php" class="space-y-4">
            <input type="hidden" name="action" value="adjust_balance">
            <input type="hidden" name="_redirect" value="<?php echo $e($tabUrl('balances', ['year' => $year])); ?>">
            <input type="hidden" name="employee_id" id="adj_emp">
            <input type="hidden" name="leave_type_id" id="adj_type">
            <input type="hidden" name="year" value="<?php echo $year; ?>">
            <div class="ph-grid2">
                <div><label class="ph-label">Entitlement (days)</label><input type="number" name="entitlement" id="adj_ent" min="0" max="366" class="field-input" required></div>
                <div><label class="ph-label">Taken so far</label><div class="field-input" style="display:flex;align-items:center;background:var(--surface-sunk)" id="adj_used"></div></div>
            </div>
            <div><label class="ph-label">Why (kept in the audit log)</label><input name="note" class="field-input" maxlength="200" placeholder="e.g. Joined in July — pro-rated"></div>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('adjustModal')">Cancel</button>
                <button class="btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

<!-- ── Leave type ───────────────────────────────────────────────────── -->
<div id="leaveTypeModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:540px">
        <h3 id="lt_title">Add leave type</h3>
        <p>A new entitlement applies to balances not yet started; change existing ones on the Balances tab.</p>
        <form method="POST" action="actions/leave_actions.php" class="space-y-4">
            <input type="hidden" name="action" value="save_leave_type">
            <input type="hidden" name="_redirect" value="leave.php?tab=types">
            <input type="hidden" name="type_id" id="lt_id">
            <div class="ph-grid2">
                <div><label class="ph-label">Name</label><input name="name" id="lt_name" class="field-input" required maxlength="100" placeholder="e.g. Annual Leave"></div>
                <div><label class="ph-label">Days a year (0 = no limit)</label><input type="number" name="days_per_year" id="lt_days" min="0" max="366" class="field-input" value="21"></div>
            </div>
            <div class="ph-grid2">
                <div>
                    <label class="ph-label">Colour</label>
                    <select name="color" id="lt_color" class="field-input"><?php foreach (array_keys(LEAVE_COLORS) as $c): ?><option value="<?php echo $c; ?>"><?php echo ucfirst($c); ?></option><?php endforeach; ?></select>
                </div>
                <div><label class="ph-label">Order in lists</label><input type="number" name="sort_order" id="lt_sort" class="field-input" value="0"></div>
            </div>
            <div><label class="ph-label">Description</label><input name="description" id="lt_desc" class="field-input" maxlength="255" placeholder="e.g. At least 21 working days a year (Employment Act s.28)"></div>
            <div class="flex flex-wrap gap-x-6 gap-y-2 text-[12.5px]" style="color:var(--text)">
                <label class="flex items-center gap-2"><input type="checkbox" name="is_paid" id="lt_paid" value="1" checked> Paid leave</label>
                <label class="flex items-center gap-2"><input type="checkbox" name="requires_approval" id="lt_appr" value="1" checked> Needs approval</label>
                <label class="flex items-center gap-2"><input type="checkbox" name="carry_forward" id="lt_carry" value="1"> Unused days carry forward</label>
            </div>
            <p class="text-[11.5px]" style="color:var(--text-subtle)">Unpaid leave is deducted from basic pay when the payroll is generated.</p>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('leaveTypeModal')">Cancel</button>
                <button class="btn-primary">Save leave type</button>
            </div>
        </form>
    </div>
</div>
<?php endif; ?>

<!-- ── Details ──────────────────────────────────────────────────────── -->
<div id="detailModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:480px">
        <h3 id="dt_title">Leave request</h3>
        <p id="dt_sub"></p>
        <div>
            <dl class="ph-dlist" id="dt_list" style="border:1px solid var(--border);border-radius:12px;overflow:hidden"></dl>
            <div class="flex justify-end mt-4"><button type="button" class="btn-ghost" onclick="closeModal('detailModal')">Close</button></div>
        </div>
    </div>
</div>

<script>
(function () {
    var FREE = <?php echo json_encode($freeJson, JSON_HEX_TAG); ?>;
    var HOLS = <?php echo json_encode(array_flip($holJson)); ?>;
    var THIS_YEAR = <?php echo $curYear; ?>;
    function $(id) { return document.getElementById(id); }
    function iso(d) { return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0'); }
    function isWork(d) { var w = d.getDay(); return w !== 0 && w !== 6 && !(iso(d) in HOLS); }
    function parse(s) { var p = String(s || '').split('-'); return p.length === 3 ? new Date(+p[0], +p[1] - 1, +p[2]) : null; }

    window.openApply = function () {
        var emp = $('lv_emp');
        if (emp && emp.tagName === 'SELECT' && !emp.value) { var me = emp.querySelector('[data-me]'); if (me) emp.value = me.value; }
        lvCalc();
        openModal('applyLeaveModal');
    };
    window.lvCalc = function () {
        var a = parse($('lv_from').value), b = parse($('lv_to').value), warn = $('lv_warn'), msgs = [];
        if ($('lv_to').value < $('lv_from').value) { $('lv_to').value = $('lv_from').value; b = a; }
        var n = 0, back = null;
        if (a && b) {
            for (var d = new Date(a); d <= b; d.setDate(d.getDate() + 1)) if (isWork(d)) n++;
            back = new Date(b); do { back.setDate(back.getDate() + 1); } while (!isWork(back));
        }
        $('lv_days').textContent = a && b ? n : '—';
        $('lv_back').textContent = back ? back.toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' }) : '—';
        var t = $('lv_type'), opt = t.options[t.selectedIndex], empId = $('lv_emp').value, free = null;
        if (opt && opt.value) {
            if (+opt.getAttribute('data-days') === 0) $('lv_free').textContent = 'No limit';
            else if (a && a.getFullYear() !== THIS_YEAR) $('lv_free').textContent = 'Checked on saving';
            else if (empId && FREE[empId] && opt.value in FREE[empId]) { free = FREE[empId][opt.value]; $('lv_free').textContent = free + ' day' + (free === 1 ? '' : 's'); }
            else $('lv_free').textContent = '—';
            if (opt.getAttribute('data-paid') === '0') msgs.push('Unpaid leave: these days come off basic pay.');
        } else $('lv_free').textContent = '—';
        if (a && b && n === 0) msgs.push('Those dates are all weekends or public holidays.');
        if (free !== null && n > free) msgs.push('That is more than the ' + free + ' day' + (free === 1 ? '' : 's') + ' free to book.');
        if (a && b && a.getFullYear() !== b.getFullYear()) msgs.push('Leave crossing into a new year is recorded as two requests.');
        warn.style.display = msgs.length ? '' : 'none';
        warn.style.color = msgs.length === 1 && msgs[0].indexOf('Unpaid') === 0 ? '#b45309' : '#b91c1c';
        warn.textContent = msgs.join(' ');
    };
    window.openApprove = function (r) {
        $('ap_id').value = r.id;
        $('ap_title').textContent = 'Approve ' + r.type.toLowerCase() + ' — ' + r.name;
        $('ap_sub').textContent = r.range + (r.paid ? '' : ' · unpaid: comes off basic pay') + (r.clash ? ' · overlaps ' + r.clash : '');
        $('ap_days').textContent = r.days;
        $('ap_left').textContent = r.left === null ? '—' : r.left;
        $('ap_after').textContent = r.after === null ? '—' : r.after;
        $('ap_after').style.color = r.after !== null && r.after < 0 ? '#b91c1c' : '';
        var w = $('ap_warn');
        w.style.display = r.after !== null && r.after < 0 ? '' : 'none';
        w.textContent = 'Not enough days left — approving will be refused. Raise the entitlement on the Balances tab first, or reject.';
        openModal('approveLeaveModal');
    };
    window.openReject = function (r) {
        $('rj_id').value = r.id;
        $('rj_title').textContent = 'Reject ' + r.name + "'s request";
        $('rj_sub').textContent = r.type + ' · ' + r.range + ' · ' + r.days + ' day' + (r.days === 1 ? '' : 's') + '. The employee sees the reason you give.';
        openModal('rejectLeaveModal');
    };
    window.openAdjust = function (r) {
        $('adj_emp').value = r.emp; $('adj_type').value = r.type; $('adj_ent').value = r.ent;
        $('adj_used').textContent = r.used + ' day' + (r.used === 1 ? '' : 's');
        $('adj_title').textContent = r.typeName + ' — ' + r.name;
        openModal('adjustModal');
    };
    window.openType = function (t) {
        t = t || {};
        $('lt_title').textContent = t.id ? 'Edit ' + t.name : 'Add leave type';
        $('lt_id').value = t.id || ''; $('lt_name').value = t.name || ''; $('lt_days').value = t.days_per_year !== undefined ? t.days_per_year : 21;
        $('lt_color').value = t.color || 'green'; $('lt_sort').value = t.sort_order || 0; $('lt_desc').value = t.description || '';
        $('lt_paid').checked = t.is_paid === undefined || String(t.is_paid) === '1';
        $('lt_appr').checked = t.requires_approval === undefined || String(t.requires_approval) === '1';
        $('lt_carry').checked = String(t.carry_forward) === '1';
        openModal('leaveTypeModal');
    };
    window.openDetail = function (r) {
        $('dt_title').textContent = r.type + ' — ' + r.name;
        $('dt_sub').textContent = r.range + ' · ' + r.days + ' working day' + (r.days === 1 ? '' : 's') + ' · ' + r.status;
        var rows = [['Asked for', r.applied], ['Pay', r.paid ? 'Paid leave' : 'Unpaid — comes off basic pay'], ['Relief', r.relief || '—'], ['Contact while away', r.contact || '—'],
                    ['Reason', r.reason || '—'], ['Decided by', r.by ? r.by + (r.at ? ' · ' + r.at : '') : '—'], ['Note from approver', r.notes || '—']];
        var dl = $('dt_list'); dl.innerHTML = ''; dl.style.gridTemplateColumns = '1fr';
        rows.forEach(function (x) {
            var div = document.createElement('div'), dt = document.createElement('dt'), dd = document.createElement('dd');
            dt.textContent = x[0]; dd.textContent = x[1]; dd.style.whiteSpace = 'pre-wrap';
            div.appendChild(dt); div.appendChild(dd); dl.appendChild(div);
        });
        openModal('detailModal');
    };
})();
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
