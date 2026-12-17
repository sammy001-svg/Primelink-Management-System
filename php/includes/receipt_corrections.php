<?php
/**
 * Correcting a receipt — Primelink Management System
 *
 * A receipt posted in error is never deleted or edited quietly. It is
 * corrected, and every correction keeps a revision with what changed, why and
 * who did it (the Corrections Register), re-posts the general ledger, settles
 * the invoices again and can tell the tenant.
 *
 *   details     the date, amount, method, reference, account or notes are wrong
 *   reallocate  the money settles the wrong charges, or belongs to another tenant
 *   cancel      it should not be there at all: entered twice, or never received
 *   restore     a receipt cancelled by mistake is brought back
 *
 * A receipt is all the lines of one payment: a payment split across rent,
 * water and garbage is one receipt of several lines sharing a payment_group.
 * A cancelled receipt keeps its lines with the status Reversed, so it stays on
 * record but no longer counts anywhere money received is added up.
 */

require_once __DIR__ . '/corrections.php';
require_once __DIR__ . '/payment_alloc.php';
require_once __DIR__ . '/bank_accounts.php';
require_once __DIR__ . '/gl_posting.php';

const RECEIPT_CANCEL_KINDS = [
    'duplicate'    => 'Entered twice (duplicate)',
    'not_received' => 'The money was never received',
    'test'         => 'Test or practice entry',
    'other'        => 'Another reason',
];

const RECEIPT_METHODS = ['Cash', 'M-Pesa', 'Bank Transfer', 'Cheque', 'Other', PAID_TO_LANDLORD];

/* ═══════════════════════════════════════════════════════════════════════
   SCHEMA
   ═══════════════════════════════════════════════════════════════════════ */

