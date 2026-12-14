<?php
/**
 * Statements — the numbers
 * Primelink Management System
 *
 * Works out every statement the system issues:
 *   • a tenant's account with us        statementLedger() + statementAgeing()
 *   • a landlord's account with us      landlordLedger()  (whole portfolio)
 *   • one property's income account     landlordLedger()  (property scope)
 *
 * Layout lives in statement_doc.php and landlord_schedule.php; this file only
 * produces figures.
 *
 * A statement is a ledger, not a payment list: charges on one side, money
 * received on the other, and a running balance down the page. The piece that
 * is easy to get wrong is the opening balance. Filter a statement to "this
 * month" and the rows before that month vanish, but what was owed on the
 * first of the month does not. Without a brought-forward figure the running
 * balance starts at zero and every line below it is wrong.
 */

require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/corrections.php';

/* ═══════════════════════════════════════════════════════════════════════
   SMALL HELPERS
   ═══════════════════════════════════════════════════════════════════════ */

/** A 'Y-m-d' string if the input is a real calendar date, otherwise null. */
function stmtValidDate(?string $d): ?string {
    $d = trim((string)$d);
    if ($d === '') return null;
    $dt = DateTime::createFromFormat('!Y-m-d', $d);
    return ($dt && $dt->format('Y-m-d') === $d) ? $d : null;
}

/** dd/mm/yyyy, the date style printed on statements. */
function stmtDate(?string $d): string {
    $d = trim((string)$d);
    if ($d === '' || str_starts_with($d, '0000')) return '';
    $ts = strtotime($d);
    return $ts ? date('d/m/Y', $ts) : '';
}

/** Collapse newlines and runs of spaces so a description sits on one line. */
function stmtOneLine(?string $s): string {
    return trim((string)preg_replace('/\s+/u', ' ', (string)$s));
}

/** The calendar day after a 'Y-m-d' date. */
function stmtNextDay(string $d): string {
    return date('Y-m-d', strtotime($d . ' +1 day'));
}

/** "10%" from 10.0, "12.5%" from 12.5. */
function stmtPercent(float $rate): string {
    return rtrim(rtrim(number_format($rate, 2), '0'), '.') . '%';
}

/* ═══════════════════════════════════════════════════════════════════════
   PERIODS
   ═══════════════════════════════════════════════════════════════════════ */

/** "Q3 2026 (Jul – Sep)" */
function statementQuarterLabel(int $year, int $quarter): string {
    $m1 = ($quarter - 1) * 3 + 1;
    return 'Q' . $quarter . ' ' . $year . ' (' . date('M', mktime(0, 0, 0, $m1, 1, $year)) . ' – '
         . date('M', mktime(0, 0, 0, $m1 + 2, 1, $year)) . ')';
}

/**
 * The periods a statement can be run for, grouped for the picker, newest
 * first: each month (m:YYYY-MM), quarter (q:YYYY-Qn) and year (y:YYYY), plus
 * all time and a custom range.
 */
function statementPeriodGroups(int $months = 24, int $quarters = 8, int $years = 6): array {
    $groups = ['Monthly' => [], 'Quarterly' => [], 'Annually' => [], 'Other' => ['all' => 'All time', 'custom' => 'Custom range']];

    $first = strtotime(date('Y-m-01'));
    for ($i = 0; $i < $months; $i++) {
        $t = strtotime("-{$i} months", $first);
        $groups['Monthly']['m:' . date('Y-m', $t)] = date('F Y', $t);
    }

    $y = (int)date('Y');
    $q = (int)ceil((int)date('n') / 3);
    for ($i = 0; $i < $quarters; $i++) {
        $groups['Quarterly'][sprintf('q:%04d-Q%d', $y, $q)] = statementQuarterLabel($y, $q);
        if (--$q === 0) { $q = 4; $y--; }
    }

    for ($i = 0; $i < $years; $i++) {
        $yy = (int)date('Y') - $i;
        $groups['Annually']['y:' . $yy] = 'Year ' . $yy;
    }
    return $groups;
}

/** Every period choice as one key => label list (the older shortcuts are still understood). */
function statementPeriodOptions(): array {
    $flat = [];
    foreach (statementPeriodGroups() as $opts) $flat += $opts;
    return $flat + [
        'this_month' => date('F Y'),
        'last_month' => date('F Y', strtotime('first day of last month')),
        'last_3m'    => 'Last 3 months',
        'this_year'  => 'Year ' . date('Y'),
    ];
}

/** Is this a period a statement can be run for? */
function statementPeriodValid(string $key): bool {
    return in_array($key, ['all', 'custom', 'this_month', 'last_month', 'last_3m', 'this_year'], true)
        || (bool)preg_match('/^(m:\d{4}-(0[1-9]|1[0-2])|q:\d{4}-Q[1-4]|y:\d{4})$/', $key);
}

