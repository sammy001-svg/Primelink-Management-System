<?php
/**
 * Statements — the document
 * Primelink Management System
 *
 * One layout for every statement the system issues, modelled on the classic
 * accounts statement:
 *
 *   company block                                   Statement  [Date | Account No.]
 *   [To: box]
 *   statement period                              [Amount Due | Amount Enc.]
 *   ┌ Date ┬ Transaction ─────────────────────────┬ Amount ┬ Balance ┐
 *   │      │ Balance forward                       │        │         │
 *   │      │ INV-…. Due …. Rent — …                │        │         │
 *   │      │ PMT RCT-…. M-Pesa …. Rent             │   -…   │         │
 *   └──────┴───────────────────────────────────────┴────────┴─────────┘
 *   [ CURRENT | 1-30 | 31-60 | 61-90 | OVER 90 | Amount Due ]   ← tenants
 *   [ B/F | Collected | Fee | Repairs & expenses | Paid out | Balance ] ← landlords
 *
 * The same markup is shown inside the app and printed, so what staff see on
 * screen is exactly what the tenant or landlord receives.
 */

require_once __DIR__ . '/statement.php';

/* ═══════════════════════════════════════════════════════════════════════
   FORMATTING
   ═══════════════════════════════════════════════════════════════════════ */

/** 120,000.00 / -30,000.00, never "-0.00". */
function sdMoney(float $v): string {
    $v = round($v, 2);
    if (abs($v) < 0.005) $v = 0.0;
    return number_format($v, 2);
}

