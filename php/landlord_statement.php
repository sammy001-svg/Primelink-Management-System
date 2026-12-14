<?php
/**
 * Landlord Statement
 * Primelink Management System
 *
 * Two views of the landlord's account with us:
 *
 *   ?view=monthly (default)  the monthly statement: a line per house with
 *                            balances, charges and payments, then the
 *                            remittance down to the balance carried forward.
 *                            &month=YYYY-MM   &format=pdf | xlsx to download
 *   ?view=ledger             the account history over a period, as a
 *                            running ledger.   &period=…   &print=1
 *
 * Who sees what:
 *   landlord               their own statement (optionally one of their properties)
 *   admin / staff          ?landlord_id=…  or  ?property_id=…
 */

require_once __DIR__ . '/includes/auth.php';
requireLogin();
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/landlord_schedule.php';

$role       = $_SESSION['role'] ?? '';
$isStaff    = in_array($role, ['admin', 'staff'], true);
$propertyId = trim((string)($_GET['property_id'] ?? '')) ?: null;

// ── Who may see which statement ──────────────────────────────────────
if ($role === 'landlord') {
    $landlordId = getLandlordId($pdo);
    if (!$landlordId) { header('Location: dashboard.php'); exit(); }
} elseif ($isStaff) {
    $landlordId = trim((string)($_GET['landlord_id'] ?? '')) ?: null;
    if ($role === 'staff') {
        require_once __DIR__ . '/includes/permissions.php';
        requirePermission($pdo, $landlordId ? 'landlords' : 'properties', 'view');
    }
} else {
    header('Location: dashboard.php');
    exit();
}

// A property must exist, and a landlord may only open their own
if ($propertyId) {
    $ps = $pdo->prepare("SELECT id, landlord_id FROM properties WHERE id = ?");
    $ps->execute([$propertyId]);
    $prop = $ps->fetch();
    if (!$prop || ($role === 'landlord' && $prop['landlord_id'] !== $landlordId)) {
        $propertyId = null;
    } elseif ($isStaff && !$landlordId) {
        $landlordId = $prop['landlord_id'] ?: null;
    }
}

if (!$landlordId && !$propertyId) {
    header('Location: ' . ($isStaff ? 'landlords.php' : 'dashboard.php'));
    exit();
}

// The monthly statement settles with a landlord; a property nobody owns
// only has an account history.
$view = ($_GET['view'] ?? 'monthly') === 'ledger' || !$landlordId ? 'ledger' : 'monthly';

$base = array_filter([
    'landlord_id' => $isStaff ? $landlordId : null,
    'property_id' => $propertyId,
], fn($v) => $v !== null && $v !== '');
$url = fn(array $extra = []) => 'landlord_statement.php?' . http_build_query(array_filter($base + $extra, fn($v) => $v !== null && $v !== ''));

// =========================================================
//  MONTHLY STATEMENT — data, and the downloads
// =========================================================
$st = null;
if ($view === 'monthly') {
    $ym = scheduleMonth($_GET['month'] ?? '');

    $preparedBy = '';
    if ($isStaff) {
        $me = getCurrentUser($pdo);
        $preparedBy = stmtOneLine($me['full_name'] ?? '');
    }

    $st = landlordMonthlyStatement($pdo, (string)$landlordId, $propertyId, $ym, $preparedBy);
    if (!$st) die('Statement not found.');

    $format = (string)($_GET['format'] ?? '');
    if ($format === 'xlsx') { exportLandlordScheduleXlsx($st); exit(); }
    if ($format === 'pdf')  { exportLandlordSchedulePdf($st);  exit(); }
}

// =========================================================
//  ACCOUNT HISTORY — data, and the print copy
// =========================================================
$doc = null;
if ($view === 'ledger') {
    $period = (string)($_GET['period'] ?? 'this_year');
    if (!array_key_exists($period, statementPeriodOptions())) $period = 'this_year';
    $customFrom = (string)($_GET['from'] ?? '');
    $customTo   = (string)($_GET['to'] ?? '');
    [$dateFrom, $dateTo, $periodLabel] = statementPeriod($period, $customFrom, $customTo);

    $doc = landlordStatementDoc($pdo, $landlordId, $propertyId, $dateFrom, $dateTo);
    if (!$doc) die('Statement not found.');

    $ledgerQuery = [
        'view'   => 'ledger',
        'period' => $period,
        'from'   => $period === 'custom' ? $customFrom : null,
        'to'     => $period === 'custom' ? $customTo : null,
    ];

    if (($_GET['print'] ?? '') === '1') {
        renderStatementPage($doc, $url($ledgerQuery));
        exit();
    }
}

// =========================================================
//  THE PAGE
// =========================================================
$landlord = null;
if ($landlordId) {
    $ls = $pdo->prepare("SELECT * FROM landlords WHERE id = ?");
    $ls->execute([$landlordId]);
    $landlord = $ls->fetch() ?: null;
}
$property = null;
if ($propertyId) {
    $pr = $pdo->prepare("SELECT * FROM properties WHERE id = ?");
    $pr->execute([$propertyId]);
    $property = $pr->fetch() ?: null;
}

if ($isStaff) {
    $backUrl = $property && !isset($_GET['landlord_id'])
        ? 'property_details.php?id=' . urlencode($property['id']) . '&tab=statement'
        : 'landlord_profile.php?id=' . urlencode((string)$landlordId) . '&tab=statement';
} else {
    $backUrl = 'dashboard.php';
}

