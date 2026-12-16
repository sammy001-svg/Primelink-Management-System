<?php
/**
 * Landlord monthly statement — Primelink Management System
 *
 * The statement a landlord receives each month, laid out like the agency's own
 * rent schedule: one line per house showing what the tenant brought forward,
 * was charged, paid and carries forward — rent, electricity, water, service
 * charges and deposit side by side — with receipt numbers, dates and remarks,
 * then the remittance worked out underneath:
 *
 *     Rent collected (amount available for commission)
 *     Less commission · Less letting fees
 *     Add electricity · water · service charges collected
 *     Less paid directly to landlord · repairs · expenses
 *     Add/(less) balance brought forward
 *     = Net amount due  − advances − rent remitted  = balance carried forward
 *
 * The remittance comes from landlordLedger(), so this statement, the
 * landlord's account history and next month's balance brought forward always
 * agree. One data structure feeds three outputs: the page in the app, an
 * Excel workbook and a PDF.
 */

require_once __DIR__ . '/statement_doc.php';
require_once __DIR__ . '/xlsx_writer.php';
require_once __DIR__ . '/pdf_writer.php';

/* ═══════════════════════════════════════════════════════════════════════
   SCHEMA
   ═══════════════════════════════════════════════════════════════════════ */

/** Staff remarks per house per month ("locked", "follow up", …). */
function ensureStatementRemarksSchema(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `landlord_statement_remarks` (
                `row_key`    VARCHAR(80)  NOT NULL,
                `period`     CHAR(7)      NOT NULL,
                `remark`     VARCHAR(255) NOT NULL,
                `updated_by` VARCHAR(36)  NULL,
                `updated_at` TIMESTAMP    DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`row_key`, `period`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (PDOException $e) {}
}

/* ═══════════════════════════════════════════════════════════════════════
   MONTHS, COLUMNS, FORMATTING
   ═══════════════════════════════════════════════════════════════════════ */

/** A valid 'YYYY-MM', defaulting to the current month. */
function scheduleMonth(?string $ym): string {
    $ym = trim((string)$ym);
    if (preg_match('/^(\d{4})-(\d{2})$/', $ym, $m) && checkdate((int)$m[2], 1, (int)$m[1])) return $ym;
    return date('Y-m');
}

/** The months offered in the picker, newest first: 'YYYY-MM' => 'August 2026'. */
function scheduleMonthOptions(int $back = 24): array {
    $out = [];
    $ts  = strtotime(date('Y-m-01'));
    for ($i = 0; $i <= $back; $i++) {
        $t = strtotime("-{$i} months", $ts);
        $out[date('Y-m', $t)] = date('F Y', $t);
    }
    return $out;
}

/**
 * A statement period from its code: 'YYYY-MM' (a month), 'YYYY-Qn' (a
 * quarter) or 'YYYY' (a year). The statement picker's 'm:' / 'q:' / 'y:'
 * forms are accepted too. Anything else is the current month.
 *
 * @return array{code:string, kind:string, unit:string, start:string, end:string,
 *               label:string, short:string, prev:string}
 *   code   what is stored against remarks and put in links (fits CHAR(7))
 *   kind   month | quarter | year;  unit  Month | Quarter | Year
 *   label  "August 2026" · "Q3 2026 (Jul – Sep)" · "Year 2026"
 *   short  "August 2026" · "Q3 2026" · "Year 2026"  (file and sheet names)
 *   prev   the period before, for "brought forward from …"
 */
function schedulePeriod(?string $code): array {
    $code = trim((string)$code);
    if (preg_match('/^[mqy]:(.+)$/', $code, $m)) $code = $m[1];

    if (preg_match('/^(\d{4})-Q([1-4])$/', $code, $m)) {
        $y = (int)$m[1];
        $q = (int)$m[2];
        $start     = sprintf('%04d-%02d-01', $y, ($q - 1) * 3 + 1);
        [$py, $pq] = $q === 1 ? [$y - 1, 4] : [$y, $q - 1];
        return [
            'code'  => sprintf('%04d-Q%d', $y, $q),
            'kind'  => 'quarter',
            'unit'  => 'Quarter',
            'start' => $start,
            'end'   => date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $y, $q * 3))),
            'label' => statementQuarterLabel($y, $q),
            'short' => "Q{$q} {$y}",
            'prev'  => "Q{$pq} {$py}",
        ];
    }

    if (preg_match('/^(\d{4})$/', $code, $m) && (int)$m[1] >= 1990 && (int)$m[1] <= 2100) {
        $y = (int)$m[1];
        return [
            'code'  => (string)$y,
            'kind'  => 'year',
            'unit'  => 'Year',
            'start' => "{$y}-01-01",
            'end'   => "{$y}-12-31",
            'label' => "Year {$y}",
            'short' => "Year {$y}",
            'prev'  => (string)($y - 1),
        ];
    }

    $ym    = scheduleMonth($code);
    $start = $ym . '-01';
    return [
        'code'  => $ym,
        'kind'  => 'month',
        'unit'  => 'Month',
        'start' => $start,
        'end'   => date('Y-m-t', strtotime($start)),
        'label' => date('F Y', strtotime($start)),
        'short' => date('F Y', strtotime($start)),
        'prev'  => date('F Y', strtotime($start . ' -1 month')),
    ];
}

/**
 * The periods offered for the rent statement, grouped for <optgroup>s:
 * ['Monthly' => ['2026-08' => 'August 2026', …], 'Quarterly' => ['2026-Q3' => …], 'Annually' => ['2026' => 'Year 2026', …]]
 */
function schedulePeriodGroups(): array {
    $out = [];
    foreach (statementPeriodGroups() as $group => $opts) {
        if ($group === 'Other') continue;
        foreach ($opts as $k => $label) $out[$group][substr((string)$k, 2)] = $label;
    }
    return $out;
}

/** <option>s for the rent statement's period picker, the chosen one selected even if it is older than the list. */
function schedulePeriodOptionsHtml(string $current): string {
    $e      = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $groups = schedulePeriodGroups();
    $listed = false;
    foreach ($groups as $opts) if (array_key_exists($current, $opts)) $listed = true;

    $html = '';
    if (!$listed) {
        $p     = schedulePeriod($current);
        $html .= '<option value="' . $e($p['code']) . '" selected>' . $e($p['label']) . '</option>';
    }
    foreach ($groups as $group => $opts) {
        $html .= '<optgroup label="' . $e($group) . '">';
        foreach ($opts as $k => $label) {
            $html .= '<option value="' . $e($k) . '"' . ((string)$k === $current ? ' selected' : '') . '>' . $e($label) . '</option>';
        }
        $html .= '</optgroup>';
    }
    return $html;
}

/**
 * The statement's columns, left to right. Money columns are keyed
 * "group.category": bf (balance brought forward), chg (charged this month),
 * paid, cf (balance carried forward).
 */
function scheduleColumns(): array {
    $cols = [
        ['key' => 'unit',   'label' => 'Hse/Rm',   'group' => null, 'type' => 'text'],
        ['key' => 'tenant', 'label' => 'Tenant',   'group' => null, 'type' => 'text'],
        ['key' => 'phone',  'label' => 'Contacts', 'group' => null, 'type' => 'text'],
    ];
    $short = ['rent' => 'Rent', 'elec' => 'Elec.', 'water' => 'Water', 'service' => 'Service', 'deposit' => 'Deposit'];
    foreach (scheduleGroups() as $g => $gl) {
        foreach ($short as $c => $l) {
            $cols[] = ['key' => $g . '.' . $c, 'label' => $l, 'group' => $g, 'type' => 'money'];
        }
        if ($g === 'chg') {
            $cols[] = ['key' => 'total_payable', 'label' => 'Total payable', 'group' => 'chg', 'type' => 'money', 'strong' => true];
        }
    }
    $cols[] = ['key' => 'rct',     'label' => 'Rct No.', 'group' => null, 'type' => 'text'];
    $cols[] = ['key' => 'dates',   'label' => 'Date',    'group' => null, 'type' => 'text'];
    $cols[] = ['key' => 'remarks', 'label' => 'Remarks', 'group' => null, 'type' => 'text'];
    return $cols;
}

/** Column-group captions; the middle two name the period ("Charged this quarter"). */
function scheduleGroups(string $kind = 'month'): array {
    $in = in_array($kind, ['month', 'quarter', 'year'], true) ? $kind : 'month';
    return ['bf' => 'Balance B/F', 'chg' => 'Charged this ' . $in, 'paid' => 'Paid this ' . $in, 'cf' => 'Balance C/F'];
}

/** A row's (or a total's) value for a column. */
function scheduleValue(array $row, string $key): mixed {
    if (str_contains($key, '.')) {
        [$g, $c] = explode('.', $key, 2);
        return (float)($row[$g][$c] ?? 0);
    }
    if ($key === 'total_payable') return (float)($row['total_payable'] ?? 0);
    return (string)($row[$key] ?? '');
}

/** Accounting style, as on the agency's spreadsheet: 1,234.00 · (1,234.00) · - */
function schedMoney(float $v): string {
    $v = round($v, 2);
    if (abs($v) < 0.005) return '-';
    return $v < 0 ? '(' . number_format(-$v, 2) . ')' : number_format($v, 2);
}

/** "Lucy" from "Lucy Wanjiru", for the short "A5 Lucy" lists in the summary. */
function scheduleFirstName(string $name): string {
    $parts = preg_split('/\s+/', trim($name));
    return (string)($parts[0] ?? '');
}

/* ═══════════════════════════════════════════════════════════════════════
   BUILDING THE STATEMENT
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * Everything on a landlord's rent statement for one month, quarter or year.
 * Returns null when the landlord (or the chosen property of theirs) does not exist.
 *
 * @param string|null $propertyId one of the landlord's properties, or null for all
 * @param string      $code       'YYYY-MM', 'YYYY-Qn' or 'YYYY' (see schedulePeriod)
 */