/** Let a receipt line be Reversed, and record who cancelled it, when and why. Run outside a transaction. */
function ensureReceiptCorrectionSchema(PDO $pdo): void {
    static $done = false;
    if ($done || $pdo->inTransaction()) return;
    $done = true;

    ensureCorrectionSchema($pdo);
    ensureBankAccountSchema($pdo);
    ensurePaymentAllocSchema($pdo);
    if (!empty($_SESSION['pl_receipt_corrections_v2'])) return;

    try {
        $st = $pdo->prepare("SELECT COLUMN_TYPE, COLUMN_DEFAULT, IS_NULLABLE FROM information_schema.columns
                             WHERE table_schema = DATABASE() AND table_name = 'transactions' AND column_name = 'status'");
        $st->execute();
        $col = $st->fetch();
        if ($col && stripos($col['COLUMN_TYPE'], 'enum(') === 0 && stripos($col['COLUMN_TYPE'], "'Reversed'") === false) {
            $values  = substr($col['COLUMN_TYPE'], 5, -1) . ",'Reversed'";
            $default = $col['COLUMN_DEFAULT'] !== null ? ' DEFAULT ' . $pdo->quote(trim((string)$col['COLUMN_DEFAULT'], "'")) : '';
            $pdo->exec("ALTER TABLE transactions MODIFY COLUMN status ENUM({$values})" . ($col['IS_NULLABLE'] === 'YES' ? ' NULL' : ' NOT NULL') . $default);
        }
    } catch (PDOException $e) {
        error_log('receipt corrections schema: ' . $e->getMessage());
    }
    // Settling an invoice again sets Partial or Overdue; an old install's list may not have them
    try {
        $st = $pdo->prepare("SELECT COLUMN_TYPE, COLUMN_DEFAULT, IS_NULLABLE FROM information_schema.columns
                             WHERE table_schema = DATABASE() AND table_name = 'invoices' AND column_name = 'status'");
        $st->execute();
        $col = $st->fetch();
        if ($col && stripos($col['COLUMN_TYPE'], 'enum(') === 0) {
            $values = substr($col['COLUMN_TYPE'], 5, -1);
            $add = '';
            foreach (['Partial', 'Overdue'] as $v) if (stripos($values, "'{$v}'") === false) $add .= ",'{$v}'";
            if ($add !== '') {
                $default = $col['COLUMN_DEFAULT'] !== null ? ' DEFAULT ' . $pdo->quote(trim((string)$col['COLUMN_DEFAULT'], "'")) : '';
                $pdo->exec("ALTER TABLE invoices MODIFY COLUMN status ENUM({$values}{$add})" . ($col['IS_NULLABLE'] === 'YES' ? ' NULL' : ' NOT NULL') . $default);
            }
        }
    } catch (PDOException $e) {
        error_log('receipt corrections schema (invoices): ' . $e->getMessage());
    }
    ensureColumn($pdo, 'transactions', 'reversed_at',     'DATETIME NULL');
    ensureColumn($pdo, 'transactions', 'reversed_by',     'VARCHAR(36) NULL');
    ensureColumn($pdo, 'transactions', 'reversal_reason', 'TEXT NULL');
    $_SESSION['pl_receipt_corrections_v2'] = 1;
}

/* ═══════════════════════════════════════════════════════════════════════
   READING A RECEIPT
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * A receipt by any of its line ids: the line clicked first, then the rest of
 * its payment in the order they were recorded.
 */
function receiptBundle(PDO $pdo, string $id): ?array {
    $st = $pdo->prepare("
        SELECT tr.*, t.full_name AS tenant_name, t.email AS tenant_email, t.phone AS tenant_phone, t.user_id AS tenant_user_id,
               ba.name AS bank_name
        FROM transactions tr
        LEFT JOIN tenants t        ON t.id = tr.tenant_id
        LEFT JOIN bank_accounts ba ON ba.id = tr.bank_account_id
        WHERE tr.id = ?");
    $st->execute([$id]);
    $head = $st->fetch();
    if (!$head) return null;

    $group = trim((string)($head['payment_group'] ?? ''));
    if ($group !== '') {
        $q = $pdo->prepare("SELECT tr.*, i.invoice_type, i.due_date AS invoice_due, i.amount AS invoice_amount
                            FROM transactions tr LEFT JOIN invoices i ON i.id = tr.invoice_id
                            WHERE tr.payment_group = ? ORDER BY tr.created_at, tr.id");
        $q->execute([$group]);
        $lines = $q->fetchAll();
    } else {
        $q = $pdo->prepare("SELECT tr.*, i.invoice_type, i.due_date AS invoice_due, i.amount AS invoice_amount
                            FROM transactions tr LEFT JOIN invoices i ON i.id = tr.invoice_id WHERE tr.id = ?");
        $q->execute([$id]);
        $lines = $q->fetchAll();
    }
    // The line the receipt is known by stays first
    usort($lines, fn($a, $b) => ($b['id'] === $id) <=> ($a['id'] === $id));

    $total = 0.0;
    foreach ($lines as $l) $total += (float)$l['amount'];

    return [
        'id'          => $id,
        'doc_no'      => docNumber(DOC_RECEIPT, $id, (int)($head['revision_no'] ?? 0)),
        'revision'    => (int)($head['revision_no'] ?? 0),
        'group'       => $group !== '' ? $group : null,
        'head'        => $head,
        'lines'       => $lines,
        'total'       => round($total, 2),
        'tenant_id'   => (string)$head['tenant_id'],
        'tenant_name' => (string)($head['tenant_name'] ?? ''),
        'status'      => (string)$head['status'],
        'cleared'     => receiptCleared($pdo, $id, $group !== '' ? $group : null),
    ];
}

/** The completed bank reconciliation that ticked this receipt off, if any. */
function receiptCleared(PDO $pdo, string $id, ?string $group): ?array {
    try {
        $st = $pdo->prepare("SELECT bc.cleared_on, r.as_at FROM bank_cleared bc LEFT JOIN reconciliations r ON r.id = bc.reconciliation_id
                             WHERE bc.source_type = 'receipt' AND bc.source_id = ? LIMIT 1");
        $st->execute([$group ?: $id]);
        return $st->fetch() ?: null;
    } catch (PDOException $e) {
        return null;   // no reconciliations yet
    }
}

/** The charge type a payment line takes from the invoice it settles. */
function receiptTypeForInvoice(?string $invoiceType): string {
    $t = trim((string)$invoiceType);
    if (in_array($t, PAYMENT_CHARGE_TYPES, true)) return $t;
    if (stripos($t, 'electric') !== false || stripos($t, 'utility') !== false) return 'Electricity';
    return 'Other';
}

/**
 * A tenant's charges the receipt can settle: everything with a balance, plus
 * whatever this receipt already settles. Balances leave out this receipt, so
 * they read as "owed before this payment".
 */
function receiptOpenItems(PDO $pdo, string $tenantId, array $bundle = []): array {
    $mine = array_column($bundle['lines'] ?? [], 'id');
    $own  = array_filter(array_column($bundle['lines'] ?? [], 'invoice_id'));
    $notMine = $mine ? ' AND t.id NOT IN (' . implode(',', array_fill(0, count($mine), '?')) . ')' : '';
    $st = $pdo->prepare("
        SELECT i.id, i.invoice_type, i.amount, i.due_date, i.status, i.revision_no, i.description,
               COALESCE((SELECT SUM(t.amount) FROM transactions t WHERE t.invoice_id = i.id AND t.status = 'Paid'{$notMine}), 0) AS paid
        FROM invoices i
        WHERE i.tenant_id = ? AND i.status <> 'Cancelled'
        ORDER BY i.due_date, i.created_at");
    $st->execute(array_merge($mine, [$tenantId]));
    $out = [];
    foreach ($st->fetchAll() as $i) {
        $balance = round((float)$i['amount'] - (float)$i['paid'], 2);
        if ($balance <= 0.009 && !in_array($i['id'], $own, true)) continue;
        $out[] = [
            'id'      => (string)$i['id'],
            'doc_no'  => docNumber(DOC_INVOICE, (string)$i['id'], (int)($i['revision_no'] ?? 0)),
            'type'    => receiptTypeForInvoice($i['invoice_type']),
            'label'   => (string)($i['invoice_type'] ?: 'Charge'),
            'due'     => (string)$i['due_date'],
            'amount'  => round((float)$i['amount'], 2),
            'balance' => max(0.0, $balance),
        ];
    }
    return $out;
}

/** "Rent 10,000.00 (INV-1A2B3C4D) + Water 1,200.00" — an allocation in one line, for the audit trail. */
function receiptAllocationText(array $lines, array $docNos = []): string {
    $parts = [];
    foreach ($lines as $l) {
        $inv = $l['invoice_id'] ?? null;
        $parts[] = trim(($l['type'] ?? $l['transaction_type'] ?? 'Payment') . ' ' . number_format((float)$l['amount'], 2)
                 . ($inv ? ' (' . ($docNos[$inv] ?? docNumber(DOC_INVOICE, (string)$inv)) . ')' : ''));
    }
    return implode(' + ', $parts) ?: '—';
}

/* ═══════════════════════════════════════════════════════════════════════
   AFTER A CORRECTION
   ═══════════════════════════════════════════════════════════════════════ */

/** Settle every invoice the receipt touched, before and after. */
function receiptResettle(PDO $pdo, array $invoiceIds): void {
    foreach (array_unique(array_filter($invoiceIds)) as $inv) resettleInvoice($pdo, (string)$inv);
}

/** Re-post every line, including lines that no longer exist (their journals are reversed). */
function receiptRepost(PDO $pdo, array $lineIds): void {
    foreach (array_unique(array_filter($lineIds)) as $lid) glSync($pdo, 'receipt', (string)$lid);
}
