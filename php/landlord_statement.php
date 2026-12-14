<?php
/**
 * Landlord Statement
 * Primelink Management System
 *
 * The landlord's account with us: rent collected on their behalf, less the
 * management fee, repairs and expenses, advances and payouts, with the
 * balance we hold for them running down the page.
 *
 *   landlord               own statement (optionally one of their properties)
 *   admin / staff          ?landlord_id=…  or  ?property_id=…
 *   ?print=1               the same statement on its own page, to print or save as PDF
 *
 * Layout and figures come from includes/statement_doc.php.
 */

require_once __DIR__ . '/includes/auth.php';
requireLogin();
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/statement_doc.php';

$role       = $_SESSION['role'] ?? '';
$isStaff    = in_array($role, ['admin', 'staff'], true);
$printMode  = ($_GET['print'] ?? '') === '1';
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

// ── Period ───────────────────────────────────────────────────────────
$period = (string)($_GET['period'] ?? 'this_year');
if (!array_key_exists($period, statementPeriodOptions())) $period = 'this_year';
$customFrom = (string)($_GET['from'] ?? '');
$customTo   = (string)($_GET['to'] ?? '');
[$dateFrom, $dateTo, $periodLabel] = statementPeriod($period, $customFrom, $customTo);

$doc = landlordStatementDoc($pdo, $landlordId, $propertyId, $dateFrom, $dateTo);
if (!$doc) die('Statement not found.');

$query = http_build_query(array_filter([
    'landlord_id' => $isStaff ? $landlordId : null,
    'property_id' => $propertyId,
    'period'      => $period,
    'from'        => $period === 'custom' ? $customFrom : null,
    'to'          => $period === 'custom' ? $customTo : null,
], fn($v) => $v !== null && $v !== ''));

// =========================================================
//  PRINT MODE
// =========================================================
if ($printMode) {
    renderStatementPage($doc, 'landlord_statement.php?' . $query);
    exit();
}

// =========================================================
//  NORMAL MODE
// =========================================================
$landlord = $doc['data']['landlord'];
$property = $doc['data']['property'];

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
}

$heading   = $property ? 'Property Statement' : ($isStaff ? 'Landlord Statement' : 'My Statement');
$subject   = $property ? $property['title'] : ($landlord['full_name'] ?? '');
$pageTitle = $heading;
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/sidebar.php';
?>

<div class="space-y-6 animate-in">

    <div class="flex flex-col md:flex-row justify-between items-start md:items-end gap-4">
        <div>
            <div class="flex items-center gap-3 mb-1">
                <a href="<?php echo htmlspecialchars($backUrl); ?>" class="p-2 bg-slate-100 dark:bg-slate-800 rounded-xl text-slate-500 hover:text-slate-900 transition-all" aria-label="Back">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="m15 18-6-6 6-6"/></svg>
                </a>
                <h1 class="text-3xl font-black text-slate-900 dark:text-white tracking-tight"><?php echo htmlspecialchars($heading); ?></h1>
            </div>
            <p class="text-slate-500 font-medium ml-11 text-sm">
                <?php echo htmlspecialchars($subject); ?> &middot; <?php echo htmlspecialchars($periodLabel); ?>
            </p>
        </div>

        <?php echo statementToolbar([
            'action'    => 'landlord_statement.php',
            'hidden'    => $isStaff && $landlordId ? ['landlord_id' => $landlordId] : [],
            'extra'     => $propertyPicker ?: ($propertyId ? '<input type="hidden" name="property_id" value="' . sdEsc($propertyId) . '">' : ''),
            'period'    => $period,
            'from'      => $customFrom,
            'to'        => $customTo,
            'print_url' => 'landlord_statement.php?' . $query . '&print=1',
        ]); ?>
    </div>

    <?php echo statementDocStyles(); ?>
    <div class="sd-paper"><?php echo renderStatementDoc($doc); ?></div>

</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
