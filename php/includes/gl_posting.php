<?php
/**
 * General ledger posting — Primelink Management System
 *
 * Billing and receipting are sub-ledgers; the chart of accounts is the
 * general ledger. This module posts every tenant invoice and every confirmed
 * receipt to the general ledger as a balanced double entry:
 *
 *   Invoice raised     Dr Rent Receivable           Cr the income account for the charge
 *                                                   (rent, water, electricity, garbage,
 *                                                   service charge, penalty, other) — or
 *                                                   Security Deposits Payable for a deposit
 *   Payment received   Dr the bank / cash account the money was banked into
 *                         (its linked ledger account, else Cash)
 *                      or Dr Owner Distributions Payable when paid straight to the landlord
 *                                                   Cr Rent Receivable
 *   Token sale         Dr bank / cash               Cr Electricity / Water income
 *
 * Every document has at most one live journal, tracked in gl_postings with
 * the figures it was posted from. When the document changes — corrected,
 * cancelled, its payment reversed or deleted — the live journal is reversed
 * and a new one posted, so the audit trail keeps both and nothing is edited
 * in place.
 *
 * Posting runs inside the same database transaction as the payment or
 * correction that caused it, so the two are saved together or not at all.
 * Documents created in bulk elsewhere (billing runs, penalties, token sales)
 * are caught up automatically whenever the ledger is opened, or on demand.
 */

require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/corrections.php';
require_once __DIR__ . '/bank_accounts.php';

/** Posting rules: key => [what it is for, default code, default account name, type]. */
const GL_RULES = [
    'receivable'      => ['Tenant receivables',                         '1100', 'Rent Receivable',             'Asset'],
    'cash'            => ['Money received (when the bank account has no ledger link)', '1000', 'Cash and Cash Equivalents', 'Asset'],
    'income_rent'     => ['Rent charged',                               '4000', 'Rental Income',               'Revenue'],
    'income_water'    => ['Water charged',                              '4100', 'Water Charges Income',        'Revenue'],
    'income_elec'     => ['Electricity charged and tokens sold',        '4200', 'Electricity Income',          'Revenue'],
    'income_garbage'  => ['Garbage charged',                            '4300', 'Garbage Charges Income',      'Revenue'],
    'income_penalty'  => ['Late payment penalties',                     '4400', 'Late Penalty Income',         'Revenue'],
    'income_service'  => ['Service charge',                             '4500', 'Service Charge Income',       'Revenue'],
    'income_other'    => ['Any other charge',                           '4700', 'Other Income',                'Revenue'],
    'deposit'         => ['Tenant deposits charged',                    '2100', 'Security Deposits Payable',   'Liability'],
    'landlord_direct' => ['Rent paid directly to the landlord',         '2300', 'Owner Distributions Payable', 'Liability'],
    // Payroll
    'pay_salaries'    => ['Payroll — gross salaries, wages, allowances and reimbursements', '5100', 'Salaries & Wages', 'Expense'],
    'pay_employer'    => ['Payroll — employer NSSF, Housing Levy, NITA, pension and cover', '5110', 'Employer Payroll Contributions', 'Expense'],
    'pay_net'         => ['Payroll — net pay owed to staff until paid', '2500', 'Net Salaries Payable',             'Liability'],
    'pay_paye'        => ['Payroll — PAYE withheld',                    '2510', 'PAYE Payable',                     'Liability'],
    'pay_nssf'        => ['Payroll — NSSF, employee and employer',      '2520', 'NSSF Payable',                     'Liability'],
    'pay_shif'        => ['Payroll — SHIF withheld',                    '2530', 'SHIF Payable',                     'Liability'],
    'pay_ahl'         => ['Payroll — Housing Levy, employee and employer', '2540', 'Housing Levy Payable',          'Liability'],
    'pay_nita'        => ['Payroll — NITA levy',                        '2550', 'NITA Levy Payable',                'Liability'],
    'pay_helb'        => ['Payroll — HELB deductions',                  '2560', 'HELB Payable',                     'Liability'],
    'pay_pension'     => ['Payroll — pension contributions',            '2570', 'Pension Contributions Payable',    'Liability'],
    'pay_other'       => ['Payroll — SACCO, welfare, union and other deductions', '2580', 'Other Payroll Deductions Payable', 'Liability'],
    'pay_loans'       => ['Staff loans and salary advances',            '1450', 'Staff Loans & Advances',           'Asset'],
    'pay_writeoff'    => ['Staff loans written off',                    '5900', 'Other Expenses',                   'Expense'],
];