/**
 * Resolve a period key to [from, to, label]. 'from' is null for "all time".
 * A period still running ends today rather than in the future. A custom
 * range with the dates the wrong way round is put the right way.
 */
function statementPeriod(string $key, ?string $customFrom = null, ?string $customTo = null): array {
    $today = date('Y-m-d');
    $cap   = fn(string $from, string $to) => ($to > $today && $from <= $today) ? $today : $to;

    if (preg_match('/^m:(\d{4})-(0[1-9]|1[0-2])$/', $key, $m)) {
        $from = "{$m[1]}-{$m[2]}-01";
        return [$from, $cap($from, date('Y-m-t', strtotime($from))), date('F Y', strtotime($from))];
    }
    if (preg_match('/^q:(\d{4})-Q([1-4])$/', $key, $m)) {
        $y = (int)$m[1]; $q = (int)$m[2];
        $from = sprintf('%04d-%02d-01', $y, ($q - 1) * 3 + 1);
        $to   = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $y, $q * 3)));
        return [$from, $cap($from, $to), statementQuarterLabel($y, $q)];
    }
    if (preg_match('/^y:(\d{4})$/', $key, $m)) {
        $from = "{$m[1]}-01-01";
        return [$from, $cap($from, "{$m[1]}-12-31"), 'Year ' . $m[1]];
    }

    switch ($key) {
        case 'this_month':
            return [date('Y-m-01'), $today, date('F Y')];
        case 'last_month':
            return [
                date('Y-m-01', strtotime('first day of last month')),
                date('Y-m-t',  strtotime('last day of last month')),
                date('F Y',    strtotime('first day of last month')),
            ];
        case 'last_3m':
            return [date('Y-m-d', strtotime('-3 months')), $today, 'Last 3 months'];
        case 'this_year':
            return [date('Y-01-01'), $today, 'Year ' . date('Y')];
        case 'custom':
            $from = stmtValidDate($customFrom);
            $to   = stmtValidDate($customTo) ?? $today;
            if ($from && $from > $to) [$from, $to] = [$to, $from];
            return [$from, $to, ($from ? stmtDate($from) : 'Opening') . ' – ' . stmtDate($to)];
        default:
            return [null, $today, 'All time'];
    }
}

/* ═══════════════════════════════════════════════════════════════════════
   TENANT — OPENING BALANCE
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * What the tenant owed immediately before a date: everything charged minus
 * everything received, across all time up to that point.
 *
 * @param string|null $before 'Y-m-d'; null means no cut-off, so zero
 */
