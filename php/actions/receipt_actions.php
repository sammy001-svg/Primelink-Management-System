<?php
/**
 * Receipt corrections — Primelink Management System
 *
 * GET  ?action=receipt&id=…                    the receipt as JSON, for the correction pop-up
 * GET  ?action=open_items&tenant_id=…&id=…     a tenant's charges the receipt can settle
 * GET  ?action=tenants                         tenants to move a receipt to
 * POST action=correct_details | reallocate | cancel | restore
 *
 * Every correction is a revision with a reason (see includes/corrections.php),
 * re-posts the ledger, settles the invoices again and can notify the tenant.
 */

require_once __DIR__ . '/../includes/auth.php';
requireRole(['admin', 'staff']);
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/permissions.php';
require_once __DIR__ . '/../includes/receipt_corrections.php';

ensureReceiptCorrectionSchema($pdo);
ensureGlSchema($pdo);
requirePermission($pdo, 'payments', 'edit');

$currency = getSetting($pdo, 'currency_symbol', 'KSh');
$action   = (string)($_POST['action'] ?? $_GET['action'] ?? '');

/* ═══════════════════════════════════════════════════════════════════════
   DATA FOR THE POP-UP
   ═══════════════════════════════════════════════════════════════════════ */

function rcJson($data, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if ($action === 'receipt') {
        $b = receiptBundle($pdo, (string)($_GET['id'] ?? ''));
        if (!$b) rcJson(['error' => 'Receipt not found.'], 404);
        $h = $b['head'];
        $docNos = [];
        $lines = array_map(function ($l) use (&$docNos) {
            if ($l['invoice_id']) $docNos[$l['invoice_id']] = docNumber(DOC_INVOICE, (string)$l['invoice_id']);
            return ['id' => $l['id'], 'type' => (string)$l['transaction_type'], 'amount' => round((float)$l['amount'], 2),
                    'invoice_id' => $l['invoice_id'], 'invoice' => $l['invoice_id'] ? $docNos[$l['invoice_id']] : null,
                    'invoice_type' => $l['invoice_type'], 'status' => $l['status']];
        }, $b['lines']);
        $accounts = array_map(fn($a) => ['id' => $a['id'], 'label' => bankAccountLabel($a)], getBankAccounts($pdo));
        rcJson([
            'id'        => $b['id'],
            'doc_no'    => $b['doc_no'],
            'status'    => $b['status'],
            'total'     => $b['total'],
            'multi'     => count($b['lines']) > 1,
            'lines'     => $lines,
            'tenant_id' => $b['tenant_id'],
            'tenant'    => $b['tenant_name'],
            'date'      => substr((string)($h['transaction_date'] ?: $h['created_at']), 0, 10),
            'method'    => (string)$h['payment_method'],
            'reference' => (string)(($h['reference_number'] ?? '') ?: ($h['reference_code'] ?? '')),
            'notes'     => (string)($h['description'] ?? ''),
            'account'   => (string)($h['bank_account_id'] ?? ''),
            'bank'      => (string)($h['bank_name'] ?? ''),
            'cleared'   => $b['cleared'] ? date('j M Y', strtotime((string)($b['cleared']['as_at'] ?: $b['cleared']['cleared_on']))) : null,
            'reversed'  => ['at' => $h['reversed_at'] ?? null, 'reason' => (string)($h['reversal_reason'] ?? '')],
            'has_email' => trim((string)($h['tenant_email'] ?? '')) !== '',
            'has_phone' => trim((string)($h['tenant_phone'] ?? '')) !== '',
            'accounts'  => $accounts,
            'methods'   => RECEIPT_METHODS,
            'types'     => PAYMENT_CHARGE_TYPES,
            'items'     => receiptOpenItems($pdo, $b['tenant_id'], $b),
            'currency'  => $currency,
        ]);
    }
    if ($action === 'open_items') {
        $b = receiptBundle($pdo, (string)($_GET['id'] ?? ''));
        rcJson(['items' => receiptOpenItems($pdo, (string)($_GET['tenant_id'] ?? ''), $b && $b['tenant_id'] === ($_GET['tenant_id'] ?? '') ? $b : [])]);
    }
    if ($action === 'tenants') {
        $rows = $pdo->query("
            SELECT t.id, t.full_name,
                   (SELECT CONCAT(u.unit_number, ', ', p.title) FROM leases l JOIN units u ON u.id = l.unit_id JOIN properties p ON p.id = u.property_id
                    WHERE l.tenant_id = t.id ORDER BY (l.status = 'Active') DESC, l.start_date DESC LIMIT 1) AS place
            FROM tenants t ORDER BY t.full_name LIMIT 3000")->fetchAll();
        rcJson(['tenants' => array_map(fn($t) => ['id' => $t['id'], 'name' => $t['full_name'], 'place' => (string)$t['place']], $rows)]);
    }
    rcJson(['error' => 'Unknown request.'], 400);
}

/* ═══════════════════════════════════════════════════════════════════════
   CORRECTIONS
   ═══════════════════════════════════════════════════════════════════════ */

/** Back to the page the form came from (a page of this app only). */
function rcBack(): string {
    $r = preg_replace('#^(\.\./)+#', '', trim((string)($_POST['_redirect'] ?? '')));
    if (!preg_match('/^[a-z0-9_]+\.php(\?[^\s<>"\'\\\\]*)?$/i', (string)$r)) $r = 'corrections_register.php';
    return '../' . $r;
}
function rcFlash(string $type, string $msg): void {
    $url = rtrim(preg_replace('/([?&])(success|error|correct)=[^&]*&?/', '$1', rcBack()), '?&');
    header('Location: ' . $url . (str_contains($url, '?') ? '&' : '?') . $type . '=' . urlencode($msg));
    exit();
}
function rcPost(string $k): string { return trim((string)($_POST[$k] ?? '')); }

$b = receiptBundle($pdo, rcPost('id'));
if (!$b) rcFlash('error', 'Receipt not found.');
$head   = $b['head'];
$reason = rcPost('reason');
if (mb_strlen($reason) < 5) rcFlash('error', 'Give the reason for the correction — it is kept on the audit trail and shown to the tenant if they are told.');
$notify = ['email' => !empty($_POST['notify_email']), 'sms' => !empty($_POST['notify_sms'])];
$tell   = $notify['email'] || $notify['sms'];
$newRev = $b['revision'] + 1;
$lineIds = array_column($b['lines'], 'id');
$oldInvoices = array_column($b['lines'], 'invoice_id');
$tenantRow = fn(string $tid) => (function () use ($pdo, $tid) {
    $st = $pdo->prepare("SELECT id, full_name, email, phone, user_id AS tenant_user_id FROM tenants WHERE id = ?");
    $st->execute([$tid]);
    return $st->fetch() ?: null;
})();

/** Save the revision and mark every line with it, inside the caller's transaction. */
$stampRevision = function (array $diff) use ($pdo, $b, $newRev, $reason, $tell, $lineIds) {
    // The receipt as it stood, without the tenant's contact details
    $snapshot = array_diff_key($b['head'], array_flip(['tenant_name', 'tenant_email', 'tenant_phone', 'tenant_user_id', 'bank_name']));
    recordRevision($pdo, DOC_RECEIPT, $b['id'], $newRev, $snapshot + ['lines' => $b['lines']], $diff, $reason, $tell);
    $in = implode(',', array_fill(0, count($lineIds), '?'));
    $pdo->prepare("UPDATE transactions SET revision_no = ?, last_corrected_at = NOW(), last_correction_reason = ?, corrected_by = ? WHERE id IN ({$in})")
        ->execute(array_merge([$newRev, $reason, $_SESSION['user_id'] ?? null], $lineIds));
};

/** Tell the tenant(s), after the correction is saved. */
$sendNotice = function (array $diff, array $tenants, array $summary) use ($pdo, $b, $newRev, $reason, $notify, $tell): string {
    if (!$tell) return '';
    $results = [];
    foreach ($tenants as $t) {
        if (!$t) continue;
        $results[] = sendCorrectionNotice($pdo, DOC_RECEIPT, $b['id'], $newRev, $t, $diff, $reason, $summary, $notify);
    }
    return $results ? summariseNotices($results) : '';
};

$docNoAfter = docNumber(DOC_RECEIPT, $b['id'], $newRev);

/* ── The details are wrong ─────────────────────────────────────────────── */
if ($action === 'correct_details') {
    if ($b['status'] === 'Reversed') rcFlash('error', 'This receipt is cancelled. Restore it before changing its details.');
    // A field the form did not send (locked on screen) keeps what it is
    $date    = isset($_POST['transaction_date']) ? rcPost('transaction_date') : substr((string)($head['transaction_date'] ?: $head['created_at']), 0, 10);
    $method  = in_array(rcPost('payment_method'), RECEIPT_METHODS, true) ? rcPost('payment_method') : (string)$head['payment_method'];
    $direct  = stripos($method, 'landlord') !== false;
    $account = $direct ? null : getBankAccount($pdo, isset($_POST['bank_account_id']) ? rcPost('bank_account_id') : ($head['bank_account_id'] ?? null));
    $amount  = (count($b['lines']) === 1 && isset($_POST['amount'])) ? round((float)$_POST['amount'], 2) : $b['total'];

    if (!strtotime($date) || $date > date('Y-m-d')) rcFlash('error', 'Give the date the money was received — it cannot be in the future.');
    if ($amount <= 0) rcFlash('error', 'The amount must be more than nil. To remove the receipt, cancel it instead.');
    if (!$direct && !$account && getBankAccounts($pdo)) rcFlash('error', 'Choose the account the money was paid into.');

    // The receipt as a whole: its total, not the first line's amount
    $oldRef = (string)(($head['reference_number'] ?? '') ?: ($head['reference_code'] ?? ''));
    $old = array_merge($head, [
        'amount'           => $b['total'],
        'transaction_date' => substr((string)($head['transaction_date'] ?: $head['created_at']), 0, 10),
        'bank_account'     => bankAccountLabel(getBankAccount($pdo, $head['bank_account_id'] ?? null)),
        'reference_number' => $oldRef,
    ]);
    $new = [
        'amount'           => $amount,
        'transaction_date' => $date,
        'payment_method'   => $method,
        'bank_account'     => bankAccountLabel($account),
        'reference_number' => rcPost('reference_number'),
        'description'      => rcPost('description'),
    ];
    $diff = buildDiff($old, $new, [
        'amount'           => ['label' => 'Amount Received', 'format' => 'money'],
        'transaction_date' => ['label' => 'Payment Date',    'format' => 'date'],
        'payment_method'   => ['label' => 'Payment Method',  'format' => 'text'],
        'bank_account'     => ['label' => 'Deposited To',    'format' => 'text'],
        'reference_number' => ['label' => 'Reference No.',   'format' => 'text'],
        'description'      => ['label' => 'Notes',           'format' => 'text'],
    ], $currency);
    if (!$diff) rcFlash('success', 'Nothing was changed — the receipt already reads that way.');

    // A receipt ticked off on a completed bank reconciliation keeps its amount, date and account
    $moneyFields = array_intersect(array_column($diff, 'field'), ['amount', 'transaction_date', 'bank_account']);
    if ($b['cleared'] && $moneyFields) {
        rcFlash('error', 'This receipt was ticked off on the bank reconciliation of ' . date('j M Y', strtotime((string)($b['cleared']['as_at'] ?: $b['cleared']['cleared_on'])))
            . ', so its amount, date and account are fixed. Only the reference and notes can change.');
    }

    $pdo->beginTransaction();
    try {
        $stampRevision($diff);
        $in = implode(',', array_fill(0, count($lineIds), '?'));
        $pdo->prepare("UPDATE transactions SET transaction_date = ?, payment_method = ?, bank_account_id = ?, reference_number = ?, description = ? WHERE id IN ({$in})")
            ->execute(array_merge([$date, $method, $account['id'] ?? null, $new['reference_number'] ?: null, $new['description'] ?: null], $lineIds));
        if (count($b['lines']) === 1) $pdo->prepare("UPDATE transactions SET amount = ? WHERE id = ?")->execute([$amount, $b['lines'][0]['id']]);
        receiptResettle($pdo, $oldInvoices);
        receiptRepost($pdo, $lineIds);
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        rcFlash('error', 'The correction was not saved: ' . $ex->getMessage());
    }
    logAction($pdo, 'receipt_corrected', 'Payments', $b['id'], "CORRECTED {$docNoAfter} — " . summariseDiff($diff) . " | Reason: {$reason}");
    $sent = $sendNotice($diff, [$tenantRow($b['tenant_id'])], ['Receipt No.' => $docNoAfter, 'Amount Received' => $currency . ' ' . number_format($amount, 2),
                                                                 'Payment Date' => date('d M Y', strtotime($date)), 'Payment Method' => $method]);
    rcFlash('success', "Receipt corrected — now {$docNoAfter}." . ($sent ? " Tenant notice: {$sent}." : ''));
}

/* ── It settles the wrong charges, or belongs to another tenant ────────── */
if ($action === 'reallocate') {
    if ($b['status'] === 'Reversed') rcFlash('error', 'This receipt is cancelled. Restore it before re-allocating it.');
    $toTenant = rcPost('tenant_id') ?: $b['tenant_id'];
    $tenant   = $tenantRow($toTenant);
    if (!$tenant) rcFlash('error', 'Choose the tenant the money belongs to.');

    $alloc = parseAllocationInput($_POST);
    if ($alloc['error']) rcFlash('error', $alloc['error']);
    if (!$alloc['lines']) rcFlash('error', 'Allocate the money to at least one charge.');
    if (abs($alloc['total'] - $b['total']) > 0.009) {
        rcFlash('error', 'The lines add up to ' . $currency . ' ' . number_format($alloc['total'], 2) . ' but the receipt is for ' . $currency . ' ' . number_format($b['total'], 2)
            . '. To change the amount received, use "Details are wrong" first.');
    }

    // Each charge named must be the tenant's and still open
    $ownLeases = [];
    $docNos    = [];
    foreach ($alloc['lines'] as $i => $l) {
        if (!$l['invoice_id']) continue;
        $st = $pdo->prepare("SELECT id, tenant_id, lease_id, invoice_type, status, revision_no FROM invoices WHERE id = ?");
        $st->execute([$l['invoice_id']]);
        $inv = $st->fetch();
        if (!$inv || $inv['tenant_id'] !== $toTenant || $inv['status'] === 'Cancelled') rcFlash('error', 'A charge chosen is not one of ' . $tenant['full_name'] . "'s.");
        $alloc['lines'][$i]['type'] = receiptTypeForInvoice($inv['invoice_type']);
        $ownLeases[$i] = $inv['lease_id'];
        $docNos[$inv['id']] = docNumber(DOC_INVOICE, (string)$inv['id'], (int)$inv['revision_no']);
    }
    $lease = $pdo->prepare("SELECT id FROM leases WHERE tenant_id = ? ORDER BY (status = 'Active') DESC, start_date DESC LIMIT 1");
    $lease->execute([$toTenant]);
    $defaultLease = $lease->fetchColumn() ?: null;

    $before = receiptAllocationText(array_map(fn($l) => ['type' => $l['transaction_type'], 'amount' => $l['amount'], 'invoice_id' => $l['invoice_id']], $b['lines']));
    $after  = receiptAllocationText($alloc['lines'], $docNos);
    $diff   = [];
    if ($toTenant !== $b['tenant_id']) $diff[] = ['field' => 'tenant', 'label' => 'Tenant', 'from' => $b['tenant_name'] ?: '—', 'to' => $tenant['full_name']];
    if ($before !== $after)            $diff[] = ['field' => 'allocation', 'label' => 'Paid for', 'from' => $before, 'to' => $after];
    if (!$diff) rcFlash('success', 'Nothing was changed — the receipt is already allocated that way.');

    $group = count($alloc['lines']) > 1 ? ($b['group'] ?: generateUUID()) : $b['group'];
    $newIds = [];
    $pdo->beginTransaction();
    try {
        $stampRevision($diff);
        $upd = $pdo->prepare("UPDATE transactions SET tenant_id = ?, lease_id = ?, invoice_id = ?, transaction_type = ?, amount = ?, payment_group = ? WHERE id = ?");
        $ins = $pdo->prepare("INSERT INTO transactions (id, tenant_id, lease_id, invoice_id, amount, transaction_type, status, payment_method, description,
                                     reference_number, reference_code, bank_account_id, payment_group, transaction_date, created_at,
                                     revision_no, last_corrected_at, last_correction_reason, corrected_by)
                              VALUES (?, ?, ?, ?, ?, ?, 'Paid', ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?)");
        foreach ($alloc['lines'] as $i => $l) {
            $leaseId = $ownLeases[$i] ?? $defaultLease;
            if (isset($b['lines'][$i])) {
                $upd->execute([$toTenant, $leaseId, $l['invoice_id'], $l['type'], $l['amount'], $group, $b['lines'][$i]['id']]);
                $newIds[] = $b['lines'][$i]['id'];
            } else {
                $nid = generateUUID();
                $ins->execute([$nid, $toTenant, $leaseId, $l['invoice_id'], $l['amount'], $l['type'], $head['payment_method'], $head['description'],
                               $head['reference_number'] ?? null, $head['reference_code'] ?? null, $head['bank_account_id'] ?? null, $group,
                               $head['transaction_date'], $head['created_at'], $newRev, $reason, $_SESSION['user_id'] ?? null]);
                $newIds[] = $nid;
            }
        }
        // Lines no longer needed go; the revision keeps what they were
        foreach (array_slice($b['lines'], count($alloc['lines'])) as $gone) {
            $pdo->prepare("DELETE FROM transactions WHERE id = ?")->execute([$gone['id']]);
        }
        receiptResettle($pdo, array_merge($oldInvoices, array_column($alloc['lines'], 'invoice_id')));
        receiptRepost($pdo, array_merge($lineIds, $newIds));
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        rcFlash('error', 'The correction was not saved: ' . $ex->getMessage());
    }
    logAction($pdo, 'receipt_reallocated', 'Payments', $b['id'], "CORRECTED {$docNoAfter} — " . summariseDiff($diff) . " | Reason: {$reason}");
    $tellTenants = [$tenantRow($toTenant)];
    if ($toTenant !== $b['tenant_id']) $tellTenants[] = $tenantRow($b['tenant_id']);
    $sent = $sendNotice($diff, $tellTenants, ['Receipt No.' => $docNoAfter, 'Amount Received' => $currency . ' ' . number_format($b['total'], 2), 'Paid for' => $after]);
    rcFlash('success', ($toTenant !== $b['tenant_id'] ? "Receipt moved to {$tenant['full_name']}" : 'Receipt re-allocated') . " — now {$docNoAfter}." . ($sent ? " Tenant notice: {$sent}." : ''));
}

/* ── It should not be there ────────────────────────────────────────────── */
if ($action === 'cancel') {
    if ($b['status'] === 'Reversed') rcFlash('error', 'This receipt is already cancelled.');
    if ($b['cleared']) {
        rcFlash('error', 'This receipt was ticked off on the bank reconciliation of ' . date('j M Y', strtotime((string)($b['cleared']['as_at'] ?: $b['cleared']['cleared_on'])))
            . ' as money that reached the bank, so it cannot be cancelled. If it bounced later, record the returned item as a bank entry in the cash book.');
    }
    $kind = array_key_exists(rcPost('cancel_kind'), RECEIPT_CANCEL_KINDS) ? RECEIPT_CANCEL_KINDS[rcPost('cancel_kind')] : RECEIPT_CANCEL_KINDS['other'];
    $why  = $kind . ' — ' . $reason;
    $diff = [['field' => 'status', 'label' => 'Status', 'from' => 'Received (' . $currency . ' ' . number_format($b['total'], 2) . ')', 'to' => 'Cancelled: ' . $kind]];

    $pdo->beginTransaction();
    try {
        $stampRevision($diff);
        $in = implode(',', array_fill(0, count($lineIds), '?'));
        $pdo->prepare("UPDATE transactions SET status = 'Reversed', reversed_at = NOW(), reversed_by = ?, reversal_reason = ? WHERE id IN ({$in})")
            ->execute(array_merge([$_SESSION['user_id'] ?? null, $why], $lineIds));
        receiptResettle($pdo, $oldInvoices);
        receiptRepost($pdo, $lineIds);
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        rcFlash('error', 'The receipt was not cancelled: ' . $ex->getMessage());
    }
    logAction($pdo, 'receipt_cancelled', 'Payments', $b['id'], "CANCELLED {$b['doc_no']} ({$currency} " . number_format($b['total'], 2) . ") — {$why}");
    $sent = $sendNotice($diff, [$tenantRow($b['tenant_id'])], ['Receipt No.' => $docNoAfter, 'Status' => 'Cancelled', 'Amount' => $currency . ' ' . number_format($b['total'], 2)]);
    rcFlash('success', "{$b['doc_no']} cancelled — " . $currency . ' ' . number_format($b['total'], 2) . ' no longer counts as received, the charges it settled are open again and its ledger posting is reversed.'
        . ($sent ? " Tenant notice: {$sent}." : ''));
}

/* ── A receipt cancelled by mistake ────────────────────────────────────── */
if ($action === 'restore') {
    if ($b['status'] !== 'Reversed') rcFlash('error', 'This receipt is not cancelled.');
    $diff = [['field' => 'status', 'label' => 'Status', 'from' => 'Cancelled', 'to' => 'Received (' . $currency . ' ' . number_format($b['total'], 2) . ')']];
    $pdo->beginTransaction();
    try {
        $stampRevision($diff);
        $in = implode(',', array_fill(0, count($lineIds), '?'));
        $pdo->prepare("UPDATE transactions SET status = 'Paid', reversed_at = NULL, reversed_by = NULL, reversal_reason = NULL WHERE id IN ({$in})")->execute($lineIds);
        receiptResettle($pdo, $oldInvoices);
        receiptRepost($pdo, $lineIds);
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        rcFlash('error', 'The receipt was not restored: ' . $ex->getMessage());
    }
    logAction($pdo, 'receipt_restored', 'Payments', $b['id'], "RESTORED {$b['doc_no']} | Reason: {$reason}");
    rcFlash('success', "{$b['doc_no']} restored as received — now {$docNoAfter}.");
}

rcFlash('error', 'Unknown action.');