function landlordMonthlyStatement(PDO $pdo, string $landlordId, ?string $propertyId, string $code, string $preparedBy = ''): ?array {
    ensureStatementRemarksSchema($pdo);

    $period = schedulePeriod($code);
    $ym     = $period['code'];
    $start  = $period['start'];
    $end    = $period['end'];

    $ls = $pdo->prepare("SELECT * FROM landlords WHERE id = ?");
    $ls->execute([$landlordId]);
    $landlord = $ls->fetch();
    if (!$landlord) return null;

    $ps = $pdo->prepare("SELECT * FROM properties WHERE landlord_id = ? ORDER BY title");
    $ps->execute([$landlordId]);
    $allProps = $ps->fetchAll();

    $props = $allProps;
    if ($propertyId) {
        $props = array_values(array_filter($allProps, fn($p) => $p['id'] === $propertyId));
        if (!$props) return null;
    }

    // One property out of several is that property's account; otherwise the
    // landlord's whole account, advances and remittances included.
    $propertyOnly = $propertyId !== null && count($allProps) > 1;
    $ledger       = landlordLedger($pdo, $landlordId, $propertyOnly ? $propertyId : null, $start, $end);

    $sections = [];
    foreach ($props as $p) $sections[] = scheduleSection($pdo, $p, $start, $end);

    // Staff remarks for the month sit beside the automatic ones
    $keys = [];
    foreach ($sections as $s) foreach ($s['rows'] as $r) $keys[] = $r['key'];
    $notes = scheduleRemarks($pdo, $keys, $ym);
    foreach ($sections as $si => $s) {
        foreach ($s['rows'] as $ri => $r) {
            $note = (string)($notes[$r['key']] ?? '');
            $sections[$si]['rows'][$ri]['note']    = $note;
            $sections[$si]['rows'][$ri]['remarks'] = implode(' · ', array_filter([$r['auto'], $note], fn($x) => $x !== ''));
        }
    }

    $allRows = [];
    foreach ($sections as $s) $allRows = array_merge($allRows, $s['rows']);

    $company            = statementCompany($pdo);
    $company['tagline'] = trim(getSetting($pdo, 'company_tagline', ''));

    $titles = array_map(fn($p) => stmtOneLine($p['title']), $props);
    $codes  = array_values(array_filter(array_map(fn($p) => stmtOneLine($p['property_code'] ?? ''), $props)));
    $areas  = array_values(array_unique(array_filter(array_map(fn($p) => stmtOneLine($p['location'] ?? ''), $props))));

    return [
        'ym'            => $ym,
        'period'        => $period,
        'start'         => $start,
        'end'           => $end,
        'month'         => $period['label'],
        'short'         => $period['short'],
        'company'       => $company,
        'landlord'      => $landlord,
        'landlord_name' => stmtOneLine($landlord['full_name'] ?? ''),
        'landlord_code' => 'LL-' . strtoupper(substr((string)$landlord['id'], 0, 6)),
        'plot_name'     => count($titles) === 1 ? $titles[0] : (count($titles) === 2 ? implode(' & ', $titles) : 'All properties (' . count($titles) . ')'),
        'plot_no'       => $codes ? implode(', ', $codes) : '—',
        'area'          => $areas ? implode(', ', $areas) : '—',
        'prepared_by'   => $preparedBy !== '' ? $preparedBy : 'Accounts Department',
        'printed'       => date('d/m/Y H:i'),
        'sections'      => $sections,
        'grand'         => count($sections) > 1 ? scheduleTotals($allRows) : null,
        'summary'       => scheduleSummary($ledger, $period, $propertyOnly),
        'notes'         => scheduleNotes($ledger, $company, $propertyOnly, $period['kind']),
        'ledger'        => $ledger,
        'property_only' => $propertyOnly,
        'property_id'   => $propertyId,
    ];
}

/**
 * One property's houses for the month. Every lease on its units is followed
 * on its own — a tenant who left mid-month and the one who moved in are two
 * lines — and a unit with nobody in it shows as vacant.
 *
 * Charges and payments are placed on a lease exactly as the landlord ledger
 * places them: the lease they name, else the invoice's lease, else the
 * tenant's current (or latest) lease. That keeps the "paid" columns here
 * equal to the collections in the remittance summary.
 */