/** The chart a fresh install starts with. */
const GL_DEFAULT_CHART = [
    ['1000', 'Cash and Cash Equivalents',   'Asset'],
    ['1100', 'Rent Receivable',             'Asset'],
    ['1200', 'Security Deposits Held',      'Asset'],
    ['1300', 'Prepaid Expenses',            'Asset'],
    ['1400', 'Other Receivables',           'Asset'],
    ['1500', 'Property & Equipment',        'Asset'],
    ['1600', 'Accumulated Depreciation',    'Asset'],
    ['2000', 'Accounts Payable',            'Liability'],
    ['2100', 'Security Deposits Payable',   'Liability'],
    ['2200', 'Accrued Liabilities',         'Liability'],
    ['2300', 'Owner Distributions Payable', 'Liability'],
    ['3000', "Owner's Capital",             'Equity'],
    ['3100', 'Retained Earnings',           'Equity'],
    ['3200', 'Owner Draws / Withdrawals',   'Equity'],
    ['4000', 'Rental Income',               'Revenue'],
    ['4100', 'Water Charges Income',        'Revenue'],
    ['4200', 'Electricity Income',          'Revenue'],
    ['4300', 'Garbage Charges Income',      'Revenue'],
    ['4400', 'Late Penalty Income',         'Revenue'],
    ['4500', 'Service Charge Income',       'Revenue'],
    ['4600', 'Management Fee Income',       'Revenue'],
    ['4700', 'Other Income',                'Revenue'],
    ['5000', 'Repairs & Maintenance',       'Expense'],
    ['5100', 'Salaries & Wages',            'Expense'],
    ['5200', 'Management Fees',             'Expense'],
    ['5300', 'Utilities (Company Paid)',    'Expense'],
    ['5400', 'Insurance',                   'Expense'],
    ['5500', 'Property Tax & Rates',        'Expense'],
    ['5600', 'Advertising & Marketing',     'Expense'],
    ['5700', 'Bank Charges',                'Expense'],
    ['5800', 'Depreciation',                'Expense'],
    ['5900', 'Other Expenses',              'Expense'],
];

/* ═══════════════════════════════════════════════════════════════════════
   SCHEMA & SETTINGS
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * Create the ledger tables and the posting register. Table changes would
 * commit a transaction that is open, so this does nothing inside one —
 * call it before beginning a transaction.
 */
