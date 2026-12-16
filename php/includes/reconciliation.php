<?php
/**
 * Reconciliations — Primelink Management System
 *
 * Bank       Each collection account keeps a cash book: tenant receipts
 *            banked into it, landlord remittances and expenses paid from it,
 *            and entries made straight to it (bank charges, interest,
 *            transfers, salaries…). Lines are ticked off against the bank
 *            statement; deposits not yet credited and payments not yet
 *            presented explain the rest. A reconciliation can be completed
 *            only when nothing is left unexplained, and what it cleared stays
 *            cleared, so the next one starts where it ended.
 *
 * Debtors    Every tenant's balance as at any date, aged by due date, and the
 *            receivables control account in the general ledger proved
 *            against their total, line by line.
 *
 * Creditors  What is owed to landlords, suppliers and the statutory bodies as
 *            at any date, and a creditor's own statement reconciled to our
 *            books item by item.
 *
 * Every reconciliation is kept: who prepared it, the figures, the items that
 * explained the difference, and when it was signed off.
 */

require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/statement_doc.php';
require_once __DIR__ . '/bank_accounts.php';
require_once __DIR__ . '/gl_posting.php';

/** What can be entered straight into a cash book, by direction. */
const BANK_ENTRY_CATEGORIES = [
    'in'  => ['Interest received', 'Transfer in', 'Capital introduced', 'Refund received', 'Other receipt'],
    'out' => ['Bank charges', 'Transfer out', 'Salaries & wages', 'Statutory remittance', 'Supplier payment',
              'Tax payment', 'Owner drawings', 'Other payment'],
];

/** Labels for the kinds of line in a cash book. */
const BANK_LINE_TYPES = [
    'receipt' => 'Receipt',
    'payout'  => 'Landlord remittance',
    'expense' => 'Expense',
    'entry'   => 'Bank entry',
];

/* ═══════════════════════════════════════════════════════════════════════
   SCHEMA
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * The cash-book entries, the register of cleared lines, the reconciliations
 * and their items; and a "paid from" account on remittances and expenses.
 * Table changes would commit an open transaction, so this does nothing
 * inside one: call it first.
 */