function scheduleSection(PDO $pdo, array $property, string $start, string $end): array {
    $cats = array_keys(landlordCategories());
    $zero = array_fill_keys($cats, 0.0);

    $us = $pdo->prepare("SELECT * FROM units WHERE property_id = ?");
    $us->execute([$property['id']]);
    $units = $us->fetchAll();
    usort($units, fn($a, $b) => strnatcasecmp((string)$a['unit_number'], (string)$b['unit_number']));
    $unitById  = [];
    foreach ($units as $u) $unitById[(string)$u['id']] = $u;
    $unitOrder = array_flip(array_keys($unitById));

    $byUnit = [];

    if ($unitById) {
        $in = implode(',', array_fill(0, count($unitById), '?'));
        $lq = $pdo->prepare("
            SELECT l.*, t.full_name AS tenant_name, t.phone AS tenant_phone
            FROM leases l
            LEFT JOIN tenants t ON t.id = l.tenant_id
            WHERE l.unit_id IN ($in)
        ");
        $lq->execute(array_keys($unitById));
        $leases = [];
        foreach ($lq->fetchAll() as $l) $leases[(string)$l['id']] = $l;

        $acc = [];
        foreach ($leases as $id => $l) {
            $acc[$id] = ['bf' => $zero, 'chg' => $zero, 'paid' => $zero, 'receipts' => [], 'direct' => 0.0];
        }

        $tenantIds = array_values(array_unique(array_filter(array_map(fn($l) => (string)$l['tenant_id'], $leases))));
        if ($tenantIds) {
            $tin = implode(',', array_fill(0, count($tenantIds), '?'));

            // Where something that names no lease belongs: the tenant's current lease, else their latest
            $fq = $pdo->prepare("SELECT id, tenant_id, status, start_date FROM leases WHERE tenant_id IN ($tin)");
            $fq->execute($tenantIds);
            $tenantLeases = $fq->fetchAll();
            usort($tenantLeases, fn($a, $b) =>
                [($b['status'] ?? '') === 'Active', (string)$b['start_date']] <=> [($a['status'] ?? '') === 'Active', (string)$a['start_date']]);
            $fallback = [];
            foreach ($tenantLeases as $l) {
                if (!isset($fallback[$l['tenant_id']])) $fallback[$l['tenant_id']] = (string)$l['id'];
            }

            // ── Charges ───────────────────────────────────────────────
            try {
                $cq = $pdo->prepare("
                    SELECT id, tenant_id, lease_id, amount, invoice_type, created_at
                    FROM invoices
                    WHERE status <> 'Cancelled' AND tenant_id IN ($tin) AND DATE(created_at) <= ?
                ");
                $cq->execute(array_merge($tenantIds, [$end]));
                foreach ($cq->fetchAll() as $r) {
                    $lid = $r['lease_id'] ?? ($fallback[$r['tenant_id']] ?? null);
                    if ($lid === null || !isset($acc[$lid])) continue;
                    $cat  = landlordCategoryOf($r['invoice_type'] ?? '');
                    $when = substr((string)$r['created_at'], 0, 10) < $start ? 'bf' : 'chg';
                    $acc[$lid][$when][$cat] += (float)$r['amount'];
                }
            } catch (PDOException $e) {
                error_log('schedule: charges failed — ' . $e->getMessage());
            }

            // ── Payments ──────────────────────────────────────────────
            // Newest first, like the receipts list, so a split payment takes
            // the same receipt number here as on the tenant's receipt.
            try {
                $pq = $pdo->prepare("
                    SELECT tr.*, iv.invoice_type AS inv_type, iv.lease_id AS inv_lease
                    FROM transactions tr
                    LEFT JOIN invoices iv ON iv.id = tr.invoice_id
                    WHERE tr.status = 'Paid' AND tr.tenant_id IN ($tin)
                      AND DATE(COALESCE(tr.transaction_date, tr.created_at)) <= ?
                    ORDER BY tr.transaction_date DESC, tr.created_at DESC
                ");
                $pq->execute(array_merge($tenantIds, [$end]));
                foreach ($pq->fetchAll() as $r) {
                    $lid = $r['lease_id'] ?? ($r['inv_lease'] ?? ($fallback[$r['tenant_id']] ?? null));
                    if ($lid === null || !isset($acc[$lid])) continue;

                    $cat    = landlordCategoryOf(($r['inv_type'] ?? '') ?: ($r['transaction_type'] ?? ''));
                    $amount = (float)$r['amount'];
                    $date   = substr((string)($r['transaction_date'] ?: $r['created_at']), 0, 10);

                    if ($date < $start) { $acc[$lid]['bf'][$cat] -= $amount; continue; }

                    $acc[$lid]['paid'][$cat] += $amount;
                    if ($cat !== 'deposit' && paidToLandlord($r['payment_method'] ?? '')) $acc[$lid]['direct'] += $amount;

                    $rk = trim((string)($r['payment_group'] ?? '')) ?: (string)$r['id'];
                    if (!isset($acc[$lid]['receipts'][$rk])) {
                        $acc[$lid]['receipts'][$rk] = [
                            'no'   => docNumber(DOC_RECEIPT, (string)$r['id'], (int)($r['revision_no'] ?? 0)),
                            'date' => $date,
                        ];
                    }
                }
            } catch (PDOException $e) {
                error_log('schedule: payments failed — ' . $e->getMessage());
            }
        }

        // ── One line per lease that touched the month ─────────────────
        $list = array_values($leases);
        usort($list, fn($a, $b) =>
            [$unitOrder[(string)$a['unit_id']] ?? 0, (string)$a['start_date']] <=> [$unitOrder[(string)$b['unit_id']] ?? 0, (string)$b['start_date']]);

        foreach ($list as $l) {
            $a       = $acc[(string)$l['id']];
            $moveIn  = substr((string)$l['start_date'], 0, 10);
            $active  = ($l['status'] ?? '') === 'Active';
            $moveOut = $active ? '' : substr((string)(($l['termination_date'] ?? null) ?: $l['end_date']), 0, 10);
            $inMonth = $moveIn <= $end && ($active || ($moveOut !== '' && $moveOut >= $start));

            $hasMoney = false;
            foreach (['bf', 'chg', 'paid'] as $g) {
                foreach ($a[$g] as $v) if (abs($v) > 0.009) $hasMoney = true;
            }
            if (!$inMonth && !$hasMoney) continue;

            $bf = $chg = $paid = $cf = [];
            foreach ($cats as $c) {
                $bf[$c]   = round($a['bf'][$c], 2);
                $chg[$c]  = round($a['chg'][$c], 2);
                $paid[$c] = round($a['paid'][$c], 2);
                $cf[$c]   = round($bf[$c] + $chg[$c] - $paid[$c], 2);
            }

            $auto = [];
            if ($moveIn >= $start && $moveIn <= $end) $auto[] = 'New tenant ' . date('d/m', strtotime($moveIn));
            if (!$active && $moveOut !== '' && $moveOut >= $start && $moveOut <= $end) $auto[] = 'Vacated ' . date('d/m', strtotime($moveOut));
            elseif (!$inMonth) $auto[] = 'Former tenant';
            if ($a['direct'] > 0.009) $auto[] = 'Paid landlord';

            $receipts = array_values($a['receipts']);
            usort($receipts, fn($x, $y) => strcmp($x['date'], $y['date']));

            $byUnit[(string)$l['unit_id']][] = [
                'key'           => (string)$l['id'],
                'unit_id'       => (string)$l['unit_id'],
                'current'       => $active,
                'unit'          => stmtOneLine($unitById[(string)$l['unit_id']]['unit_number'] ?? ''),
                'tenant'        => stmtOneLine($l['tenant_name'] ?? '') ?: '—',
                'phone'         => stmtOneLine($l['tenant_phone'] ?? ''),
                'bf'            => $bf,
                'chg'           => $chg,
                'paid'          => $paid,
                'cf'            => $cf,
                'total_payable' => round(array_sum($bf) + array_sum($chg), 2),
                'rct'           => implode(', ', array_column($receipts, 'no')),
                'dates'         => implode(', ', array_map(fn($x) => date('d/m/y', strtotime($x['date'])), $receipts)),
                'auto'          => implode(' · ', $auto),
                'vacant'        => false,
            ];
        }
    }

    // Houses in order, with the empty ones in their place
    $rows = [];
    foreach ($unitById as $uid => $u) {
        if (!empty($byUnit[$uid])) {
            foreach ($byUnit[$uid] as $r) $rows[] = $r;
            continue;
        }
        $rows[] = [
            'key'           => 'unit:' . $uid,
            'unit_id'       => (string)$uid,
            'current'       => false,
            'unit'          => stmtOneLine($u['unit_number'] ?? ''),
            'tenant'        => 'VACANT',
            'phone'         => '',
            'bf'            => $zero,
            'chg'           => $zero,
            'paid'          => $zero,
            'cf'            => $zero,
            'total_payable' => 0.0,
            'rct'           => '',
            'dates'         => '',
            'auto'          => ($u['status'] ?? '') === 'Maintenance' ? 'Under maintenance' : 'Vacant',
            'vacant'        => true,
        ];
    }

    $currency = getSetting($pdo, 'currency_symbol', 'KSh');
    $meta = [];
    if (!empty($property['property_code'])) $meta[] = 'Plot No. ' . stmtOneLine($property['property_code']);
    if (!empty($property['location']))      $meta[] = stmtOneLine($property['location']);
    $let = count(array_unique(array_column(array_filter($rows, fn($r) => $r['current']), 'unit_id')));
    $meta[] = count($unitById) . ' units, ' . $let . ' let';
    if ((float)($property['water_rate'] ?? 0) > 0)  $meta[] = 'Water @ ' . $currency . ' ' . number_format((float)$property['water_rate'], 2) . '/unit';
    if ((float)($property['garbage_fee'] ?? 0) > 0) $meta[] = 'Garbage ' . $currency . ' ' . number_format((float)$property['garbage_fee'], 2) . '/month';

    return [
        'property' => $property,
        'title'    => stmtOneLine($property['title'] ?? ''),
        'meta'     => implode(' · ', $meta),
        'rows'     => $rows,
        'totals'   => scheduleTotals($rows),
    ];
}

/** Column totals for a set of rows. */
function scheduleTotals(array $rows): array {
    $zero = array_fill_keys(array_keys(landlordCategories()), 0.0);
    $t    = ['bf' => $zero, 'chg' => $zero, 'paid' => $zero, 'cf' => $zero, 'total_payable' => 0.0];
    foreach ($rows as $r) {
        foreach (['bf', 'chg', 'paid', 'cf'] as $g) {
            foreach ($r[$g] as $c => $v) $t[$g][$c] += $v;
        }
        $t['total_payable'] += $r['total_payable'];
    }
    foreach (['bf', 'chg', 'paid', 'cf'] as $g) {
        foreach ($t[$g] as $c => $v) $t[$g][$c] = round($v, 2);
    }
    $t['total_payable'] = round($t['total_payable'], 2);
    return $t;
}

/**
 * The remittance, worked down to the balance carried forward. Every figure
 * comes from the landlord ledger for the month.
 *
 * @return array{lines: array, net: float, balance: float}
 *   each line: label, amount (signed; deductions negative), style
 *   (plain | subtotal | total)
 */
function scheduleSummary(array $ledger, array $period, bool $propertyOnly): array {
    $t      = $ledger['totals'];
    $c      = $ledger['cats'];
    $fee    = $ledger['fee'];
    $policy = $ledger['policy'];
    $month  = $period['short'];
    $prev   = $period['prev'];
    $rows   = $ledger['rows'];

    $units = function (string $kind) use ($rows): array {
        $out = [];
        foreach ($rows as $r) {
            if ($r['kind'] !== $kind) continue;
            $out[] = trim(($r['unit'] ?? '') . ' ' . scheduleFirstName($r['who'] ?? ''));
        }
        return array_values(array_unique(array_filter($out)));
    };
    $letting = $units('letting');
    $direct  = $units('direct');

    $lines   = [];
    $lines[] = ['label' => 'Rent collected (amount available for commission)', 'amount' => $c['rent'], 'style' => 'plain'];
    $lines[] = ['label' => $fee['type'] === 'fixed'
                    ? 'Less: Management commission (fixed monthly fee)'
                    : 'Less: Management commission @ ' . stmtPercent($fee['rate']),
                'amount' => $t['fees'], 'style' => 'plain'];
    if ($policy['letting_rate'] > 0 || abs($t['letting']) > 0.009) {
        $lines[] = ['label' => 'Less: Letting fees @ ' . stmtPercent($policy['letting_rate']) . " of first month's rent"
                             . ($letting ? ' — ' . implode(', ', $letting) : ''),
                    'amount' => $t['letting'], 'style' => 'plain'];
    }
    $lines[] = ['label' => 'Add: Electricity collected',             'amount' => $c['elec'],    'style' => 'plain'];
    $lines[] = ['label' => 'Add: Water collected',                   'amount' => $c['water'],   'style' => 'plain'];
    $lines[] = ['label' => 'Add: Service & other charges collected', 'amount' => $c['service'], 'style' => 'plain'];
    if ($policy['remit_deposit']) {
        $lines[] = ['label' => 'Add: Deposits collected', 'amount' => $c['deposit'], 'style' => 'plain'];
    }
    $lines[] = ['label' => 'Less: Paid directly to landlord' . ($direct ? ' — ' . implode(', ', $direct) : ''),
                'amount' => $t['direct'], 'style' => 'plain'];
    $lines[] = ['label' => 'Less: Repairs & maintenance', 'amount' => $t['repairs'],  'style' => 'plain'];
    $lines[] = ['label' => 'Less: Property expenses',     'amount' => $t['expenses'], 'style' => 'plain'];
    $lines[] = ['label' => 'Add/(less): Balance brought forward from ' . $prev, 'amount' => $ledger['opening'], 'style' => 'plain'];

    $net = round($ledger['opening'] + $t['collected'] + $t['fees'] + $t['letting'] + $t['direct'] + $t['repairs'] + $t['expenses'], 2);

    if ($propertyOnly) {
        $lines[] = ['label' => 'Net income for ' . $month, 'amount' => $net, 'style' => 'total'];
        return ['lines' => $lines, 'net' => $net, 'balance' => $net];
    }

    $lines[] = ['label' => 'Net amount due for ' . $month, 'amount' => $net, 'style' => 'subtotal'];

    $advances = array_values(array_filter($rows, fn($r) => $r['kind'] === 'advance'));
    $payouts  = array_values(array_filter($rows, fn($r) => $r['kind'] === 'payout'));
    if (!$advances) $lines[] = ['label' => 'Less: Advances', 'amount' => 0.0, 'style' => 'plain'];
    foreach ($advances as $r) {
        $lines[] = ['label' => 'Less: Advance — ' . date('d/m/y', strtotime($r['date'])) . (!empty($r['detail']) ? ' — ' . $r['detail'] : ''),
                    'amount' => $r['amount'], 'style' => 'plain'];
    }
    if (!$payouts) $lines[] = ['label' => 'Less: Rent remitted', 'amount' => 0.0, 'style' => 'plain'];
    foreach ($payouts as $r) {
        $lines[] = ['label' => 'Less: Rent remitted — ' . date('d/m/y', strtotime($r['date']))
                             . (!empty($r['ref']) ? ' — ' . $r['ref'] : '') . (!empty($r['detail']) ? ' (' . $r['detail'] . ')' : ''),
                    'amount' => $r['amount'], 'style' => 'plain'];
    }
    $lines[] = ['label' => 'Balance payable / (overpaid), carried forward', 'amount' => $ledger['closing'], 'style' => 'total'];

    return ['lines' => $lines, 'net' => $net, 'balance' => $ledger['closing']];
}

/** The small print under the remittance. */
function scheduleNotes(array $ledger, array $company, bool $propertyOnly, string $kind = 'month'): array {
    $policy = $ledger['policy'];
    $cur    = $company['currency'];
    $unit   = in_array($kind, ['month', 'quarter', 'year'], true) ? $kind : 'month';

    $notes   = [];
    $notes[] = 'Commission: ' . $ledger['fee']['label'] . '. Electricity, water and service charges are passed on in full, without commission.';
    if ($policy['letting_rate'] > 0) {
        $notes[] = 'Letting fee: ' . stmtPercent($policy['letting_rate']) . " of the first month's rent for each new tenant placed.";
    }
    if ($policy['remit_deposit']) {
        $notes[] = 'Tenant deposits collected are passed on to the landlord.';
    } else {
        $notes[] = 'Tenant deposits are held in trust by ' . $company['name'] . '.'
                 . ($ledger['deposits_held'] > 0.009 ? ' Received this ' . $unit . ': ' . $cur . ' ' . number_format($ledger['deposits_held'], 2) . '.' : '');
    }
    $notes[] = 'Service & other: garbage, Wi-Fi, service charge, penalties and other charges.';
    $notes[] = 'Balance B/F and C/F are what each tenant owed at the start and end of the ' . $unit . '; figures in brackets are credits (paid in advance).';
    if ($propertyOnly) {
        $notes[] = 'This statement covers one property. Advances and remittances appear on the full landlord statement.';
    }
    return $notes;
}

/* ═══════════════════════════════════════════════════════════════════════
   REMARKS
   ═══════════════════════════════════════════════════════════════════════ */

function scheduleRemarks(PDO $pdo, array $keys, string $ym): array {
    if (!$keys) return [];
    try {
        $in = implode(',', array_fill(0, count($keys), '?'));
        $st = $pdo->prepare("SELECT row_key, remark FROM landlord_statement_remarks WHERE period = ? AND row_key IN ($in)");
        $st->execute(array_merge([$ym], $keys));
        return array_column($st->fetchAll(), 'remark', 'row_key');
    } catch (PDOException $e) {
        return [];
    }
}

/** Save the remarks typed on a statement. An emptied box removes its remark. */
function saveScheduleRemarks(PDO $pdo, array $remarks, string $ym, ?string $userId): int {
    ensureStatementRemarksSchema($pdo);
    $ym  = schedulePeriod($ym)['code'];
    $up  = $pdo->prepare("
        INSERT INTO landlord_statement_remarks (row_key, period, remark, updated_by)
        VALUES (?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE remark = VALUES(remark), updated_by = VALUES(updated_by)
    ");
    $del = $pdo->prepare("DELETE FROM landlord_statement_remarks WHERE row_key = ? AND period = ?");

    $saved = 0;
    foreach ($remarks as $key => $text) {
        $key = (string)$key;
        if (!preg_match('/^(unit:)?[A-Za-z0-9-]{1,64}$/', $key)) continue;
        $text = mb_substr(stmtOneLine((string)$text), 0, 255);
        if ($text === '') $del->execute([$key, $ym]);
        else              $up->execute([$key, $ym, $text, $userId]);
        $saved++;
    }
    return $saved;
}

/* ═══════════════════════════════════════════════════════════════════════
   IN THE APP
   ═══════════════════════════════════════════════════════════════════════ */

function scheduleStyles(): string {
    static $done = false;
    if ($done) return '';
    $done = true;
    return <<<'CSS'
<style>
.ls { background:#fff; color:#111827; font-family:Arial, Helvetica, sans-serif; font-size:11px; line-height:1.35;
      padding:18px 20px 22px; min-width:1180px; text-align:left; }
.ls *, .ls *::before, .ls *::after { box-sizing:border-box; }
.ls table { border-collapse:collapse; }
.ls-top { display:flex; justify-content:space-between; align-items:flex-start; gap:24px; padding-bottom:10px; border-bottom:2px solid #111827; }
.ls-brand { display:flex; gap:12px; align-items:center; }
.ls-logo { max-height:52px; max-width:130px; object-fit:contain; }
.ls-co { font-size:18px; font-weight:800; letter-spacing:.2px; color:#111827; }
.ls-tag { font-size:9.5px; font-weight:700; text-transform:uppercase; letter-spacing:.4px; color:#374151; margin-top:2px; }
.ls-addr { font-size:10px; color:#4b5563; margin-top:2px; }
.ls-title { text-align:right; }
.ls-t1 { font-size:19px; font-weight:800; text-transform:uppercase; letter-spacing:.6px; }
.ls-t2 { font-size:13px; font-weight:700; color:#15803d; margin-top:2px; }
.ls-info { width:100%; margin:10px 0 14px; border:1px solid #9ca3af; }
.ls-info th { width:9%; background:#f3f4f6; font-size:9.5px; font-weight:700; text-transform:uppercase; letter-spacing:.3px;
              color:#4b5563; text-align:left; padding:5px 8px; border:1px solid #d1d5db; white-space:nowrap; }
.ls-info td { padding:5px 8px; border:1px solid #d1d5db; font-weight:700; font-size:11.5px; }
.ls-sec { display:flex; flex-wrap:wrap; align-items:baseline; gap:10px; background:#334155; color:#fff; padding:6px 10px; margin-top:12px; }
.ls-sec b { font-size:12.5px; text-transform:uppercase; letter-spacing:.4px; }
.ls-sec span { font-size:10.5px; color:#cbd5e1; }
.ls-grid { width:100%; font-size:10.5px; }
.ls-grid th, .ls-grid td { border:1px solid #c7ccd4; padding:3px 5px; }
.ls-grid thead th { font-size:9.5px; font-weight:700; text-align:center; color:#1f2937; line-height:1.2; }
.ls-grid .g-none { background:#f3f4f6; }
.ls-grid .g-bf   { background:#ededed; }
.ls-grid .g-chg  { background:#ddebf7; }
.ls-grid .g-paid { background:#e2efda; }
.ls-grid .g-cf   { background:#fff2cc; }
.ls-grid td.m { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; }
.ls-grid td.strong { font-weight:700; background:#f5f9fd; }
.ls-grid td.t { white-space:nowrap; }
.ls-grid td.wrap { white-space:normal; min-width:90px; }
.ls-grid tbody tr:nth-child(even) td { background-color:#fafafa; }
.ls-grid tbody tr:nth-child(even) td.strong { background:#eef4fb; }
.ls-grid tr.vac td { color:#6b7280; font-style:italic; }
.ls-grid tfoot td { font-weight:700; background:#e5e7eb; border-top:2px solid #374151; }
.ls-grand { margin-top:8px; font-size:11px; font-weight:700; text-align:right; color:#111827; }
.ls-auto { display:block; color:#6b7280; font-size:9.5px; }
.ls-rem input { width:100%; min-width:120px; border:1px solid #d1d5db; border-radius:4px; padding:2px 5px; font-size:10.5px;
                font-family:inherit; background:#fff; color:#111827; }
.ls-rem input:focus { outline:none; border-color:#16a34a; box-shadow:0 0 0 2px rgba(22,163,74,.15); }
.ls-save { display:flex; justify-content:flex-end; margin-top:8px; }
.ls-save button { font:inherit; font-weight:700; font-size:11px; padding:6px 14px; border-radius:6px; border:1px solid #16a34a;
                  background:#16a34a; color:#fff; cursor:pointer; }
.ls-bottom { display:grid; grid-template-columns:minmax(0, 1.25fr) minmax(0, 1fr); gap:26px; margin-top:18px; align-items:start; }
.ls-sum { width:100%; border:1px solid #9ca3af; }
.ls-sum caption { text-align:left; font-weight:800; font-size:11.5px; text-transform:uppercase; letter-spacing:.4px; padding:0 0 5px; }
.ls-sum td { padding:4px 10px; border-bottom:1px solid #e5e7eb; }
.ls-sum td.a { text-align:right; white-space:nowrap; width:130px; font-variant-numeric:tabular-nums; }
.ls-sum tr.subtotal td { font-weight:700; border-top:1px solid #374151; background:#f9fafb; }
.ls-sum tr.total td { font-weight:800; font-size:12px; background:#ecfdf5; border-top:1px solid #111827; border-bottom:3px double #111827; }
.ls-notes h4 { margin:0 0 5px; font-size:11.5px; font-weight:800; text-transform:uppercase; letter-spacing:.4px; }
.ls-notes p { margin:0 0 4px; font-size:10.5px; color:#374151; }
.ls-sign { display:grid; grid-template-columns:repeat(3, 1fr); gap:14px; margin-top:22px; }
.ls-sign div { border-top:1px solid #111827; padding-top:3px; font-size:9.5px; color:#4b5563; text-transform:uppercase; letter-spacing:.3px; }
.ls-paper { background:#fff; border:1px solid var(--border, #e4e7ec); border-radius:8px; overflow-x:auto;
            box-shadow:0 1px 2px rgba(16,24,40,.04), 0 8px 24px -8px rgba(16,24,40,.10); }
</style>
CSS;
}

/**
 * The statement as a page section.
 *
 * $opt: editable (bool) — staff may type remarks;
 *       action, redirect — where the remarks form posts and returns to.
 */
function renderLandlordSchedule(array $st, array $opt = []): string {
    $edit   = !empty($opt['editable']);
    $cols   = scheduleColumns();
    $groups = scheduleGroups($st['period']['kind'] ?? 'month');
    $co     = $st['company'];
    $e      = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

    // Header spans: plain columns stand two rows tall, money groups share a caption
    $spans = [];
    foreach ($cols as $c) {
        $g = $c['group'] ?? '';
        if ($g !== '' && $spans && $spans[count($spans) - 1]['g'] === $g) { $spans[count($spans) - 1]['n']++; continue; }
        $spans[] = ['g' => $g, 'n' => 1, 'label' => $c['label']];
    }

    ob_start();
    echo scheduleStyles();
    ?>
<div class="ls">
    <div class="ls-top">
        <div class="ls-brand">
            <?php if (!empty($co['logo'])): ?>
            <img class="ls-logo" src="<?php echo $e($co['logo']); ?>" alt="" onerror="this.remove()">
            <?php endif; ?>
            <div>
                <div class="ls-co"><?php echo $e($co['name']); ?></div>
                <?php if ($co['tagline'] !== ''): ?><div class="ls-tag"><?php echo $e($co['tagline']); ?></div><?php endif; ?>
                <div class="ls-addr"><?php echo $e(implode(' · ', $co['lines'])); ?></div>
            </div>
        </div>
        <div class="ls-title">
            <div class="ls-t1">Landlord Statement</div>
            <div class="ls-t2"><?php echo $e($st['month']); ?></div>
        </div>
    </div>

    <table class="ls-info">
        <tr>
            <th>Landlord</th><td><?php echo $e($st['landlord_name']); ?></td>
            <th>Landlord code</th><td><?php echo $e($st['landlord_code']); ?></td>
            <th>Plot name</th><td><?php echo $e($st['plot_name']); ?></td>
            <th>Plot no.</th><td><?php echo $e($st['plot_no']); ?></td>
        </tr>
        <tr>
            <th>Area</th><td><?php echo $e($st['area']); ?></td>
            <th><?php echo $e($st['period']['unit'] ?? 'Month'); ?></th><td><?php echo $e($st['month']); ?></td>
            <th>Prepared by</th><td><?php echo $e($st['prepared_by']); ?></td>
            <th>Printed</th><td><?php echo $e($st['printed']); ?></td>
        </tr>
    </table>

    <?php foreach ($st['sections'] as $sec): ?>
    <div class="ls-sec"><b><?php echo $e($sec['title']); ?></b><span><?php echo $e($sec['meta']); ?></span></div>
    <table class="ls-grid">
        <thead>
            <tr>
                <?php foreach ($spans as $sp): ?>
                <?php if ($sp['g'] === ''): ?>
                <th rowspan="2" class="g-none"><?php echo $e($sp['label']); ?></th>
                <?php else: ?>
                <th colspan="<?php echo $sp['n']; ?>" class="g-<?php echo $sp['g']; ?>"><?php echo $e(strtoupper($groups[$sp['g']])); ?></th>
                <?php endif; ?>
                <?php endforeach; ?>
            </tr>
            <tr>
                <?php foreach ($cols as $c): if (($c['group'] ?? '') === '') continue; ?>
                <th class="g-<?php echo $c['group']; ?>"><?php echo $e($c['label']); ?></th>
                <?php endforeach; ?>
            </tr>
        </thead>
        <tbody>
            <?php if (!$sec['rows']): ?>
            <tr><td colspan="<?php echo count($cols); ?>" style="text-align:center;color:#6b7280;padding:14px;">No houses recorded for this property.</td></tr>
            <?php endif; ?>
            <?php foreach ($sec['rows'] as $r): ?>
            <tr class="<?php echo $r['vacant'] ? 'vac' : ''; ?>">
                <?php foreach ($cols as $c):
                    $v = scheduleValue($r, $c['key']);
                    if ($c['type'] === 'money'):
                ?>
                <td class="m<?php echo !empty($c['strong']) ? ' strong' : ''; ?>"><?php echo $e(schedMoney((float)$v)); ?></td>
                <?php elseif ($c['key'] === 'remarks' && $edit): ?>
                <td class="ls-rem">
                    <?php if ($r['auto'] !== ''): ?><span class="ls-auto"><?php echo $e($r['auto']); ?></span><?php endif; ?>
                    <input type="text" form="lsRemarks" name="remarks[<?php echo $e($r['key']); ?>]" value="<?php echo $e($r['note'] ?? ''); ?>"
                           maxlength="255" placeholder="Add remark" aria-label="Remark for <?php echo $e($r['unit']); ?>">
                </td>
                <?php else: ?>
                <td class="<?php echo in_array($c['key'], ['tenant', 'rct', 'remarks'], true) ? 'wrap' : 't'; ?>"><?php echo $e($v); ?></td>
                <?php endif; ?>
                <?php endforeach; ?>
            </tr>
            <?php endforeach; ?>
        </tbody>
        <tfoot>
            <tr>
                <td colspan="3">Total</td>
                <?php foreach ($cols as $c): if ($c['type'] !== 'money') continue; ?>
                <td class="m"><?php echo $e(schedMoney((float)scheduleValue($sec['totals'], $c['key']))); ?></td>
                <?php endforeach; ?>
                <td colspan="3"></td>
            </tr>
        </tfoot>
    </table>
    <?php endforeach; ?>

    <?php if (!empty($st['grand'])): $g = $st['grand']; ?>
    <div class="ls-grand">
        All properties — Total payable <?php echo $e(schedMoney($g['total_payable'])); ?>
        &nbsp;·&nbsp; Paid <?php echo $e(schedMoney(array_sum($g['paid']))); ?>
        &nbsp;·&nbsp; Balance C/F <?php echo $e(schedMoney(array_sum($g['cf']))); ?>
    </div>
    <?php endif; ?>

    <?php if ($edit): ?>
    <form id="lsRemarks" method="POST" action="<?php echo $e($opt['action'] ?? 'actions/landlord_statement_actions.php'); ?>" class="ls-save">
        <input type="hidden" name="action" value="save_remarks">
        <input type="hidden" name="period" value="<?php echo $e($st['ym']); ?>">
        <input type="hidden" name="_redirect" value="<?php echo $e($opt['redirect'] ?? ''); ?>">
        <button type="submit">Save remarks</button>
    </form>
    <?php endif; ?>

    <div class="ls-bottom">
        <table class="ls-sum">
            <caption>Remittance summary — <?php echo $e($st['month']); ?></caption>
            <?php foreach ($st['summary']['lines'] as $ln): ?>
            <tr class="<?php echo $ln['style'] !== 'plain' ? $e($ln['style']) : ''; ?>">
                <td><?php echo $e($ln['label']); ?></td>
                <td class="a"><?php echo $e(schedMoney((float)$ln['amount'])); ?></td>
            </tr>
            <?php endforeach; ?>
        </table>
        <div class="ls-notes">
            <h4>Notes</h4>
            <?php foreach ($st['notes'] as $n): ?><p><?php echo $e($n); ?></p><?php endforeach; ?>
            <div class="ls-sign">
                <div>Prepared by</div><div>Checked by</div><div>Landlord</div>
            </div>
        </div>
    </div>
</div>
    <?php
    return (string)ob_get_clean();
}

/** "Otieno Githuki Statement August 2026.pdf" */
function scheduleFileName(array $st, string $ext): string {
    $name = preg_replace('/[^A-Za-z0-9 _.-]+/', '', $st['landlord_name']) ?: 'Landlord';
    $plot = count($st['sections']) === 1 ? ' ' . preg_replace('/[^A-Za-z0-9 _.-]+/', '', $st['sections'][0]['title']) : '';
    return trim(preg_replace('/\s+/', ' ', $name . $plot . ' Statement ' . ($st['short'] ?? $st['month']))) . '.' . $ext;
}

/* ═══════════════════════════════════════════════════════════════════════
   EXCEL
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * The statement as a live workbook: totals, total payable and balances
 * carried forward are formulas, so a landlord can adjust a figure and see
 * the sheet follow.
 */
function exportLandlordScheduleXlsx(array $st): void {
    $cols  = scheduleColumns();
    $nCols = count($cols);
    $co    = $st['company'];

    // Column positions (1-based) of each money cell, for formulas
    $pos = [];
    foreach ($cols as $i => $c) $pos[$c['key']] = $i + 1;
    $L = fn(string $key) => XlsxWriter::col($pos[$key]);

    $book          = new XlsxWriter();
    $book->title   = 'Landlord Statement — ' . $st['landlord_name'] . ' — ' . $st['month'];
    $book->creator = $co['name'];
    $sh            = $book->addSheet($st['short'] ?? $st['month']);
    $sh->setup['footer']    = $co['name'] . ' · Landlord statement · ' . $st['landlord_name'] . ' · ' . $st['month'];
    $sh->setup['paper']     = 9;
    $sh->setup['landscape'] = true;

    $fills = ['bf' => 'EDEDED', 'chg' => 'DDEBF7', 'paid' => 'E2EFDA', 'cf' => 'FFF2CC', '' => 'F3F4F6'];
    $grid  = ['border' => 'all', 'border_color' => 'B6BCC6'];

    // Widths
    foreach ($cols as $i => $c) {
        $w = match ($c['key']) {
            'unit' => 7.5, 'tenant' => 22, 'phone' => 13.5, 'rct' => 16, 'dates' => 10.5, 'remarks' => 26,
            'total_payable' => 12.5, default => 10.5,
        };
        $sh->width($i + 1, $w);
    }

    // ── Letterhead ────────────────────────────────────────────────────
    $split = 16;
    $sh->set(1, 1, $co['name'], ['bold' => true, 'size' => 16, 'color' => '111827']);
    $sh->merge(1, 1, 1, $split);
    $sh->set(1, $split + 1, 'LANDLORD STATEMENT', ['bold' => true, 'size' => 15, 'align' => 'right']);
    $sh->merge(1, $split + 1, 1, $nCols);
    $sh->height(1, 24);

    $sh->set(2, 1, mb_strtoupper($co['tagline']), ['bold' => true, 'size' => 8.5, 'color' => '374151']);
    $sh->merge(2, 1, 2, $split);
    $sh->set(2, $split + 1, $st['month'], ['bold' => true, 'size' => 11, 'color' => '15803D', 'align' => 'right']);
    $sh->merge(2, $split + 1, 2, $nCols);

    $sh->set(3, 1, implode('  ·  ', $co['lines']), ['size' => 9, 'color' => '4B5563']);
    $sh->merge(3, 1, 3, $split);
    $sh->set(3, $split + 1, 'Printed ' . $st['printed'], ['size' => 8, 'color' => '6B7280', 'align' => 'right']);
    $sh->merge(3, $split + 1, 3, $nCols);
    $sh->height(4, 6);

    // ── Landlord & plot details ───────────────────────────────────────
    $info = [
        5 => [['Landlord', $st['landlord_name']], ['Landlord code', $st['landlord_code']], ['Plot name', $st['plot_name']], ['Plot no.', $st['plot_no']]],
        6 => [['Area', $st['area']], [$st['period']['unit'] ?? 'Month', $st['month']], ['Prepared by', $st['prepared_by']], ['Printed', $st['printed']]],
    ];
    $starts = [1, 8, 15, 21];
    foreach ($info as $row => $items) {
        foreach ($items as $k => [$label, $value]) {
            $c1   = $starts[$k];
            $cEnd = ($starts[$k + 1] ?? ($nCols + 1)) - 1;
            $sh->set($row, $c1, $label, ['bold' => true, 'size' => 8, 'color' => '4B5563', 'fill' => 'F3F4F6'] + $grid);
            $sh->merge($row, $c1, $row, $c1 + 1, ['fill' => 'F3F4F6'] + $grid);
            $sh->set($row, $c1 + 2, $value, ['bold' => true, 'size' => 10] + $grid);
            $sh->merge($row, $c1 + 2, $row, $cEnd, $grid);
        }
        $sh->height($row, 18);
    }

    // ── One table per property ────────────────────────────────────────
    $r          = 8;
    $totalCells = [];   // money key => list of section total cell refs
    $firstHead  = null;

    foreach ($st['sections'] as $sec) {
        $sh->set($r, 1, mb_strtoupper($sec['title']) . ($sec['meta'] !== '' ? '   —   ' . $sec['meta'] : ''),
                 ['bold' => true, 'size' => 10.5, 'color' => 'FFFFFF', 'fill' => '334155']);
        $sh->merge($r, 1, $r, $nCols, ['fill' => '334155']);
        $sh->height($r, 18);
        $r++;

        // Two heading rows
        $h1 = $r;
        $h2 = $r + 1;
        if ($firstHead === null) $firstHead = $h1;
        $i = 0;
        while ($i < $nCols) {
            $c = $cols[$i];
            $g = $c['group'] ?? '';
            if ($g === '') {
                $style = ['bold' => true, 'size' => 8.5, 'align' => 'center', 'wrap' => true, 'fill' => $fills['']] + $grid;
                $sh->set($h1, $i + 1, $c['label'], $style);
                $sh->merge($h1, $i + 1, $h2, $i + 1, $style);
                $i++;
                continue;
            }
            $j = $i;
            while ($j + 1 < $nCols && ($cols[$j + 1]['group'] ?? '') === $g) $j++;
            $style = ['bold' => true, 'size' => 8.5, 'align' => 'center', 'fill' => $fills[$g]] + $grid;
            $sh->set($h1, $i + 1, mb_strtoupper(scheduleGroups($st['period']['kind'] ?? 'month')[$g]), $style);
            $sh->merge($h1, $i + 1, $h1, $j + 1, $style);
            for ($k = $i; $k <= $j; $k++) {
                $sh->set($h2, $k + 1, $cols[$k]['label'], ['bold' => true, 'size' => 8.5, 'align' => 'center', 'wrap' => true, 'fill' => $fills[$g]] + $grid);
            }
            $i = $j + 1;
        }
        $sh->height($h1, 16);
        $sh->height($h2, 24);
        $r = $h2 + 1;

        $first = $r;
        foreach ($sec['rows'] as $row) {
            $vac  = !empty($row['vacant']);
            $base = ['size' => 9, 'italic' => $vac, 'color' => $vac ? '6B7280' : '111827'] + $grid;
            foreach ($cols as $ci => $c) {
                $col = $ci + 1;
                if ($c['type'] !== 'money') {
                    $sh->set($r, $col, (string)scheduleValue($row, $c['key']), $base + ['wrap' => $c['key'] === 'remarks' || $c['key'] === 'rct']);
                    continue;
                }
                $money = $base + ['numfmt' => 'money', 'align' => 'right'];
                if ($c['key'] === 'total_payable') {
                    $sh->set($r, $col, ['f' => 'SUM(' . $L('bf.rent') . $r . ':' . $L('chg.deposit') . $r . ')', 'v' => (float)$row['total_payable']],
                             $money + ['bold' => true, 'fill' => 'F5F9FD']);
                } elseif (str_starts_with($c['key'], 'cf.')) {
                    $cat = substr($c['key'], 3);
                    $sh->set($r, $col, ['f' => $L('bf.' . $cat) . $r . '+' . $L('chg.' . $cat) . $r . '-' . $L('paid.' . $cat) . $r,
                                        'v' => (float)$row['cf'][$cat]], $money);
                } else {
                    $sh->set($r, $col, (float)scheduleValue($row, $c['key']), $money);
                }
            }
            $r++;
        }
        $last = $r - 1;

        // Totals
        $tot = ['bold' => true, 'size' => 9, 'fill' => 'E5E7EB', 'border' => ['left' => 'thin', 'right' => 'thin', 'top' => 'medium', 'bottom' => 'thin'], 'border_color' => '374151'];
        $sh->set($r, 1, 'Total — ' . $sec['title'], $tot);
        $sh->merge($r, 1, $r, 3, $tot);
        foreach ($cols as $ci => $c) {
            if ($c['type'] !== 'money') continue;
            $col  = $ci + 1;
            $val  = (float)scheduleValue($sec['totals'], $c['key']);
            $cell = $last >= $first ? ['f' => 'SUM(' . XlsxWriter::col($col) . $first . ':' . XlsxWriter::col($col) . $last . ')', 'v' => $val] : $val;
            $sh->set($r, $col, $cell, $tot + ['numfmt' => 'money', 'align' => 'right']);
            $totalCells[$c['key']][] = XlsxWriter::ref($r, $col);
        }
        $sh->set($r, $nCols - 2, null, $tot);
        $sh->merge($r, $nCols - 2, $r, $nCols, $tot);
        $r += 2;
    }

    if (!empty($st['grand'])) {
        $tot = ['bold' => true, 'size' => 9.5, 'fill' => 'D1D5DB', 'border' => ['left' => 'thin', 'right' => 'thin', 'top' => 'medium', 'bottom' => 'double'], 'border_color' => '111827'];
        $sh->set($r, 1, 'Total — all properties', $tot);
        $sh->merge($r, 1, $r, 3, $tot);
        foreach ($cols as $ci => $c) {
            if ($c['type'] !== 'money') continue;
            $sh->set($r, $ci + 1, ['f' => implode('+', $totalCells[$c['key']] ?? ['0']), 'v' => (float)scheduleValue($st['grand'], $c['key'])],
                     $tot + ['numfmt' => 'money', 'align' => 'right']);
        }
        $sh->set($r, $nCols - 2, null, $tot);
        $sh->merge($r, $nCols - 2, $r, $nCols, $tot);
        $r += 2;
    }

    // ── Remittance summary, with the notes beside it ──────────────────
    $sumL1 = 4;                    // label from D …
    $sumL2 = $pos['total_payable'] - 1;
    $sumA  = $pos['total_payable']; // … amount under "Total payable"
    $noteC = $sumA + 2;

    $top = $r;
    $sh->set($r, $sumL1, 'REMITTANCE SUMMARY — ' . mb_strtoupper($st['month']), ['bold' => true, 'size' => 10.5]);
    $sh->merge($r, $sumL1, $r, $sumA);
    $sh->set($r, $noteC, 'NOTES', ['bold' => true, 'size' => 10.5]);
    $sh->merge($r, $noteC, $r, $nCols);
    $r++;

    foreach ($st['summary']['lines'] as $ln) {
        $isTotal = $ln['style'] === 'total';
        $isSub   = $ln['style'] === 'subtotal';
        $labelSt = ['size' => 9.5, 'bold' => $isTotal || $isSub, 'fill' => $isTotal ? 'ECFDF5' : ($isSub ? 'F9FAFB' : null),
                    'border' => ['bottom' => 'hair', 'top' => $isSub || $isTotal ? 'thin' : null], 'border_color' => '9CA3AF'];
        $labelSt = array_filter($labelSt, fn($v) => $v !== null);
        $amtSt   = $labelSt + ['numfmt' => 'money', 'align' => 'right'];
        if ($isTotal) $amtSt['border'] = ['top' => 'thin', 'bottom' => 'double'];

        $sh->set($r, $sumL1, $ln['label'], $labelSt);
        $sh->merge($r, $sumL1, $r, $sumL2, $labelSt);
        $sh->set($r, $sumA, (float)$ln['amount'], $amtSt);
        $r++;
    }

    // Notes, then signatures, in the right-hand block
    $nr = $top + 1;
    foreach ($st['notes'] as $note) {
        $sh->set($nr, $noteC, $note, ['size' => 8.5, 'color' => '374151', 'wrap' => true, 'valign' => 'top']);
        $sh->merge($nr, $noteC, $nr, $nCols);
        // Merged cells do not grow to fit wrapped text, so give long notes room
        $sh->height($nr, max(15, 12 * (int)ceil(mb_strlen($note) / 115)));
        $nr++;
    }
    $nr += 2;
    $third = max(1, intdiv($nCols - $noteC + 1, 3));
    foreach (['Prepared by', 'Checked by', 'Landlord'] as $k => $who) {
        $c1 = $noteC + $k * $third;
        $c2 = $k === 2 ? $nCols : $c1 + $third - 2;
        $st1 = ['size' => 8, 'color' => '4B5563', 'border' => ['top' => 'thin'], 'border_color' => '111827'];
        $sh->set($nr, $c1, mb_strtoupper($who), $st1);
        $sh->merge($nr, $c1, $nr, max($c1, $c2), $st1);
    }

    $sh->freeze(($firstHead ?? 9) + 2, 4);
    if ($firstHead) $sh->setup['title_rows'] = [$firstHead, $firstHead + 1];

    $book->download(scheduleFileName($st, 'xlsx'));
}

/* ═══════════════════════════════════════════════════════════════════════
   PDF
   ═══════════════════════════════════════════════════════════════════════ */

function exportLandlordSchedulePdf(array $st): void {
    (new ScheduleStatementPdf($st))->download();
}

/**
 * Lays the statement out on A4 landscape (A3 when a portfolio's figures are
 * too wide to read on A4): letterhead and details on the first page, each
 * property's table with its headings repeated on every page it runs onto,
 * then the remittance summary, notes and signature lines.
 */
final class ScheduleStatementPdf {
    private PdfWriter $pdf;
    private array $cols;
    private array $widths = [];
    private array $xs     = [];
    private float $font   = 6.4;
    private float $rowH;
    private float $M      = 22.0;
    private float $y      = 0.0;

    private const INK    = [0.07, 0.09, 0.15];
    private const MUTED  = [0.36, 0.40, 0.46];
    private const GRID   = [0.70, 0.73, 0.77];
    private const GREEN  = [0.08, 0.50, 0.24];
    private const BAND   = [0.20, 0.25, 0.33];
    private const FILLS  = [
        ''     => [0.953, 0.957, 0.965],
        'bf'   => [0.929, 0.929, 0.929],
        'chg'  => [0.867, 0.922, 0.969],
        'paid' => [0.886, 0.937, 0.855],
        'cf'   => [1.000, 0.949, 0.800],
    ];

    public function __construct(private array $st) {
        $this->cols = scheduleColumns();
        $this->layout();
    }

    /** Size the columns to what they hold, then pick a type size that fits the page. */
    private function layout(): void {
        $measure = new PdfWriter();
        $ref     = 6.4;
        $pad     = 3.0;
        $caps    = ['unit' => [16, 40], 'tenant' => [50, 105], 'phone' => [34, 58], 'rct' => [34, 82], 'dates' => [28, 62], 'remarks' => [44, 125]];

        $rows = [];
        foreach ($this->st['sections'] as $s) { $rows = array_merge($rows, $s['rows']); $rows[] = $s['totals']; }
        if (!empty($this->st['grand'])) $rows[] = $this->st['grand'];

        $natural = [];
        foreach ($this->cols as $i => $c) {
            $w = $measure->textWidth($c['label'], $ref, 'B');
            foreach ($rows as $r) $w = max($w, $measure->textWidth($this->cell($r, $c), $ref, 'B'));
            $natural[$i] = $w;
        }

        $calc = function (float $f) use ($natural, $caps, $ref, $pad): array {
            $out = [];
            foreach ($this->cols as $i => $c) {
                $w = $natural[$i] * $f / $ref;
                if (isset($caps[$c['key']])) {
                    [$lo, $hi] = $caps[$c['key']];
                    $w = max($lo * $f / $ref, min($hi * $f / $ref, $w));
                }
                $out[$i] = $w + $pad;
            }
            return $out;
        };

        $size  = 'A4';
        $avail = 841.89 - 2 * $this->M;
        $font  = $ref;
        $w     = $calc($font);
        $fixed = $pad * count($this->cols);
        if (array_sum($w) > $avail) {
            $font = max(4.6, $ref * ($avail - $fixed) / (array_sum($w) - $fixed));
            $w    = $calc($font);
            if (array_sum($w) > $avail) {
                // Too wide to read on A4: go up a paper size at the normal type size
                $size  = 'A3';
                $avail = 1190.55 - 2 * $this->M;
                $font  = $ref;
                $w     = $calc($font);
                if (array_sum($w) > $avail) {
                    $font = max(4.6, $ref * ($avail - $fixed) / (array_sum($w) - $fixed));
                    $w    = $calc($font);
                }
            }
        }

        // Spare width goes to the tenant and remarks columns
        $spare = $avail - array_sum($w);
        if ($spare > 0) {
            foreach ($this->cols as $i => $c) {
                if ($c['key'] === 'tenant')  $w[$i] += $spare * 0.4;
                if ($c['key'] === 'remarks') $w[$i] += $spare * 0.6;
            }
        } elseif ($spare < 0) {
            $k = $avail / array_sum($w);
            foreach ($w as $i => $v) $w[$i] = $v * $k;
        }

        $this->pdf         = new PdfWriter($size, true);
        $this->pdf->title  = 'Landlord Statement — ' . $this->st['landlord_name'] . ' — ' . $this->st['month'];
        $this->pdf->author = $this->st['company']['name'];
        $this->font        = $font;
        $this->rowH        = round($font * 2.1, 2);
        $this->widths      = $w;

        $x = $this->M;
        foreach ($w as $i => $cw) { $this->xs[$i] = $x; $x += $cw; }
    }

    private function cell(array $row, array $col): string {
        $v = scheduleValue($row, $col['key']);
        return $col['type'] === 'money' ? schedMoney((float)$v) : stmtOneLine((string)$v);
    }

    private function bottom(): float {
        return $this->pdf->pageHeight() - $this->M - 14;
    }

    public function download(): void {
        $p = $this->pdf;

        $this->firstPage();
        foreach ($this->st['sections'] as $sec) {
            if ($this->y + 40 > $this->bottom()) $this->nextPage();
            $this->sectionBand($sec, false);
            $this->tableHead();
            foreach ($sec['rows'] as $i => $row) {
                if ($this->y + $this->rowH > $this->bottom()) {
                    $this->nextPage();
                    $this->sectionBand($sec, true);
                    $this->tableHead();
                }
                $this->tableRow($row, !empty($row['vacant']) ? 'vacant' : ($i % 2 ? 'zebra' : 'body'));
            }
            if ($this->y + $this->rowH > $this->bottom()) { $this->nextPage(); $this->tableHead(); }
            $this->tableRow($sec['totals'] + ['unit' => 'Total — ' . $sec['title']], 'total');
            $this->y += 8;
        }
        if (!empty($this->st['grand'])) {
            if ($this->y + $this->rowH > $this->bottom()) { $this->nextPage(); $this->tableHead(); }
            $this->tableRow($this->st['grand'] + ['unit' => 'Total — all properties'], 'grand');
            $this->y += 8;
        }

        $this->summary();
        $this->footers();

        $p->download(scheduleFileName($this->st, 'pdf'));
    }

    /* ── Page furniture ────────────────────────────────────────────── */

    private function firstPage(): void {
        $p  = $this->pdf;
        $co = $this->st['company'];
        $W  = $p->pageWidth();
        $p->addPage();

        $x = $this->M;
        $y = $this->M;
        if (!empty($co['logo']) && !preg_match('#^(https?:)?//#i', $co['logo'])) {
            $drawn = $p->image(dirname(__DIR__) . '/' . $co['logo'], $x, $y, 120, 44);
            if ($drawn) $x += $drawn[0] + 10;
        }
        $p->text($x, $y + 14, $co['name'], 15, 'B', 'L', self::INK);
        if ($co['tagline'] !== '') $p->text($x, $y + 24, mb_strtoupper($co['tagline']), 6.8, 'B', 'L', [0.22, 0.25, 0.32]);
        $p->text($x, $y + 33, implode('  ·  ', $co['lines']), 6.8, 'R', 'L', self::MUTED);

        $right = $W - $this->M;
        $p->text($right, $y + 15, 'LANDLORD STATEMENT', 15, 'B', 'R', self::INK);
        $p->text($right, $y + 28, $this->st['month'], 10.5, 'B', 'R', self::GREEN);
        $p->text($right, $y + 37, 'Printed ' . $this->st['printed'], 6.5, 'R', 'R', self::MUTED);

        $y += 46;
        $p->line($this->M, $y, $right, $y, 1.4, self::INK);
        $y += 6;

        // Details grid: two rows of four
        $items = [
            [['Landlord', $this->st['landlord_name']], ['Landlord code', $this->st['landlord_code']], ['Plot name', $this->st['plot_name']], ['Plot no.', $this->st['plot_no']]],
            [['Area', $this->st['area']], [$this->st['period']['unit'] ?? 'Month', $this->st['month']], ['Prepared by', $this->st['prepared_by']], ['Printed', $this->st['printed']]],
        ];
        $cw = ($right - $this->M) / 4;
        $ch = 21;
        foreach ($items as $ri => $row) {
            foreach ($row as $k => [$label, $value]) {
                $cx = $this->M + $k * $cw;
                $cy = $y + $ri * $ch;
                $p->rect($cx, $cy, $cw, $ch, $k % 2 ? null : [0.985, 0.985, 0.99], self::GRID, 0.4);
                $p->text($cx + 5, $cy + 8, mb_strtoupper($label), 5.6, 'B', 'L', self::MUTED);
                $p->text($cx + 5, $cy + 17, $p->fit($value, $cw - 10, 8.2, 'B'), 8.2, 'B', 'L', self::INK);
            }
        }
        $this->y = $y + 2 * $ch + 10;
    }

    private function nextPage(): void {
        $p = $this->pdf;
        $p->addPage();
        $right = $p->pageWidth() - $this->M;
        $y = $this->M;
        $p->text($this->M, $y + 8, $this->st['company']['name'] . ' — Landlord Statement — ' . $this->st['landlord_name'], 7.5, 'B', 'L', self::INK);
        $p->text($right, $y + 8, $this->st['month'] . ' (continued)', 7, 'R', 'R', self::MUTED);
        $p->line($this->M, $y + 12, $right, $y + 12, 0.8, self::INK);
        $this->y = $y + 18;
    }

    private function footers(): void {
        $p = $this->pdf;
        $n = $p->pageCount();
        $right = $p->pageWidth() - $this->M;
        $fy    = $p->pageHeight() - $this->M + 8;
        for ($i = 0; $i < $n; $i++) {
            $p->setPage($i);
            $p->line($this->M, $fy - 9, $right, $fy - 9, 0.4, self::GRID);
            $p->text($this->M, $fy, $this->st['company']['name'] . ' · Landlord statement · ' . $this->st['landlord_name'] . ' · ' . $this->st['month']
                     . ' · Computer-generated statement', 6, 'R', 'L', self::MUTED);
            $p->text($right, $fy, 'Page ' . ($i + 1) . ' of ' . $n, 6, 'R', 'R', self::MUTED);
        }
    }

    /* ── The table ─────────────────────────────────────────────────── */

    private function sectionBand(array $sec, bool $cont): void {
        $p = $this->pdf;
        $h = max(12.0, $this->font * 2.4);
        $right = $p->pageWidth() - $this->M;
        $p->rect($this->M, $this->y, $right - $this->M, $h, self::BAND);
        $title = mb_strtoupper($sec['title']) . ($cont ? ' (continued)' : '');
        $size  = $this->font + 1.6;
        $p->text($this->M + 5, $this->y + $h / 2 + $size * 0.35, $title, $size, 'B', 'L', [1, 1, 1]);
        $tw = $p->textWidth($title, $size, 'B');
        if ($sec['meta'] !== '') {
            $p->text($this->M + 14 + $tw, $this->y + $h / 2 + $size * 0.35,
                     $p->fit($sec['meta'], $right - $this->M - 24 - $tw, $this->font + 0.4), $this->font + 0.4, 'R', 'L', [0.80, 0.84, 0.88]);
        }
        $this->y += $h;
    }

    private function tableHead(): void {
        $p    = $this->pdf;
        $f    = $this->font;
        $h1   = round($f * 2.0, 2);
        $h2   = round($f * 2.2, 2);
        $cols = $this->cols;
        $n    = count($cols);
        $groups = scheduleGroups($this->st['period']['kind'] ?? 'month');

        $i = 0;
        while ($i < $n) {
            $g = $cols[$i]['group'] ?? '';
            if ($g === '') {
                $x = $this->xs[$i]; $w = $this->widths[$i];
                $p->rect($x, $this->y, $w, $h1 + $h2, self::FILLS[''], self::GRID, 0.4);
                $p->text($x + $w / 2, $this->y + ($h1 + $h2) / 2 + $f * 0.35, $p->fit($cols[$i]['label'], $w - 2, $f, 'B'), $f, 'B', 'C', self::INK);
                $i++;
                continue;
            }
            $j = $i;
            while ($j + 1 < $n && ($cols[$j + 1]['group'] ?? '') === $g) $j++;
            $x = $this->xs[$i];
            $w = $this->xs[$j] + $this->widths[$j] - $x;
            $p->rect($x, $this->y, $w, $h1, self::FILLS[$g], self::GRID, 0.4);
            $p->text($x + $w / 2, $this->y + $h1 / 2 + $f * 0.35, mb_strtoupper($groups[$g]), $f, 'B', 'C', self::INK);
            for ($k = $i; $k <= $j; $k++) {
                $cx = $this->xs[$k]; $cw = $this->widths[$k];
                $p->rect($cx, $this->y + $h1, $cw, $h2, self::FILLS[$g], self::GRID, 0.4);
                $p->text($cx + $cw / 2, $this->y + $h1 + $h2 / 2 + $f * 0.35, $p->fit($cols[$k]['label'], $cw - 2, $f, 'B'), $f, 'B', 'C', self::INK);
            }
            $i = $j + 1;
        }
        $this->y += $h1 + $h2;
    }

    /** @param string $kind body | zebra | vacant | total | grand */
    private function tableRow(array $row, string $kind): void {
        $p     = $this->pdf;
        $f     = $this->font;
        $h     = $this->rowH;
        $y     = $this->y;
        $isTot = $kind === 'total' || $kind === 'grand';
        $fill  = match ($kind) {
            'zebra' => [0.98, 0.98, 0.985],
            'total' => [0.90, 0.91, 0.93],
            'grand' => [0.82, 0.84, 0.87],
            default => null,
        };
        $font  = $isTot ? 'B' : ($kind === 'vacant' ? 'I' : 'R');
        $color = $kind === 'vacant' ? self::MUTED : self::INK;
        $base  = $y + $h / 2 + $f * 0.35;

        if ($isTot) {
            // Label across the first three columns
            $w3 = $this->widths[0] + $this->widths[1] + $this->widths[2];
            $p->rect($this->xs[0], $y, $w3, $h, $fill, self::GRID, 0.4);
            $p->text($this->xs[0] + 2, $base, $p->fit((string)$row['unit'], $w3 - 4, $f, 'B'), $f, 'B', 'L', self::INK);
        }

        foreach ($this->cols as $i => $c) {
            if ($isTot && $i < 3) continue;
            $x = $this->xs[$i];
            $w = $this->widths[$i];
            $cellFill = $fill;
            if (!$isTot && !empty($c['strong'])) $cellFill = [0.96, 0.976, 0.99];
            $p->rect($x, $y, $w, $h, $cellFill, self::GRID, 0.4);

            if ($isTot && $c['type'] !== 'money') continue;
            $text = $this->cell($row, $c);
            if ($c['type'] === 'money') {
                $p->text($x + $w - 1.5, $base, $text, $f, ($isTot || !empty($c['strong'])) ? 'B' : 'R', 'R', $color);
            } else {
                $p->text($x + 1.5, $base, $p->fit($text, $w - 3, $f, $font), $f, $font, 'L', $color);
            }
        }

        if ($isTot) {
            $right = $this->xs[count($this->xs) - 1] + $this->widths[count($this->widths) - 1];
            $p->line($this->xs[0], $y, $right, $y, 0.9, self::INK);
        }
        $this->y += $h;
    }

    /* ── Remittance, notes, signatures ─────────────────────────────── */

    private function summary(): void {
        $p      = $this->pdf;
        $lines  = $this->st['summary']['lines'];
        $notes  = $this->st['notes'];
        $right  = $p->pageWidth() - $this->M;
        $sumW   = min(400.0, ($right - $this->M) * 0.52);
        $noteX  = $this->M + $sumW + 24;
        $noteW  = $right - $noteX;
        $lh     = 10.5;

        $noteLines = [];
        foreach ($notes as $n) foreach ($p->wrap($n, $noteW, 6.8) as $l) $noteLines[] = $l;
        $need = max(count($lines) * $lh + 22, count($noteLines) * 8.6 + 60);

        if ($this->y + $need > $this->bottom()) $this->nextPage();
        $y = $this->y + 4;

        // Remittance
        $p->text($this->M, $y + 8, 'REMITTANCE SUMMARY — ' . mb_strtoupper($this->st['month']), 8.6, 'B', 'L', self::INK);
        $y += 13;
        $amtX = $this->M + $sumW - 4;
        foreach ($lines as $ln) {
            $style = $ln['style'];
            if ($style === 'total') $p->rect($this->M, $y, $sumW, $lh + 1, [0.925, 0.99, 0.96]);
            if ($style === 'subtotal') $p->rect($this->M, $y, $sumW, $lh, [0.976, 0.98, 0.984]);
            $font  = $style === 'plain' ? 'R' : 'B';
            $label = $p->fit($ln['label'], $sumW - 92, 7.3, $font);
            $p->text($this->M + 4, $y + 7.4, $label, 7.3, $font, 'L', self::INK);
            $p->text($amtX, $y + 7.4, schedMoney((float)$ln['amount']), 7.3, $font, 'R', self::INK);
            if ($style === 'subtotal' || $style === 'total') $p->line($this->M, $y, $this->M + $sumW, $y, 0.7, self::INK);
            else $p->line($this->M, $y + $lh, $this->M + $sumW, $y + $lh, 0.25, self::GRID);
            if ($style === 'total') {
                $p->line($this->M, $y + $lh + 1, $this->M + $sumW, $y + $lh + 1, 0.6, self::INK);
                $p->line($this->M, $y + $lh + 2.6, $this->M + $sumW, $y + $lh + 2.6, 0.6, self::INK);
            }
            $y += $lh;
        }
        $p->rect($this->M, $this->y + 17, $sumW, $y - $this->y - 17 + 3, null, self::GRID, 0.5);

        // Notes and signatures
        $ny = $this->y + 4;
        $p->text($noteX, $ny + 8, 'NOTES', 8.6, 'B', 'L', self::INK);
        $ny += 16;
        foreach ($noteLines as $l) {
            $p->text($noteX, $ny, $l, 6.8, 'R', 'L', [0.22, 0.25, 0.32]);
            $ny += 8.6;
        }
        $ny += 26;
        $third = ($noteW - 20) / 3;
        foreach (['PREPARED BY', 'CHECKED BY', 'LANDLORD'] as $k => $who) {
            $sx = $noteX + $k * ($third + 10);
            $p->line($sx, $ny, $sx + $third, $ny, 0.6, self::INK);
            $p->text($sx, $ny + 8, $who, 6.2, 'B', 'L', self::MUTED);
        }

        $this->y = max($y, $ny + 10);
    }
}