function sdEsc($s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/**
 * The uploaded logo as a URL a page in php/ can load, or '' when there is none.
 * Uploads have been written both beside the pages and one level up, so look
 * in both places rather than print a broken image.
 */
function statementLogoSrc(string $logoUrl): string {
    $logoUrl = trim($logoUrl);
    if ($logoUrl === '') return '';
    if (preg_match('#^(https?:)?//#i', $logoUrl) || str_starts_with($logoUrl, 'data:image/')) return $logoUrl;

    $rel     = ltrim($logoUrl, '/');
    $phpRoot = dirname(__DIR__);
    if (is_file($phpRoot . '/' . $rel))          return $rel;
    if (is_file(dirname($phpRoot) . '/' . $rel)) return '../' . $rel;
    return '';
}

/** Company details as printed at the head of every statement. */
function statementCompany(PDO $pdo): array {
    $s = getSettings($pdo, [
        'company_name', 'company_address', 'company_phone', 'company_email',
        'logo_url', 'currency_symbol', 'invoice_footer', 'mpesa_shortcode',
    ]);

    $lines = [];
    foreach (preg_split('/\r\n|\r|\n/', trim((string)($s['company_address'] ?? ''))) as $l) {
        if (trim($l) !== '') $lines[] = trim($l);
    }
    if (!empty($s['company_phone'])) $lines[] = 'Tel: ' . $s['company_phone'];
    if (!empty($s['company_email'])) $lines[] = 'Email: ' . $s['company_email'];

    return [
        'name'     => ($s['company_name'] ?? '') ?: 'Primelink Management System',
        'lines'    => $lines,
        'logo'     => statementLogoSrc((string)($s['logo_url'] ?? '')),
        'currency' => ($s['currency_symbol'] ?? '') ?: 'KSh',
        'footer'   => trim((string)($s['invoice_footer'] ?? '')),
        'paybill'  => trim((string)($s['mpesa_shortcode'] ?? '')),
        'phone'    => (string)($s['company_phone'] ?? ''),
        'email'    => (string)($s['company_email'] ?? ''),
    ];
}

/* ═══════════════════════════════════════════════════════════════════════
   RENDERING
   ═══════════════════════════════════════════════════════════════════════ */

/** The statement's stylesheet. Printed once per page however many calls. */
function statementDocStyles(): string {
    static $done = false;
    if ($done) return '';
    $done = true;

    return <<<'CSS'
<style>
.sd { background:#fff; color:#111; font-family:"Times New Roman", Times, serif; font-size:10pt; line-height:1.35;
      width:100%; max-width:210mm; margin:0 auto; padding:14mm 14mm 12mm; box-sizing:border-box; text-align:left; }
.sd *, .sd *::before, .sd *::after { box-sizing:border-box; }
.sd a { color:inherit; text-decoration:none; border-bottom:1px dotted #9aa1ab; }
.sd a:hover { border-bottom-color:#111; }
.sd .sd-sans, .sd th, .sd .sd-title { font-family:Arial, Helvetica, sans-serif; }

.sd-head { display:flex; justify-content:space-between; align-items:flex-start; gap:24px; }
.sd-co { display:flex; gap:12px; align-items:flex-start; padding-top:2px; }
.sd-logo { max-height:58px; max-width:130px; object-fit:contain; }
.sd-co-name { font-size:14pt; font-weight:bold; margin-bottom:3px; }
.sd-co div { font-size:10.5pt; }
.sd-right { text-align:right; }
.sd-title { font-size:24pt; font-weight:bold; letter-spacing:.2px; line-height:1; margin:0 0 10px; color:#111; }

.sd table { border-collapse:collapse; }
.sd-box { margin-left:auto; }
.sd-box th, .sd-box td { border:1px solid #111; padding:3px 10px; text-align:center; width:34mm; white-space:nowrap; }
.sd-box th { font-size:8.5pt; font-weight:normal; background:#efefef; }
.sd-box td { font-size:10pt; height:22px; }

.sd-to { width:96mm; border:1px solid #111; margin-top:16px; }
.sd-to-h { border-bottom:1px solid #111; padding:2px 8px; font-family:Arial, Helvetica, sans-serif; font-size:8.5pt; background:#efefef; }
.sd-to-b { padding:6px 8px 8px; min-height:30mm; font-size:10pt; }
.sd-to-name { font-weight:bold; }

.sd-due { display:flex; justify-content:space-between; align-items:flex-end; gap:16px; margin-top:16px; }
.sd-period { font-family:Arial, Helvetica, sans-serif; font-size:8.5pt; color:#333; padding-bottom:4px; }
.sd-due .sd-box td { font-weight:bold; }
.sd-due .sd-box { border-bottom:0; }
.sd-due .sd-box tr:last-child td { border-bottom:0; }

.sd-tx { width:100%; border:1px solid #111; table-layout:fixed; }
.sd-tx th { border:1px solid #111; font-size:8.5pt; font-weight:normal; padding:5px 8px; text-align:center; background:#efefef; }
.sd-tx td { border-left:1px solid #111; border-right:1px solid #111; padding:1.5px 8px; vertical-align:top;
            overflow-wrap:anywhere; }
.sd-tx tbody tr:first-child td { padding-top:6px; }
.sd-tx .c-date { width:24mm; white-space:nowrap; }
.sd-tx .c-amt  { width:34mm; text-align:right; white-space:nowrap; }
.sd-tx .sd-fwd td { color:#111; }
.sd-tx .sd-empty { color:#555; font-style:italic; padding-top:10px; padding-bottom:10px; }
.sd-tx .sd-fill td { padding:0; }
.sd-tx thead { display:table-header-group; }
.sd-tx tr { page-break-inside:avoid; }

.sd-foot { width:100%; table-layout:fixed; }
.sd-foot th, .sd-foot td { border:1px solid #111; text-align:center; padding:5px 6px; }
.sd-foot th { border-top:0; font-size:8pt; font-weight:normal; background:#efefef; text-transform:uppercase; line-height:1.25; }
.sd-foot td { font-size:10pt; padding:9px 6px; }
.sd-foot .sd-strong { font-weight:bold; }
.sd-foot th.sd-strong { text-transform:none; font-weight:normal; }

.sd-notes { margin-top:14px; font-family:Arial, Helvetica, sans-serif; font-size:8.5pt; color:#333; }
.sd-notes p { margin:0 0 4px; }
.sd-small { margin-top:10px; padding-top:6px; border-top:1px solid #d4d4d4; font-family:Arial, Helvetica, sans-serif;
            font-size:7.5pt; color:#666; display:flex; justify-content:space-between; gap:12px; flex-wrap:wrap; }

/* Shown inside the app: a sheet of paper on the page, in light and dark mode */
.sd-paper { background:#fff; border:1px solid var(--border, #e4e7ec); border-radius:8px; overflow-x:auto;
            box-shadow:0 1px 2px rgba(16,24,40,.04), 0 8px 24px -8px rgba(16,24,40,.10); }
.sd-paper .sd { min-width:760px; }

@media print {
  .sd { padding:0; max-width:none; }
  .sd a { border:0; }
  .sd-paper { border:0; box-shadow:none; border-radius:0; overflow:visible; }
  .sd-box th, .sd-tx th, .sd-foot th, .sd-to-h { -webkit-print-color-adjust:exact; print-color-adjust:exact; }
}
</style>
CSS;
}

/**
 * Render a statement.
 *
 * $d keys:
 *   title, company (statementCompany()), meta [[label, value], …],
 *   to_label, to_lines [name, line, …], period (text),
 *   boxes [[label, value], …], forward ['date' => Y-m-d, 'balance' => float] | null,
 *   rows [['date' => Y-m-d, 'text', 'amount' => float, 'balance' => float,
 *          'doc_no' => optional, 'href' => optional], …],
 *   empty_text, footer [[label, value, strong?], …], notes [text, …],
 *   small [text, …]
 */
function renderStatementDoc(array $d): string {
    $co   = $d['company'];
    $rows = $d['rows'] ?? [];

    // Keep the ledger box a sensible height when there are only a few lines,
    // so a short statement still reads as a complete document.
    $lines  = count($rows) + (!empty($d['forward']) ? 1 : 0);
    $fillPx = max(0, 14 - $lines) * 17;

    ob_start();
    ?>
<div class="sd">
    <div class="sd-head">
        <div class="sd-co">
            <?php if (!empty($co['logo'])): ?>
            <img class="sd-logo" src="<?php echo sdEsc($co['logo']); ?>" alt="" onerror="this.remove()">
            <?php endif; ?>
            <div>
                <div class="sd-co-name"><?php echo sdEsc($co['name']); ?></div>
                <?php foreach ($co['lines'] as $l): ?><div><?php echo sdEsc($l); ?></div><?php endforeach; ?>
            </div>
        </div>
        <div class="sd-right">
            <div class="sd-title"><?php echo sdEsc($d['title'] ?? 'Statement'); ?></div>
            <table class="sd-box">
                <tr><?php foreach ($d['meta'] as $m): ?><th><?php echo sdEsc($m[0]); ?></th><?php endforeach; ?></tr>
                <tr><?php foreach ($d['meta'] as $m): ?><td><?php echo sdEsc($m[1]); ?></td><?php endforeach; ?></tr>
            </table>
        </div>
    </div>

    <div class="sd-to">
        <div class="sd-to-h"><?php echo sdEsc($d['to_label'] ?? 'To:'); ?></div>
        <div class="sd-to-b">
            <?php foreach ($d['to_lines'] as $i => $l): ?>
            <div<?php echo $i === 0 ? ' class="sd-to-name"' : ''; ?>><?php echo sdEsc($l); ?></div>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="sd-due">
        <div class="sd-period"><?php echo sdEsc($d['period'] ?? ''); ?></div>
        <table class="sd-box">
            <tr><?php foreach ($d['boxes'] as $b): ?><th><?php echo sdEsc($b[0]); ?></th><?php endforeach; ?></tr>
            <tr><?php foreach ($d['boxes'] as $b): ?><td><?php echo sdEsc($b[1]); ?></td><?php endforeach; ?></tr>
        </table>
    </div>

    <table class="sd-tx">
        <thead>
            <tr>
                <th class="c-date">Date</th>
                <th>Transaction</th>
                <th class="c-amt">Amount</th>
                <th class="c-amt">Balance</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!empty($d['forward'])): ?>
            <tr class="sd-fwd">
                <td class="c-date"><?php echo sdEsc(stmtDate($d['forward']['date'])); ?></td>
                <td>Balance forward</td>
                <td class="c-amt"></td>
                <td class="c-amt"><?php echo sdMoney((float)$d['forward']['balance']); ?></td>
            </tr>
            <?php endif; ?>

            <?php if (!$rows): ?>
            <tr>
                <td class="c-date"></td>
                <td class="sd-empty"><?php echo sdEsc($d['empty_text'] ?? 'No transactions in this period.'); ?></td>
                <td class="c-amt"></td>
                <td class="c-amt"></td>
            </tr>
            <?php endif; ?>

            <?php foreach ($rows as $r):
                $text = sdEsc($r['text']);
                if (!empty($r['href']) && !empty($r['doc_no'])) {
                    $needle = sdEsc($r['doc_no']);
                    $pos    = strpos($text, $needle);
                    if ($pos !== false) {
                        $text = substr_replace($text,
                            '<a href="' . sdEsc($r['href']) . '" target="_blank" rel="noopener">' . $needle . '</a>',
                            $pos, strlen($needle));
                    }
                }
            ?>
            <tr>
                <td class="c-date"><?php echo sdEsc(stmtDate($r['date'])); ?></td>
                <td><?php echo $text; ?></td>
                <td class="c-amt"><?php echo sdMoney((float)$r['amount']); ?></td>
                <td class="c-amt"><?php echo sdMoney((float)$r['balance']); ?></td>
            </tr>
            <?php endforeach; ?>

            <?php if ($fillPx > 0): ?>
            <tr class="sd-fill" aria-hidden="true">
                <td class="c-date" style="height:<?php echo $fillPx; ?>px"></td><td></td><td class="c-amt"></td><td class="c-amt"></td>
            </tr>
            <?php endif; ?>
        </tbody>
    </table>

    <?php if (!empty($d['footer'])): ?>
    <table class="sd-foot">
        <tr>
            <?php foreach ($d['footer'] as $f): ?>
            <th class="<?php echo !empty($f[2]) ? 'sd-strong' : ''; ?>"><?php echo sdEsc($f[0]); ?></th>
            <?php endforeach; ?>
        </tr>
        <tr>
            <?php foreach ($d['footer'] as $f): ?>
            <td class="<?php echo !empty($f[2]) ? 'sd-strong' : ''; ?>"><?php echo sdEsc($f[1]); ?></td>
            <?php endforeach; ?>
        </tr>
    </table>
    <?php endif; ?>

    <?php if (!empty($d['notes'])): ?>
    <div class="sd-notes">
        <?php foreach ($d['notes'] as $n): ?><p><?php echo sdEsc($n); ?></p><?php endforeach; ?>
    </div>
    <?php endif; ?>

    <?php if (!empty($d['small'])): ?>
    <div class="sd-small">
        <?php foreach ($d['small'] as $s): ?><span><?php echo sdEsc($s); ?></span><?php endforeach; ?>
    </div>
    <?php endif; ?>
</div>
    <?php
    return (string)ob_get_clean();
}

/**
 * A statement on its own page, ready to print or save as PDF. The browser
 * offers the <title> as the file name, so it reads like the sample's:
 * "Trystar Statement as at 11062025".
 */
function renderStatementPage(array $d, string $backUrl): void {
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo sdEsc($d['file_title'] ?? 'Statement'); ?></title>
    <?php echo statementDocStyles(); ?>
    <style>
        @page { size: A4; margin: 12mm; }
        html, body { margin: 0; padding: 0; }
        @media screen {
            body { background: #e9ecf1; padding: 64px 16px 32px; font-family: Arial, Helvetica, sans-serif; }
            .sd { box-shadow: 0 2px 4px rgba(0,0,0,.06), 0 12px 32px -8px rgba(0,0,0,.18); }
            .sd-bar { position: fixed; inset: 0 0 auto 0; z-index: 10; display: flex; justify-content: space-between;
                      align-items: center; gap: 12px; padding: 10px 20px; background: #16202f; color: #cbd5e1; font-size: 12.5px; }
            .sd-bar a, .sd-bar button { font: inherit; font-weight: 600; padding: 7px 16px; border-radius: 7px; cursor: pointer;
                      text-decoration: none; border: 1px solid #334155; background: transparent; color: #e2e8f0; }
            .sd-bar button { background: #16a34a; border-color: #16a34a; color: #fff; margin-left: 8px; }
        }
        @media print { .sd-bar { display: none !important; } body { background: #fff; } }
    </style>
</head>
<body>
    <div class="sd-bar">
        <span><?php echo sdEsc($d['file_title'] ?? 'Statement'); ?></span>
        <span>
            <a href="<?php echo sdEsc($backUrl); ?>">&larr; Back</a>
            <button type="button" onclick="window.print()">Print / Save PDF</button>
        </span>
    </div>
    <?php echo renderStatementDoc($d); ?>
</body>
</html>
    <?php
}

/**
 * Period picker and print button shown above a statement inside the app.
 *
 * $o: action (url the form submits to), hidden [name => value],
 *     names ['period' => …, 'from' => …, 'to' => …], period, from, to,
 *     print_url, extra (html placed before the picker, e.g. a property choice)
 */
function statementToolbar(array $o): string {
    $n       = ($o['names'] ?? []) + ['period' => 'period', 'from' => 'from', 'to' => 'to'];
    $period  = $o['period'] ?? 'all';
    $custom  = $period === 'custom';
    $formId  = 'sdt' . substr(md5(json_encode($o)), 0, 6);

    ob_start();
    ?>
<form id="<?php echo $formId; ?>" method="GET" action="<?php echo sdEsc($o['action'] ?? ''); ?>"
      class="flex flex-wrap items-center gap-2">
    <?php foreach (($o['hidden'] ?? []) as $k => $v): ?>
    <input type="hidden" name="<?php echo sdEsc($k); ?>" value="<?php echo sdEsc($v); ?>">
    <?php endforeach; ?>

    <?php echo $o['extra'] ?? ''; ?>

    <select name="<?php echo sdEsc($n['period']); ?>" class="field-input" style="width:auto;min-width:150px"
            onchange="var c=this.value==='custom';this.form.querySelectorAll('.sdt-custom').forEach(function(e){e.style.display=c?'':'none'});if(!c)this.form.submit();">
        <?php
        $groups = statementPeriodGroups();
        $listed = false;
        foreach ($groups as $opts) if (isset($opts[$period])) $listed = true;
        if (!$listed):   // an older shortcut, or a period further back than the list goes
            [, , $currentLabel] = statementPeriod($period, $o['from'] ?? null, $o['to'] ?? null);
        ?>
        <option value="<?php echo sdEsc($period); ?>" selected><?php echo sdEsc($currentLabel); ?></option>
        <?php endif; ?>
        <?php foreach ($groups as $groupLabel => $opts): ?>
        <optgroup label="<?php echo sdEsc($groupLabel); ?>">
            <?php foreach ($opts as $k => $label): ?>
            <option value="<?php echo sdEsc($k); ?>" <?php echo $period === $k ? 'selected' : ''; ?>><?php echo sdEsc($label); ?></option>
            <?php endforeach; ?>
        </optgroup>
        <?php endforeach; ?>
    </select>

    <span class="sdt-custom flex items-center gap-2" style="<?php echo $custom ? '' : 'display:none'; ?>">
        <input type="date" name="<?php echo sdEsc($n['from']); ?>" value="<?php echo sdEsc($o['from'] ?? ''); ?>" class="field-input" style="width:auto">
        <span class="text-xs" style="color:var(--text-muted)">to</span>
        <input type="date" name="<?php echo sdEsc($n['to']); ?>" value="<?php echo sdEsc($o['to'] ?? ''); ?>" class="field-input" style="width:auto">
        <button type="submit" class="btn-ghost">Apply</button>
    </span>

    <?php if (!empty($o['print_url'])): ?>
    <a href="<?php echo sdEsc($o['print_url']); ?>" target="_blank" rel="noopener" class="btn-primary">
        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M6 9V2h12v7M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2M6 14h12v8H6z"/></svg>
        Print / Save PDF
    </a>
    <?php endif; ?>
</form>
    <?php
    return (string)ob_get_clean();
}

/* ═══════════════════════════════════════════════════════════════════════
   TENANT STATEMENT
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * Everything needed to print a tenant's statement for a period.
 * Returns null when the tenant does not exist.
 *
 * @param bool $links link invoice and receipt numbers to their documents
 */
function tenantStatementDoc(PDO $pdo, string $tenantId, ?string $from, ?string $to, bool $links = true): ?array {
    $stmt = $pdo->prepare("SELECT * FROM tenants WHERE id = ?");
    $stmt->execute([$tenantId]);
    $tenant = $stmt->fetch();
    if (!$tenant) return null;

    // Where they rent: every current unit, or the last one if they have moved out
    $leases = [];
    try {
        $ls = $pdo->prepare("
            SELECT l.status, u.unit_number, p.title AS property_title, p.location
            FROM leases l
            JOIN units u      ON u.id = l.unit_id
            JOIN properties p ON p.id = u.property_id
            WHERE l.tenant_id = ?
            ORDER BY (l.status = 'Active') DESC, l.start_date DESC
        ");
        $ls->execute([$tenantId]);
        $leases = $ls->fetchAll();
    } catch (PDOException $e) {}
    $current = array_values(array_filter($leases, fn($l) => ($l['status'] ?? '') === 'Active'));
    $shown   = $current ?: array_slice($leases, 0, 1);

    $co     = statementCompany($pdo);
    $cur    = $co['currency'];
    $ledger = statementLedger($pdo, $tenantId, $from, $to);
    $ageing = statementAgeing($pdo, $tenantId, $ledger['to']);
    $due    = $ledger['closing'];

    $account = 'PRM-' . strtoupper(substr((string)$tenant['id'], 0, 6));
    $ref     = 'STMT-' . date('Ym', strtotime($ledger['to'])) . '-' . strtoupper(substr(str_replace('-', '', $tenantId), 0, 6));

    $to_lines = [stmtOneLine($tenant['full_name'])];
    foreach ($shown as $l) {
        $to_lines[] = 'Unit ' . stmtOneLine($l['unit_number']) . ', ' . stmtOneLine($l['property_title']);
    }
    if (!empty($shown[0]['location']))   $to_lines[] = stmtOneLine($shown[0]['location']);
    if (!empty($tenant['phone']))         $to_lines[] = 'Tel: ' . stmtOneLine($tenant['phone']);
    if (!empty($tenant['email']))         $to_lines[] = 'Email: ' . stmtOneLine($tenant['email']);

    $rows = [];
    foreach ($ledger['rows'] as $r) {
        $isCharge = $r['kind'] === 'charge';
        $rows[] = [
            'date'    => $r['date'],
            'text'    => $r['narration'],
            'amount'  => $isCharge ? $r['debit'] : -$r['credit'],
            'balance' => $r['balance'],
            'doc_no'  => $r['doc_no'],
            'href'    => $links ? ($isCharge ? 'view_invoice.php?id=' : 'view_receipt.php?id=') . urlencode($r['id']) : '',
        ];
    }

    $notes = [];
    if ($co['paybill'] !== '' && $co['paybill'] !== '—') {
        $acct    = $shown[0]['unit_number'] ?? $account;
        $notes[] = 'To pay: M-Pesa Paybill/Till ' . $co['paybill'] . ', Account ' . $acct
                 . '. Please quote account number ' . $account . ' on all payments and correspondence.';
    } else {
        $notes[] = 'Please quote account number ' . $account . ' on all payments and correspondence.';
    }
    if ($due < -0.009) $notes[] = 'Your account is in credit: the negative balance is held in your favour.';
    if ($co['footer'] !== '') $notes[] = $co['footer'];

    $asAt = stmtDate($ledger['to']);

    return [
        'file_title' => stmtOneLine($tenant['full_name']) . ' Statement as at ' . date('dmY', strtotime($ledger['to'])),
        'title'      => 'Statement',
        'company'    => $co,
        'meta'       => [['Date', $asAt], ['Account No.', $account]],
        'to_label'   => 'To:',
        'to_lines'   => $to_lines,
        'period'     => $from ? 'Statement period: ' . stmtDate($from) . ' to ' . $asAt
                              : 'All transactions to ' . $asAt,
        'boxes'      => [['Amount Due', $cur . ' ' . sdMoney($due)], ['Amount Enc.', '']],
        'forward'    => $from ? ['date' => $from, 'balance' => $ledger['opening']] : null,
        'rows'       => $rows,
        'empty_text' => 'No charges or payments in this period.',
        'footer'     => [
            ['Current',               sdMoney($ageing['current'])],
            ['1-30 days past due',    sdMoney($ageing['d30'])],
            ['31-60 days past due',   sdMoney($ageing['d60'])],
            ['61-90 days past due',   sdMoney($ageing['d90'])],
            ['Over 90 days past due', sdMoney($ageing['over90'])],
            ['Amount Due',            $cur . ' ' . sdMoney($due), true],
        ],
        'notes'      => $notes,
        'small'      => [
            'Computer-generated statement. No signature required.',
            'Ref ' . $ref . ' · Printed ' . date('d/m/Y H:i'),
        ],
        'data'       => ['ledger' => $ledger, 'ageing' => $ageing, 'tenant' => $tenant, 'account' => $account],
    ];
}

/* ═══════════════════════════════════════════════════════════════════════
   LANDLORD / PROPERTY STATEMENT
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * A landlord's statement (whole portfolio) or, with a property id, the
 * statement for that one property. Returns null when neither exists.
 */
function landlordStatementDoc(PDO $pdo, ?string $landlordId, ?string $propertyId, ?string $from, ?string $to): ?array {
    $property = null;
    if ($propertyId) {
        $ps = $pdo->prepare("SELECT * FROM properties WHERE id = ?");
        $ps->execute([$propertyId]);
        $property = $ps->fetch();
        if (!$property) return null;
        $landlordId = $property['landlord_id'] ?: $landlordId;
    }

    $landlord = null;
    if ($landlordId) {
        $ls = $pdo->prepare("SELECT * FROM landlords WHERE id = ?");
        $ls->execute([$landlordId]);
        $landlord = $ls->fetch() ?: null;
    }
    if (!$landlord && !$property) return null;

    $co     = statementCompany($pdo);
    $cur    = $co['currency'];
    $ledger = landlordLedger($pdo, $landlord['id'] ?? null, $propertyId, $from, $to);
    $t      = $ledger['totals'];
    $asAt   = stmtDate($ledger['to']);
    $isProp = $ledger['scope'] === 'property';

    if ($isProp) {
        $account = !empty($property['property_code'])
            ? stmtOneLine($property['property_code'])
            : 'PR-' . strtoupper(substr((string)$property['id'], 0, 6));
        $ref = 'PSTMT-' . date('Ym', strtotime($ledger['to'])) . '-' . strtoupper(substr(str_replace('-', '', $property['id']), 0, 6));
    } else {
        $account = 'LL-' . strtoupper(substr((string)$landlord['id'], 0, 6));
        $ref     = 'LSTMT-' . date('Ym', strtotime($ledger['to'])) . '-' . strtoupper(substr(str_replace('-', '', $landlord['id']), 0, 6));
    }

    $to_lines = [$landlord ? stmtOneLine($landlord['full_name']) : 'Property owner'];
    if ($isProp) {
        $to_lines[] = 'Re: ' . stmtOneLine($property['title']) . (!empty($property['location']) ? ', ' . stmtOneLine($property['location']) : '');
    }
    if ($landlord) {
        foreach (preg_split('/\r\n|\r|\n/', trim((string)($landlord['address'] ?? ''))) as $l) {
            if (trim($l) !== '') $to_lines[] = stmtOneLine($l);
        }
        if (!empty($landlord['phone'])) $to_lines[] = 'Tel: ' . stmtOneLine($landlord['phone']);
        if (!empty($landlord['email'])) $to_lines[] = 'Email: ' . stmtOneLine($landlord['email']);
    }

    $rows = [];
    foreach ($ledger['rows'] as $r) {
        $rows[] = ['date' => $r['date'], 'text' => $r['narration'], 'amount' => $r['amount'], 'balance' => $r['balance']];
    }

    $balanceLabel = $isProp ? 'Net Income' : 'Balance Payable';
    $footer = [
        ['Brought forward',           sdMoney($ledger['opening'])],
        ['Collected',                 sdMoney($t['collected'])],
        ['Commission & letting fees', sdMoney($t['fees'] + $t['letting'])],
        ['Repairs & expenses',        sdMoney($t['repairs'] + $t['expenses'])],
        [$isProp ? 'Paid direct to landlord' : 'Paid to landlord',
                                      sdMoney($t['direct'] + ($isProp ? 0 : $t['advances'] + $t['payouts']))],
        [$balanceLabel,               $cur . ' ' . sdMoney($ledger['closing']), true],
    ];

    $policy = $ledger['policy'];
    $notes  = ['Management commission: ' . $ledger['fee']['label'] . ', charged at the end of each month. '
             . 'Electricity, water and service charges collected are passed on in full, without commission.'];
    if ($policy['letting_rate'] > 0) {
        $notes[] = 'Letting fee: ' . stmtPercent($policy['letting_rate']) . " of the first month's rent for each new tenant placed.";
    }
    $notes[] = $policy['remit_deposit']
        ? 'Tenant deposits collected are passed on to the landlord.'
        : 'Tenant deposits are held in trust by ' . $co['name'] . ' and are not included in the balance.';
    if ($isProp) {
        $notes[] = 'Advances and remittances are made to the landlord, not to a property, so they appear on the landlord statement.';
        if ($ledger['fee']['type'] === 'fixed') {
            $notes[] = 'The fixed monthly management fee is charged on the landlord statement, not per property.';
        }
    } else {
        $notes[] = 'Balance payable is money collected on your behalf, less commission, fees and costs paid for your properties, and less advances, remittances and payments tenants made to you directly.';
    }
    if ($ledger['closing'] < -0.009) {
        $notes[] = 'A negative balance is owed to ' . $co['name'] . ' and will be recovered from future collections.';
    }
    $contact = array_filter([$co['phone'], $co['email']]);
    if ($contact) $notes[] = 'Queries on this statement: ' . implode(' · ', $contact) . '.';

    $name = $isProp ? stmtOneLine($property['title']) : stmtOneLine($landlord['full_name']);

    return [
        'file_title' => $name . ($isProp ? ' Property Statement' : ' Statement') . ' as at ' . date('dmY', strtotime($ledger['to'])),
        'title'      => $isProp ? 'Property Statement' : 'Statement',
        'company'    => $co,
        'meta'       => [['Date', $asAt], ['Account No.', $account]],
        'to_label'   => 'To:',
        'to_lines'   => $to_lines,
        'period'     => $from ? 'Statement period: ' . stmtDate($from) . ' to ' . $asAt
                              : 'All transactions to ' . $asAt,
        'boxes'      => [[$balanceLabel, $cur . ' ' . sdMoney($ledger['closing'])],
                         ['Paid Out', $isProp ? '—' : $cur . ' ' . sdMoney(-($t['advances'] + $t['payouts']))]],
        'forward'    => $from ? ['date' => $from, 'balance' => $ledger['opening']] : null,
        'rows'       => $rows,
        'empty_text' => 'No collections, deductions or payouts in this period.',
        'footer'     => $footer,
        'notes'      => $notes,
        'small'      => [
            'Computer-generated statement. No signature required.',
            'Ref ' . $ref . ' · Printed ' . date('d/m/Y H:i'),
        ],
        'data'       => ['ledger' => $ledger, 'landlord' => $landlord, 'property' => $property],
    ];
}