function ensureGlSchema(PDO $pdo): void {
    static $done = false;
    if ($done || $pdo->inTransaction()) return;
    $done = true;

    $sqls = [
        "CREATE TABLE IF NOT EXISTS accounts (
            id VARCHAR(36) NOT NULL PRIMARY KEY, code VARCHAR(20) NOT NULL UNIQUE,
            name VARCHAR(100) NOT NULL, type ENUM('Asset','Liability','Equity','Revenue','Expense') NOT NULL,
            description TEXT NULL, is_active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS journal_entries (
            id VARCHAR(36) NOT NULL PRIMARY KEY, entry_date DATE NOT NULL,
            reference VARCHAR(50) NOT NULL, narration TEXT NOT NULL,
            status ENUM('Draft','Posted','Reversed') NOT NULL DEFAULT 'Draft',
            total_amount DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            reversed_entry_id VARCHAR(36) NULL, created_by VARCHAR(36) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, posted_at DATETIME NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS journal_lines (
            id VARCHAR(36) NOT NULL PRIMARY KEY, journal_entry_id VARCHAR(36) NOT NULL,
            account_id VARCHAR(36) NOT NULL, description VARCHAR(255) NULL,
            debit DECIMAL(15,2) NOT NULL DEFAULT 0.00, credit DECIMAL(15,2) NOT NULL DEFAULT 0.00,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_jl_entry (journal_entry_id), KEY idx_jl_account (account_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS gl_postings (
            id               VARCHAR(36)   NOT NULL PRIMARY KEY,
            source_type      VARCHAR(20)   NOT NULL,
            source_id        VARCHAR(36)   NOT NULL,
            journal_entry_id VARCHAR(36)   NOT NULL,
            amount           DECIMAL(15,2) NOT NULL,
            entry_date       DATE          NOT NULL,
            k1               VARCHAR(255)  NOT NULL DEFAULT '',
            k2               VARCHAR(255)  NOT NULL DEFAULT '',
            k3               VARCHAR(255)  NOT NULL DEFAULT '',
            k4               VARCHAR(255)  NOT NULL DEFAULT '',
            posted_at        TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_gl_source (source_type, source_id),
            KEY idx_gl_journal (journal_entry_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    foreach ($sqls as $sql) {
        try { $pdo->exec($sql); } catch (PDOException $e) { error_log('gl schema: ' . $e->getMessage()); }
    }

    if (empty($_SESSION['pl_gl_schema_v1'])) {
        ensureColumn($pdo, 'journal_entries', 'source_type', 'VARCHAR(20) NULL');
        ensureColumn($pdo, 'journal_entries', 'source_id',   'VARCHAR(36) NULL');
        ensureColumn($pdo, 'journal_entries', 'is_system',   'TINYINT(1) NOT NULL DEFAULT 0');
        try { $pdo->exec("CREATE INDEX idx_je_source ON journal_entries (source_type, source_id)"); } catch (PDOException $e) {}
        ensureTransactionColumns($pdo);
        ensureBankAccountSchema($pdo);
        $_SESSION['pl_gl_schema_v1'] = 1;
    }

    try {
        if ((int)$pdo->query("SELECT COUNT(*) FROM accounts")->fetchColumn() === 0) {
            $ins = $pdo->prepare("INSERT IGNORE INTO accounts (id, code, name, type) VALUES (?, ?, ?, ?)");
            foreach (GL_DEFAULT_CHART as [$code, $name, $type]) $ins->execute([generateUUID(), $code, $name, $type]);
        }
    } catch (PDOException $e) {}
}

/** What an automatic journal was posted from, in words, for the journals page. */
function glSourceLabel(?string $type): string {
    return [
        'invoice'   => 'a tenant invoice',
        'receipt'   => 'a tenant receipt',
        'payroll'   => 'an approved payroll',
        'salarypay' => 'salaries paid',
        'statremit' => 'a statutory remittance',
        'loandisb'  => 'a staff loan paid out',
        'loanwo'    => 'a staff loan written off',
        'loanrepay' => 'a staff loan repayment',
    ][(string)$type] ?? 'the system';
}

function glEnabled(PDO $pdo): bool {
    return getSetting($pdo, 'gl_auto_post', '1') !== '0';
}

/** Documents dated before this are left out of the ledger ('' = everything). */
function glCutover(PDO $pdo): string {
    $d = trim(getSetting($pdo, 'gl_post_from', ''));
    return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : '';
}

/** The ledger account a posting rule uses: the one chosen in settings, else the default code (created if missing). */
function glAccount(PDO $pdo, string $rule): string {
    static $cache = [];
    if (isset($cache[$rule])) return $cache[$rule];
    [, $code, $name, $type] = GL_RULES[$rule] ?? GL_RULES['income_other'];

    $mapped = trim(getSetting($pdo, 'gl_map_' . $rule, ''));
    if ($mapped !== '' && ($id = glValidAccount($pdo, $mapped))) return $cache[$rule] = $id;

    $st = $pdo->prepare("SELECT id FROM accounts WHERE code = ? LIMIT 1");
    $st->execute([$code]);
    if ($id = $st->fetchColumn()) return $cache[$rule] = (string)$id;

    $id = generateUUID();
    $pdo->prepare("INSERT INTO accounts (id, code, name, type, description) VALUES (?, ?, ?, ?, ?)")
        ->execute([$id, $code, $name, $type, 'Created for automatic posting']);
    return $cache[$rule] = $id;
}

function glValidAccount(PDO $pdo, ?string $id): ?string {
    if (!$id) return null;
    $st = $pdo->prepare("SELECT id FROM accounts WHERE id = ?");
    $st->execute([$id]);
    $found = $st->fetchColumn();
    return $found ? (string)$found : null;
}

/** Which income account a charge or receipt type belongs to. */
function glCategory(?string $type): string {
    $t = strtolower(trim((string)$type));
    if ($t === '')                                                                  return 'rent';
    if (str_contains($t, 'deposit'))                                                return 'deposit';
    if (str_contains($t, 'penalt') || str_contains($t, 'late'))                     return 'penalty';
    if (str_contains($t, 'electric') || str_contains($t, 'power') || str_contains($t, 'kplc')) return 'elec';
    if (str_contains($t, 'water'))                                                  return 'water';
    if (str_contains($t, 'garbage') || str_contains($t, 'refuse') || str_contains($t, 'waste')) return 'garbage';
    if (str_contains($t, 'service'))                                                return 'service';
    if (str_contains($t, 'rent'))                                                   return 'rent';
    return 'other';
}

/** Run inside the caller's transaction, or in one of our own. */
function glTx(PDO $pdo, callable $fn) {
    if ($pdo->inTransaction()) return $fn();
    $pdo->beginTransaction();
    try {
        $out = $fn();
        $pdo->commit();
        return $out;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/* ═══════════════════════════════════════════════════════════════════════
   WHAT A DOCUMENT POSTS
   ═══════════════════════════════════════════════════════════════════════ */

function glLoadInvoice(PDO $pdo, string $id): ?array {
    $st = $pdo->prepare("
        SELECT i.*, t.full_name AS tenant_name, u.unit_number, p.title AS property_title
        FROM invoices i
        LEFT JOIN tenants t    ON t.id = i.tenant_id
        LEFT JOIN leases l     ON l.id = i.lease_id
        LEFT JOIN units u      ON u.id = l.unit_id
        LEFT JOIN properties p ON p.id = u.property_id
        WHERE i.id = ?
    ");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function glLoadReceipt(PDO $pdo, string $id): ?array {
    $st = $pdo->prepare("
        SELECT tr.*, t.full_name AS tenant_name, ba.ledger_account_id, ba.name AS bank_name
        FROM transactions tr
        LEFT JOIN tenants t        ON t.id  = tr.tenant_id
        LEFT JOIN bank_accounts ba ON ba.id = tr.bank_account_id
        WHERE tr.id = ?
    ");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** The figures a posting depends on; a change to any of them means re-posting. */
function glKeys(string $type, array $r): array {
    if ($type === 'invoice') {
        return [
            'amount' => round((float)$r['amount'], 2),
            'date'   => substr((string)$r['created_at'], 0, 10),
            'k1'     => mb_substr((string)($r['invoice_type'] ?? ''), 0, 255),
            'k2'     => (string)($r['tenant_id'] ?? ''),
            'k3'     => '',
            'k4'     => '',
        ];
    }
    return [
        'amount' => round((float)$r['amount'], 2),
        'date'   => substr((string)(($r['transaction_date'] ?? null) ?: $r['created_at']), 0, 10),
        'k1'     => (string)($r['bank_account_id'] ?? ''),
        'k2'     => (string)($r['invoice_id'] ?? ''),
        'k3'     => mb_substr((string)($r['payment_method'] ?? ''), 0, 255),
        'k4'     => mb_substr((string)($r['transaction_type'] ?? ''), 0, 255),
    ];
}

function glInScope(PDO $pdo, string $date): bool {
    $from = glCutover($pdo);
    return $from === '' || $date >= $from;
}

/** Journal for an invoice, or null when it should not be in the ledger. */
function glInvoicePlan(PDO $pdo, array $i): ?array {
    if (($i['status'] ?? '') === 'Cancelled' || (float)$i['amount'] <= 0) return null;
    $date = substr((string)$i['created_at'], 0, 10);
    if (!glInScope($pdo, $date)) return null;

    $cat    = glCategory($i['invoice_type'] ?? '');
    $credit = glAccount($pdo, $cat === 'deposit' ? 'deposit' : 'income_' . $cat);
    $debit  = glAccount($pdo, 'receivable');
    $amount = round((float)$i['amount'], 2);
    $doc    = docNumber(DOC_INVOICE, (string)$i['id'], (int)($i['revision_no'] ?? 0));
    $type   = trim((string)($i['invoice_type'] ?? '')) ?: 'Charge';
    $who    = trim((string)($i['tenant_name'] ?? '')) ?: 'Tenant';
    $where  = trim((!empty($i['unit_number']) ? 'Unit ' . $i['unit_number'] : '') . (!empty($i['property_title']) ? ', ' . $i['property_title'] : ''), ', ');

    return [
        'date'      => $date,
        'reference' => $doc,
        'amount'    => $amount,
        'narration' => "{$type} invoice {$doc} — {$who}" . ($where !== '' ? " ({$where})" : ''),
        'lines'     => [
            [$debit,  $amount, 0.0,     "{$type} due from {$who}"],
            [$credit, 0.0,     $amount, "{$type} charged — {$doc}"],
        ],
    ];
}

/** Journal for a receipt, or null when it should not be in the ledger (not confirmed, nil, before cut-over). */
function glReceiptPlan(PDO $pdo, array $t): ?array {
    if (($t['status'] ?? '') !== 'Paid' || (float)$t['amount'] <= 0) return null;
    $date = substr((string)(($t['transaction_date'] ?? null) ?: $t['created_at']), 0, 10);
    if (!glInScope($pdo, $date)) return null;

    $amount = round((float)$t['amount'], 2);
    $method = trim((string)($t['payment_method'] ?? ''));
    $direct = stripos($method, 'landlord') !== false;
    $debit  = $direct ? glAccount($pdo, 'landlord_direct')
                      : (glValidAccount($pdo, $t['ledger_account_id'] ?? null) ?? glAccount($pdo, 'cash'));

    // A token is bought outright: no invoice was raised, so it is income straight away
    $token  = empty($t['invoice_id']) && stripos((string)($t['transaction_type'] ?? ''), 'token') !== false;
    $cat    = glCategory($t['transaction_type'] ?? '');
    $credit = $token ? glAccount($pdo, in_array($cat, ['elec', 'water'], true) ? 'income_' . $cat : 'income_other')
                     : glAccount($pdo, 'receivable');

    $doc  = docNumber(DOC_RECEIPT, (string)$t['id'], (int)($t['revision_no'] ?? 0));
    $who  = trim((string)($t['tenant_name'] ?? '')) ?: 'Tenant';
    $ref  = trim((string)(($t['reference_number'] ?? '') ?: ($t['reference_code'] ?? '')));
    $how  = trim($method . ($ref !== '' ? ' ' . $ref : ''));
    $into = $direct ? 'paid directly to landlord' : (!empty($t['bank_name']) ? 'into ' . $t['bank_name'] : '');

    return [
        'date'      => $date,
        'reference' => $doc,
        'amount'    => $amount,
        'narration' => ($token ? 'Token sale ' : 'Receipt ') . "{$doc} — {$who}"
                     . ($how !== '' || $into !== '' ? ' (' . trim($how . ($how !== '' && $into !== '' ? ', ' : '') . $into) . ')' : ''),
        'lines'     => [
            [$debit,  $amount, 0.0,     $direct ? "Paid to landlord by {$who}" : "Received from {$who}"],
            [$credit, 0.0,     $amount, $token ? ((string)$t['transaction_type'] . ' sold') : "Settles {$who}'s account"],
        ],
    ];
}

/* ═══════════════════════════════════════════════════════════════════════
   POSTING
   ═══════════════════════════════════════════════════════════════════════ */

function glPostJournal(PDO $pdo, array $plan, string $sourceType, string $sourceId): string {
    $id = generateUUID();
    $pdo->prepare("INSERT INTO journal_entries
                       (id, entry_date, reference, narration, status, total_amount, created_by, posted_at, source_type, source_id, is_system)
                   VALUES (?, ?, ?, ?, 'Posted', ?, ?, NOW(), ?, ?, 1)")
        ->execute([$id, $plan['date'], mb_substr($plan['reference'], 0, 50), $plan['narration'], $plan['amount'],
                   $_SESSION['user_id'] ?? null, $sourceType, $sourceId]);

    $line = $pdo->prepare("INSERT INTO journal_lines (id, journal_entry_id, account_id, description, debit, credit) VALUES (?, ?, ?, ?, ?, ?)");
    $dr = 0.0; $cr = 0.0;
    foreach ($plan['lines'] as [$account, $debit, $credit, $desc]) {
        $line->execute([generateUUID(), $id, $account, mb_substr($desc, 0, 255), $debit, $credit]);
        $dr += $debit; $cr += $credit;
    }
    if (abs($dr - $cr) > 0.001) throw new RuntimeException('Unbalanced automatic journal for ' . $plan['reference']);
    return $id;
}

/**
 * Reverse a posted journal with an equal and opposite one, dated with the
 * original so the period it hit is corrected, and mark the original Reversed.
 */
function glReverseJournal(PDO $pdo, string $journalId, string $why): void {
    $st = $pdo->prepare("SELECT * FROM journal_entries WHERE id = ?");
    $st->execute([$journalId]);
    $e = $st->fetch();
    if (!$e || $e['status'] !== 'Posted') return;   // already reversed, or gone

    $ls = $pdo->prepare("SELECT * FROM journal_lines WHERE journal_entry_id = ?");
    $ls->execute([$journalId]);
    $lines = $ls->fetchAll();

    $rid = generateUUID();
    $pdo->prepare("INSERT INTO journal_entries
                       (id, entry_date, reference, narration, status, total_amount, reversed_entry_id, created_by, posted_at, source_type, source_id, is_system)
                   VALUES (?, ?, ?, ?, 'Posted', ?, ?, ?, NOW(), ?, ?, 1)")
        ->execute([$rid, $e['entry_date'], mb_substr('REV-' . $e['reference'], 0, 50),
                   'Reversal of ' . $e['reference'] . ' — ' . $why . ' (' . date('d/m/Y') . ')',
                   $e['total_amount'], $journalId, $_SESSION['user_id'] ?? null, $e['source_type'] ?? null, $e['source_id'] ?? null]);

    $ins = $pdo->prepare("INSERT INTO journal_lines (id, journal_entry_id, account_id, description, debit, credit) VALUES (?, ?, ?, ?, ?, ?)");
    foreach ($lines as $l) {
        $ins->execute([generateUUID(), $rid, $l['account_id'], mb_substr('Reversal: ' . ($l['description'] ?? ''), 0, 255), $l['credit'], $l['debit']]);
    }
    $pdo->prepare("UPDATE journal_entries SET status = 'Reversed' WHERE id = ?")->execute([$journalId]);
}

/**
 * Bring one document's ledger posting up to date: post it if it is new,
 * reverse and re-post it if it changed, reverse it if it was cancelled,
 * unconfirmed or deleted. Returns true when anything was written.
 *
 * Safe to call inside the caller's transaction — that is how payments and
 * corrections post atomically.
 *
 * @param string $type 'invoice' | 'receipt'
 */
function glSync(PDO $pdo, string $type, string $id): bool {
    if (!glEnabled($pdo) || $id === '' || !in_array($type, ['invoice', 'receipt'], true)) return false;
    ensureGlSchema($pdo);

    return (bool)glTx($pdo, function () use ($pdo, $type, $id) {
        $row  = $type === 'invoice' ? glLoadInvoice($pdo, $id) : glLoadReceipt($pdo, $id);
        $plan = $row ? ($type === 'invoice' ? glInvoicePlan($pdo, $row) : glReceiptPlan($pdo, $row)) : null;
        $keys = $row ? glKeys($type, $row) : null;

        $st = $pdo->prepare("SELECT * FROM gl_postings WHERE source_type = ? AND source_id = ? FOR UPDATE");
        $st->execute([$type, $id]);
        $cur = $st->fetch() ?: null;

        if ($cur && $plan && $keys
            && abs((float)$cur['amount'] - $keys['amount']) < 0.005 && (string)$cur['entry_date'] === $keys['date']
            && $cur['k1'] === $keys['k1'] && $cur['k2'] === $keys['k2'] && $cur['k3'] === $keys['k3'] && $cur['k4'] === $keys['k4']) {
            return false;   // already posted as it stands
        }
        if (!$cur && !$plan) return false;

        if ($cur) {
            glReverseJournal($pdo, (string)$cur['journal_entry_id'],
                $plan ? 'document corrected' : ($row ? 'document cancelled or no longer confirmed' : 'document deleted'));
        }

        if (!$plan) {
            $pdo->prepare("DELETE FROM gl_postings WHERE id = ?")->execute([$cur['id']]);
            return true;
        }

        $jid = glPostJournal($pdo, $plan, $type, $id);
        if ($cur) {
            $pdo->prepare("UPDATE gl_postings SET journal_entry_id = ?, amount = ?, entry_date = ?, k1 = ?, k2 = ?, k3 = ?, k4 = ?, posted_at = NOW()
                           WHERE id = ?")
                ->execute([$jid, $keys['amount'], $keys['date'], $keys['k1'], $keys['k2'], $keys['k3'], $keys['k4'], $cur['id']]);
        } else {
            $pdo->prepare("INSERT INTO gl_postings (id, source_type, source_id, journal_entry_id, amount, entry_date, k1, k2, k3, k4)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
                ->execute([generateUUID(), $type, $id, $jid, $keys['amount'], $keys['date'], $keys['k1'], $keys['k2'], $keys['k3'], $keys['k4']]);
        }
        return true;
    });
}

/* ═══════════════════════════════════════════════════════════════════════
   CATCHING UP
   ═══════════════════════════════════════════════════════════════════════ */

/** SQL for documents whose ledger posting is missing, out of date, or should no longer be there. */
function glStaleSql(string $what): string {
    $inv = "FROM invoices i
            LEFT JOIN gl_postings g ON g.source_type = 'invoice' AND g.source_id = i.id
            WHERE (i.status <> 'Cancelled' AND i.amount > 0 AND DATE(i.created_at) >= ?
                   AND (g.id IS NULL OR g.amount <> ROUND(i.amount, 2) OR g.entry_date <> DATE(i.created_at)
                        OR g.k1 <> COALESCE(i.invoice_type, '') OR g.k2 <> COALESCE(i.tenant_id, '')))
               OR (g.id IS NOT NULL AND (i.status = 'Cancelled' OR i.amount <= 0 OR DATE(i.created_at) < ?))";
    $rec = "FROM transactions t
            LEFT JOIN gl_postings g ON g.source_type = 'receipt' AND g.source_id = t.id
            WHERE (t.status = 'Paid' AND t.amount > 0 AND DATE(COALESCE(t.transaction_date, t.created_at)) >= ?
                   AND (g.id IS NULL OR g.amount <> ROUND(t.amount, 2) OR g.entry_date <> DATE(COALESCE(t.transaction_date, t.created_at))
                        OR g.k1 <> COALESCE(t.bank_account_id, '') OR g.k2 <> COALESCE(t.invoice_id, '')
                        OR g.k3 <> COALESCE(t.payment_method, '') OR g.k4 <> COALESCE(t.transaction_type, '')))
               OR (g.id IS NOT NULL AND (COALESCE(t.status, '') <> 'Paid' OR t.amount <= 0
                                         OR DATE(COALESCE(t.transaction_date, t.created_at)) < ?))";
    $orphan = "FROM gl_postings g
               LEFT JOIN invoices i     ON g.source_type = 'invoice' AND i.id = g.source_id
               LEFT JOIN transactions t ON g.source_type = 'receipt' AND t.id = g.source_id
               WHERE (g.source_type = 'invoice' AND i.id IS NULL) OR (g.source_type = 'receipt' AND t.id IS NULL)";
    return ['invoice' => $inv, 'receipt' => $rec, 'orphan' => $orphan][$what];
}

/** How many documents are waiting to be posted or re-posted. */
function glPendingCount(PDO $pdo): int {
    if (!glEnabled($pdo)) return 0;
    $from = glCutover($pdo) ?: '1000-01-01';
    $n = 0;
    try {
        foreach (['invoice', 'receipt'] as $w) {
            $st = $pdo->prepare('SELECT COUNT(*) ' . glStaleSql($w));
            $st->execute([$from, $from]);
            $n += (int)$st->fetchColumn();
        }
        $n += (int)$pdo->query('SELECT COUNT(*) ' . glStaleSql('orphan'))->fetchColumn();
    } catch (PDOException $e) {
        error_log('gl pending: ' . $e->getMessage());
    }
    return $n;
}

/**
 * Post everything that is missing or out of date — bulk billing, token
 * sales, history from before automatic posting, deleted documents.
 * Each document is posted in its own transaction, so one bad record cannot
 * hold up the rest.
 *
 * @return array{synced: int, errors: int, remaining: int}
 */
function glCatchUp(PDO $pdo, int $limit = 300): array {
    $out = ['synced' => 0, 'errors' => 0, 'remaining' => 0];
    if (!glEnabled($pdo) || $pdo->inTransaction()) return $out;
    ensureGlSchema($pdo);

    $from  = glCutover($pdo) ?: '1000-01-01';
    $limit = max(1, $limit);
    $todo  = [];
    try {
        foreach (['invoice' => 'i.id', 'receipt' => 't.id'] as $type => $col) {
            $st = $pdo->prepare("SELECT {$col} AS id " . glStaleSql($type) . " LIMIT " . (int)$limit);
            $st->execute([$from, $from]);
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) $todo[] = [$type, (string)$id];
        }
        foreach ($pdo->query("SELECT g.source_type, g.source_id " . glStaleSql('orphan') . " LIMIT " . (int)$limit)->fetchAll() as $r) {
            $todo[] = [(string)$r['source_type'], (string)$r['source_id']];
        }
    } catch (PDOException $e) {
        error_log('gl catch-up: ' . $e->getMessage());
        return $out;
    }

    foreach (array_slice($todo, 0, $limit) as [$type, $id]) {
        try {
            if (glSync($pdo, $type, $id)) $out['synced']++;
        } catch (Throwable $e) {
            $out['errors']++;
            error_log("gl catch-up {$type} {$id}: " . $e->getMessage());
        }
    }
    $out['remaining'] = glPendingCount($pdo);
    return $out;
}

/**
 * For handlers that raise documents in bulk (bulk invoicing, billing runs,
 * penalties): once the request has done its own work, post whatever it
 * created. Runs after the handler exits, outside its transactions.
 */
function glCatchUpOnExit(PDO $pdo): void {
    static $registered = false;
    if ($registered) return;
    $registered = true;
    register_shutdown_function(function () use ($pdo) {
        try { glCatchUp($pdo, 500); } catch (Throwable $e) { error_log('gl catch-up on exit: ' . $e->getMessage()); }
    });
}

/* ═══════════════════════════════════════════════════════════════════════
   CHECKING THE LEDGER AGAINST BILLING
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * Receivables per the ledger against receivables per tenant accounts, and
 * what has been posted. The two receivable figures agree when every
 * document is posted and nobody has journalled by hand into the receivable
 * account.
 */
function glReconciliation(PDO $pdo): array {
    ensureGlSchema($pdo);
    $from = glCutover($pdo) ?: '1000-01-01';
    $out  = ['ledger_ar' => 0.0, 'billing_ar' => 0.0, 'difference' => 0.0, 'invoices' => 0, 'receipts' => 0,
             'last' => null, 'pending' => glPendingCount($pdo)];
    try {
        $ar = glAccount($pdo, 'receivable');
        $st = $pdo->prepare("SELECT COALESCE(SUM(jl.debit - jl.credit), 0)
                             FROM journal_lines jl
                             JOIN journal_entries je ON je.id = jl.journal_entry_id AND je.status IN ('Posted', 'Reversed')
                             WHERE jl.account_id = ?");
        $st->execute([$ar]);
        $out['ledger_ar'] = round((float)$st->fetchColumn(), 2);

        $c = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM invoices WHERE status <> 'Cancelled' AND amount > 0 AND DATE(created_at) >= ?");
        $c->execute([$from]);
        $p = $pdo->prepare("SELECT COALESCE(SUM(amount), 0) FROM transactions
                            WHERE status = 'Paid' AND amount > 0 AND DATE(COALESCE(transaction_date, created_at)) >= ?
                              AND NOT (invoice_id IS NULL AND COALESCE(transaction_type, '') LIKE '%Token%')");
        $p->execute([$from]);
        $out['billing_ar'] = round((float)$c->fetchColumn() - (float)$p->fetchColumn(), 2);
        $out['difference'] = round($out['ledger_ar'] - $out['billing_ar'], 2);

        foreach ($pdo->query("SELECT source_type, COUNT(*) n, MAX(posted_at) last FROM gl_postings GROUP BY source_type")->fetchAll() as $r) {
            if ($r['source_type'] === 'invoice') $out['invoices'] = (int)$r['n'];
            if ($r['source_type'] === 'receipt') $out['receipts'] = (int)$r['n'];
            if ($r['last'] && (!$out['last'] || $r['last'] > $out['last'])) $out['last'] = $r['last'];
        }
    } catch (Throwable $e) {
        error_log('gl reconciliation: ' . $e->getMessage());
    }
    return $out;
}
