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
 * Layout lives in statement_doc.php; this file only produces figures.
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

/* ═══════════════════════════════════════════════════════════════════════
   PERIODS
   ═══════════════════════════════════════════════════════════════════════ */

/** Period choices offered on every statement screen, key => label. */
function statementPeriodOptions(): array {
    return [
        'all'        => 'All time',
        'this_month' => date('F Y'),
        'last_month' => date('F Y', strtotime('first day of last month')),
        'last_3m'    => 'Last 3 months',
        'this_year'  => 'Year ' . date('Y'),
        'custom'     => 'Custom range',
    ];
}

/**
 * Resolve a period key to [from, to, label]. 'from' is null for "all time".
 * A custom range with the dates the wrong way round is put the right way.
 */
function statementPeriod(string $key, ?string $customFrom = null, ?string $customTo = null): array {
    $today = date('Y-m-d');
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
   LANDLORD / PROPERTY — THE LEDGER
   ═══════════════════════════════════════════════════════════════════════ */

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
        : rtrim(rtrim(number_format($rate, 2), '0'), '.') . '% of rent collected';

    return ['type' => $type, 'rate' => $rate, 'label' => $label];
}

/**
 * The landlord's account with us: rent collected on their behalf, less our
 * management fee, repairs and expenses paid for their properties, advances
 * and payouts already made. The balance is what we hold for them.
 *
 * Give a property id to see one property alone. Advances and payouts are
 * made to the landlord rather than to a property, so a property statement
 * leaves them out and its balance is the property's net income.
 *
 * The deductions match the payout calculator (payouts.php), so a month that
 * has been paid out comes back to nil.
 *
 * Each row: kind, date, doc_no, narration, amount (+ for the landlord,
 * - against them), balance.
 *
 * @return array{from: ?string, to: string, scope: string, opening: float,
 *               rows: array, closing: float, totals: array, fee: array}
 */
