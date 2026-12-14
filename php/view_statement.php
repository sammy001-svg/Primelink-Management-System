<?php
/**
 * Tenant Statement of Account
 * Primelink Management System
 *
 * Normal mode:  the statement inside the app, with a period filter
 * ?print=1:     the same statement on its own page, to print or save as PDF
 *
 * Layout and figures come from includes/statement_doc.php, so the tenant's
 * copy, the staff view on the tenant's page and the printout are identical.
 */

require_once __DIR__ . '/includes/auth.php';
requireLogin();
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/statement_doc.php';

$role      = $_SESSION['role'] ?? 'tenant';
$tenantId  = trim((string)($_GET['tenant_id'] ?? ''));
$printMode = ($_GET['print'] ?? '') === '1';

// ── Who may see which statement ──────────────────────────────────────
if ($role === 'tenant') {
    // A tenant only ever sees their own, whatever the URL says
    $stmt = $pdo->prepare("SELECT id FROM tenants WHERE user_id = ?");
    $stmt->execute([$_SESSION['user_id']]);
    $tenantId = (string)($stmt->fetchColumn() ?: '');
    $backUrl  = 'financials.php';
} elseif ($role === 'landlord') {
    // A landlord sees tenants who rent, or have rented, from them
    $landlordId = getLandlordId($pdo);
    $own = $pdo->prepare("
        SELECT COUNT(*) FROM leases l
        JOIN units u      ON u.id = l.unit_id
        JOIN properties p ON p.id = u.property_id
        WHERE l.tenant_id = ? AND p.landlord_id = ?
    ");
    $own->execute([$tenantId, (string)$landlordId]);
    if (!$landlordId || (int)$own->fetchColumn() === 0) {
        header('Location: landlord_tenants.php');
        exit();
    }
    $backUrl = 'landlord_tenants.php';
} else {
    $backUrl = $tenantId ? 'tenant_details.php?id=' . urlencode($tenantId) . '&tab=statement' : 'tenant_payments.php';
}

if ($tenantId === '') {
    header('Location: ' . ($role === 'tenant' ? 'financials.php' : 'tenant_payments.php'));
    exit();
}

// ── Period ───────────────────────────────────────────────────────────
$period = (string)($_GET['period'] ?? 'all');
if (!array_key_exists($period, statementPeriodOptions())) $period = 'all';
$customFrom = (string)($_GET['from'] ?? '');
$customTo   = (string)($_GET['to'] ?? '');
[$dateFrom, $dateTo, $periodLabel] = statementPeriod($period, $customFrom, $customTo);

$doc = tenantStatementDoc($pdo, $tenantId, $dateFrom, $dateTo, !$printMode);
if (!$doc) die('Tenant not found.');

$query = http_build_query(array_filter([
    'tenant_id' => $role === 'tenant' ? null : $tenantId,
    'period'    => $period,
    'from'      => $period === 'custom' ? $customFrom : null,
    'to'        => $period === 'custom' ? $customTo : null,
], fn($v) => $v !== null && $v !== ''));

// =========================================================
//  PRINT MODE
// =========================================================
if ($printMode) {
    renderStatementPage($doc, 'view_statement.php?' . $query);
    exit();
}

// =========================================================
//  NORMAL MODE
// =========================================================
$tenant    = $doc['data']['tenant'];
$pageTitle = 'Statement: ' . $tenant['full_name'];
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/sidebar.php';
?>

<div class="space-y-6 animate-in">

    <div class="flex flex-col md:flex-row justify-between items-start md:items-end gap-4">
        <div>
            <div class="flex items-center gap-3 mb-1">
                <a href="<?php echo htmlspecialchars($backUrl); ?>" class="p-2 bg-slate-100 dark:bg-slate-800 rounded-xl text-slate-500 hover:text-slate-900 transition-all" aria-label="Back">
                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="m15 18-6-6 6-6"/></svg>
                </a>
                <h1 class="text-3xl font-black text-slate-900 dark:text-white tracking-tight">Statement of Account</h1>
            </div>
            <p class="text-slate-500 font-medium text-sm ml-12">
                <?php echo htmlspecialchars($tenant['full_name']); ?> &middot; <?php echo htmlspecialchars($periodLabel); ?>
            </p>
        </div>

        <?php echo statementToolbar([
            'action'    => 'view_statement.php',
            'hidden'    => $role === 'tenant' ? [] : ['tenant_id' => $tenantId],
            'period'    => $period,
            'from'      => $customFrom,
            'to'        => $customTo,
            'print_url' => 'view_statement.php?' . $query . '&print=1',
        ]); ?>
    </div>

    <?php echo statementDocStyles(); ?>
    <div class="sd-paper"><?php echo renderStatementDoc($doc); ?></div>

</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