// A landlord with several properties can narrow the statement to one
$propertyChoices = [];
if ($landlordId) {
    $pc = $pdo->prepare("SELECT id, title FROM properties WHERE landlord_id = ? ORDER BY title");
    $pc->execute([$landlordId]);
    $propertyChoices = $pc->fetchAll();
}
$propertyPicker = '';
if (count($propertyChoices) > 1) {
    $propertyPicker = '<select name="property_id" class="field-input" style="width:auto;min-width:170px" onchange="this.form.submit()">'
        . '<option value="">All properties</option>';
    foreach ($propertyChoices as $pcRow) {
        $propertyPicker .= '<option value="' . sdEsc($pcRow['id']) . '"' . ($pcRow['id'] === $propertyId ? ' selected' : '') . '>'
                         . sdEsc($pcRow['title']) . '</option>';
    }
    $propertyPicker .= '</select>';
} elseif ($propertyId) {
    $propertyPicker = '<input type="hidden" name="property_id" value="' . sdEsc($propertyId) . '">';
}

$heading   = $property && count($propertyChoices) > 1 ? 'Property Statement' : ($isStaff ? 'Landlord Statement' : 'My Statement');
$subject   = $property ? $property['title'] : ($landlord['full_name'] ?? '');
$pageTitle = $heading;
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/sidebar.php';
?>

<div class="space-y-5 animate-in">

    <div class="flex flex-col md:flex-row justify-between items-start md:items-end gap-4">
        <div>
            <div class="flex items-center gap-3 mb-1">
                <a href="<?php echo htmlspecialchars($backUrl); ?>" class="p-2 bg-slate-100 dark:bg-slate-800 rounded-xl text-slate-500 hover:text-slate-900 transition-all" aria-label="Back">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="m15 18-6-6 6-6"/></svg>
                </a>
                <h1 class="text-3xl font-black text-slate-900 dark:text-white tracking-tight"><?php echo htmlspecialchars($heading); ?></h1>
            </div>
            <p class="text-slate-500 font-medium ml-11 text-sm">
                <?php echo htmlspecialchars($subject); ?> &middot;
                <?php echo htmlspecialchars($view === 'monthly' ? $st['month'] : $periodLabel); ?>
            </p>
        </div>
    </div>

    <!-- Which view -->
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="flex gap-1 p-1 rounded-xl" style="background:var(--surface-hover)">
            <?php if ($landlordId): ?>
            <a href="<?php echo htmlspecialchars($url(['view' => 'monthly'])); ?>"
               class="px-4 py-2 rounded-lg text-xs font-bold transition-all"
               style="<?php echo $view === 'monthly' ? 'background:var(--surface);color:var(--text);box-shadow:var(--shadow-raised)' : 'color:var(--text-muted)'; ?>">
                Monthly statement
            </a>
            <?php endif; ?>
            <a href="<?php echo htmlspecialchars($url(['view' => 'ledger'])); ?>"
               class="px-4 py-2 rounded-lg text-xs font-bold transition-all"
               style="<?php echo $view === 'ledger' ? 'background:var(--surface);color:var(--text);box-shadow:var(--shadow-raised)' : 'color:var(--text-muted)'; ?>">
                Account history
            </a>
        </div>

        <?php if ($view === 'monthly'): ?>
        <form method="GET" action="landlord_statement.php" class="flex flex-wrap items-center gap-2">
            <?php if ($isStaff && $landlordId): ?><input type="hidden" name="landlord_id" value="<?php echo sdEsc($landlordId); ?>"><?php endif; ?>
            <input type="hidden" name="view" value="monthly">
            <?php echo $propertyPicker; ?>
            <select name="month" class="field-input" style="width:auto;min-width:150px" onchange="this.form.submit()" aria-label="Month">
                <?php foreach (scheduleMonthOptions() as $k => $label): ?>
                <option value="<?php echo sdEsc($k); ?>" <?php echo $k === $st['ym'] ? 'selected' : ''; ?>><?php echo sdEsc($label); ?></option>
                <?php endforeach; ?>
            </select>
            <a href="<?php echo htmlspecialchars($url(['view' => 'monthly', 'month' => $st['ym'], 'format' => 'pdf'])); ?>" class="btn-primary">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                Download PDF
            </a>
            <a href="<?php echo htmlspecialchars($url(['view' => 'monthly', 'month' => $st['ym'], 'format' => 'xlsx'])); ?>" class="btn-ghost">
                <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="3" width="18" height="18" rx="2"/><path d="M3 9h18M3 15h18M9 3v18"/></svg>
                Download Excel
            </a>
        </form>
        <?php else: ?>
        <?php echo statementToolbar([
            'action'    => 'landlord_statement.php',
            'hidden'    => array_filter(['landlord_id' => $isStaff ? $landlordId : null, 'view' => 'ledger'], fn($v) => $v !== null && $v !== ''),
            'extra'     => $propertyPicker,
            'period'    => $period,
            'from'      => $customFrom,
            'to'        => $customTo,
            'print_url' => $url($ledgerQuery + ['print' => '1']),
        ]); ?>
        <?php endif; ?>
    </div>

    <?php if ($view === 'monthly'): ?>
    <?php if (isset($_GET['saved'])): ?>
    <div class="glass-card px-4 py-3 text-sm font-semibold" style="color:var(--positive)">Remarks saved.</div>
    <?php endif; ?>
    <div class="ls-paper">
        <?php echo renderLandlordSchedule($st, [
            'editable' => $isStaff,
            'redirect' => $url(['view' => 'monthly', 'month' => $st['ym']]),
        ]); ?>
    </div>
    <?php else: ?>
    <?php echo statementDocStyles(); ?>
    <div class="sd-paper"><?php echo renderStatementDoc($doc); ?></div>
    <?php endif; ?>

</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