function landlordLedger(PDO $pdo, ?string $landlordId, ?string $propertyId, ?string $from = null, ?string $to = null): array {
    ensureCorrectionSchema($pdo);

    $to       = $to ?: date('Y-m-d');
    $scope    = $propertyId ? 'property' : 'landlord';
    $fee      = landlordFeeTerms($pdo, $landlordId);
    $currency = getSetting($pdo, 'currency_symbol', 'KSh');

    // Which properties are in scope
    [$scopeSql, $scopeArg] = $propertyId ? ['p.id = ?', $propertyId] : ['p.landlord_id = ?', (string)$landlordId];

    $all = [];   // every entry up to $to; split into brought-forward and period below

    // ── Rent collected ────────────────────────────────────────────────
    // A payment belongs to the unit of the lease it was paid against; when it
    // names none, the invoice's lease, then the tenant's current lease.
    $byMonth = [];
    try {
        $stmt = $pdo->prepare("
            SELECT tr.*, t.full_name AS tenant_name, u.unit_number, p.title AS property_title
            FROM transactions tr
            JOIN tenants t ON t.id = tr.tenant_id
            JOIN leases l  ON l.id = COALESCE(
                    tr.lease_id,
                    (SELECT i.lease_id FROM invoices i WHERE i.id = tr.invoice_id),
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
            $group  = trim((string)($r['payment_group'] ?? ''));
            $amount = round((float)$r['amount'], 2);
            $date   = substr((string)($r['transaction_date'] ?: $r['created_at']), 0, 10);
            $type   = stmtOneLine($r['transaction_type'] ?? '') ?: 'Rent';

            $byMonth[substr($date, 0, 7)] = ($byMonth[substr($date, 0, 7)] ?? 0) + $amount;

            if ($group !== '' && isset($byGroup[$group])) {
                $i = $byGroup[$group];
                $all[$i]['amount'] = round($all[$i]['amount'] + $amount, 2);
                $all[$i]['types'][] = $type;
                continue;
            }

            $where = 'Unit ' . stmtOneLine($r['unit_number'] ?? '')
                   . ($scope === 'landlord' ? ', ' . stmtOneLine($r['property_title'] ?? '') : '');

            $all[] = [
                'kind'   => 'collection',
                'date'   => $date,
                'sort'   => (string)($r['created_at'] ?? ''),
                'doc_no' => docNumber(DOC_RECEIPT, (string)$r['id'], (int)($r['revision_no'] ?? 0)),
                'who'    => stmtOneLine($r['tenant_name'] ?? ''),
                'where'  => $where,
                'types'  => [$type],
                'amount' => $amount,
            ];
            if ($group !== '') $byGroup[$group] = array_key_last($all);
        }
    } catch (PDOException $e) {
        error_log('statement: collections failed — ' . $e->getMessage());
    }

    foreach ($all as $i => $r) {
        $all[$i]['narration'] = $r['doc_no'] . '. ' . implode(', ', array_unique($r['types']))
            . ' received from ' . $r['who'] . ' — ' . $r['where'];
    }

    // ── Management fee, once a month on what was collected that month ──
    // A fixed fee is charged to the landlord, not split across properties.
    ksort($byMonth);
    foreach ($byMonth as $ym => $collected) {
        $monthName = date('F Y', strtotime($ym . '-01'));
        if ($fee['type'] === 'fixed') {
            if ($scope === 'property') continue;
            $amount = $fee['rate'];
            $text   = 'Management fee (fixed) — ' . $monthName;
        } else {
            $amount = round($collected * $fee['rate'] / 100, 2);
            $text   = 'Management fee — ' . rtrim(rtrim(number_format($fee['rate'], 2), '0'), '.') . '% of '
                    . $currency . ' ' . number_format($collected, 2) . ' collected in ' . $monthName;
        }
        if ($amount <= 0) continue;

        $date  = min(date('Y-m-t', strtotime($ym . '-01')), $to);
        $all[] = ['kind' => 'fee', 'date' => $date, 'sort' => $date, 'doc_no' => '', 'narration' => $text, 'amount' => -$amount];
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
                          'narration' => 'Advance paid' . ($purpose !== '' ? ' — ' . $purpose : ''),
                          'amount' => -round((float)$r['amount'], 2)];
            }
        } catch (PDOException $e) {}

        // ── Payouts ───────────────────────────────────────────────────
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
                $parts  = array_filter([
                    'Payout' . ($ref !== '' ? ' ' . $ref : ''),
                    $method,
                    $period !== '' ? 'Settlement for ' . $period : '',
                    ($r['status'] ?? '') === 'Pending' ? 'Pending' : '',
                ]);

                $all[] = ['kind' => 'payout', 'date' => $date, 'sort' => (string)($r['created_at'] ?? ''),
                          'doc_no' => $ref, 'narration' => implode('. ', $parts),
                          'amount' => -round((float)$r['amount'], 2)];
            }
        } catch (PDOException $e) {
            error_log('statement: payouts failed — ' . $e->getMessage());
        }
    }

    // Money in before deductions on the same day
    $order = ['collection' => 0, 'fee' => 1, 'repair' => 2, 'expense' => 3, 'advance' => 4, 'payout' => 5];
    usort($all, function ($a, $b) use ($order) {
        if ($a['date'] !== $b['date']) return strcmp($a['date'], $b['date']);
        if ($a['kind'] !== $b['kind']) return $order[$a['kind']] <=> $order[$b['kind']];
        return strcmp($a['sort'], $b['sort']);
    });

    $opening = 0.0;
    $rows    = [];
    $totals  = ['collected' => 0.0, 'fees' => 0.0, 'repairs' => 0.0, 'expenses' => 0.0, 'advances' => 0.0, 'payouts' => 0.0];
    $bucket  = ['collection' => 'collected', 'fee' => 'fees', 'repair' => 'repairs',
                'expense' => 'expenses', 'advance' => 'advances', 'payout' => 'payouts'];

    foreach ($all as $r) {
        if ($from && $r['date'] < $from) { $opening += $r['amount']; continue; }
        $rows[] = $r;
        $totals[$bucket[$r['kind']]] += $r['amount'];
    }

    $running = $opening;
    foreach ($rows as $i => $r) {
        $running += $r['amount'];
        $rows[$i]['balance'] = round($running, 2);
    }

    foreach ($totals as $k => $v) $totals[$k] = round($v, 2);

    return [
        'from'    => $from,
        'to'      => $to,
        'scope'   => $scope,
        'opening' => round($opening, 2),
        'rows'    => $rows,
        'closing' => round($running, 2),
        'totals'  => $totals,
        'fee'     => $fee,
    ];
}
