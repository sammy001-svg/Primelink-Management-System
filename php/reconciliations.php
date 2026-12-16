<?php
/**
 * Reconciliations — Primelink Management System
 *
 *   Bank       every collection account, when it was last reconciled to its
 *              bank statement, and what is still waiting to clear
 *   Debtors    tenant balances aged as at any date, and the receivables
 *              control account proved against them
 *   Creditors  what is owed to landlords, suppliers and statutory bodies as at
 *              any date, with each creditor's statement reconciled to ours
 *   History    every reconciliation prepared, with who did it and when
 */

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'staff']);
require_once __DIR__ . '/includes/permissions.php';
require_once __DIR__ . '/includes/reconciliation.php';
requirePermission($pdo, 'reconciliations', 'view');

ensureGlSchema($pdo);
ensureReconciliationSchema($pdo);

$tab   = in_array($_GET['tab'] ?? '', ['bank', 'debtors', 'creditors', 'history'], true) ? (string)$_GET['tab'] : 'bank';
$today = date('Y-m-d');
$asAt  = recDate($_GET['as_at'] ?? '') ?? $today;
if ($asAt > $today) $asAt = $today;

$company    = statementCompany($pdo);
$cur        = $company['currency'];
$canPrepare = canDo($pdo, 'reconciliations', 'create');
$canSignOff = canDo($pdo, 'reconciliations', 'edit');
$flash      = (string)($_GET['success'] ?? '');
$flashErr   = (string)($_GET['error'] ?? '');
$e          = 'sdEsc';
$export     = ($_GET['export'] ?? '') === 'xlsx';

// ── Data for the open tab (and its download) ─────────────────────────
if ($tab === 'bank') {
    $overview   = bankReconciliationOverview($pdo);
    $unassigned = unassignedOutflows($pdo);
    $recent     = reconciliationHistory($pdo, 'bank', null, 10);
}

if ($tab === 'debtors') {
    glCatchUp($pdo, 300);   // the ledger side must be up to date before it is compared
    $propertyId  = (string)($_GET['property_id'] ?? '') ?: null;
    $overdueOnly = !empty($_GET['overdue']);
    $aged        = agedDebtors($pdo, $asAt, $propertyId, $overdueOnly);
    $control     = debtorsControl($pdo, $asAt);   // always every tenant: the ledger has no property filter
    if ($export) { exportAgedDebtorsXlsx($pdo, $aged, $control); exit(); }

    $properties = [];
    try { $properties = $pdo->query("SELECT id, title FROM properties ORDER BY title")->fetchAll(); } catch (PDOException $ex) {}
    $signoffs = reconciliationHistory($pdo, 'debtors', null, 6);
    $viewing  = !empty($_GET['rec']) ? reconciliationById($pdo, (string)$_GET['rec']) : null;
    if ($viewing && $viewing['rec_type'] !== 'debtors') $viewing = null;
}

if ($tab === 'creditors') {
    $creditors = creditorsListing($pdo, $asAt);
    if ($export) { exportCreditorsXlsx($pdo, $creditors); exit(); }
    $recent = reconciliationHistory($pdo, 'creditor', null, 10);
}

if ($tab === 'history') {
    $typeFilter = in_array($_GET['type'] ?? '', ['bank', 'debtors', 'creditor'], true) ? (string)$_GET['type'] : null;
    $history    = reconciliationHistory($pdo, $typeFilter, null, 300);
}

$pageTitle = 'Reconciliations';
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/sidebar.php';

$tabUrl = fn(string $t, array $q = []) => 'reconciliations.php?' . http_build_query(['tab' => $t] + $q);
$money  = fn(float $v) => $e(recMoney($v));

/** A status pill for a reconciliation. */
$statusBadge = function (string $status, float $diff = 0.0) use ($e): string {
    if ($status === 'Completed' && abs($diff) >= 0.005) return '<span class="badge badge-red">Signed off with difference</span>';
    return '<span class="badge ' . ($status === 'Completed' ? 'badge-green' : 'badge-orange') . '">' . $e($status) . '</span>';
};
?>