function openingBalance(PDO $pdo, string $tenantId, ?string $before): float {
    if (!$before) return 0.0;

    try {
        $c = $pdo->prepare("
            SELECT COALESCE(SUM(amount), 0) FROM invoices
            WHERE tenant_id = ? AND status <> 'Cancelled' AND DATE(created_at) < ?
        ");
        $c->execute([$tenantId, $before]);
        $charged = (float)$c->fetchColumn();

        $p = $pdo->prepare("
            SELECT COALESCE(SUM(amount), 0) FROM transactions
            WHERE tenant_id = ? AND status = 'Paid'
              AND DATE(COALESCE(transaction_date, created_at)) < ?
        ");
        $p->execute([$tenantId, $before]);
        $paid = (float)$p->fetchColumn();
    } catch (PDOException $e) {
        error_log('statement: opening balance failed — ' . $e->getMessage());
        return 0.0;
    }

    return round($charged - $paid, 2);
}

/* ═══════════════════════════════════════════════════════════════════════
   TENANT — THE LEDGER
   ═══════════════════════════════════════════════════════════════════════ */

/** "Due 17/04/2025. Rent — June 2025 rent", the words after an invoice number. */
function stmtChargeNarration(string $dueDate, string $type, string $desc): string {
    $parts = [];
    if (stmtDate($dueDate) !== '') $parts[] = 'Due ' . stmtDate($dueDate);

    if ($desc === '')                          $parts[] = $type;
    elseif (stripos($desc, $type) === 0)       $parts[] = $desc;   // already says what it is
    else                                       $parts[] = $type . ' — ' . $desc;

    return implode('. ', $parts);
}

/** "M-Pesa QX12ABC. Rent, Water", the words after a receipt number. */
function stmtPaymentNarration(string $method, string $reference, array $types): string {
    $how   = trim($method . ($reference !== '' ? ' ' . $reference : ''));
    $parts = array_filter([$how, implode(', ', array_unique($types))], fn($p) => $p !== '');
    return implode('. ', $parts);
}

/**
 * Charges and payments for a period, in date order, each carrying the running
 * balance after it. Every line quotes the document behind it (invoice or
 * receipt number), and a payment split across several charges reads as the
 * one receipt the tenant was given.
 *
 * Each row: kind (charge|payment), id, date, doc_no, narration, due_date,
 * status, debit, credit, balance.
 *
 * @return array{from: ?string, to: string, opening: float, rows: array,
 *               charged: float, paid: float, closing: float}
 */
function statementLedger(PDO $pdo, string $tenantId, ?string $from = null, ?string $to = null): array {
    ensureCorrectionSchema($pdo);   // revision numbers feed the document numbers

    $to      = $to ?: date('Y-m-d');
    $opening = openingBalance($pdo, $tenantId, $from);
    $rows    = [];

    // ── Charges ───────────────────────────────────────────────────────
    try {
        $sql    = "SELECT * FROM invoices
                   WHERE tenant_id = ? AND status <> 'Cancelled' AND DATE(created_at) <= ?";
        $params = [$tenantId, $to];
        if ($from) { $sql .= " AND DATE(created_at) >= ?"; $params[] = $from; }

        $stmt = $pdo->prepare($sql . " ORDER BY created_at");
        $stmt->execute($params);
        foreach ($stmt->fetchAll() as $r) {
            $docNo = docNumber(DOC_INVOICE, (string)$r['id'], (int)($r['revision_no'] ?? 0));
            $type  = stmtOneLine($r['invoice_type'] ?? '') ?: 'Charge';
            $due   = (string)($r['due_date'] ?? '');

            $rows[] = [
                'kind'      => 'charge',
                'id'        => (string)$r['id'],
                'date'      => substr((string)$r['created_at'], 0, 10),
                'sort'      => (string)$r['created_at'],
                'doc_no'    => $docNo,
                'narration' => $docNo . '. ' . stmtChargeNarration($due, $type, stmtOneLine($r['description'] ?? '')),
                'due_date'  => $due,
                'status'    => (string)($r['status'] ?? ''),
                'debit'     => round((float)$r['amount'], 2),
                'credit'    => 0.0,
            ];
        }
    } catch (PDOException $e) {
        error_log('statement: charges failed — ' . $e->getMessage());
    }

    // ── Money received ────────────────────────────────────────────────
    // Read newest first, as tenantReceipts() does, so a split payment takes
    // the same receipt number here as on the receipt the tenant holds.
    try {
        $sql    = "SELECT * FROM transactions
                   WHERE tenant_id = ? AND status = 'Paid'
                     AND DATE(COALESCE(transaction_date, created_at)) <= ?";
        $params = [$tenantId, $to];
        if ($from) { $sql .= " AND DATE(COALESCE(transaction_date, created_at)) >= ?"; $params[] = $from; }

        $stmt = $pdo->prepare($sql . " ORDER BY transaction_date DESC, created_at DESC");
        $stmt->execute($params);

        $byGroup = [];
        foreach ($stmt->fetchAll() as $r) {
            $group  = trim((string)($r['payment_group'] ?? ''));
            $type   = stmtOneLine($r['transaction_type'] ?? '') ?: 'Payment';
            $amount = round((float)$r['amount'], 2);

            if ($group !== '' && isset($byGroup[$group])) {
                $i = $byGroup[$group];
                $rows[$i]['credit'] = round($rows[$i]['credit'] + $amount, 2);
                $rows[$i]['types'][] = $type;
                continue;
            }

            $rows[] = [
                'kind'      => 'payment',
                'id'        => (string)$r['id'],
                'date'      => substr((string)($r['transaction_date'] ?: $r['created_at']), 0, 10),
                'sort'      => (string)($r['created_at'] ?? ''),
                'doc_no'    => docNumber(DOC_RECEIPT, (string)$r['id'], (int)($r['revision_no'] ?? 0)),
                'method'    => stmtOneLine($r['payment_method'] ?? ''),
                'reference' => stmtOneLine(($r['reference_number'] ?? '') ?: ($r['reference_code'] ?? '')),
                'types'     => [$type],
                'due_date'  => '',
                'status'    => 'Paid',
                'debit'     => 0.0,
                'credit'    => $amount,
            ];
            if ($group !== '') $byGroup[$group] = array_key_last($rows);
        }
    } catch (PDOException $e) {
        error_log('statement: payments failed — ' . $e->getMessage());
    }

    foreach ($rows as $i => $r) {
        if ($r['kind'] === 'payment') {
            $rows[$i]['narration'] = 'PMT ' . $r['doc_no'] . '. '
                . stmtPaymentNarration($r['method'], $r['reference'], $r['types']);
        }
    }

    // Charges before payments on the same day: a payment settles what was
    // already raised, so it reads correctly against the running balance.
    usort($rows, function ($a, $b) {
        if ($a['date'] !== $b['date']) return strcmp($a['date'], $b['date']);
        if ($a['kind'] !== $b['kind']) return $a['kind'] === 'charge' ? -1 : 1;
        return strcmp($a['sort'], $b['sort']);
    });

    $running = $opening;
    $charged = 0.0;
    $paid    = 0.0;
    foreach ($rows as $i => $r) {
        $running += $r['debit'] - $r['credit'];
        $charged += $r['debit'];
        $paid    += $r['credit'];
        $rows[$i]['balance'] = round($running, 2);
    }

    return [
        'from'    => $from,
        'to'      => $to,
        'opening' => $opening,
        'rows'    => $rows,
        'charged' => round($charged, 2),
        'paid'    => round($paid, 2),
        'closing' => round($running, 2),
    ];
}

/* ═══════════════════════════════════════════════════════════════════════
   TENANT — AGEING
   ═══════════════════════════════════════════════════════════════════════ */

/** The ageing bucket for a number of days past the due date. */
function ageingBucket(int $daysPastDue): string {
    if ($daysPastDue <= 0)  return 'current';
    if ($daysPastDue <= 30) return 'd30';
    if ($daysPastDue <= 60) return 'd60';
    if ($daysPastDue <= 90) return 'd90';
    return 'over90';
}

/** Human label for an ageing bucket. */
function ageingLabel(string $key): string {
    return [
        'current' => 'Current',
        'd30'     => '1-30 days past due',
        'd60'     => '31-60 days past due',
        'd90'     => '61-90 days past due',
        'over90'  => 'Over 90 days past due',
    ][$key] ?? $key;
}

/**
 * The balance owed at a date, split by how long it has been past due.
 *
 * Payments are taken to settle the oldest charges first, so whatever is still
 * owed is made up of the most recent charges. Walking the charges newest-first
 * and filling the balance from them gives buckets that always add up to the
 * amount due on the statement, whether or not each payment was linked to a
 * particular invoice when it was recorded.
 *
 * @return array{current: float, d30: float, d60: float, d90: float, over90: float, total: float}
 */
function statementAgeing(PDO $pdo, string $tenantId, ?string $asAt = null): array {
    $asAt = stmtValidDate($asAt) ?? date('Y-m-d');
    $out  = ['current' => 0.0, 'd30' => 0.0, 'd60' => 0.0, 'd90' => 0.0, 'over90' => 0.0, 'total' => 0.0];

    $balance      = openingBalance($pdo, $tenantId, stmtNextDay($asAt));
    $out['total'] = $balance;
    if ($balance <= 0.009) return $out;   // settled or in credit: nothing to age

    $remaining = $balance;
    try {
        $stmt = $pdo->prepare("
            SELECT amount, due_date, created_at FROM invoices
            WHERE tenant_id = ? AND status <> 'Cancelled' AND DATE(created_at) <= ?
            ORDER BY created_at DESC
        ");
        $stmt->execute([$tenantId, $asAt]);

        $asAtTs = strtotime($asAt);
        foreach ($stmt->fetchAll() as $r) {
            if ($remaining <= 0.009) break;
            $take = min($remaining, (float)$r['amount']);
            if ($take <= 0) continue;

            $due  = strtotime((string)($r['due_date'] ?: substr((string)$r['created_at'], 0, 10))) ?: $asAtTs;
            $days = (int)round(($asAtTs - $due) / 86400);

            $out[ageingBucket($days)] += $take;
            $remaining -= $take;
        }
    } catch (PDOException $e) {
        error_log('statement: ageing failed — ' . $e->getMessage());
    }

    // Anything the charges cannot explain is shown as current rather than lost
    if ($remaining > 0.009) $out['current'] += $remaining;

    foreach ($out as $k => $v) $out[$k] = round($v, 2);
    return $out;
}

/* ═══════════════════════════════════════════════════════════════════════
   LANDLORD — HOW THE MONEY IS SPLIT
   ═══════════════════════════════════════════════════════════════════════ */

/** The columns a landlord statement groups money into, key => label. */
function landlordCategories(): array {
    return [
        'rent'    => 'Rent',
        'elec'    => 'Electricity',
        'water'   => 'Water',
        'service' => 'Service & other',
        'deposit' => 'Deposit',
    ];
}

/**
 * Which column an invoice or payment type belongs in. Garbage, Wi-Fi,
 * service charge, penalties and anything unrecognised are "service & other":
 * remitted to the landlord in full, without commission.
 */
function landlordCategoryOf(?string $type): string {
    $t = strtolower(trim((string)$type));
    if ($t === '')                     return 'rent';
    if (str_contains($t, 'deposit'))   return 'deposit';
    if (str_contains($t, 'electric') || str_contains($t, 'power') || str_contains($t, 'kplc')) return 'elec';
    if (str_contains($t, 'water'))     return 'water';
    if (str_contains($t, 'rent'))      return 'rent';
    return 'service';
}

/** A payment the tenant made straight to the landlord rather than to us. */
function paidToLandlord(?string $method): bool {
    return stripos((string)$method, 'landlord') !== false;
}

/**
 * How the agency settles with landlords, from Settings → Invoice & Billing:
 * the letting fee on a new tenancy, and whether tenant deposits are passed
 * on to the landlord or held by the agency.
 *
 * @return array{letting_rate: float, remit_deposit: bool}
 */
function landlordPolicy(PDO $pdo): array {
    return [
        'letting_rate'  => max(0.0, min(100.0, (float)getSetting($pdo, 'letting_fee_rate', '50'))),
        'remit_deposit' => getSetting($pdo, 'landlord_deposit_policy', 'held') === 'remit',
    ];
}

/**
 * How a landlord pays for management: a percentage of rent collected, or a
 * fixed amount a month. Falls back to the system default rate when the
 * property has no landlord on file.
 *
 * @return array{type: string, rate: float, label: string}
 */
function landlordFeeTerms(PDO $pdo, ?string $landlordId): array {
    $type = 'percentage';
    $rate = (float)getSetting($pdo, 'management_fee_rate', '10');

    if ($landlordId) {
        try {
            $stmt = $pdo->prepare("SELECT * FROM landlords WHERE id = ?");
            $stmt->execute([$landlordId]);
            if ($ll = $stmt->fetch()) {
                $type = ($ll['fee_type'] ?? 'percentage') === 'fixed' ? 'fixed' : 'percentage';
                $rate = (float)($ll['management_fee'] ?? 10.0);
            }
        } catch (PDOException $e) {}
    }

    $label = $type === 'fixed'
        ? getSetting($pdo, 'currency_symbol', 'KSh') . ' ' . number_format($rate, 2) . ' a month (fixed)'
        : stmtPercent($rate) . ' of rent collected';

    return ['type' => $type, 'rate' => $rate, 'label' => $label];
}

/* ═══════════════════════════════════════════════════════════════════════
   LANDLORD / PROPERTY — THE LEDGER
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * The landlord's account with us. Each month:
 *
 *   + rent, electricity, water and service charges collected
 *   − commission on the rent collected (or the fixed monthly fee)
 *   − letting fee on each new tenancy
 *   − anything tenants paid straight to the landlord (counted, then taken off)
 *   − repairs and property expenses we paid
 *   − advances and remittances already made
 *
 * Deposits are held by the agency unless Settings say they are passed on.
 * The balance is what we owe the landlord; the monthly statement's "balance
 * carried forward" is this figure at month end.
 *
 * Give a property id to see one property alone. Advances and payouts are
 * made to the landlord rather than to a property, so a property statement
 * leaves them out and its balance is the property's net income.
 *
 * Each row: kind, date, narration, amount (+ for the landlord, − against
 * them), balance, plus unit/who/detail/ref where they apply.
 *
 * @return array{from: ?string, to: string, scope: string, opening: float,
 *               rows: array, closing: float, totals: array, cats: array,
 *               deposits_held: float, fee: array, policy: array}
 */
function landlordLedger(PDO $pdo, ?string $landlordId, ?string $propertyId, ?string $from = null, ?string $to = null): array {
    ensureCorrectionSchema($pdo);

    $to       = $to ?: date('Y-m-d');
    $scope    = $propertyId ? 'property' : 'landlord';
    $fee      = landlordFeeTerms($pdo, $landlordId);
    $policy   = landlordPolicy($pdo);
    $currency = getSetting($pdo, 'currency_symbol', 'KSh');
    $labels   = landlordCategories();

    // Which properties are in scope
    [$scopeSql, $scopeArg] = $propertyId ? ['p.id = ?', $propertyId] : ['p.landlord_id = ?', (string)$landlordId];

    $all          = [];   // every entry up to $to; split into brought-forward and period below
    $rentByMonth  = [];
    $activeMonths = [];
    $depositsHeld = 0.0;

    // ── Money collected ───────────────────────────────────────────────
    // A payment belongs to the unit of the lease it was paid against; when it
    // names none, the invoice's lease, then the tenant's current lease. It is
    // classed by the invoice it settled, or by its own type.
    try {
        $stmt = $pdo->prepare("
            SELECT tr.*, iv.invoice_type AS inv_type, t.full_name AS tenant_name,
                   u.unit_number, p.title AS property_title
            FROM transactions tr
            LEFT JOIN invoices iv ON iv.id = tr.invoice_id
            JOIN tenants t ON t.id = tr.tenant_id
            JOIN leases l  ON l.id = COALESCE(
                    tr.lease_id,
                    iv.lease_id,
                    (SELECT l2.id FROM leases l2 WHERE l2.tenant_id = tr.tenant_id
                     ORDER BY (l2.status = 'Active') DESC, l2.start_date DESC LIMIT 1))
            JOIN units u      ON u.id = l.unit_id
            JOIN properties p ON p.id = u.property_id
            WHERE {$scopeSql} AND tr.status = 'Paid'
              AND DATE(COALESCE(tr.transaction_date, tr.created_at)) <= ?
            ORDER BY tr.transaction_date DESC, tr.created_at DESC
        ");
        $stmt->execute([$scopeArg, $to]);

        $byGroup = [];
        foreach ($stmt->fetchAll() as $r) {
            $amount = round((float)$r['amount'], 2);
            $date   = substr((string)($r['transaction_date'] ?: $r['created_at']), 0, 10);
            $cat    = landlordCategoryOf(($r['inv_type'] ?? '') ?: ($r['transaction_type'] ?? ''));

            if ($cat === 'deposit' && !$policy['remit_deposit']) {
                if (!$from || $date >= $from) $depositsHeld += $amount;
                continue;   // held in trust by the agency, not the landlord's money yet
            }

            $ym = substr($date, 0, 7);
            $activeMonths[$ym] = true;
            if ($cat === 'rent') $rentByMonth[$ym] = ($rentByMonth[$ym] ?? 0) + $amount;

            $direct = paidToLandlord($r['payment_method'] ?? '') ? $amount : 0.0;
            $group  = trim((string)($r['payment_group'] ?? ''));

            if ($group !== '' && isset($byGroup[$group])) {
                $i = $byGroup[$group];
                $all[$i]['amount']      = round($all[$i]['amount'] + $amount, 2);
                $all[$i]['cats'][$cat]  = round(($all[$i]['cats'][$cat] ?? 0) + $amount, 2);
                $all[$i]['direct']      = round($all[$i]['direct'] + $direct, 2);
                continue;
            }

            $unit  = stmtOneLine($r['unit_number'] ?? '');
            $all[] = [
                'kind'   => 'collection',
                'date'   => $date,
                'sort'   => (string)($r['created_at'] ?? ''),
                'doc_no' => docNumber(DOC_RECEIPT, (string)$r['id'], (int)($r['revision_no'] ?? 0)),
                'who'    => stmtOneLine($r['tenant_name'] ?? ''),
                'unit'   => $unit,
                'where'  => 'Unit ' . $unit . ($scope === 'landlord' ? ', ' . stmtOneLine($r['property_title'] ?? '') : ''),
                'cats'   => [$cat => $amount],
                'direct' => $direct,
                'amount' => $amount,
            ];
            if ($group !== '') $byGroup[$group] = array_key_last($all);
        }
    } catch (PDOException $e) {
        error_log('statement: collections failed — ' . $e->getMessage());
    }

    // A payment made straight to the landlord is counted (commission is
    // earned on it) and then taken off again: the landlord already has it.
    $directRows = [];
    foreach ($all as $i => $r) {
        $what = implode(', ', array_map(fn($c) => $labels[$c], array_keys($r['cats'])));
        $all[$i]['narration'] = $r['doc_no'] . '. ' . $what . ' received from ' . $r['who'] . ' — ' . $r['where']
                              . ($r['direct'] > 0.009 ? ' (paid directly to landlord)' : '');
        if ($r['direct'] > 0.009) {
            $directRows[] = [
                'kind' => 'direct', 'date' => $r['date'], 'sort' => $r['sort'], 'doc_no' => '',
                'unit' => $r['unit'], 'who' => $r['who'],
                'narration' => 'Paid directly to landlord by ' . $r['who'] . ' — ' . $r['where'] . ' (' . $r['doc_no'] . ')',
                'amount' => -$r['direct'],
            ];
        }
    }
    $all = array_merge($all, $directRows);

    // ── Commission, once a month on the rent collected that month ─────
    // A fixed fee is charged to the landlord, not split across properties.
    ksort($activeMonths);
    foreach (array_keys($activeMonths) as $ym) {
        $monthName = date('F Y', strtotime($ym . '-01'));
        if ($fee['type'] === 'fixed') {
            if ($scope === 'property') continue;
            $amount = $fee['rate'];
            $text   = 'Management commission (fixed) — ' . $monthName;
        } else {
            $rent   = round($rentByMonth[$ym] ?? 0.0, 2);
            $amount = round($rent * $fee['rate'] / 100, 2);
            $text   = 'Management commission — ' . stmtPercent($fee['rate']) . ' of ' . $currency . ' '
                    . number_format($rent, 2) . ' rent collected in ' . $monthName;
        }
        if ($amount <= 0) continue;

        $date  = min(date('Y-m-t', strtotime($ym . '-01')), $to);
        $all[] = ['kind' => 'fee', 'date' => $date, 'sort' => $date, 'doc_no' => '', 'narration' => $text, 'amount' => -$amount];
    }

    // ── Letting fee on each new tenancy ───────────────────────────────
    // Renewals, and leases keyed in long after they began (tenants brought
    // over when the system was set up), are not new lettings.
    if ($policy['letting_rate'] > 0) {
        try {
            $stmt = $pdo->prepare("
                SELECT l.*, u.unit_number, p.title AS property_title, t.full_name AS tenant_name
                FROM leases l
                JOIN units u        ON u.id = l.unit_id
                JOIN properties p   ON p.id = u.property_id
                LEFT JOIN tenants t ON t.id = l.tenant_id
                WHERE {$scopeSql}
                ORDER BY l.start_date, l.created_at
            ");
            $stmt->execute([$scopeArg]);

            $seen = [];
            foreach ($stmt->fetchAll() as $r) {
                $pair    = $r['tenant_id'] . '|' . $r['unit_id'];
                $renewal = isset($seen[$pair]) || !empty($r['parent_lease_id']);
                $seen[$pair] = true;

                $start = substr((string)$r['start_date'], 0, 10);
                if ($renewal || $start === '' || $start > $to) continue;

                $created = strtotime((string)($r['created_at'] ?? '')) ?: strtotime($start);
                if (abs($created - strtotime($start)) > 45 * 86400) continue;

                $rent   = round((float)$r['monthly_rent'], 2);
                $amount = round($rent * $policy['letting_rate'] / 100, 2);
                if ($amount <= 0) continue;

                $unit = stmtOneLine($r['unit_number'] ?? '');
                $who  = stmtOneLine($r['tenant_name'] ?? '');
                $all[] = [
                    'kind' => 'letting', 'date' => $start, 'sort' => (string)($r['created_at'] ?? $start), 'doc_no' => '',
                    'unit' => $unit, 'who' => $who,
                    'narration' => 'Letting fee — ' . stmtPercent($policy['letting_rate']) . " of first month's rent ("
                                 . $currency . ' ' . number_format($rent, 2) . '), Unit ' . $unit
                                 . ($scope === 'landlord' ? ', ' . stmtOneLine($r['property_title'] ?? '') : '')
                                 . ($who !== '' ? ' — ' . $who : ''),
                    'amount' => -$amount,
                ];
            }
        } catch (PDOException $e) {
            error_log('statement: letting fees failed — ' . $e->getMessage());
        }
    }

    // ── Repairs paid on the landlord's behalf ─────────────────────────
    try {
        $stmt = $pdo->prepare("
            SELECT m.*, u.unit_number, p.title AS property_title
            FROM maintenance_requests m
            LEFT JOIN units u ON u.id = m.unit_id
            JOIN properties p ON p.id = COALESCE(m.property_id, u.property_id)
            WHERE {$scopeSql} AND m.cost_status = 'Paid' AND COALESCE(m.actual_cost, 0) > 0
        ");
        $stmt->execute([$scopeArg]);
        foreach ($stmt->fetchAll() as $r) {
            $date = substr((string)(($r['updated_at'] ?? null) ?: $r['created_at']), 0, 10);
            if ($date > $to) continue;

            $where = array_filter([
                $scope === 'landlord' ? stmtOneLine($r['property_title'] ?? '') : '',
                !empty($r['unit_number']) ? 'Unit ' . stmtOneLine($r['unit_number']) : '',
            ]);
            $text = 'Repairs: ' . (stmtOneLine($r['title'] ?? '') ?: 'Maintenance')
                  . ($where ? ' — ' . implode(', ', $where) : '')
                  . (!empty($r['vendor_name']) ? ' (' . stmtOneLine($r['vendor_name']) . ')' : '');

            $all[] = ['kind' => 'repair', 'date' => $date, 'sort' => (string)$r['created_at'], 'doc_no' => '',
                      'narration' => $text, 'amount' => -round((float)$r['actual_cost'], 2)];
        }
    } catch (PDOException $e) {
        // No maintenance costing on this install yet: nothing to deduct
    }

    // ── Property expenses ─────────────────────────────────────────────
    try {
        $stmt = $pdo->prepare("
            SELECT e.*, p.title AS property_title
            FROM expenses e
            JOIN properties p ON p.id = e.property_id
            WHERE {$scopeSql} AND e.expense_date <= ?
        ");
        $stmt->execute([$scopeArg, $to]);
        foreach ($stmt->fetchAll() as $r) {
            $detail = array_filter([
                stmtOneLine($r['category'] ?? ''),
                $scope === 'landlord' ? stmtOneLine($r['property_title'] ?? '') : '',
            ]);
            $text = 'Expense: ' . (stmtOneLine($r['description'] ?? '') ?: 'Property expense')
                  . ($detail ? ' — ' . implode(', ', $detail) : '');

            $all[] = ['kind' => 'expense', 'date' => substr((string)$r['expense_date'], 0, 10),
                      'sort' => (string)($r['created_at'] ?? ''), 'doc_no' => '',
                      'narration' => $text, 'amount' => -round((float)$r['amount'], 2)];
        }
    } catch (PDOException $e) {
        error_log('statement: expenses failed — ' . $e->getMessage());
    }

    if ($scope === 'landlord' && $landlordId) {
        // ── Advances already paid to the landlord ─────────────────────
        try {
            $stmt = $pdo->prepare("
                SELECT * FROM landlord_advances
                WHERE landlord_id = ? AND status IN ('Approved', 'Deducted')
            ");
            $stmt->execute([$landlordId]);
            foreach ($stmt->fetchAll() as $r) {
                $date = substr((string)(($r['approved_at'] ?? null) ?: $r['requested_at']), 0, 10);
                if ($date > $to) continue;
                $purpose = stmtOneLine($r['purpose'] ?? '');
                $all[] = ['kind' => 'advance', 'date' => $date, 'sort' => (string)$r['requested_at'], 'doc_no' => '',
                          'detail' => $purpose,
                          'narration' => 'Advance paid' . ($purpose !== '' ? ' — ' . $purpose : ''),
                          'amount' => -round((float)$r['amount'], 2)];
            }
        } catch (PDOException $e) {}

        // ── Remittances ───────────────────────────────────────────────
        try {
            $stmt = $pdo->prepare("
                SELECT * FROM landlord_payouts
                WHERE landlord_id = ? AND (status IS NULL OR status <> 'Failed')
            ");
            $stmt->execute([$landlordId]);
            foreach ($stmt->fetchAll() as $r) {
                $date = substr((string)(($r['payout_date'] ?? null) ?: $r['created_at']), 0, 10);
                if ($date > $to) continue;

                $ref    = stmtOneLine(($r['reference_code'] ?? '') ?: ($r['reference_no'] ?? ''));
                $method = stmtOneLine(($r['payment_method'] ?? '') ?: ($r['method'] ?? ''));
                $period = (!empty($r['period_month']) && !empty($r['period_year']))
                        ? date('F Y', mktime(0, 0, 0, (int)$r['period_month'], 1, (int)$r['period_year']))
                        : '';
                $pending = ($r['status'] ?? '') === 'Pending';
                $parts   = array_filter([
                    'Remitted to landlord' . ($ref !== '' ? ' ' . $ref : ''),
                    $method,
                    $period !== '' ? 'Settlement for ' . $period : '',
                    $pending ? 'Pending' : '',
                ]);

                $all[] = ['kind' => 'payout', 'date' => $date, 'sort' => (string)($r['created_at'] ?? ''),
                          'doc_no' => $ref, 'ref' => $ref, 'detail' => trim($method . ($pending ? ' (pending)' : '')),
                          'narration' => implode('. ', $parts),
                          'amount' => -round((float)$r['amount'], 2)];
            }
        } catch (PDOException $e) {
            error_log('statement: payouts failed — ' . $e->getMessage());
        }
    }

    // Money in before deductions on the same day
    $order = ['collection' => 0, 'direct' => 1, 'fee' => 2, 'letting' => 3, 'repair' => 4,
              'expense' => 5, 'advance' => 6, 'payout' => 7];
    usort($all, function ($a, $b) use ($order) {
        if ($a['date'] !== $b['date']) return strcmp($a['date'], $b['date']);
        if ($a['kind'] !== $b['kind']) return $order[$a['kind']] <=> $order[$b['kind']];
        return strcmp($a['sort'], $b['sort']);
    });

    $bucket  = ['collection' => 'collected', 'direct' => 'direct', 'fee' => 'fees', 'letting' => 'letting',
                'repair' => 'repairs', 'expense' => 'expenses', 'advance' => 'advances', 'payout' => 'payouts'];
    $totals  = array_fill_keys(array_values($bucket), 0.0);
    $cats    = array_fill_keys(array_keys($labels), 0.0);
    $opening = 0.0;
    $rows    = [];

    foreach ($all as $r) {
        if ($from && $r['date'] < $from) { $opening += $r['amount']; continue; }
        $rows[] = $r;
        $totals[$bucket[$r['kind']]] += $r['amount'];
        if ($r['kind'] === 'collection') {
            foreach ($r['cats'] as $c => $v) $cats[$c] += $v;
        }
    }

    $running = $opening;
    foreach ($rows as $i => $r) {
        $running += $r['amount'];
        $rows[$i]['balance'] = round($running, 2);
    }

    foreach ($totals as $k => $v) $totals[$k] = round($v, 2);
    foreach ($cats as $k => $v)   $cats[$k]   = round($v, 2);

    return [
        'from'          => $from,
        'to'            => $to,
        'scope'         => $scope,
        'opening'       => round($opening, 2),
        'rows'          => $rows,
        'closing'       => round($running, 2),
        'totals'        => $totals,
        'cats'          => $cats,
        'deposits_held' => round($depositsHeld, 2),
        'fee'           => $fee,
        'policy'        => $policy,
    ];
}
