<?php
/**
 * Expense Action Handler
 * Primelink Management System
 */

require_once __DIR__ . '/../includes/auth.php';
requireRole(['admin', 'staff']);

require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/corrections.php';
require_once __DIR__ . '/../includes/bank_accounts.php';

// Schema self-heal
foreach ([
    "ALTER TABLE expenses ADD COLUMN IF NOT EXISTS vendor      VARCHAR(255) NULL",
    "ALTER TABLE expenses ADD COLUMN IF NOT EXISTS notes       TEXT NULL",
    "ALTER TABLE expenses ADD COLUMN IF NOT EXISTS created_by  VARCHAR(36) NULL",
] as $ddl) {
    try { $pdo->exec($ddl); } catch (PDOException $e) {}
}
ensureColumn($pdo, 'expenses', 'bank_account_id', 'VARCHAR(36) NULL');   // the account it was paid from

$action   = $_POST['action']    ?? '';
$redirect = trim($_POST['_redirect'] ?? '../expenses.php');

/** The account an expense was paid from, if a real one was chosen. */
function expensePaidFrom(PDO $pdo): ?string {
    $acc = getBankAccount($pdo, (string)($_POST['bank_account_id'] ?? ''));
    return $acc ? (string)$acc['id'] : null;
}

/** True when the expense has been ticked off on a completed bank reconciliation. */
function expenseCleared(PDO $pdo, string $id): bool {
    try {
        $st = $pdo->prepare("SELECT COUNT(*) FROM bank_cleared WHERE source_type = 'expense' AND source_id = ?");
        $st->execute([$id]);
        return (int)$st->fetchColumn() > 0;
    } catch (PDOException $e) {
        return false;   // no reconciliations yet
    }
}

// ── Create ────────────────────────────────────────────────────────────
if ($action === 'create') {
    $description = trim($_POST['description'] ?? '');
    $amount      = (float)($_POST['amount'] ?? 0);
    $category    = $_POST['category']    ?? 'Other';
    $vendor      = trim($_POST['vendor'] ?? '');
    $notes       = trim($_POST['notes']  ?? '');
    $propertyId  = !empty($_POST['property_id']) ? $_POST['property_id'] : null;
    $expenseDate = $_POST['expense_date'] ?? date('Y-m-d');

    if (!$description || $amount <= 0) {
        header('Location: ' . $redirect . '?error=' . urlencode('Description and a valid amount are required.'));
        exit();
    }

    try {
        $pdo->prepare("
            INSERT INTO expenses (id, description, amount, category, vendor, notes, property_id, expense_date, created_by, bank_account_id)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ")->execute([generateUUID(), $description, $amount, $category, $vendor ?: null, $notes ?: null, $propertyId, $expenseDate,
                     $_SESSION['user_id'] ?? null, expensePaidFrom($pdo)]);

        logAction($pdo, 'expense_created', 'Expenses', null, "{$category}: {$description} — " . number_format($amount));
        header('Location: ' . $redirect . '?success=expense_recorded');
    } catch (PDOException $e) {
        header('Location: ' . $redirect . '?error=' . urlencode($e->getMessage()));
    }
    exit();
}

// ── Edit ──────────────────────────────────────────────────────────────
if ($action === 'edit') {
    $id          = trim($_POST['id'] ?? '');
    $description = trim($_POST['description'] ?? '');
    $amount      = (float)($_POST['amount'] ?? 0);
    $category    = $_POST['category']    ?? 'Other';
    $vendor      = trim($_POST['vendor'] ?? '');
    $notes       = trim($_POST['notes']  ?? '');
    $propertyId  = !empty($_POST['property_id']) ? $_POST['property_id'] : null;
    $expenseDate = $_POST['expense_date'] ?? date('Y-m-d');

    if (!$id || !$description || $amount <= 0) {
        header('Location: ' . $redirect . '?error=' . urlencode('Invalid data submitted.'));
        exit();
    }

    $bankId = expensePaidFrom($pdo);

    // Once the bank statement has been reconciled with it, what the bank saw cannot change
    if (expenseCleared($pdo, $id)) {
        $cur = $pdo->prepare("SELECT amount, expense_date, bank_account_id FROM expenses WHERE id = ?");
        $cur->execute([$id]);
        $was = $cur->fetch();
        if ($was && (abs((float)$was['amount'] - $amount) >= 0.005 || substr((string)$was['expense_date'], 0, 10) !== $expenseDate
                     || (string)($was['bank_account_id'] ?? '') !== (string)$bankId)) {
            header('Location: ' . $redirect . '?error=' . urlencode(
                'This expense is on a completed bank reconciliation: its amount, date and account cannot change. Reopen the reconciliation first.'));
            exit();
        }
    }

    try {
        $pdo->prepare("
            UPDATE expenses
            SET description = ?, amount = ?, category = ?, vendor = ?, notes = ?, property_id = ?, expense_date = ?, bank_account_id = ?
            WHERE id = ?
        ")->execute([$description, $amount, $category, $vendor ?: null, $notes ?: null, $propertyId, $expenseDate, $bankId, $id]);

        logAction($pdo, 'expense_updated', 'Expenses', $id, "{$category}: {$description}");
        header('Location: ' . $redirect . '?success=expense_updated');
    } catch (PDOException $e) {
        header('Location: ' . $redirect . '?error=' . urlencode($e->getMessage()));
    }
    exit();
}

// ── Delete ────────────────────────────────────────────────────────────
if ($action === 'delete') {
    $id = trim($_POST['id'] ?? '');
    if (!$id) { header('Location: ' . $redirect); exit(); }
    if (expenseCleared($pdo, $id)) {
        header('Location: ' . $redirect . '?error=' . urlencode(
            'This expense is on a completed bank reconciliation and cannot be deleted. Reopen the reconciliation first.'));
        exit();
    }

    try {
        $row = $pdo->prepare("SELECT description, amount, category FROM expenses WHERE id = ?");
        $row->execute([$id]);
        $exp = $row->fetch();

        $pdo->prepare("DELETE FROM expenses WHERE id = ?")->execute([$id]);
        logAction($pdo, 'expense_deleted', 'Expenses', $id, $exp ? "{$exp['category']}: {$exp['description']}" : $id);
        header('Location: ' . $redirect . '?success=expense_deleted');
    } catch (PDOException $e) {
        header('Location: ' . $redirect . '?error=' . urlencode($e->getMessage()));
    }
    exit();
}

header('Location: ' . $redirect);
exit();
?>