<style>
td.m, th.m { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; }
.rc-tab.on { background:var(--surface); color:var(--text); box-shadow:var(--shadow-raised); }
.rc-sum td { padding:7px 12px; border-bottom:1px solid var(--border); font-size:13px; }
.rc-sum td.a { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; font-weight:700; width:170px; }
.rc-sum tr.subtotal td { font-weight:800; border-top:1px solid var(--text-muted); }
.rc-diff { border-radius:12px; padding:12px 14px; display:flex; justify-content:space-between; align-items:center; gap:12px; font-weight:800; }
.rc-diff.ok  { background:color-mix(in srgb, #16a34a 12%, transparent); color:#15803d; }
.rc-diff.bad { background:color-mix(in srgb, #dc2626 10%, transparent); color:#b91c1c; }
.rc-bar { display:flex; height:10px; border-radius:999px; overflow:hidden; background:var(--surface-hover); }
.rc-bar span { display:block; height:100%; }
.rc-kpi p.v { font-variant-numeric:tabular-nums; }
</style>

<div class="space-y-6 animate-in">

    <div class="flex flex-col md:flex-row md:items-end justify-between gap-4">
        <div>
            <h1 class="text-3xl font-black text-slate-900 dark:text-white tracking-tight">Reconciliations</h1>
            <p class="text-slate-500 dark:text-slate-400 font-medium text-sm">
                Bank accounts to their statements, tenant balances to the receivables ledger, and what we owe to our creditors' records.
            </p>
        </div>
        <div class="flex gap-1 p-1 rounded-xl w-fit" style="background:var(--surface-hover)">
            <?php foreach (['bank' => 'Bank', 'debtors' => 'Debtors', 'creditors' => 'Creditors', 'history' => 'History'] as $tk => $tl): ?>
            <a href="<?php echo $e($tabUrl($tk)); ?>" class="rc-tab px-4 py-2 rounded-lg text-xs font-black transition-all <?php echo $tab === $tk ? 'on' : ''; ?>"
               style="<?php echo $tab === $tk ? '' : 'color:var(--text-muted)'; ?>"><?php echo $tl; ?></a>
            <?php endforeach; ?>
        </div>
    </div>

    <?php if ($flash !== ''): ?><div class="glass-card px-4 py-3 text-sm font-semibold" style="color:var(--positive)"><?php echo $e($flash); ?></div><?php endif; ?>
    <?php if ($flashErr !== ''): ?><div class="glass-card px-4 py-3 text-sm font-semibold" style="color:var(--danger)"><?php echo $e($flashErr); ?></div><?php endif; ?>

<?php /* ════════════════════════════════ BANK ════════════════════════════════ */ ?>
<?php if ($tab === 'bank'):
    $counts = ['current' => 0, 'due' => 0, 'never' => 0, 'open' => 0];
    foreach ($overview as $o) {
        if (isset($counts[$o['state']])) $counts[$o['state']]++;
        $counts['open'] += $o['open'];
    }
?>
    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 rc-kpi">
        <div class="glass-card p-5">
            <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Accounts</p>
            <p class="v text-2xl font-black mt-1" style="color:var(--text)"><?php echo count($overview); ?></p>
        </div>
        <div class="glass-card p-5">
            <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Reconciled to last month</p>
            <p class="v text-2xl font-black mt-1" style="color:var(--positive)"><?php echo $counts['current']; ?></p>
        </div>
        <div class="glass-card p-5">
            <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Due or never reconciled</p>
            <p class="v text-2xl font-black mt-1" style="color:<?php echo $counts['due'] + $counts['never'] ? '#d97706' : 'var(--text-muted)'; ?>"><?php echo $counts['due'] + $counts['never']; ?></p>
        </div>
        <div class="glass-card p-5">
            <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Lines not yet cleared</p>
            <p class="v text-2xl font-black mt-1" style="color:var(--text)"><?php echo number_format($counts['open']); ?></p>
        </div>
    </div>

    <div class="glass-card overflow-hidden">
        <div class="p-5" style="border-bottom:1px solid var(--border)">
            <h2 class="text-sm font-black uppercase tracking-widest" style="color:var(--text)">Bank reconciliation by account</h2>
            <p class="text-xs mt-1" style="color:var(--text-muted)">
                The cash book of each account holds the receipts banked into it, landlord remittances and expenses paid from it,
                and bank entries (charges, interest, transfers). Reconcile it to each bank or M-Pesa statement.
            </p>
        </div>
        <?php if (!$overview): ?>
        <p class="p-8 text-center text-sm" style="color:var(--text-muted)">
            No collection accounts yet. <a href="bank_accounts.php" class="font-bold" style="color:var(--positive)">Add your bank and M-Pesa accounts</a> first.
        </p>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Account</th>
                        <th class="m">Cash book today</th>
                        <th>Last reconciled</th>
                        <th class="m">Statement balance</th>
                        <th class="m">Not yet cleared</th>
                        <th>Status</th>
                        <th class="text-right"></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($overview as $o): $a = $o['account']; ?>
                    <tr>
                        <td>
                            <div class="font-bold text-sm" style="color:var(--text)"><?php echo $e($a['name']); ?></div>
                            <div class="text-[11px]" style="color:var(--text-muted)"><?php echo $e($a['account_type'] . (($a['account_no'] ?: $a['paybill_no']) ? ' · ' . ($a['account_no'] ?: $a['paybill_no']) : '')); ?></div>
                        </td>
                        <td class="m text-sm font-bold"><?php echo $money($o['book']); ?></td>
                        <td class="text-sm"><?php echo $o['last'] ? $e(stmtDate($o['last']['as_at'])) : '<span style="color:var(--text-muted)">Never</span>'; ?></td>
                        <td class="m text-sm"><?php echo $o['last'] ? $money((float)$o['last']['statement_balance']) : '—'; ?></td>
                        <td class="m text-sm"><?php echo $o['open'] ? $e($o['open'] . ' · ' . recMoney($o['open_net'])) : '—'; ?></td>
                        <td>
                            <?php if ($o['draft']): ?><span class="badge badge-orange">Draft in progress</span>
                            <?php elseif ($o['state'] === 'current'): ?><span class="badge badge-green">Up to date</span>
                            <?php elseif ($o['state'] === 'due'): ?><span class="badge badge-orange">Due</span>
                            <?php elseif ($o['state'] === 'never'): ?><span class="badge badge-red">Never reconciled</span>
                            <?php else: ?><span class="badge badge-slate">No activity</span><?php endif; ?>
                        </td>
                        <td class="text-right whitespace-nowrap">
                            <?php if ($o['last']): ?>
                            <a href="bank_reconciliation.php?id=<?php echo urlencode($o['last']['id']); ?>" class="btn-ghost text-xs">Last report</a>
                            <?php endif; ?>
                            <a href="bank_reconciliation.php?account=<?php echo urlencode($a['id']); ?>" class="btn-primary text-xs">
                                <?php echo $o['draft'] ? 'Continue' : 'Reconcile'; ?>
                            </a>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>

    <?php if (($unassigned['payouts'] + $unassigned['expenses']) > 0 && $overview): ?>
    <div class="glass-card p-6" style="border-left:4px solid #f59e0b">
        <h2 class="text-sm font-black mb-1" style="color:var(--text)">Payments out with no bank account</h2>
        <p class="text-xs mb-4" style="color:var(--text-muted)">
            <?php echo $e($unassigned['payouts'] . ' landlord remittance' . ($unassigned['payouts'] === 1 ? '' : 's') . ' (' . $cur . ' ' . number_format($unassigned['payouts_total'], 2) . ') and '
                . $unassigned['expenses'] . ' expense' . ($unassigned['expenses'] === 1 ? '' : 's') . ' (' . $cur . ' ' . number_format($unassigned['expenses_total'], 2) . ')'); ?>
            were recorded before "Paid from" existed, so no cash book shows them. Assign them to the account they were paid from.
        </p>
        <?php if ($canPrepare): ?>
        <button type="button" class="btn-primary" onclick="openModal('assignModal')">Assign to an account…</button>

        <div class="modal-overlay" id="assignModal" style="display:none;">
            <div class="modal-card max-w-md">
                <button type="button" onclick="closeModal('assignModal')" aria-label="Close"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></button>
                <h2>Assign payments out to an account</h2>
                <p>Remittances and expenses recorded without a "Paid from" account join that account's cash book.</p>
                <form method="POST" action="actions/reconciliation_actions.php" class="space-y-4"
                      data-confirm="Assign these payments to the chosen account? They will appear in its cash book for reconciliation.">
                    <input type="hidden" name="action" value="assign_outflows">
                    <div>
                        <label class="form-label">Which payments</label>
                        <select name="what" class="field-input">
                            <option value="both">Remittances and expenses</option>
                            <option value="payouts">Landlord remittances only</option>
                            <option value="expenses">Expenses only</option>
                        </select>
                    </div>
                    <div>
                        <label class="form-label">Remittance method</label>
                        <select name="method" class="field-input">
                            <option value="">Any</option>
                            <?php foreach (['Bank Transfer', 'M-Pesa', 'Cheque', 'Cash'] as $m): ?><option value="<?php echo $e($m); ?>"><?php echo $e($m); ?></option><?php endforeach; ?>
                        </select>
                    </div>
                    <?php echo renderBankAccountSelect($pdo, ['label' => 'Paid from', 'id' => 'assign_account', 'class' => 'field-input', 'label_class' => 'form-label']); ?>
                    <button type="submit" class="btn-primary">Assign</button>
                </form>
            </div>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($recent): ?>
    <div class="glass-card overflow-hidden">
        <div class="p-5" style="border-bottom:1px solid var(--border)">
            <h2 class="text-sm font-black uppercase tracking-widest" style="color:var(--text)">Recent bank reconciliations</h2>
        </div>
        <div class="overflow-x-auto">
            <table class="data-table">
                <thead><tr><th>Account</th><th>Statement date</th><th class="m">Statement</th><th class="m">Cash book</th><th class="m">Difference</th><th>Status</th><th>Prepared by</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($recent as $r): ?>
                    <tr>
                        <td class="text-sm font-bold"><?php echo $e($r['subject_name']); ?></td>
                        <td class="text-sm"><?php echo $e(stmtDate($r['as_at'])); ?></td>
                        <td class="m text-sm"><?php echo $money((float)$r['statement_balance']); ?></td>
                        <td class="m text-sm"><?php echo $money((float)$r['book_balance']); ?></td>
                        <td class="m text-sm"><?php echo $money((float)$r['difference']); ?></td>
                        <td><?php echo $statusBadge($r['status'], (float)$r['difference']); ?></td>
                        <td class="text-sm"><?php echo $e($r['prepared_name'] ?? ''); ?></td>
                        <td class="text-right"><a href="<?php echo $e(reconciliationUrl($r)); ?>" class="text-xs font-bold" style="color:var(--positive)">Open</a></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

<?php /* ════════════════════════════════ DEBTORS ════════════════════════════════ */ ?>
<?php elseif ($tab === 'debtors'):
    $t       = $aged['totals'];
    $owed    = max(0.0, $t['owed']);
    $buckets = ['current' => ['Current', '#16a34a'], 'd30' => ['1–30 days', '#84cc16'], 'd60' => ['31–60 days', '#f59e0b'],
                'd90' => ['61–90 days', '#f97316'], 'over90' => ['Over 90 days', '#dc2626']];
    $q       = array_filter(['as_at' => $asAt, 'property_id' => $propertyId, 'overdue' => $overdueOnly ? '1' : null]);
    $diffOk  = abs($control['difference']) < 0.005;
?>
    <form method="GET" action="reconciliations.php" class="glass-card p-4 flex flex-wrap items-end gap-3">
        <input type="hidden" name="tab" value="debtors">
        <div class="space-y-1.5">
            <label class="text-[10px] font-black text-slate-400 uppercase tracking-widest">As at</label>
            <input type="date" name="as_at" value="<?php echo $e($asAt); ?>" max="<?php echo $e($today); ?>" class="field-input">
        </div>
        <?php if (count($properties) > 1): ?>
        <div class="space-y-1.5">
            <label class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Property</label>
            <select name="property_id" class="field-input">
                <option value="">All properties</option>
                <?php foreach ($properties as $p): ?>
                <option value="<?php echo $e($p['id']); ?>" <?php echo $p['id'] === $propertyId ? 'selected' : ''; ?>><?php echo $e($p['title']); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <?php endif; ?>
        <label class="flex items-center gap-2 text-sm font-bold pb-2" style="color:var(--text)">
            <input type="checkbox" name="overdue" value="1" <?php echo $overdueOnly ? 'checked' : ''; ?>> Overdue only
        </label>
        <button type="submit" class="btn-primary">Show</button>
        <a href="<?php echo $e($tabUrl('debtors', $q + ['export' => 'xlsx'])); ?>" class="btn-ghost">Download Excel</a>
    </form>

    <?php if ($viewing): $vs = json_decode((string)$viewing['summary_json'], true) ?: []; ?>
    <div class="glass-card p-5 space-y-3" style="border-left:4px solid <?php echo abs((float)$viewing['difference']) < 0.005 ? '#16a34a' : '#dc2626'; ?>">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <h2 class="text-sm font-black uppercase tracking-widest" style="color:var(--text)">
                Signed off as at <?php echo $e(stmtDate($viewing['as_at'])); ?>
            </h2>
            <span class="text-xs" style="color:var(--text-muted)">
                by <?php echo $e(recUserName($pdo, $viewing['completed_by']) ?: '—'); ?>
                on <?php echo $e($viewing['completed_at'] ? date('d/m/Y H:i', strtotime($viewing['completed_at'])) : ''); ?>
            </span>
        </div>
        <table class="w-full rc-sum">
            <?php foreach ($vs['lines'] ?? [] as $ln): ?>
            <tr class="<?php echo $e($ln['style'] ?? ''); ?>"><td><?php echo $e($ln['label']); ?></td><td class="a"><?php echo $money((float)$ln['amount']); ?></td></tr>
            <?php endforeach; ?>
            <tr class="subtotal"><td>Unexplained difference</td><td class="a"><?php echo $money((float)$viewing['difference']); ?></td></tr>
        </table>
        <?php if (trim((string)$viewing['notes']) !== ''): ?>
        <p class="text-sm" style="color:var(--text-muted);white-space:pre-wrap"><?php echo $e($viewing['notes']); ?></p>
        <?php endif; ?>
        <p class="text-xs" style="color:var(--text-muted)">The figures below are live, as at the date chosen above.</p>
    </div>
    <?php endif; ?>

    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 rc-kpi">
        <div class="glass-card p-5">
            <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Owed by tenants</p>
            <p class="v text-2xl font-black mt-1" style="color:var(--text)"><?php echo $e($cur . ' ' . number_format($t['owed'], 2)); ?></p>
            <p class="text-[11px] mt-1" style="color:var(--text-muted)"><?php echo $aged['debtors']; ?> debtor<?php echo $aged['debtors'] === 1 ? '' : 's'; ?></p>
        </div>
        <div class="glass-card p-5">
            <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Over 30 days past due</p>
            <p class="v text-2xl font-black mt-1" style="color:#dc2626"><?php echo $e($cur . ' ' . number_format($t['d60'] + $t['d90'] + $t['over90'], 2)); ?></p>
            <p class="text-[11px] mt-1" style="color:var(--text-muted)"><?php echo $owed > 0 ? round(($t['d60'] + $t['d90'] + $t['over90']) / $owed * 100) : 0; ?>% of the amount owed</p>
        </div>
        <div class="glass-card p-5">
            <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Paid in advance</p>
            <p class="v text-2xl font-black mt-1" style="color:var(--positive)"><?php echo $e($cur . ' ' . number_format(-$t['credit'], 2)); ?></p>
            <p class="text-[11px] mt-1" style="color:var(--text-muted)"><?php echo $aged['in_credit']; ?> tenant<?php echo $aged['in_credit'] === 1 ? '' : 's'; ?> in credit</p>
        </div>
        <div class="glass-card p-5">
            <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Net debtors</p>
            <p class="v text-2xl font-black mt-1" style="color:var(--text)"><?php echo $e($cur . ' ' . number_format($t['balance'], 2)); ?></p>
            <p class="text-[11px] mt-1" style="color:var(--text-muted)">As at <?php echo $e(stmtDate($asAt)); ?></p>
        </div>
    </div>

    <?php if ($owed > 0): ?>
    <div class="glass-card p-5 space-y-3">
        <div class="rc-bar" role="img" aria-label="Amount owed by age">
            <?php foreach ($buckets as $bk => [$bl, $bc]): if ($t[$bk] <= 0) continue; ?>
            <span style="width:<?php echo round($t[$bk] / $owed * 100, 2); ?>%;background:<?php echo $bc; ?>" title="<?php echo $e($bl . ': ' . number_format($t[$bk], 2)); ?>"></span>
            <?php endforeach; ?>
        </div>
        <div class="flex flex-wrap gap-x-6 gap-y-1 text-xs">
            <?php foreach ($buckets as $bk => [$bl, $bc]): ?>
            <span style="color:var(--text-muted)"><span style="display:inline-block;width:9px;height:9px;border-radius:2px;background:<?php echo $bc; ?>;margin-right:5px"></span><?php echo $e($bl); ?>
                <strong style="color:var(--text)"><?php echo $e(number_format($t[$bk], 2)); ?></strong></span>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>

    <!-- Receivables control account -->
    <div class="grid grid-cols-1 xl:grid-cols-5 gap-5">
        <div class="glass-card p-5 xl:col-span-3 space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h2 class="text-sm font-black uppercase tracking-widest" style="color:var(--text)">Receivables control reconciliation</h2>
                <span class="text-xs" style="color:var(--text-muted)">As at <?php echo $e(stmtDate($asAt)); ?> · all tenants</span>
            </div>
            <?php if (!empty($control['error'])): ?>
            <p class="text-sm" style="color:var(--danger)"><?php echo $e($control['error']); ?></p>
            <?php else: ?>
            <table class="w-full rc-sum">
                <?php foreach ($control['lines'] as $ln): ?>
                <tr class="<?php echo $e($ln['style']); ?>"><td><?php echo $e($ln['label']); ?></td><td class="a"><?php echo $money((float)$ln['amount']); ?></td></tr>
                <?php endforeach; ?>
            </table>
            <div class="rc-diff <?php echo $diffOk ? 'ok' : 'bad'; ?>">
                <span><?php echo $diffOk ? 'Ledger agrees with tenant accounts' : 'Unexplained difference'; ?></span>
                <span><?php echo $money($control['difference']); ?></span>
            </div>
            <?php if (!$control['enabled']): ?>
            <p class="text-xs" style="color:#d97706">Automatic posting to the ledger is switched off (Chart of Accounts → Automatic posting), so new charges and receipts are not reaching the ledger.</p>
            <?php endif; ?>
            <?php if ($control['pending'] > 0): ?>
            <p class="text-xs" style="color:#d97706"><?php echo (int)$control['pending']; ?> document(s) are still waiting to be posted, which can account for a difference. Open the Chart of Accounts to post them.</p>
            <?php endif; ?>
            <?php if (!$diffOk && !$control['pending']): ?>
            <p class="text-xs" style="color:var(--text-muted)">
                A difference left after these items usually means a journal entered by hand to another account, a receivables entry
                dated differently from its document, or a ledger start date that does not match how history was entered.
            </p>
            <?php endif; ?>
            <?php endif; ?>
        </div>

        <div class="glass-card p-5 xl:col-span-2 space-y-3">
            <h2 class="text-sm font-black uppercase tracking-widest" style="color:var(--text)">Sign off</h2>
            <?php if ($canSignOff && empty($control['error'])): ?>
            <p class="text-xs" style="color:var(--text-muted)">Record that the receivables ledger was checked against tenant accounts as at <?php echo $e(stmtDate($asAt)); ?>.</p>
            <button type="button" class="btn-green w-full" onclick="openModal('signoffModal')">Sign off as at <?php echo $e(stmtDate($asAt)); ?></button>

            <div class="modal-overlay" id="signoffModal" style="display:none;">
                <div class="modal-card max-w-md">
                    <button type="button" onclick="closeModal('signoffModal')" aria-label="Close"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M18 6 6 18"/><path d="m6 6 12 12"/></svg></button>
                    <h2>Sign off debtors reconciliation</h2>
                    <p>As at <?php echo $e(stmtDate($asAt)); ?> — <?php echo $diffOk ? 'the ledger agrees with tenant accounts.' : 'there is an unexplained difference of ' . $e(recMoney($control['difference'])) . '.'; ?></p>
                    <form method="POST" action="actions/reconciliation_actions.php" class="space-y-4">
                        <input type="hidden" name="action" value="debtors_signoff">
                        <input type="hidden" name="as_at" value="<?php echo $e($asAt); ?>">
                        <div>
                            <label class="form-label"><?php echo $diffOk ? 'Note (optional)' : 'Explain the difference'; ?></label>
                            <textarea name="notes" rows="4" class="field-input" placeholder="<?php echo $diffOk ? 'Anything a reviewer should know' : 'What causes the difference and what will be done about it'; ?>"
                                      <?php echo $diffOk ? '' : 'required'; ?>></textarea>
                        </div>
                        <button type="submit" class="btn-green">Sign off</button>
                    </form>
                </div>
            </div>
            <?php else: ?>
            <p class="text-xs" style="color:var(--text-muted)">Signing off needs permission to complete reconciliations.</p>
            <?php endif; ?>
            <?php if ($signoffs): ?>
            <div class="pt-2 space-y-1.5">
                <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Earlier sign-offs</p>
                <?php foreach ($signoffs as $s): ?>
                <a href="<?php echo $e(reconciliationUrl($s)); ?>" class="flex justify-between text-xs py-1" style="color:var(--text);border-bottom:1px solid var(--border)">
                    <span><?php echo $e(stmtDate($s['as_at'])); ?> · <?php echo $e($s['completed_name'] ?? $s['prepared_name'] ?? ''); ?></span>
                    <span style="color:<?php echo abs((float)$s['difference']) < 0.005 ? 'var(--positive)' : 'var(--danger)'; ?>">
                        <?php echo abs((float)$s['difference']) < 0.005 ? 'Agreed' : 'Diff ' . $e(recMoney((float)$s['difference'])); ?>
                    </span>
                </a>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>

    <!-- Aged debtors -->
    <div class="glass-card overflow-hidden">
        <div class="p-5 flex flex-wrap items-center justify-between gap-2" style="border-bottom:1px solid var(--border)">
            <h2 class="text-sm font-black uppercase tracking-widest" style="color:var(--text)">Aged debtors</h2>
            <span class="text-xs" style="color:var(--text-muted)">
                <?php echo count($aged['rows']); ?> account<?php echo count($aged['rows']) === 1 ? '' : 's'; ?> with a balance ·
                payments settle the oldest charges first · aged from each charge's due date
            </span>
        </div>
        <?php if (!$aged['rows']): ?>
        <p class="p-8 text-center text-sm" style="color:var(--text-muted)">No tenant balances as at <?php echo $e(stmtDate($asAt)); ?>.</p>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Tenant</th><th>Unit</th>
                        <th class="m">Current</th><th class="m">1–30</th><th class="m">31–60</th><th class="m">61–90</th><th class="m">90+</th>
                        <th class="m">Balance</th><th>Last paid</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($aged['rows'] as $r): ?>
                    <tr>
                        <td>
                            <a href="tenant_details.php?id=<?php echo urlencode($r['tenant_id']); ?>&tab=statement" class="font-bold text-sm hover:underline" style="color:var(--text)"><?php echo $e($r['name']); ?></a>
                            <div class="text-[11px]" style="color:var(--text-muted)"><?php echo $e($r['phone']); ?><?php echo !$r['active'] ? ' · former tenant' : ''; ?></div>
                        </td>
                        <td class="text-sm"><?php echo $e(trim($r['unit'] . ($r['property'] !== '' ? ' · ' . $r['property'] : ''), ' ·')); ?></td>
                        <?php foreach (['current', 'd30', 'd60', 'd90', 'over90'] as $bk): ?>
                        <td class="m text-sm" style="<?php echo in_array($bk, ['d60', 'd90', 'over90'], true) && $r[$bk] > 0 ? 'color:#dc2626;font-weight:700' : ''; ?>"><?php echo $money($r[$bk]); ?></td>
                        <?php endforeach; ?>
                        <td class="m text-sm font-black" style="color:<?php echo $r['balance'] < 0 ? 'var(--positive)' : 'var(--text)'; ?>"><?php echo $money($r['balance']); ?></td>
                        <td class="text-xs whitespace-nowrap" style="color:var(--text-muted)"><?php echo $r['last_paid'] !== '' ? $e(stmtDate($r['last_paid'])) : 'Never'; ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr style="font-weight:800">
                        <td colspan="2">Total</td>
                        <?php foreach (['current', 'd30', 'd60', 'd90', 'over90', 'balance'] as $bk): ?>
                        <td class="m"><?php echo $money($t[$bk]); ?></td>
                        <?php endforeach; ?>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <?php endif; ?>
    </div>

<?php /* ════════════════════════════════ CREDITORS ════════════════════════════════ */ ?>
<?php elseif ($tab === 'creditors'):
    $g = $creditors['groups'];
?>
    <form method="GET" action="reconciliations.php" class="glass-card p-4 flex flex-wrap items-end gap-3">
        <input type="hidden" name="tab" value="creditors">
        <div class="space-y-1.5">
            <label class="text-[10px] font-black text-slate-400 uppercase tracking-widest">As at</label>
            <input type="date" name="as_at" value="<?php echo $e($asAt); ?>" max="<?php echo $e($today); ?>" class="field-input">
        </div>
        <button type="submit" class="btn-primary">Show</button>
        <a href="<?php echo $e($tabUrl('creditors', ['as_at' => $asAt, 'export' => 'xlsx'])); ?>" class="btn-ghost">Download Excel</a>
    </form>

    <div class="grid grid-cols-2 lg:grid-cols-4 gap-4 rc-kpi">
        <div class="glass-card p-5">
            <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Total owed</p>
            <p class="v text-2xl font-black mt-1" style="color:var(--text)"><?php echo $e($cur . ' ' . number_format($creditors['total'], 2)); ?></p>
            <p class="text-[11px] mt-1" style="color:var(--text-muted)">As at <?php echo $e(stmtDate($asAt)); ?></p>
        </div>
        <?php foreach (['landlord' => 'Landlords', 'supplier' => 'Suppliers', 'statutory' => 'Statutory'] as $gk => $gl): ?>
        <div class="glass-card p-5">
            <p class="text-[10px] font-black text-slate-400 uppercase tracking-widest"><?php echo $gl; ?></p>
            <p class="v text-2xl font-black mt-1" style="color:var(--text)"><?php echo $e($cur . ' ' . number_format($g[$gk]['total'], 2)); ?></p>
            <p class="text-[11px] mt-1" style="color:var(--text-muted)"><?php echo count($g[$gk]['rows']); ?> account<?php echo count($g[$gk]['rows']) === 1 ? '' : 's'; ?></p>
        </div>
        <?php endforeach; ?>
    </div>

    <?php foreach ($g as $gk => $group): ?>
    <div class="glass-card overflow-hidden">
        <div class="p-5 flex items-center justify-between" style="border-bottom:1px solid var(--border)">
            <h2 class="text-sm font-black uppercase tracking-widest" style="color:var(--text)"><?php echo $e($group['label']); ?></h2>
            <span class="text-sm font-black" style="color:var(--text)"><?php echo $e($cur . ' ' . recMoney($group['total'])); ?></span>
        </div>
        <?php if (!$group['rows']): ?>
        <p class="p-6 text-sm" style="color:var(--text-muted)">Nothing owed.</p>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="data-table">
                <thead><tr><th>Creditor</th><th>Details</th><th class="m">Balance owed</th><th class="text-right"></th></tr></thead>
                <tbody>
                    <?php foreach ($group['rows'] as $r): ?>
                    <tr>
                        <td>
                            <div class="font-bold text-sm" style="color:var(--text)"><?php echo $e($r['name']); ?></div>
                            <div class="text-[11px]" style="color:var(--text-muted)"><?php echo $e($r['detail']); ?></div>
                        </td>
                        <td class="text-xs" style="color:var(--text-muted)"><?php echo $e($r['last']); ?></td>
                        <td class="m text-sm font-black" style="color:<?php echo $r['balance'] < 0 ? '#d97706' : 'var(--text)'; ?>"
                            title="<?php echo $r['balance'] < 0 ? 'Debit balance: they owe us' : ''; ?>"><?php echo $money($r['balance']); ?></td>
                        <td class="text-right whitespace-nowrap">
                            <?php if ($r['type'] === 'landlord'): ?>
                            <a href="landlord_statement.php?landlord_id=<?php echo urlencode($r['id']); ?>&view=ledger" class="btn-ghost text-xs">Statement</a>
                            <?php endif; ?>
                            <?php if (in_array($r['type'], ['landlord', 'supplier'], true)): ?>
                            <a href="creditor_reconciliation.php?<?php echo $e(http_build_query(['type' => $r['type'], 'subject' => $r['id'], 'as_at' => $asAt])); ?>" class="btn-primary text-xs">Reconcile statement</a>
                            <?php else: ?>
                            <a href="payroll.php?tab=statutory" class="btn-ghost text-xs">Remittances</a>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
    <?php endforeach; ?>

    <p class="text-xs" style="color:var(--text-muted)">
        Landlord balances are their account with us (rent collected less commission, deductions and remittances); a figure in
        brackets means the landlord owes us. Supplier balances are maintenance costs approved and not yet marked paid.
        Statutory balances are deductions from finalised payrolls not yet recorded as remitted.
    </p>

    <?php if ($recent): ?>
    <div class="glass-card overflow-hidden">
        <div class="p-5" style="border-bottom:1px solid var(--border)">
            <h2 class="text-sm font-black uppercase tracking-widest" style="color:var(--text)">Recent creditor reconciliations</h2>
        </div>
        <div class="overflow-x-auto">
            <table class="data-table">
                <thead><tr><th>Creditor</th><th>As at</th><th class="m">Their balance</th><th class="m">Our balance</th><th class="m">Difference</th><th>Status</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($recent as $r): ?>
                    <tr>
                        <td class="text-sm font-bold"><?php echo $e($r['subject_name']); ?> <span class="text-[11px] font-normal" style="color:var(--text-muted)"><?php echo $e(ucfirst((string)$r['subject_type'])); ?></span></td>
                        <td class="text-sm"><?php echo $e(stmtDate($r['as_at'])); ?></td>
                        <td class="m text-sm"><?php echo $money((float)$r['statement_balance']); ?></td>
                        <td class="m text-sm"><?php echo $money((float)$r['book_balance']); ?></td>
                        <td class="m text-sm"><?php echo $money((float)$r['difference']); ?></td>
                        <td><?php echo $statusBadge($r['status']); ?></td>
                        <td class="text-right"><a href="<?php echo $e(reconciliationUrl($r)); ?>" class="text-xs font-bold" style="color:var(--positive)">Open</a></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>

<?php /* ════════════════════════════════ HISTORY ════════════════════════════════ */ ?>
<?php else: ?>
    <div class="glass-card overflow-hidden">
        <div class="p-5 flex flex-wrap items-center justify-between gap-3" style="border-bottom:1px solid var(--border)">
            <h2 class="text-sm font-black uppercase tracking-widest" style="color:var(--text)">Every reconciliation</h2>
            <div class="flex gap-1 p-1 rounded-xl" style="background:var(--surface-hover)">
                <?php foreach (['' => 'All', 'bank' => 'Bank', 'debtors' => 'Debtors', 'creditor' => 'Creditors'] as $hk => $hl): ?>
                <a href="<?php echo $e($tabUrl('history', $hk !== '' ? ['type' => $hk] : [])); ?>"
                   class="rc-tab px-3 py-1.5 rounded-lg text-[11px] font-black uppercase <?php echo (string)$typeFilter === $hk ? 'on' : ''; ?>"
                   style="<?php echo (string)$typeFilter === $hk ? '' : 'color:var(--text-muted)'; ?>"><?php echo $hl; ?></a>
                <?php endforeach; ?>
            </div>
        </div>
        <?php if (!$history): ?>
        <p class="p-8 text-center text-sm" style="color:var(--text-muted)">No reconciliations yet.</p>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="data-table">
                <thead>
                    <tr><th>Type</th><th>Subject</th><th>As at</th><th class="m">Statement / ledger</th><th class="m">Books</th><th class="m">Difference</th>
                        <th>Status</th><th>Prepared</th><th>Completed</th><th></th></tr>
                </thead>
                <tbody>
                    <?php foreach ($history as $r): ?>
                    <tr>
                        <td class="text-xs font-bold whitespace-nowrap"><?php echo $e(reconciliationTypeLabel($r['rec_type'])); ?></td>
                        <td class="text-sm"><?php echo $e($r['subject_name']); ?></td>
                        <td class="text-sm whitespace-nowrap"><?php echo $e(stmtDate($r['as_at'])); ?></td>
                        <td class="m text-sm"><?php echo $money((float)$r['statement_balance']); ?></td>
                        <td class="m text-sm"><?php echo $money((float)$r['book_balance']); ?></td>
                        <td class="m text-sm"><?php echo $money((float)$r['difference']); ?></td>
                        <td><?php echo $statusBadge($r['status'], (float)$r['difference']); ?></td>
                        <td class="text-xs"><?php echo $e($r['prepared_name'] ?? ''); ?><div style="color:var(--text-muted)"><?php echo $e($r['created_at'] ? date('d/m/Y', strtotime($r['created_at'])) : ''); ?></div></td>
                        <td class="text-xs"><?php echo $e($r['completed_name'] ?? ''); ?><div style="color:var(--text-muted)"><?php echo $e($r['completed_at'] ? date('d/m/Y H:i', strtotime($r['completed_at'])) : ''); ?></div></td>
                        <td class="text-right whitespace-nowrap">
                            <a href="<?php echo $e(reconciliationUrl($r)); ?>" class="text-xs font-bold" style="color:var(--positive)">Open</a>
                            <?php if ($r['status'] === 'Draft' && $canPrepare): ?>
                            <form method="POST" action="actions/reconciliation_actions.php" class="inline" onsubmit="return confirm('Delete this draft?')">
                                <input type="hidden" name="action" value="rec_delete">
                                <input type="hidden" name="rec_id" value="<?php echo $e($r['id']); ?>">
                                <button type="submit" class="text-xs font-bold ml-2" style="color:var(--danger)">Delete</button>
                            </form>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
<?php endif; ?>

</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