function ensureReconciliationSchema(PDO $pdo): void {
    static $done = false;
    if ($done || $pdo->inTransaction()) return;
    $done = true;

    ensureBankAccountSchema($pdo);
    if (!empty($_SESSION['pl_recon_schema_v1'])) return;

    $sqls = [
        "CREATE TABLE IF NOT EXISTS bank_book_entries (
            id                 VARCHAR(36)   NOT NULL PRIMARY KEY,
            bank_account_id    VARCHAR(36)   NOT NULL,
            entry_date         DATE          NOT NULL,
            direction          VARCHAR(3)    NOT NULL,
            amount             DECIMAL(15,2) NOT NULL,
            category           VARCHAR(40)   NOT NULL,
            description        VARCHAR(255)  NOT NULL,
            reference          VARCHAR(80)   NULL,
            counter_account_id VARCHAR(36)   NULL,
            transfer_id        VARCHAR(36)   NULL,
            created_by         VARCHAR(36)   NULL,
            created_at         TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
            KEY idx_bbe_account (bank_account_id, entry_date),
            KEY idx_bbe_transfer (transfer_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS bank_cleared (
            source_type       VARCHAR(12) NOT NULL,
            source_id         VARCHAR(64) NOT NULL,
            bank_account_id   VARCHAR(36) NOT NULL,
            cleared_on        DATE        NOT NULL,
            reconciliation_id VARCHAR(36) NULL,
            created_at        TIMESTAMP   DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (source_type, source_id),
            KEY idx_bc_account (bank_account_id),
            KEY idx_bc_rec (reconciliation_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS reconciliations (
            id                VARCHAR(36)   NOT NULL PRIMARY KEY,
            rec_type          VARCHAR(12)   NOT NULL,
            subject_type      VARCHAR(20)   NULL,
            subject_id        VARCHAR(150)  NULL,
            subject_name      VARCHAR(150)  NULL,
            as_at             DATE          NOT NULL,
            statement_ref     VARCHAR(80)   NULL,
            statement_balance DECIMAL(15,2) NOT NULL DEFAULT 0,
            book_balance      DECIMAL(15,2) NOT NULL DEFAULT 0,
            adjusted_balance  DECIMAL(15,2) NOT NULL DEFAULT 0,
            difference        DECIMAL(15,2) NOT NULL DEFAULT 0,
            status            VARCHAR(12)   NOT NULL DEFAULT 'Draft',
            notes             TEXT          NULL,
            summary_json      MEDIUMTEXT    NULL,
            prepared_by       VARCHAR(36)   NULL,
            completed_by      VARCHAR(36)   NULL,
            completed_at      DATETIME      NULL,
            created_at        TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
            updated_at        TIMESTAMP     NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_rec_subject (rec_type, subject_id, as_at),
            KEY idx_rec_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS reconciliation_items (
            id                INT AUTO_INCREMENT PRIMARY KEY,
            reconciliation_id VARCHAR(36)   NOT NULL,
            item_kind         VARCHAR(20)   NOT NULL,
            item_date         DATE          NULL,
            description       VARCHAR(255)  NOT NULL DEFAULT '',
            reference         VARCHAR(80)   NULL,
            amount            DECIMAL(15,2) NOT NULL DEFAULT 0,
            source_type       VARCHAR(12)   NULL,
            source_id         VARCHAR(64)   NULL,
            KEY idx_ri_rec (reconciliation_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    foreach ($sqls as $sql) {
        try { $pdo->exec($sql); } catch (PDOException $e) { error_log('reconciliation schema: ' . $e->getMessage()); }
    }

    // Where a remittance or an expense was paid from
    ensureColumn($pdo, 'landlord_payouts', 'bank_account_id', 'VARCHAR(36) NULL');
    ensureColumn($pdo, 'landlord_payouts', 'payment_method',  'VARCHAR(50) NULL');
    ensureColumn($pdo, 'expenses',         'bank_account_id', 'VARCHAR(36) NULL');

    $_SESSION['pl_recon_schema_v1'] = 1;
}

/* ═══════════════════════════════════════════════════════════════════════
   SMALL HELPERS
   ═══════════════════════════════════════════════════════════════════════ */

/** Accounting style: 1,234.00 · (1,234.00) · - */
function recMoney(float $v): string {
    $v = round($v, 2);
    if (abs($v) < 0.005) return '-';
    return $v < 0 ? '(' . number_format(-$v, 2) . ')' : number_format($v, 2);
}

/** A posted amount: "1,234.56" → 1234.56; nothing usable → null. */
function recAmount($raw): ?float {
    $s = str_replace([',', ' ', "\u{00A0}"], '', trim((string)$raw));
    if ($s === '' || !is_numeric($s)) return null;
    return round((float)$s, 2);
}

/** A posted date, or null. */
function recDate($raw): ?string {
    return stmtValidDate(is_string($raw) ? $raw : null);
}

function recUserName(PDO $pdo, ?string $userId): string {
    if (!$userId) return '';
    static $cache = [];
    if (isset($cache[$userId])) return $cache[$userId];
    try {
        $st = $pdo->prepare("SELECT full_name FROM profiles WHERE id = ?");
        $st->execute([$userId]);
        return $cache[$userId] = stmtOneLine((string)($st->fetchColumn() ?: ''));
    } catch (PDOException $e) {
        return $cache[$userId] = '';
    }
}

/* ═══════════════════════════════════════════════════════════════════════
   RECONCILIATION RECORDS
   ═══════════════════════════════════════════════════════════════════════ */

function reconciliationById(PDO $pdo, string $id): ?array {
    if ($id === '') return null;
    $st = $pdo->prepare("SELECT * FROM reconciliations WHERE id = ?");
    $st->execute([$id]);
    $r = $st->fetch();
    return $r ?: null;
}

function reconciliationItems(PDO $pdo, string $recId, ?array $kinds = null): array {
    $sql    = "SELECT * FROM reconciliation_items WHERE reconciliation_id = ?";
    $params = [$recId];
    if ($kinds) {
        $sql   .= " AND item_kind IN (" . implode(',', array_fill(0, count($kinds), '?')) . ")";
        $params = array_merge($params, $kinds);
    }
    $st = $pdo->prepare($sql . " ORDER BY item_date, id");
    $st->execute($params);
    return $st->fetchAll();
}

/** The open (draft) reconciliation for a subject, if any. */
function reconciliationDraft(PDO $pdo, string $type, string $subjectId): ?array {
    $st = $pdo->prepare("SELECT * FROM reconciliations WHERE rec_type = ? AND subject_id = ? AND status = 'Draft'
                         ORDER BY created_at DESC LIMIT 1");
    $st->execute([$type, $subjectId]);
    return $st->fetch() ?: null;
}

/** The most recent completed reconciliation for a subject, if any. */
function reconciliationLast(PDO $pdo, string $type, string $subjectId): ?array {
    $st = $pdo->prepare("SELECT * FROM reconciliations WHERE rec_type = ? AND subject_id = ? AND status = 'Completed'
                         ORDER BY as_at DESC, completed_at DESC LIMIT 1");
    $st->execute([$type, $subjectId]);
    return $st->fetch() ?: null;
}

/** Reconciliations, newest first. */
function reconciliationHistory(PDO $pdo, ?string $type = null, ?string $subjectId = null, int $limit = 100): array {
    $where  = [];
    $params = [];
    if ($type)      { $where[] = 'r.rec_type = ?';   $params[] = $type; }
    if ($subjectId) { $where[] = 'r.subject_id = ?'; $params[] = $subjectId; }
    try {
        $st = $pdo->prepare("
            SELECT r.*, pp.full_name AS prepared_name, pc.full_name AS completed_name
            FROM reconciliations r
            LEFT JOIN profiles pp ON pp.id = r.prepared_by
            LEFT JOIN profiles pc ON pc.id = r.completed_by
            " . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . "
            ORDER BY r.as_at DESC, r.created_at DESC
            LIMIT " . max(1, $limit));
        $st->execute($params);
        return $st->fetchAll();
    } catch (PDOException $e) {
        return [];
    }
}

function reconciliationTypeLabel(string $type): string {
    return ['bank' => 'Bank', 'debtors' => 'Debtors control', 'creditor' => 'Creditor statement'][$type] ?? ucfirst($type);
}

/** Where to open a reconciliation. */
function reconciliationUrl(array $r): string {
    return match ($r['rec_type']) {
        'bank'     => 'bank_reconciliation.php?id=' . urlencode($r['id']),
        'creditor' => 'creditor_reconciliation.php?id=' . urlencode($r['id']),
        default    => 'reconciliations.php?tab=debtors&as_at=' . urlencode($r['as_at']) . '&rec=' . urlencode($r['id']),
    };
}

/* ═══════════════════════════════════════════════════════════════════════
   BANK — THE CASH BOOK
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * Every line in a collection account's cash book, oldest first.
 *
 * A tenant payment split across several charges is one deposit, as it is on
 * the bank statement. Each line:
 *   key (type:id), type, id, date, dir (in|out), amount (positive), signed,
 *   doc, ref, description, party, cleared_on, rec_id, deletable
 */
function bankBookLines(PDO $pdo, string $accountId): array {
    $lines = [];

    $cleared = [];
    try {
        $st = $pdo->prepare("SELECT * FROM bank_cleared WHERE bank_account_id = ?");
        $st->execute([$accountId]);
        foreach ($st->fetchAll() as $c) $cleared[$c['source_type'] . ':' . $c['source_id']] = $c;
    } catch (PDOException $e) {}

    // ── Receipts banked here ──────────────────────────────────────────
    // Newest first, as everywhere else, so a split payment carries the same
    // receipt number here as on the tenant's receipt.
    try {
        $st = $pdo->prepare("
            SELECT tr.*, t.full_name AS tenant_name
            FROM transactions tr
            LEFT JOIN tenants t ON t.id = tr.tenant_id
            WHERE tr.bank_account_id = ? AND tr.status = 'Paid'
            ORDER BY tr.transaction_date DESC, tr.created_at DESC
        ");
        $st->execute([$accountId]);
        $groups = [];
        foreach ($st->fetchAll() as $r) {
            $amount = round((float)$r['amount'], 2);
            $group  = trim((string)($r['payment_group'] ?? ''));
            if ($group !== '' && isset($groups[$group])) {
                $lines[$groups[$group]]['signed'] = round($lines[$groups[$group]]['signed'] + $amount, 2);
                continue;
            }
            $ref = stmtOneLine(($r['reference_number'] ?? '') ?: ($r['reference_code'] ?? ''));
            $lines[] = [
                'type'        => 'receipt',
                'id'          => mb_substr($group !== '' ? $group : (string)$r['id'], 0, 64),
                'date'        => substr((string)(($r['transaction_date'] ?? null) ?: $r['created_at']), 0, 10),
                'sort'        => (string)($r['created_at'] ?? ''),
                'signed'      => $amount,
                'doc'         => docNumber(DOC_RECEIPT, (string)$r['id'], (int)($r['revision_no'] ?? 0)),
                'ref'         => $ref,
                'description' => trim(stmtOneLine($r['payment_method'] ?? '') . ' receipt'),
                'party'       => stmtOneLine($r['tenant_name'] ?? '') ?: 'Tenant',
            ];
            if ($group !== '') $groups[$group] = array_key_last($lines);
        }
    } catch (PDOException $e) {
        error_log('cash book: receipts — ' . $e->getMessage());
    }

    // ── Landlord remittances paid from here ───────────────────────────
    try {
        $st = $pdo->prepare("
            SELECT lp.*, l.full_name AS landlord_name
            FROM landlord_payouts lp
            LEFT JOIN landlords l ON l.id = lp.landlord_id
            WHERE lp.bank_account_id = ? AND (lp.status IS NULL OR lp.status = 'Completed')
        ");
        $st->execute([$accountId]);
        foreach ($st->fetchAll() as $r) {
            $period = (!empty($r['period_month']) && !empty($r['period_year']))
                    ? date('M Y', mktime(0, 0, 0, (int)$r['period_month'], 1, (int)$r['period_year'])) : '';
            $lines[] = [
                'type'        => 'payout',
                'id'          => (string)$r['id'],
                'date'        => substr((string)(($r['payout_date'] ?? null) ?: ($r['created_at'] ?? date('Y-m-d'))), 0, 10),
                'sort'        => (string)($r['created_at'] ?? ''),
                'signed'      => -round((float)$r['amount'], 2),
                'doc'         => stmtOneLine(($r['reference_code'] ?? '') ?: ($r['reference_no'] ?? '')),
                'ref'         => stmtOneLine(($r['payment_method'] ?? '') ?: ($r['method'] ?? '')),
                'description' => 'Landlord remittance' . ($period !== '' ? ' — ' . $period : ''),
                'party'       => stmtOneLine($r['landlord_name'] ?? '') ?: 'Landlord',
            ];
        }
    } catch (PDOException $e) {
        error_log('cash book: payouts — ' . $e->getMessage());
    }

    // ── Expenses paid from here ───────────────────────────────────────
    try {
        $st = $pdo->prepare("
            SELECT e.*, p.title AS property_title
            FROM expenses e
            LEFT JOIN properties p ON p.id = e.property_id
            WHERE e.bank_account_id = ?
        ");
        $st->execute([$accountId]);
        foreach ($st->fetchAll() as $r) {
            $lines[] = [
                'type'        => 'expense',
                'id'          => (string)$r['id'],
                'date'        => substr((string)$r['expense_date'], 0, 10),
                'sort'        => (string)($r['created_at'] ?? ''),
                'signed'      => -round((float)$r['amount'], 2),
                'doc'         => '',
                'ref'         => stmtOneLine($r['category'] ?? ''),
                'description' => stmtOneLine($r['description'] ?? '') . (!empty($r['property_title']) ? ' — ' . stmtOneLine($r['property_title']) : ''),
                'party'       => stmtOneLine($r['vendor'] ?? ''),
            ];
        }
    } catch (PDOException $e) {
        error_log('cash book: expenses — ' . $e->getMessage());
    }

    // ── Payroll: net salaries (one line per batch, as the bank shows it),
    //    statutory remittances, staff loans paid out and repaid by hand ──
    foreach (payrollCashBookLines($pdo, $accountId) as $l) $lines[] = $l;

    // ── Entries made straight to the cash book ────────────────────────
    try {
        $st = $pdo->prepare("
            SELECT be.*, ba.name AS counter_name
            FROM bank_book_entries be
            LEFT JOIN bank_accounts ba ON ba.id = be.counter_account_id
            WHERE be.bank_account_id = ?
        ");
        $st->execute([$accountId]);
        foreach ($st->fetchAll() as $r) {
            $amount = round((float)$r['amount'], 2);
            $lines[] = [
                'type'        => 'entry',
                'id'          => (string)$r['id'],
                'date'        => substr((string)$r['entry_date'], 0, 10),
                'sort'        => (string)($r['created_at'] ?? ''),
                'signed'      => $r['direction'] === 'out' ? -$amount : $amount,
                'doc'         => '',
                'ref'         => stmtOneLine($r['reference'] ?? ''),
                'description' => stmtOneLine($r['category']) . ' — ' . stmtOneLine($r['description']),
                'party'       => !empty($r['counter_name']) ? ($r['direction'] === 'out' ? 'To ' : 'From ') . stmtOneLine($r['counter_name']) : '',
            ];
        }
    } catch (PDOException $e) {
        error_log('cash book: entries — ' . $e->getMessage());
    }

    foreach ($lines as $i => $l) {
        $key = $l['type'] . ':' . $l['id'];
        $c   = $cleared[$key] ?? null;
        $lines[$i] += [
            'key'        => $key,
            'dir'        => $l['signed'] < 0 ? 'out' : 'in',
            'amount'     => round(abs($l['signed']), 2),
            'cleared_on' => $c['cleared_on'] ?? null,
            'rec_id'     => $c['reconciliation_id'] ?? null,
        ];
        $lines[$i]['deletable'] = $l['type'] === 'entry' && !$c;
    }

    // Money in before money out on the same day
    usort($lines, function ($a, $b) {
        if ($a['date'] !== $b['date']) return strcmp($a['date'], $b['date']);
        if ($a['dir'] !== $b['dir'])   return $a['dir'] === 'in' ? -1 : 1;
        return strcmp($a['sort'], $b['sort']);
    });
    return $lines;
}

/** The cash book balance at the end of a day. */
function bankBookBalance(array $account, array $lines, string $asAt): float {
    $b = (float)($account['opening_balance'] ?? 0);
    foreach ($lines as $l) if ($l['date'] <= $asAt) $b += $l['signed'];
    return round($b, 2);
}

/**
 * A bank reconciliation's figures for a statement balance and the lines
 * ticked as on the statement.
 *
 *   Balance per bank statement
 *   + deposits in the cash book not yet credited by the bank
 *   − payments in the cash book not yet presented
 *   = adjusted bank balance, which must equal the cash book balance.
 *
 * @param array $ticked line keys => true
 */
function bankRecFigures(array $account, array $lines, string $asAt, float $statement, array $ticked): array {
    $book = (float)($account['opening_balance'] ?? 0);
    $f = ['cleared_in' => 0.0, 'cleared_out' => 0.0, 'outstanding_in' => 0.0, 'outstanding_out' => 0.0,
          'ticked' => [], 'outstanding' => [], 'later' => 0];

    foreach ($lines as $l) {
        if ($l['date'] > $asAt) {
            if (!$l['cleared_on']) $f['later']++;
            continue;
        }
        $book += $l['signed'];
        if ($l['cleared_on']) continue;   // settled on an earlier statement

        if (isset($ticked[$l['key']])) {
            $f[$l['dir'] === 'in' ? 'cleared_in' : 'cleared_out'] += $l['amount'];
            $f['ticked'][] = $l;
        } else {
            $f[$l['dir'] === 'in' ? 'outstanding_in' : 'outstanding_out'] += $l['amount'];
            $f['outstanding'][] = $l;
        }
    }

    $adjusted = $statement + $f['outstanding_in'] - $f['outstanding_out'];
    foreach (['cleared_in', 'cleared_out', 'outstanding_in', 'outstanding_out'] as $k) $f[$k] = round($f[$k], 2);

    return $f + [
        'statement'  => round($statement, 2),
        'book'       => round($book, 2),
        'adjusted'   => round($adjusted, 2),
        'difference' => round($adjusted - $book, 2),
    ];
}

/** Where every collection account stands: book balance, last reconciled, what is waiting. */
function bankReconciliationOverview(PDO $pdo, bool $activeOnly = true): array {
    $out   = [];
    $today = date('Y-m-d');
    $due   = date('Y-m-t', strtotime('first day of last month'));   // last month's statement should be done
    foreach (getBankAccounts($pdo, $activeOnly) as $a) {
        $lines = bankBookLines($pdo, (string)$a['id']);
        $last  = reconciliationLast($pdo, 'bank', (string)$a['id']);
        $draft = reconciliationDraft($pdo, 'bank', (string)$a['id']);

        $open = 0;
        $openNet = 0.0;
        foreach ($lines as $l) {
            if ($l['cleared_on']) continue;
            $open++;
            $openNet += $l['signed'];
        }

        $state = !$last ? 'never' : ($last['as_at'] >= $due ? 'current' : 'due');
        if (!$last && !$lines && abs((float)$a['opening_balance']) < 0.005) $state = 'empty';

        $out[] = [
            'account'   => $a,
            'book'      => bankBookBalance($a, $lines, $today),
            'lines'     => count($lines),
            'open'      => $open,
            'open_net'  => round($openNet, 2),
            'last'      => $last,
            'draft'     => $draft,
            'state'     => $state,
        ];
    }
    return $out;
}

/** Remittances and expenses not yet tied to the account they were paid from. */
function unassignedOutflows(PDO $pdo): array {
    $out = ['payouts' => 0, 'payouts_total' => 0.0, 'expenses' => 0, 'expenses_total' => 0.0];
    try {
        $r = $pdo->query("SELECT COUNT(*) n, COALESCE(SUM(amount), 0) t FROM landlord_payouts
                          WHERE (bank_account_id IS NULL OR bank_account_id = '') AND (status IS NULL OR status = 'Completed')")->fetch();
        $out['payouts'] = (int)$r['n'];
        $out['payouts_total'] = (float)$r['t'];
    } catch (PDOException $e) {}
    try {
        $r = $pdo->query("SELECT COUNT(*) n, COALESCE(SUM(amount), 0) t FROM expenses
                          WHERE bank_account_id IS NULL OR bank_account_id = ''")->fetch();
        $out['expenses'] = (int)$r['n'];
        $out['expenses_total'] = (float)$r['t'];
    } catch (PDOException $e) {}
    return $out;
}

/** The "Paid from" account picker for remittance and expense forms. */
function renderPaidFromSelect(PDO $pdo, array $opts = []): string {
    return renderBankAccountSelect($pdo, $opts + [
        'name'     => 'bank_account_id',
        'label'    => 'Paid From',
        'required' => false,
    ]);
}

/* ═══════════════════════════════════════════════════════════════════════
   DEBTORS — AGED BALANCES
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * Every tenant's balance at the end of a day, split by how long it has been
 * past due. Payments settle the oldest charges first (as on the tenant's
 * statement), so what is still owed is made up of the latest charges.
 *
 * @return array{as_at: string, rows: array, totals: array, debtors: int, in_credit: int}
 *   each row: tenant_id, name, phone, unit, property, property_id, active,
 *   balance, current, d30, d60, d90, over90, last_paid
 */
function agedDebtors(PDO $pdo, string $asAt, ?string $propertyId = null, bool $overdueOnly = false): array {
    $zero   = ['current' => 0.0, 'd30' => 0.0, 'd60' => 0.0, 'd90' => 0.0, 'over90' => 0.0];
    $out    = ['as_at' => $asAt, 'rows' => [], 'totals' => $zero + ['balance' => 0.0, 'owed' => 0.0, 'credit' => 0.0],
               'debtors' => 0, 'in_credit' => 0];

    try {
        $charges = [];
        $st = $pdo->prepare("
            SELECT tenant_id, amount, due_date, created_at FROM invoices
            WHERE tenant_id IS NOT NULL AND status <> 'Cancelled' AND DATE(created_at) <= ?
            ORDER BY created_at DESC
        ");
        $st->execute([$asAt]);
        foreach ($st->fetchAll() as $r) $charges[(string)$r['tenant_id']][] = $r;

        $paid = [];
        $st = $pdo->prepare("
            SELECT tenant_id, COALESCE(SUM(amount), 0) AS paid, MAX(DATE(COALESCE(transaction_date, created_at))) AS last_paid
            FROM transactions
            WHERE tenant_id IS NOT NULL AND status = 'Paid' AND DATE(COALESCE(transaction_date, created_at)) <= ?
            GROUP BY tenant_id
        ");
        $st->execute([$asAt]);
        foreach ($st->fetchAll() as $r) $paid[(string)$r['tenant_id']] = $r;

        // Each tenant's current lease, else the latest
        $place = [];
        $ls = $pdo->query("
            SELECT l.tenant_id, l.status, l.start_date, u.unit_number, p.title AS property_title, p.id AS property_id
            FROM leases l
            JOIN units u      ON u.id = l.unit_id
            JOIN properties p ON p.id = u.property_id
        ")->fetchAll();
        usort($ls, fn($a, $b) => [($b['status'] ?? '') === 'Active', (string)$b['start_date']]
                              <=> [($a['status'] ?? '') === 'Active', (string)$a['start_date']]);
        foreach ($ls as $l) {
            if (!isset($place[(string)$l['tenant_id']])) $place[(string)$l['tenant_id']] = $l;
        }

        $names = [];
        foreach ($pdo->query("SELECT id, full_name, phone FROM tenants")->fetchAll() as $t) $names[(string)$t['id']] = $t;
    } catch (PDOException $e) {
        error_log('aged debtors: ' . $e->getMessage());
        return $out;
    }

    $asAtTs = strtotime($asAt);
    $ids    = array_unique(array_merge(array_keys($charges), array_keys($paid)));

    foreach ($ids as $tid) {
        $charged = 0.0;
        foreach ($charges[$tid] ?? [] as $c) $charged += (float)$c['amount'];
        $balance = round($charged - (float)($paid[$tid]['paid'] ?? 0), 2);
        if (abs($balance) < 0.005) continue;

        $where = $place[$tid] ?? null;
        if ($propertyId && ($where['property_id'] ?? '') !== $propertyId) continue;

        $b = $zero;
        if ($balance > 0) {
            $remaining = $balance;
            foreach ($charges[$tid] ?? [] as $c) {
                if ($remaining <= 0.005) break;
                $take = min($remaining, (float)$c['amount']);
                if ($take <= 0) continue;
                $due  = strtotime((string)($c['due_date'] ?: substr((string)$c['created_at'], 0, 10))) ?: $asAtTs;
                $b[ageingBucket((int)round(($asAtTs - $due) / 86400))] += $take;
                $remaining -= $take;
            }
            if ($remaining > 0.005) $b['current'] += $remaining;
        }
        foreach ($b as $k => $v) $b[$k] = round($v, 2);

        $overdue = $b['d30'] + $b['d60'] + $b['d90'] + $b['over90'];
        if ($overdueOnly && $overdue < 0.005) continue;

        $out['rows'][] = $b + [
            'tenant_id'   => $tid,
            'name'        => stmtOneLine($names[$tid]['full_name'] ?? '') ?: 'Unknown tenant',
            'phone'       => stmtOneLine($names[$tid]['phone'] ?? ''),
            'unit'        => stmtOneLine($where['unit_number'] ?? ''),
            'property'    => stmtOneLine($where['property_title'] ?? ''),
            'property_id' => (string)($where['property_id'] ?? ''),
            'active'      => ($where['status'] ?? '') === 'Active',
            'balance'     => $balance,
            'overdue'     => round($overdue, 2),
            'last_paid'   => (string)($paid[$tid]['last_paid'] ?? ''),
        ];
    }

    usort($out['rows'], fn($a, $b) => $b['balance'] <=> $a['balance']);

    foreach ($out['rows'] as $r) {
        foreach ($zero as $k => $_) $out['totals'][$k] += $r[$k];
        $out['totals']['balance'] += $r['balance'];
        if ($r['balance'] > 0) { $out['totals']['owed'] += $r['balance']; $out['debtors']++; }
        else                   { $out['totals']['credit'] += $r['balance']; $out['in_credit']++; }
    }
    foreach ($out['totals'] as $k => $v) $out['totals'][$k] = round($v, 2);
    return $out;
}

/**
 * The receivables control account proved against the tenant accounts.
 *
 * Balance per tenant accounts (the aged debtors' total)
 *   − balances from before the ledger's start date (never posted)
 *   + token purchases credited to tenant accounts (posted as income, not receivables)
 *   − nil and negative entries (never posted)
 *   + charges and receipts that name no tenant (posted, but on no tenant's account)
 *   = receivables the automatic postings account for
 *   + journals entered by hand to the receivables account
 *   = what the ledger should show; against what it does show.
 */
function debtorsControl(PDO $pdo, string $asAt): array {
    ensureGlSchema($pdo);
    $from  = glCutover($pdo);
    // COALESCE: a receipt with no type is not a token sale, and must not drop out of both sides as NULL
    $token = "(invoice_id IS NULL AND COALESCE(transaction_type, '') LIKE '%Token%')";
    $txDay = "DATE(COALESCE(transaction_date, created_at))";

    $q = function (string $sql, array $params) use ($pdo): float {
        $st = $pdo->prepare($sql);
        $st->execute($params);
        return round((float)$st->fetchColumn(), 2);
    };

    $out = ['as_at' => $asAt, 'from' => $from, 'enabled' => glEnabled($pdo), 'pending' => glPendingCount($pdo),
            'lines' => [], 'sub_ledger' => 0.0, 'expected' => 0.0, 'ledger' => 0.0, 'manual' => 0.0,
            'difference' => 0.0, 'account' => ['code' => '', 'name' => 'Receivables']];

    try {
        $ar = glAccount($pdo, 'receivable');
        $acc = $pdo->prepare("SELECT code, name FROM accounts WHERE id = ?");
        $acc->execute([$ar]);
        $out['account'] = $acc->fetch() ?: $out['account'];

        $S = $q("SELECT COALESCE(SUM(amount), 0) FROM invoices WHERE tenant_id IS NOT NULL AND status <> 'Cancelled' AND DATE(created_at) <= ?", [$asAt])
           - $q("SELECT COALESCE(SUM(amount), 0) FROM transactions WHERE tenant_id IS NOT NULL AND status = 'Paid' AND {$txDay} <= ?", [$asAt]);

        $before = 0.0;
        if ($from !== '') {
            $before = $q("SELECT COALESCE(SUM(amount), 0) FROM invoices
                          WHERE tenant_id IS NOT NULL AND status <> 'Cancelled' AND amount > 0 AND DATE(created_at) < ? AND DATE(created_at) <= ?",
                         [$from, $asAt])
                    - $q("SELECT COALESCE(SUM(amount), 0) FROM transactions
                          WHERE tenant_id IS NOT NULL AND status = 'Paid' AND amount > 0 AND NOT {$token} AND {$txDay} < ? AND {$txDay} <= ?",
                         [$from, $asAt]);
        }
        $tokens = $q("SELECT COALESCE(SUM(amount), 0) FROM transactions
                      WHERE tenant_id IS NOT NULL AND status = 'Paid' AND {$token} AND {$txDay} <= ?", [$asAt]);
        $nil    = $q("SELECT COALESCE(SUM(amount), 0) FROM invoices
                      WHERE tenant_id IS NOT NULL AND status <> 'Cancelled' AND amount <= 0 AND DATE(created_at) <= ?", [$asAt])
                - $q("SELECT COALESCE(SUM(amount), 0) FROM transactions
                      WHERE tenant_id IS NOT NULL AND status = 'Paid' AND amount <= 0 AND NOT {$token} AND {$txDay} <= ?", [$asAt]);
        $since  = $from !== '' ? $from : '1000-01-01';
        $orphan = $q("SELECT COALESCE(SUM(amount), 0) FROM invoices
                      WHERE tenant_id IS NULL AND status <> 'Cancelled' AND amount > 0 AND DATE(created_at) >= ? AND DATE(created_at) <= ?",
                     [$since, $asAt])
                - $q("SELECT COALESCE(SUM(amount), 0) FROM transactions
                      WHERE tenant_id IS NULL AND status = 'Paid' AND amount > 0 AND NOT {$token} AND {$txDay} >= ? AND {$txDay} <= ?",
                     [$since, $asAt]);

        $lineSql = "SELECT COALESCE(SUM(jl.debit - jl.credit), 0)
                    FROM journal_lines jl
                    JOIN journal_entries je ON je.id = jl.journal_entry_id AND je.status IN ('Posted', 'Reversed')
                    WHERE jl.account_id = ? AND je.entry_date <= ?";
        $L      = $q($lineSql, [$ar, $asAt]);
        $manual = $q($lineSql . " AND COALESCE(je.is_system, 0) = 0", [$ar, $asAt]);

        $S        = round($S, 2);
        $expected = round($S - $before + $tokens - $nil + $orphan, 2);

        $lines   = [];
        $lines[] = ['label' => 'Balance per tenant accounts (aged debtors)', 'amount' => $S, 'style' => 'plain', 'always' => true];
        $lines[] = ['label' => 'Less: balances from before the ledger start date' . ($from !== '' ? ' (' . stmtDate($from) . ')' : ''),
                    'amount' => -$before, 'style' => 'plain'];
        $lines[] = ['label' => 'Add: token purchases credited to tenant accounts (posted as income)', 'amount' => $tokens, 'style' => 'plain'];
        $lines[] = ['label' => 'Less: nil and negative entries (not posted)', 'amount' => -$nil, 'style' => 'plain'];
        $lines[] = ['label' => 'Add: charges and receipts with no tenant account', 'amount' => $orphan, 'style' => 'plain'];
        $lines[] = ['label' => 'Receivables accounted for by automatic postings', 'amount' => $expected, 'style' => 'subtotal', 'always' => true];
        $lines[] = ['label' => 'Add: journals entered by hand to this account', 'amount' => $manual, 'style' => 'plain'];
        $lines[] = ['label' => 'Expected ledger balance', 'amount' => round($expected + $manual, 2), 'style' => 'subtotal', 'always' => true];
        $lines[] = ['label' => 'Balance per general ledger — ' . trim(($out['account']['code'] ?? '') . ' ' . ($out['account']['name'] ?? '')),
                    'amount' => $L, 'style' => 'plain', 'always' => true];

        $out['lines']      = array_values(array_filter($lines, fn($l) => !empty($l['always']) || abs($l['amount']) >= 0.005));
        $out['sub_ledger'] = $S;
        $out['expected']   = round($expected + $manual, 2);
        $out['ledger']     = $L;
        $out['manual']     = $manual;
        $out['difference'] = round($L - $expected - $manual, 2);
    } catch (Throwable $e) {
        error_log('debtors control: ' . $e->getMessage());
        $out['error'] = 'The ledger could not be read.';
    }
    return $out;
}

/* ═══════════════════════════════════════════════════════════════════════
   CREDITORS
   ═══════════════════════════════════════════════════════════════════════ */

/** Approved, unpaid job costs owed to a supplier, as at a day. */
function supplierOpenJobs(PDO $pdo, string $asAt, ?string $vendor = null): array {
    $out = [];
    try {
        $st = $pdo->query("
            SELECT m.*, p.title AS property_title, u.unit_number
            FROM maintenance_requests m
            LEFT JOIN units u      ON u.id = m.unit_id
            LEFT JOIN properties p ON p.id = COALESCE(m.property_id, u.property_id)
            WHERE m.cost_status = 'Approved'
        ");
        foreach ($st->fetchAll() as $r) {
            $amount = (float)(($r['actual_cost'] ?? null) ?: ($r['quoted_amount'] ?? 0));
            if ($amount <= 0) continue;
            $date = substr((string)(($r['updated_at'] ?? null) ?: $r['created_at']), 0, 10);
            if ($date > $asAt) continue;
            $name = stmtOneLine($r['vendor_name'] ?? '') ?: 'Supplier not named';
            if ($vendor !== null && strcasecmp($name, $vendor) !== 0) continue;
            $out[] = [
                'id'       => (string)$r['id'],
                'vendor'   => $name,
                'date'     => $date,
                'title'    => stmtOneLine($r['title'] ?? '') ?: 'Maintenance job',
                'where'    => trim(stmtOneLine($r['property_title'] ?? '') . (!empty($r['unit_number']) ? ', Unit ' . stmtOneLine($r['unit_number']) : ''), ', '),
                'amount'   => round($amount, 2),
                'estimate' => empty($r['actual_cost']),
            ];
        }
    } catch (PDOException $e) {
        // No maintenance costing on this install
    }
    usort($out, fn($a, $b) => strcmp($a['date'], $b['date']));
    return $out;
}

/** Statutory deductions withheld and not yet remitted, as at a day, by authority. */
function statutoryCreditors(PDO $pdo, string $asAt): array {
    $out = [];
    $file = __DIR__ . '/payroll_extras.php';
    if (!is_file($file)) return $out;
    require_once $file;
    try {
        ensurePayrollExtras($pdo);
        $st = $pdo->prepare("SELECT * FROM payroll_periods WHERE status = 'Finalised' ORDER BY period_year, period_month");
        $st->execute();
        foreach ($st->fetchAll() as $period) {
            $end = date('Y-m-t', mktime(0, 0, 0, (int)$period['period_month'], 1, (int)$period['period_year']));
            if ($end > $asAt) continue;
            foreach (statutoryPosition($pdo, $period) as $key => $p) {
                if ($p['amount'] <= 0.009) continue;
                $rem      = $p['remittance'];
                $remitted = ($rem && (string)$rem['paid_on'] <= $asAt) ? (float)$rem['amount'] : 0.0;
                $owed     = round($p['amount'] - $remitted, 2);
                if (abs($owed) < 0.005) continue;
                if (!isset($out[$key])) {
                    $out[$key] = ['key' => $key, 'label' => $p['label'], 'body' => $p['body'], 'amount' => 0.0,
                                  'months' => [], 'oldest_due' => $p['due_date']];
                }
                $out[$key]['amount'] += $owed;
                $out[$key]['months'][] = date('M Y', strtotime($end));
                if ($p['due_date'] < $out[$key]['oldest_due']) $out[$key]['oldest_due'] = $p['due_date'];
            }
        }
    } catch (Throwable $e) {
        error_log('statutory creditors: ' . $e->getMessage());
    }
    foreach ($out as $k => $v) $out[$k]['amount'] = round($v['amount'], 2);
    return array_values($out);
}

/**
 * Everyone we owe, as at a day.
 *
 * @return array{as_at: string, groups: array<string, array{label: string, rows: array, total: float}>, total: float}
 *   each row: type (landlord|supplier|statutory), id, name, detail, balance, last
 */
function creditorsListing(PDO $pdo, string $asAt): array {
    $groups = [
        'landlord'  => ['label' => 'Landlords — rent collected not yet remitted', 'rows' => [], 'total' => 0.0],
        'supplier'  => ['label' => 'Suppliers — approved job costs not yet paid', 'rows' => [], 'total' => 0.0],
        'statutory' => ['label' => 'Statutory deductions not yet remitted',       'rows' => [], 'total' => 0.0],
    ];

    try {
        foreach ($pdo->query("SELECT id, full_name, phone FROM landlords ORDER BY full_name")->fetchAll() as $l) {
            $lg  = landlordLedger($pdo, (string)$l['id'], null, null, $asAt);
            $bal = (float)$lg['closing'];
            if (abs($bal) < 0.005 && !$lg['rows']) continue;
            $lastPay = '';
            foreach ($lg['rows'] as $r) if ($r['kind'] === 'payout' && $r['date'] > $lastPay) $lastPay = $r['date'];
            $groups['landlord']['rows'][] = [
                'type'    => 'landlord',
                'id'      => (string)$l['id'],
                'name'    => stmtOneLine($l['full_name'] ?? '') ?: 'Landlord',
                'detail'  => 'LL-' . strtoupper(substr((string)$l['id'], 0, 6)) . (!empty($l['phone']) ? ' · ' . stmtOneLine($l['phone']) : ''),
                'balance' => round($bal, 2),
                'last'    => $lastPay !== '' ? 'Last remitted ' . stmtDate($lastPay) : 'Nothing remitted yet',
            ];
        }
    } catch (PDOException $e) {
        error_log('creditors: landlords — ' . $e->getMessage());
    }

    $byVendor = [];
    foreach (supplierOpenJobs($pdo, $asAt) as $j) {
        $k = mb_strtolower($j['vendor']);
        if (!isset($byVendor[$k])) $byVendor[$k] = ['name' => $j['vendor'], 'amount' => 0.0, 'jobs' => 0, 'oldest' => $j['date']];
        $byVendor[$k]['amount'] += $j['amount'];
        $byVendor[$k]['jobs']++;
        if ($j['date'] < $byVendor[$k]['oldest']) $byVendor[$k]['oldest'] = $j['date'];
    }
    foreach ($byVendor as $v) {
        $groups['supplier']['rows'][] = [
            'type'    => 'supplier',
            'id'      => $v['name'],
            'name'    => $v['name'],
            'detail'  => $v['jobs'] . ' job' . ($v['jobs'] === 1 ? '' : 's') . ' approved',
            'balance' => round($v['amount'], 2),
            'last'    => 'Oldest ' . stmtDate($v['oldest']),
        ];
    }

    foreach (statutoryCreditors($pdo, $asAt) as $s) {
        $groups['statutory']['rows'][] = [
            'type'    => 'statutory',
            'id'      => $s['key'],
            'name'    => $s['label'],
            'detail'  => $s['body'],
            'balance' => $s['amount'],
            'last'    => implode(', ', $s['months']) . ' · due from ' . stmtDate($s['oldest_due']),
        ];
    }

    $total = 0.0;
    foreach ($groups as $k => $g) {
        usort($groups[$k]['rows'], fn($a, $b) => $b['balance'] <=> $a['balance']);
        $groups[$k]['total'] = round(array_sum(array_column($g['rows'], 'balance')), 2);
        $total += $groups[$k]['total'];
    }
    return ['as_at' => $asAt, 'groups' => $groups, 'total' => round($total, 2)];
}

/**
 * Our side of a creditor's account as at a day: the balance and the entries
 * behind it, for reconciling their statement.
 *
 * @param string $type landlord | supplier
 * @return array{name: string, balance: float, rows: array, ok: bool}
 *   each row: date, doc, narration, amount (+ we owe more, − we owe less), balance
 */
function creditorAccount(PDO $pdo, string $type, string $id, string $asAt): array {
    $out = ['name' => '', 'balance' => 0.0, 'rows' => [], 'ok' => false, 'detail' => ''];

    if ($type === 'landlord') {
        $st = $pdo->prepare("SELECT * FROM landlords WHERE id = ?");
        $st->execute([$id]);
        $l = $st->fetch();
        if (!$l) return $out;
        $from = date('Y-m-d', strtotime($asAt . ' -120 days'));
        $lg   = landlordLedger($pdo, $id, null, $from, $asAt);
        $rows = [['date' => $from, 'doc' => '', 'narration' => 'Balance brought forward', 'amount' => null, 'balance' => $lg['opening']]];
        foreach ($lg['rows'] as $r) {
            $rows[] = ['date' => $r['date'], 'doc' => (string)($r['doc_no'] ?? ''),
                       'narration' => (string)($r['narration'] ?? ''), 'amount' => (float)$r['amount'], 'balance' => (float)$r['balance']];
        }
        return ['name' => stmtOneLine($l['full_name'] ?? ''), 'balance' => (float)$lg['closing'], 'rows' => $rows, 'ok' => true,
                'detail' => 'LL-' . strtoupper(substr((string)$l['id'], 0, 6)) . ' · our account with the landlord (last 120 days shown)'];
    }

    if ($type === 'supplier') {
        $jobs = supplierOpenJobs($pdo, $asAt, $id);
        $bal  = 0.0;
        $rows = [];
        foreach ($jobs as $j) {
            $bal   += $j['amount'];
            $rows[] = ['date' => $j['date'], 'doc' => '', 'narration' => $j['title'] . ($j['where'] !== '' ? ' — ' . $j['where'] : '')
                       . ($j['estimate'] ? ' (quoted)' : ''), 'amount' => $j['amount'], 'balance' => round($bal, 2)];
        }
        return ['name' => $id, 'balance' => round($bal, 2), 'rows' => $rows, 'ok' => true,
                'detail' => 'Approved maintenance costs not yet marked paid'];
    }
    return $out;
}

/** Reconciling-item kinds on a creditor's statement, and which way each moves their balance. */
const CREDITOR_ITEM_KINDS = [
    'payment_transit' => ['Payment we made, not yet on their statement', -1],
    'invoice_unbooked'=> ['Their invoice not yet in our books',           -1],
    'credit_pending'  => ['Credit or claim not yet on their statement',   -1],
    'our_charge'      => ['Charge in our books not on their statement',   +1],
    'their_error'     => ['Error on their statement (signed)',             0],
    'other'           => ['Other difference (signed)',                     0],
];

/* ═══════════════════════════════════════════════════════════════════════
   EXCEL
   ═══════════════════════════════════════════════════════════════════════ */

function recXlsxHeader(XlsxSheet $sh, array $company, string $title, string $sub, int $cols): int {
    $sh->set(1, 1, $company['name'], ['bold' => true, 'size' => 15]);
    $sh->merge(1, 1, 1, $cols);
    $sh->set(2, 1, mb_strtoupper($title), ['bold' => true, 'size' => 12, 'color' => '15803D']);
    $sh->merge(2, 1, 2, $cols);
    $sh->set(3, 1, $sub, ['size' => 9, 'color' => '4B5563']);
    $sh->merge(3, 1, 3, $cols);
    $sh->height(1, 22);
    return 5;
}

function exportAgedDebtorsXlsx(PDO $pdo, array $aged, array $control): void {
    require_once __DIR__ . '/xlsx_writer.php';
    $co   = statementCompany($pdo);
    $book = new XlsxWriter();
    $book->title   = 'Aged debtors as at ' . stmtDate($aged['as_at']);
    $book->creator = $co['name'];

    $sh   = $book->addSheet('Aged debtors');
    $head = ['Tenant', 'Phone', 'Unit', 'Property', 'Current', '1-30 days', '31-60 days', '61-90 days', 'Over 90 days', 'Balance', 'Last paid'];
    $n    = count($head);
    $r    = recXlsxHeader($sh, $co, 'Aged debtors', 'Tenant balances as at ' . stmtDate($aged['as_at']) . ' · printed ' . date('d/m/Y H:i'), $n);
    $grid = ['border' => 'all', 'border_color' => 'C7CCD4'];

    foreach ($head as $i => $h) {
        $sh->set($r, $i + 1, $h, ['bold' => true, 'fill' => 'E5E7EB', 'align' => $i >= 4 && $i <= 9 ? 'right' : 'left', 'wrap' => true] + $grid);
    }
    $sh->freeze($r + 1, 2);
    $first = $r + 1;
    foreach ($aged['rows'] as $row) {
        $r++;
        $vals = [$row['name'], $row['phone'], $row['unit'], $row['property'],
                 $row['current'], $row['d30'], $row['d60'], $row['d90'], $row['over90'], $row['balance'],
                 $row['last_paid'] !== '' ? stmtDate($row['last_paid']) : ''];
        foreach ($vals as $i => $v) {
            $money = $i >= 4 && $i <= 9;
            $sh->set($r, $i + 1, $v, ($money ? ['numfmt' => 'money', 'align' => 'right'] : []) + ($i === 9 ? ['bold' => true] : []) + $grid);
        }
    }
    $r++;
    $sh->set($r, 1, 'Total (' . count($aged['rows']) . ' accounts)', ['bold' => true, 'fill' => 'F3F4F6'] + $grid);
    $sh->merge($r, 1, $r, 4, ['fill' => 'F3F4F6'] + $grid);
    for ($c = 5; $c <= 10; $c++) {
        $L = XlsxWriter::col($c);
        $key = ['current', 'd30', 'd60', 'd90', 'over90', 'balance'][$c - 5];
        $sh->set($r, $c, ['f' => "SUM({$L}{$first}:{$L}" . ($r - 1) . ")", 'v' => $aged['totals'][$key]],
                 ['bold' => true, 'numfmt' => 'money', 'align' => 'right', 'fill' => 'F3F4F6'] + $grid);
    }
    $sh->set($r, 11, '', ['fill' => 'F3F4F6'] + $grid);
    foreach ([28, 14, 8, 22, 13, 13, 13, 13, 13, 14, 11] as $i => $w) $sh->width($i + 1, $w);
    $sh->setup['title_rows'] = [5, 5];
    $sh->setup['footer'] = $co['name'] . ' · Aged debtors as at ' . stmtDate($aged['as_at']);

    // The control account proof on its own sheet
    $cs = $book->addSheet('Control account');
    $r  = recXlsxHeader($cs, $co, 'Receivables control reconciliation', 'As at ' . stmtDate($control['as_at']), 2);
    foreach ($control['lines'] as $ln) {
        $strong = $ln['style'] !== 'plain';
        $cs->set($r, 1, $ln['label'], ['bold' => $strong] + $grid);
        $cs->set($r, 2, $ln['amount'], ['numfmt' => 'money', 'align' => 'right', 'bold' => $strong] + $grid);
        $r++;
    }
    $cs->set($r, 1, 'Unexplained difference', ['bold' => true, 'fill' => abs($control['difference']) < 0.005 ? 'DCFCE7' : 'FEE2E2'] + $grid);
    $cs->set($r, 2, $control['difference'], ['bold' => true, 'numfmt' => 'money', 'align' => 'right',
                                              'fill' => abs($control['difference']) < 0.005 ? 'DCFCE7' : 'FEE2E2'] + $grid);
    $cs->width(1, 70);
    $cs->width(2, 18);
    $cs->setup['landscape'] = false;

    $book->download('Aged debtors ' . date('Y-m-d', strtotime($aged['as_at'])) . '.xlsx');
}

function exportCreditorsXlsx(PDO $pdo, array $list): void {
    require_once __DIR__ . '/xlsx_writer.php';
    $co   = statementCompany($pdo);
    $book = new XlsxWriter();
    $book->title   = 'Creditors as at ' . stmtDate($list['as_at']);
    $book->creator = $co['name'];
    $sh   = $book->addSheet('Creditors');
    $r    = recXlsxHeader($sh, $co, 'Creditors listing', 'Amounts owed as at ' . stmtDate($list['as_at']) . ' · printed ' . date('d/m/Y H:i'), 4);
    $grid = ['border' => 'all', 'border_color' => 'C7CCD4'];

    foreach (['Creditor', 'Details', 'Notes', 'Balance owed'] as $i => $h) {
        $sh->set($r, $i + 1, $h, ['bold' => true, 'fill' => 'E5E7EB', 'align' => $i === 3 ? 'right' : 'left'] + $grid);
    }
    $totals = [];
    foreach ($list['groups'] as $g) {
        if (!$g['rows']) continue;
        $r++;
        $sh->set($r, 1, mb_strtoupper($g['label']), ['bold' => true, 'color' => 'FFFFFF', 'fill' => '334155']);
        $sh->merge($r, 1, $r, 4, ['fill' => '334155']);
        $first = $r + 1;
        foreach ($g['rows'] as $row) {
            $r++;
            $sh->set($r, 1, $row['name'], $grid);
            $sh->set($r, 2, $row['detail'], $grid);
            $sh->set($r, 3, $row['last'], $grid);
            $sh->set($r, 4, $row['balance'], ['numfmt' => 'money', 'align' => 'right'] + $grid);
        }
        $r++;
        $sh->set($r, 1, 'Subtotal', ['bold' => true, 'fill' => 'F3F4F6'] + $grid);
        $sh->merge($r, 1, $r, 3, ['fill' => 'F3F4F6'] + $grid);
        $sh->set($r, 4, ['f' => "SUM(D{$first}:D" . ($r - 1) . ")", 'v' => $g['total']],
                 ['bold' => true, 'numfmt' => 'money', 'align' => 'right', 'fill' => 'F3F4F6'] + $grid);
        $totals[] = 'D' . $r;
    }
    $r += 2;
    $sh->set($r, 1, 'Total owed', ['bold' => true, 'size' => 11] + $grid);
    $sh->merge($r, 1, $r, 3, $grid);
    $sh->set($r, 4, ['f' => $totals ? implode('+', $totals) : '0', 'v' => $list['total']],
             ['bold' => true, 'size' => 11, 'numfmt' => 'money', 'align' => 'right', 'border' => ['top' => 'thin', 'bottom' => 'double']]);
    foreach ([32, 42, 40, 16] as $i => $w) $sh->width($i + 1, $w);
    $sh->setup['landscape'] = false;
    $sh->setup['footer'] = $co['name'] . ' · Creditors as at ' . stmtDate($list['as_at']);

    $book->download('Creditors ' . $list['as_at'] . '.xlsx');
}

/* ═══════════════════════════════════════════════════════════════════════
   PRINTED REPORTS
   ═══════════════════════════════════════════════════════════════════════ */

function recReportStyles(): string {
    static $done = false;
    if ($done) return '';
    $done = true;
    return <<<'CSS'
<style>
.rr { background:#fff; color:#111827; font-family:Arial, Helvetica, sans-serif; font-size:12px; line-height:1.45; padding:26px 30px 30px; text-align:left; }
.rr *, .rr *::before, .rr *::after { box-sizing:border-box; }
.rr table { border-collapse:collapse; width:100%; }
.rr-top { display:flex; justify-content:space-between; gap:24px; padding-bottom:12px; border-bottom:2px solid #111827; }
.rr-brand { display:flex; gap:12px; align-items:center; }
.rr-logo { max-height:50px; max-width:120px; object-fit:contain; }
.rr-co { font-size:17px; font-weight:800; }
.rr-addr { font-size:10.5px; color:#4b5563; }
.rr-title { text-align:right; }
.rr-t1 { font-size:17px; font-weight:800; text-transform:uppercase; letter-spacing:.5px; }
.rr-t2 { font-size:12.5px; font-weight:700; color:#15803d; margin-top:2px; }
.rr-info { margin:12px 0 16px; }
.rr-info th { background:#f3f4f6; font-size:9.5px; text-transform:uppercase; letter-spacing:.3px; color:#4b5563; text-align:left;
              padding:5px 8px; border:1px solid #d1d5db; width:16%; }
.rr-info td { padding:5px 8px; border:1px solid #d1d5db; font-weight:700; }
.rr-sum { max-width:640px; border:1px solid #9ca3af; margin-bottom:18px; }
.rr-sum td { padding:6px 10px; border-bottom:1px solid #e5e7eb; }
.rr-sum td.a { text-align:right; white-space:nowrap; width:150px; font-variant-numeric:tabular-nums; }
.rr-sum tr.sub td { font-weight:700; border-top:1px solid #374151; background:#f9fafb; }
.rr-sum tr.tot td { font-weight:800; background:#ecfdf5; border-top:1px solid #111827; border-bottom:3px double #111827; }
.rr-sum tr.bad td { background:#fef2f2; color:#b91c1c; }
.rr h4 { margin:16px 0 6px; font-size:11.5px; text-transform:uppercase; letter-spacing:.4px; }
.rr-list th { background:#e5e7eb; font-size:10px; text-transform:uppercase; letter-spacing:.3px; text-align:left; padding:5px 7px; border:1px solid #c7ccd4; }
.rr-list td { padding:4px 7px; border:1px solid #d9dde3; font-size:11px; }
.rr-list td.m, .rr-list th.m { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; }
.rr-list tfoot td { font-weight:700; background:#f3f4f6; }
.rr-muted { color:#6b7280; }
.rr-notes { margin-top:14px; font-size:11px; color:#374151; white-space:pre-wrap; }
.rr-sign { display:grid; grid-template-columns:repeat(3, 1fr); gap:20px; margin-top:34px; }
.rr-sign div { border-top:1px solid #111827; padding-top:4px; font-size:10px; color:#4b5563; text-transform:uppercase; letter-spacing:.3px; }
.rr-stamp { display:inline-block; padding:2px 8px; border-radius:4px; font-size:10px; font-weight:800; letter-spacing:.4px; text-transform:uppercase; }
.rr-stamp.ok { background:#dcfce7; color:#166534; }
.rr-stamp.draft { background:#fef3c7; color:#92400e; }
.rr-paper { background:#fff; border:1px solid var(--border, #e4e7ec); border-radius:8px; overflow-x:auto;
            box-shadow:0 1px 2px rgba(16,24,40,.04), 0 8px 24px -8px rgba(16,24,40,.10); }
</style>
CSS;
}

/** Letterhead, title and the details grid shared by every reconciliation report. */
function recReportHead(array $co, string $title, string $sub, array $info, string $status): string {
    $e = 'sdEsc';
    $h = '<div class="rr-top"><div class="rr-brand">';
    if (!empty($co['logo'])) $h .= '<img class="rr-logo" src="' . $e($co['logo']) . '" alt="" onerror="this.remove()">';
    $h .= '<div><div class="rr-co">' . $e($co['name']) . '</div><div class="rr-addr">' . $e(implode(' · ', $co['lines'])) . '</div></div></div>';
    $h .= '<div class="rr-title"><div class="rr-t1">' . $e($title) . '</div><div class="rr-t2">' . $e($sub) . '</div>'
        . '<div style="margin-top:4px"><span class="rr-stamp ' . ($status === 'Completed' ? 'ok' : 'draft') . '">'
        . $e($status === 'Completed' ? 'Completed' : 'Draft') . '</span></div></div></div>';
    $h .= '<table class="rr-info">';
    foreach (array_chunk($info, 2, true) as $pair) {
        $h .= '<tr>';
        foreach ($pair as $k => $v) $h .= '<th>' . $e($k) . '</th><td>' . $e($v) . '</td>';
        if (count($pair) === 1) $h .= '<th></th><td></td>';
        $h .= '</tr>';
    }
    return $h . '</table>';
}

/** Summary table rows: [label, amount, class]. */
function recSummaryTable(array $rows): string {
    $h = '<table class="rr-sum">';
    foreach ($rows as [$label, $amount, $cls]) {
        $h .= '<tr class="' . sdEsc($cls) . '"><td>' . sdEsc($label) . '</td><td class="a">' . sdEsc(recMoney((float)$amount)) . '</td></tr>';
    }
    return $h . '</table>';
}

/** A list of cash-book lines. */
function recLineTable(array $lines, string $empty): string {
    if (!$lines) return '<p class="rr-muted" style="font-size:11px">' . sdEsc($empty) . '</p>';
    $h = '<table class="rr-list"><thead><tr><th>Date</th><th>Type</th><th>Document</th><th>Details</th><th>Reference</th><th class="m">Amount</th></tr></thead><tbody>';
    $t = 0.0;
    foreach ($lines as $l) {
        $t += (float)$l['amount'];
        $h .= '<tr><td>' . sdEsc(stmtDate($l['date'])) . '</td><td>' . sdEsc(BANK_LINE_TYPES[$l['type']] ?? $l['type']) . '</td>'
            . '<td>' . sdEsc($l['doc'] ?? '') . '</td>'
            . '<td>' . sdEsc(trim(($l['party'] ?? '') . (($l['party'] ?? '') !== '' && ($l['description'] ?? '') !== '' ? ' — ' : '') . ($l['description'] ?? ''))) . '</td>'
            . '<td>' . sdEsc($l['ref'] ?? '') . '</td><td class="m">' . sdEsc(recMoney((float)$l['amount'])) . '</td></tr>';
    }
    return $h . '</tbody><tfoot><tr><td colspan="5">Total (' . count($lines) . ')</td><td class="m">' . sdEsc(recMoney($t)) . '</td></tr></tfoot></table>';
}

/** A stand-alone page for printing or saving as PDF. */
function recPrintPage(string $title, string $backUrl, string $body): void {
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo sdEsc($title); ?></title>
    <?php echo recReportStyles(); ?>
    <style>
        @page { size: A4; margin: 12mm; }
        html, body { margin: 0; padding: 0; }
        @media screen {
            body { background: #e9ecf1; padding: 64px 16px 32px; font-family: Arial, Helvetica, sans-serif; }
            .rr { max-width: 900px; margin: 0 auto; box-shadow: 0 2px 4px rgba(0,0,0,.06), 0 12px 32px -8px rgba(0,0,0,.18); }
            .rr-bar { position: fixed; inset: 0 0 auto 0; z-index: 10; display: flex; justify-content: space-between; align-items: center;
                      gap: 12px; padding: 10px 20px; background: #16202f; color: #cbd5e1; font-size: 12.5px; }
            .rr-bar a, .rr-bar button { font: inherit; font-weight: 600; padding: 7px 16px; border-radius: 7px; cursor: pointer;
                      text-decoration: none; border: 1px solid #334155; background: transparent; color: #e2e8f0; }
            .rr-bar button { background: #16a34a; border-color: #16a34a; color: #fff; margin-left: 8px; }
        }
        @media print { .rr-bar { display: none !important; } body { background: #fff; } .rr { padding: 0; } }
    </style>
</head>
<body>
    <div class="rr-bar">
        <span><?php echo sdEsc($title); ?></span>
        <span>
            <a href="<?php echo sdEsc($backUrl); ?>">&larr; Back</a>
            <button type="button" onclick="window.print()">Print / Save PDF</button>
        </span>
    </div>
    <?php echo $body; ?>
</body>
</html>
    <?php
}

/**
 * The bank reconciliation statement as a document: summary, then the items
 * that explain it, then what was cleared.
 */
function renderBankRecReport(PDO $pdo, array $rec, array $account, array $outstanding, array $cleared): string {
    $co   = statementCompany($pdo);
    $cur  = $co['currency'];
    $sum  = json_decode((string)($rec['summary_json'] ?? ''), true) ?: [];
    $ins  = array_values(array_filter($outstanding, fn($l) => $l['dir'] === 'in'));
    $outs = array_values(array_filter($outstanding, fn($l) => $l['dir'] === 'out'));

    $info = [
        'Account'         => bankAccountLabel($account),
        'Statement date'  => stmtDate($rec['as_at']),
        'Statement ref.'  => (string)($rec['statement_ref'] ?: '—'),
        'Currency'        => $cur,
        'Prepared by'     => recUserName($pdo, $rec['prepared_by']) ?: '—',
        'Completed'       => $rec['completed_at'] ? date('d/m/Y H:i', strtotime($rec['completed_at'])) . ' — ' . (recUserName($pdo, $rec['completed_by']) ?: '') : 'Not yet',
    ];

    $h  = recReportStyles() . '<div class="rr">';
    $h .= recReportHead($co, 'Bank reconciliation', 'As at ' . stmtDate($rec['as_at']), $info, (string)$rec['status']);
    $h .= recSummaryTable([
        ['Balance as per bank statement', (float)$rec['statement_balance'], ''],
        ['Add: deposits not yet credited by the bank (' . count($ins) . ')', array_sum(array_column($ins, 'amount')), ''],
        ['Less: payments not yet presented (' . count($outs) . ')', -array_sum(array_column($outs, 'amount')), ''],
        ['Adjusted bank balance', (float)$rec['adjusted_balance'], 'sub'],
        ['Balance as per cash book', (float)$rec['book_balance'], ''],
        ['Difference', (float)$rec['difference'], abs((float)$rec['difference']) < 0.005 ? 'tot' : 'tot bad'],
    ]);
    if ($sum) {
        $h .= '<p class="rr-muted" style="font-size:11px;margin:-8px 0 14px">Cleared on this statement: '
            . sdEsc(($sum['cleared_count'] ?? count($cleared)) . ' lines — deposits ' . recMoney((float)($sum['cleared_in'] ?? 0))
            . ', payments ' . recMoney((float)($sum['cleared_out'] ?? 0))) . '.</p>';
    }
    $h .= '<h4>Deposits not yet credited</h4>' . recLineTable($ins, 'None.');
    $h .= '<h4>Payments not yet presented</h4>' . recLineTable($outs, 'None.');
    $h .= '<h4>Cleared on this statement</h4>' . recLineTable($cleared, 'Nothing was cleared on this statement.');
    if (trim((string)$rec['notes']) !== '') $h .= '<h4>Notes</h4><div class="rr-notes">' . sdEsc($rec['notes']) . '</div>';
    $h .= '<div class="rr-sign"><div>Prepared by</div><div>Reviewed by</div><div>Approved by</div></div></div>';
    return $h;
}

/** A creditor statement reconciliation as a document. */
function renderCreditorRecReport(PDO $pdo, array $rec, array $items): string {
    $co   = statementCompany($pdo);
    $kind = $rec['subject_type'] === 'landlord' ? 'Landlord' : 'Supplier';
    $info = [
        $kind            => (string)$rec['subject_name'],
        'Statement date' => stmtDate($rec['as_at']),
        'Their reference'=> (string)($rec['statement_ref'] ?: '—'),
        'Currency'       => $co['currency'],
        'Prepared by'    => recUserName($pdo, $rec['prepared_by']) ?: '—',
        'Completed'      => $rec['completed_at'] ? date('d/m/Y H:i', strtotime($rec['completed_at'])) . ' — ' . (recUserName($pdo, $rec['completed_by']) ?: '') : 'Not yet',
    ];
    $rows = [['Balance as per their statement', (float)$rec['statement_balance'], '']];
    foreach ($items as $it) {
        $label = (CREDITOR_ITEM_KINDS[$it['item_kind']][0] ?? 'Adjustment') . ($it['description'] !== '' ? ' — ' . $it['description'] : '')
               . (!empty($it['reference']) ? ' (' . $it['reference'] . ')' : '') . (!empty($it['item_date']) ? ' ' . stmtDate($it['item_date']) : '');
        $rows[] = [$label, (float)$it['amount'], ''];
    }
    $rows[] = ['Adjusted balance per their statement', (float)$rec['adjusted_balance'], 'sub'];
    $rows[] = ['Balance as per our books', (float)$rec['book_balance'], ''];
    $rows[] = ['Difference', (float)$rec['difference'], abs((float)$rec['difference']) < 0.005 ? 'tot' : 'tot bad'];

    $h  = recReportStyles() . '<div class="rr">';
    $h .= recReportHead($co, 'Creditor statement reconciliation', 'As at ' . stmtDate($rec['as_at']), $info, (string)$rec['status']);
    $h .= recSummaryTable($rows);
    if (trim((string)$rec['notes']) !== '') $h .= '<h4>Notes</h4><div class="rr-notes">' . sdEsc($rec['notes']) . '</div>';
    $h .= '<div class="rr-sign"><div>Prepared by</div><div>Reviewed by</div><div>' . sdEsc($kind) . ' / approved by</div></div></div>';
    return $h;
}
