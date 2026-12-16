<?php
/**
 * Bank Reconciliation — Primelink Management System
 *
 * One collection account against its bank statement.
 *   ?account=ID        work on the account's open reconciliation, or start one
 *   ?id=REC            open a reconciliation; a completed one reads as a report
 *   ?id=REC&print=1    the report on its own page, to print or save as PDF
 *
 * Tick every cash-book line that appears on the statement. What is left
 * unticked — deposits the bank has not credited, payments not yet presented —
 * explains the gap between the statement and the cash book. Charges,
 * interest and other items only the bank knows about are added as bank
 * entries. Completion needs a difference of nil.
 */

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'staff']);
require_once __DIR__ . '/includes/permissions.php';
require_once __DIR__ . '/includes/reconciliation.php';
requirePermission($pdo, 'reconciliations', 'view');

ensureReconciliationSchema($pdo);

$rec = null;
if (!empty($_GET['id'])) {
    $rec = reconciliationById($pdo, (string)$_GET['id']);
    if (!$rec || $rec['rec_type'] !== 'bank') {
        header('Location: reconciliations.php?tab=bank&error=' . urlencode('That reconciliation could not be found.'));
        exit();
    }
    $accountId = (string)$rec['subject_id'];
} else {
    $accountId = (string)($_GET['account'] ?? '');
}

$account = getBankAccount($pdo, $accountId);
if (!$account) {
    header('Location: reconciliations.php?tab=bank&error=' . urlencode('Choose an account to reconcile.'));
    exit();
}
if (!$rec) $rec = reconciliationDraft($pdo, 'bank', $accountId);

$company     = statementCompany($pdo);
$cur         = $company['currency'];
$canPrepare  = canDo($pdo, 'reconciliations', 'create');
$canComplete = canDo($pdo, 'reconciliations', 'edit');
$isAdmin     = ($_SESSION['role'] ?? '') === 'admin';
$flash       = (string)($_GET['success'] ?? '');
$flashErr    = (string)($_GET['error'] ?? '');

$lines = bankBookLines($pdo, $accountId);
$last  = reconciliationLast($pdo, 'bank', $accountId);
$e     = 'sdEsc';

// ═════════════════════════════════════════════════════════════════════
//  A COMPLETED RECONCILIATION (or a draft, printed)
// ═════════════════════════════════════════════════════════════════════
$isCompleted = $rec && $rec['status'] === 'Completed';
if ($isCompleted || ($rec && ($_GET['print'] ?? '') === '1')) {
    if ($isCompleted) {
        $outstanding = [];
        foreach (reconciliationItems($pdo, $rec['id'], ['out_in', 'out_out']) as $it) {
            $outstanding[] = [
                'date' => (string)$it['item_date'], 'type' => (string)$it['source_type'], 'doc' => (string)($it['reference'] ?? ''),
                'party' => '', 'description' => (string)$it['description'], 'ref' => '',
                'amount' => (float)$it['amount'], 'dir' => $it['item_kind'] === 'out_in' ? 'in' : 'out',
            ];
        }
        $cleared = array_values(array_filter($lines, fn($l) => $l['rec_id'] === $rec['id']));
    } else {
        $ticks = [];
        foreach (reconciliationItems($pdo, $rec['id'], ['tick']) as $t) $ticks[$t['source_type'] . ':' . $t['source_id']] = true;
        $fig = bankRecFigures($account, $lines, (string)$rec['as_at'], (float)$rec['statement_balance'], $ticks);
        $outstanding = $fig['outstanding'];
        $cleared     = $fig['ticked'];
        // A draft prints as it stands now, not as it was last saved
        $rec['book_balance']     = $fig['book'];
        $rec['adjusted_balance'] = $fig['adjusted'];
        $rec['difference']       = $fig['difference'];
        $rec['summary_json']     = json_encode(['cleared_count' => count($fig['ticked']), 'cleared_in' => $fig['cleared_in'], 'cleared_out' => $fig['cleared_out']]);
    }
    $report = renderBankRecReport($pdo, $rec, $account, $outstanding, $cleared);

    if (($_GET['print'] ?? '') === '1') {
        recPrintPage('Bank reconciliation — ' . $account['name'] . ' — ' . stmtDate($rec['as_at']),
                     $isCompleted ? 'bank_reconciliation.php?id=' . urlencode($rec['id']) : 'bank_reconciliation.php?account=' . urlencode($accountId),
                     $report);
        exit();
    }

    $isLatest  = $last && $last['id'] === $rec['id'];
    $pageTitle = 'Bank Reconciliation';
    include __DIR__ . '/includes/header.php';
    include __DIR__ . '/includes/sidebar.php';
    ?>
<div class="space-y-5 animate-in">
    <div class="flex flex-col md:flex-row justify-between items-start md:items-end gap-4">
        <div>
            <div class="flex items-center gap-3 mb-1">
                <a href="reconciliations.php?tab=bank" class="p-2 bg-slate-100 dark:bg-slate-800 rounded-xl text-slate-500 hover:text-slate-900 transition-all" aria-label="Back">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="m15 18-6-6 6-6"/></svg>
                </a>
                <h1 class="text-3xl font-black text-slate-900 dark:text-white tracking-tight">Bank Reconciliation</h1>
            </div>
            <p class="text-slate-500 font-medium ml-11 text-sm">
                <?php echo $e(bankAccountLabel($account)); ?> &middot; statement of <?php echo $e(stmtDate($rec['as_at'])); ?>
            </p>
        </div>
        <div class="flex flex-wrap gap-2">
            <a href="bank_reconciliation.php?id=<?php echo urlencode($rec['id']); ?>&print=1" class="btn-primary">Print / PDF</a>
            <a href="bank_reconciliation.php?account=<?php echo urlencode($accountId); ?>" class="btn-ghost">Reconcile next statement</a>
            <?php if ($isAdmin && $isLatest): ?>
            <form method="POST" action="actions/reconciliation_actions.php"
                  onsubmit="return confirm('Reopen this reconciliation? Its lines go back to being uncleared, ticked as they were, until it is completed again.')">
                <input type="hidden" name="action" value="bank_reopen">
                <input type="hidden" name="rec_id" value="<?php echo $e($rec['id']); ?>">
                <button type="submit" class="btn-ghost" style="color:var(--danger)">Reopen</button>
            </form>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($flash !== ''): ?><div class="glass-card px-4 py-3 text-sm font-semibold" style="color:var(--positive)"><?php echo $e($flash); ?></div><?php endif; ?>
    <?php if ($flashErr !== ''): ?><div class="glass-card px-4 py-3 text-sm font-semibold" style="color:var(--danger)"><?php echo $e($flashErr); ?></div><?php endif; ?>

    <div class="rr-paper"><?php echo $report; ?></div>
</div>
<?php include __DIR__ . '/includes/footer.php'; ?>
    <?php
    exit();
}

// ═════════════════════════════════════════════════════════════════════
//  WORKING ON A RECONCILIATION
// ═════════════════════════════════════════════════════════════════════
$today   = date('Y-m-d');
$minDate = $last ? stmtNextDay($last['as_at']) : '';

if ($rec) {
    $asAt = (string)$rec['as_at'];
} else {
    // Last month's statement, unless that is already done
    $asAt = recDate($_GET['as_at'] ?? '') ?? date('Y-m-t', strtotime('first day of last month'));
    if ($minDate !== '' && $asAt < $minDate) $asAt = $today;
}
$statementVal = $rec ? number_format((float)$rec['statement_balance'], 2, '.', '') : '';

$ticks = [];
if ($rec) {
    foreach (reconciliationItems($pdo, $rec['id'], ['tick']) as $t) $ticks[$t['source_type'] . ':' . $t['source_id']] = true;
}

$open       = array_values(array_filter($lines, fn($l) => !$l['cleared_on']));
$clearedNet = 0.0;
foreach ($lines as $l) if ($l['cleared_on']) $clearedNet += $l['signed'];
$opening    = (float)$account['opening_balance'];

$otherAccounts = array_values(array_filter(getBankAccounts($pdo), fn($a) => $a['id'] !== $accountId));

$pageTitle = 'Bank Reconciliation';
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/sidebar.php';
?>

<style>
.br-row.is-later { display:none; }
.br-row.is-ticked td { background: color-mix(in srgb, var(--positive, #16a34a) 7%, transparent); }
.br-row td.m { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; }
.br-sum td { padding:7px 12px; border-bottom:1px solid var(--border); font-size:13px; }
.br-sum td.a { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; font-weight:700; }
.br-sum tr.sub td { font-weight:800; border-top:1px solid var(--text-muted); }
.br-diff { border-radius:12px; padding:12px 14px; display:flex; justify-content:space-between; align-items:center; gap:12px; font-weight:800; }
.br-diff.ok  { background:color-mix(in srgb, #16a34a 12%, transparent); color:#15803d; }
.br-diff.bad { background:color-mix(in srgb, #dc2626 10%, transparent); color:#b91c1c; }
.br-chk { width:17px; height:17px; accent-color:#16a34a; cursor:pointer; }
.br-tab.on { background:var(--surface); color:var(--text); box-shadow:var(--shadow-raised); }
</style>

<div class="space-y-5 animate-in">

    <div class="flex flex-col md:flex-row justify-between items-start md:items-end gap-4">
        <div>
            <div class="flex items-center gap-3 mb-1">
                <a href="reconciliations.php?tab=bank" class="p-2 bg-slate-100 dark:bg-slate-800 rounded-xl text-slate-500 hover:text-slate-900 transition-all" aria-label="Back">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="m15 18-6-6 6-6"/></svg>
                </a>
                <h1 class="text-3xl font-black text-slate-900 dark:text-white tracking-tight">Bank Reconciliation</h1>
                <?php if ($rec): ?><span class="badge badge-orange">Draft</span><?php endif; ?>
            </div>
            <p class="text-slate-500 font-medium ml-11 text-sm">
                <?php echo $e(bankAccountLabel($account)); ?> &middot;
                <?php if ($last): ?>
                last reconciled to <?php echo $e(stmtDate($last['as_at'])); ?> (statement <?php echo $e($cur . ' ' . number_format((float)$last['statement_balance'], 2)); ?>)
                <?php else: ?>
                first reconciliation of this account
                <?php endif; ?>
            </p>
        </div>
        <?php if ($rec): ?>
        <div class="flex flex-wrap gap-2">
            <a href="bank_reconciliation.php?id=<?php echo urlencode($rec['id']); ?>&print=1" class="btn-ghost">Print draft</a>
            <?php if ($canPrepare): ?>
            <button type="submit" form="brDelete" class="btn-ghost" style="color:var(--danger)">Delete draft</button>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>

    <?php if ($flash !== ''): ?><div class="glass-card px-4 py-3 text-sm font-semibold" style="color:var(--positive)"><?php echo $e($flash); ?></div><?php endif; ?>
    <?php if ($flashErr !== ''): ?><div class="glass-card px-4 py-3 text-sm font-semibold" style="color:var(--danger)"><?php echo $e($flashErr); ?></div><?php endif; ?>

    <?php if (!$last): ?>
    <div class="glass-card p-4 text-sm" style="color:var(--text-muted)">
        <strong style="color:var(--text)">First reconciliation.</strong>
        The cash book starts from the account's opening balance of <?php echo $e($cur . ' ' . number_format($opening, 2)); ?>.
        Tick every line that has gone through the bank up to the statement date — earlier statements included — and add any
        bank charges or interest the cash book does not have yet.
    </div>
    <?php endif; ?>

    <form method="POST" action="actions/reconciliation_actions.php" id="brForm" class="space-y-5">
        <input type="hidden" name="action" value="bank_save">
        <input type="hidden" name="account_id" value="<?php echo $e($accountId); ?>">
        <input type="hidden" name="entry_id" id="brEntryId" value="">
        <!-- Enter in a field saves the draft, never a row's Delete -->
        <button type="submit" name="do" value="save" tabindex="-1" aria-hidden="true"
                style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden"></button>

        <div class="grid grid-cols-1 xl:grid-cols-5 gap-5">
            <!-- The statement -->
            <div class="glass-card p-5 xl:col-span-3 space-y-4">
                <h2 class="text-sm font-black uppercase tracking-widest" style="color:var(--text)">Bank statement</h2>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div class="space-y-1.5">
                        <label for="brAsAt" class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Statement date</label>
                        <input type="date" name="as_at" id="brAsAt" class="field-input w-full" value="<?php echo $e($asAt); ?>"
                               max="<?php echo $e($today); ?>" <?php echo $minDate !== '' ? 'min="' . $e($minDate) . '"' : ''; ?> <?php echo $canPrepare ? '' : 'disabled'; ?>>
                    </div>
                    <div class="space-y-1.5">
                        <label for="brStatement" class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Closing balance per statement (<?php echo $e($cur); ?>)</label>
                        <input type="text" inputmode="decimal" name="statement_balance" id="brStatement" class="field-input w-full" autocomplete="off"
                               value="<?php echo $e($statementVal); ?>" placeholder="0.00" <?php echo $canPrepare ? '' : 'disabled'; ?>>
                    </div>
                    <div class="space-y-1.5">
                        <label for="brRef" class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Statement reference</label>
                        <input type="text" name="statement_ref" id="brRef" class="field-input w-full" maxlength="80"
                               value="<?php echo $e($rec['statement_ref'] ?? ''); ?>" placeholder="e.g. Statement 11/2026" <?php echo $canPrepare ? '' : 'disabled'; ?>>
                    </div>
                </div>
                <div class="space-y-1.5">
                    <label for="brNotes" class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Notes</label>
                    <textarea name="notes" id="brNotes" rows="2" class="field-input w-full resize-y" placeholder="Anything a reviewer should know"
                              <?php echo $canPrepare ? '' : 'disabled'; ?>><?php echo $e($rec['notes'] ?? ''); ?></textarea>
                </div>
            </div>

            <!-- The proof, live -->
            <div class="glass-card p-5 xl:col-span-2 space-y-3">
                <h2 class="text-sm font-black uppercase tracking-widest" style="color:var(--text)">Reconciliation</h2>
                <table class="w-full br-sum">
                    <tr><td>Balance per bank statement</td><td class="a" id="sStatement">-</td></tr>
                    <tr><td>Add: deposits not yet credited (<span id="nIn">0</span>)</td><td class="a" id="sOutIn">-</td></tr>
                    <tr><td>Less: payments not yet presented (<span id="nOut">0</span>)</td><td class="a" id="sOutOut">-</td></tr>
                    <tr class="sub"><td>Adjusted bank balance</td><td class="a" id="sAdjusted">-</td></tr>
                    <tr><td>Balance per cash book at <span id="sDate"></span></td><td class="a" id="sBook">-</td></tr>
                </table>
                <div class="br-diff bad" id="sDiffBox"><span id="sDiffLabel">Difference</span><span id="sDiff">-</span></div>
                <p class="text-[11px]" style="color:var(--text-muted)">
                    Ticked on this statement: deposits <strong id="sClrIn">-</strong>, payments <strong id="sClrOut">-</strong>.
                    <span id="sLater"></span>
                </p>
            </div>
        </div>

        <!-- The cash book -->
        <div class="glass-card overflow-hidden">
            <div class="p-5 flex flex-col lg:flex-row lg:items-center justify-between gap-3" style="border-bottom:1px solid var(--border)">
                <div class="flex gap-1 p-1 rounded-xl w-fit" style="background:var(--surface-hover)">
                    <?php foreach (['all' => 'All', 'in' => 'Money in', 'out' => 'Money out', 'open' => 'Not ticked'] as $fk => $fl): ?>
                    <button type="button" class="br-tab px-3 py-1.5 rounded-lg text-[11px] font-black uppercase tracking-wide <?php echo $fk === 'all' ? 'on' : ''; ?>"
                            data-filter="<?php echo $fk; ?>" style="color:var(--text-muted)"><?php echo $fl; ?></button>
                    <?php endforeach; ?>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <input type="search" id="brSearch" placeholder="Search name, receipt, reference…" class="field-input" style="width:230px">
                    <?php if ($canPrepare): ?>
                    <button type="button" class="btn-ghost" id="brTickAll">Tick all to statement date</button>
                    <button type="button" class="btn-ghost" id="brUntickAll">Untick all</button>
                    <button type="button" class="btn-primary" onclick="openModal('brEntryModal')">
                        <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 5v14M5 12h14"/></svg>
                        Bank entry
                    </button>
                    <?php endif; ?>
                </div>
            </div>

            <?php if (!$open): ?>
            <div class="text-center py-14 text-sm" style="color:var(--text-muted)">
                Every line in this cash book has been cleared. New receipts, remittances and expenses paid through
                <?php echo $e($account['name']); ?> will appear here.
            </div>
            <?php else: ?>
            <div class="overflow-x-auto">
                <table class="data-table" id="brTable">
                    <thead>
                        <tr>
                            <th style="width:42px"><?php if ($canPrepare): ?><input type="checkbox" class="br-chk" id="brChkAll" aria-label="Tick every visible line"><?php endif; ?></th>
                            <th>Date</th>
                            <th>Type</th>
                            <th>Document</th>
                            <th>Details</th>
                            <th>Reference</th>
                            <th class="text-right">Money in</th>
                            <th class="text-right">Money out</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($open as $l):
                            $search = mb_strtolower($l['party'] . ' ' . $l['description'] . ' ' . $l['doc'] . ' ' . $l['ref'] . ' ' . number_format($l['amount'], 2));
                        ?>
                        <tr class="br-row" data-key="<?php echo $e($l['key']); ?>" data-date="<?php echo $e($l['date']); ?>"
                            data-dir="<?php echo $l['dir']; ?>" data-amount="<?php echo $e(number_format($l['amount'], 2, '.', '')); ?>"
                            data-search="<?php echo $e($search); ?>">
                            <td>
                                <input type="checkbox" class="br-chk br-tick" name="tick[]" value="<?php echo $e($l['key']); ?>"
                                       aria-label="On the statement" <?php echo isset($ticks[$l['key']]) ? 'checked' : ''; ?> <?php echo $canPrepare ? '' : 'disabled'; ?>>
                            </td>
                            <td class="whitespace-nowrap text-sm font-bold" style="color:var(--text)"><?php echo $e(stmtDate($l['date'])); ?></td>
                            <td class="text-xs whitespace-nowrap" style="color:var(--text-muted)"><?php echo $e(BANK_LINE_TYPES[$l['type']] ?? $l['type']); ?></td>
                            <td class="text-xs font-mono whitespace-nowrap"><?php echo $e($l['doc']); ?></td>
                            <td class="text-sm">
                                <div class="font-semibold" style="color:var(--text)"><?php echo $e($l['party'] !== '' ? $l['party'] : $l['description']); ?></div>
                                <?php if ($l['party'] !== '' && $l['description'] !== ''): ?>
                                <div class="text-xs" style="color:var(--text-muted)"><?php echo $e($l['description']); ?></div>
                                <?php endif; ?>
                            </td>
                            <td class="text-xs" style="color:var(--text-muted)"><?php echo $e($l['ref']); ?></td>
                            <td class="m text-sm font-bold" style="color:var(--positive)"><?php echo $l['dir'] === 'in' ? $e(number_format($l['amount'], 2)) : ''; ?></td>
                            <td class="m text-sm font-bold" style="color:var(--danger)"><?php echo $l['dir'] === 'out' ? $e(number_format($l['amount'], 2)) : ''; ?></td>
                            <td class="text-right">
                                <?php if ($l['deletable'] && $canPrepare): ?>
                                <button type="submit" name="do" value="delete_entry" class="text-xs font-bold" style="color:var(--danger)"
                                        onclick="if (!confirm('Delete this bank entry?')) return false; document.getElementById('brEntryId').value = <?php echo $e(json_encode($l['id'])); ?>;"
                                        title="Delete this bank entry">Delete</button>
                                <?php endif; ?>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php endif; ?>
        </div>

        <?php if ($canPrepare): ?>
        <div class="flex flex-wrap items-center justify-end gap-3">
            <span class="text-xs" style="color:var(--text-muted)" id="brCompleteHint"></span>
            <button type="submit" name="do" value="save" class="btn-ghost">Save draft</button>
            <?php if ($canComplete): ?>
            <button type="submit" name="do" value="complete" class="btn-green" id="brComplete"
                    onclick="return confirm('Complete this reconciliation? Ticked lines will be cleared and the statement locked.')">
                Complete reconciliation
            </button>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <?php if ($canPrepare): ?>
        <!-- Bank entry: charges, interest, transfers and anything else only the bank statement shows -->
        <div class="modal-overlay" id="brEntryModal" style="display:none;" onclick="if(event.target===this)closeModal('brEntryModal')">
            <div class="modal-card max-w-lg" onclick="event.stopPropagation()">
                <h2 class="text-xl font-black mb-1">Bank entry</h2>
                <p class="text-sm mb-5" style="color:var(--text-muted)">
                    For what the statement shows and the cash book does not: bank charges, interest, transfers between accounts,
                    salaries or statutory payments made from this account. The entry is added to the cash book and ticked.
                </p>
                <div class="space-y-4">
                    <div class="flex gap-2">
                        <label class="flex-1 flex items-center gap-2 p-3 rounded-xl cursor-pointer" style="border:1px solid var(--border)">
                            <input type="radio" name="entry_dir" value="out" checked> <span class="text-sm font-bold">Money out</span>
                        </label>
                        <label class="flex-1 flex items-center gap-2 p-3 rounded-xl cursor-pointer" style="border:1px solid var(--border)">
                            <input type="radio" name="entry_dir" value="in"> <span class="text-sm font-bold">Money in</span>
                        </label>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div class="space-y-1.5">
                            <label for="brEntryCat" class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Category</label>
                            <select name="entry_category" id="brEntryCat" class="field-input w-full"></select>
                        </div>
                        <div class="space-y-1.5">
                            <label for="brEntryDate" class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Date</label>
                            <input type="date" name="entry_date" id="brEntryDate" class="field-input w-full" value="<?php echo $e($asAt); ?>"
                                   max="<?php echo $e($today); ?>" <?php echo $minDate !== '' ? 'min="' . $e($minDate) . '"' : ''; ?>>
                        </div>
                    </div>
                    <div class="space-y-1.5" id="brCounterWrap" style="display:none">
                        <label for="brEntryCounter" class="text-[10px] font-black text-slate-400 uppercase tracking-widest" id="brCounterLabel">Other account</label>
                        <select name="entry_counter" id="brEntryCounter" class="field-input w-full">
                            <option value="">— Choose —</option>
                            <?php foreach ($otherAccounts as $oa): ?>
                            <option value="<?php echo $e($oa['id']); ?>"><?php echo $e(bankAccountLabel($oa)); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="grid grid-cols-2 gap-3">
                        <div class="space-y-1.5">
                            <label for="brEntryAmount" class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Amount (<?php echo $e($cur); ?>)</label>
                            <input type="text" inputmode="decimal" name="entry_amount" id="brEntryAmount" class="field-input w-full" placeholder="0.00" autocomplete="off">
                        </div>
                        <div class="space-y-1.5">
                            <label for="brEntryRef" class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Reference</label>
                            <input type="text" name="entry_reference" id="brEntryRef" class="field-input w-full" maxlength="80" placeholder="As on the statement">
                        </div>
                    </div>
                    <div class="space-y-1.5">
                        <label for="brEntryDesc" class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Description</label>
                        <input type="text" name="entry_description" id="brEntryDesc" class="field-input w-full" maxlength="255" placeholder="e.g. Ledger fees November">
                    </div>
                    <div class="flex justify-end gap-2 pt-2">
                        <button type="button" class="btn-ghost" onclick="closeModal('brEntryModal')">Cancel</button>
                        <button type="submit" name="do" value="add_entry" class="btn-green" id="brEntrySubmit">Add entry</button>
                    </div>
                </div>
            </div>
        </div>
        <?php endif; ?>
    </form>

    <?php if ($rec && $canPrepare): ?>
    <form method="POST" action="actions/reconciliation_actions.php" id="brDelete"
          onsubmit="return confirm('Delete this draft? Ticks are lost; bank entries you added stay in the cash book.')">
        <input type="hidden" name="action" value="rec_delete">
        <input type="hidden" name="rec_id" value="<?php echo $e($rec['id']); ?>">
    </form>
    <?php endif; ?>
</div>

<script>
(function () {
    var OPENING  = <?php echo json_encode(round($opening + $clearedNet, 2)); ?>;   // opening balance plus everything cleared before
    var TODAY    = <?php echo json_encode($today); ?>;
    var MIN_DATE = <?php echo json_encode($minDate); ?>;
    var CAN_EDIT = <?php echo json_encode($canPrepare); ?>;
    var CATS     = <?php echo json_encode(BANK_ENTRY_CATEGORIES); ?>;

    var form   = document.getElementById('brForm');
    var asAtEl = document.getElementById('brAsAt');
    var stEl   = document.getElementById('brStatement');
    var rows   = Array.prototype.slice.call(document.querySelectorAll('.br-row'));
    var filter = 'all';

    function num(v) {
        v = String(v == null ? '' : v).replace(/[,\s]/g, '');
        if (v === '' || isNaN(v)) return null;
        return Math.round(parseFloat(v) * 100) / 100;
    }
    function money(n) {
        n = Math.round(n * 100) / 100;
        if (Math.abs(n) < 0.005) return '-';
        var s = Math.abs(n).toLocaleString('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        return n < 0 ? '(' + s + ')' : s;
    }
    function dmy(d) { return d ? d.split('-').reverse().join('/') : ''; }
    function set(id, v) { var el = document.getElementById(id); if (el) el.textContent = v; }

    function recalc() {
        var asAt = asAtEl.value || TODAY;
        var stmt = num(stEl.value);
        var book = OPENING, outIn = 0, outOut = 0, nIn = 0, nOut = 0, clrIn = 0, clrOut = 0, later = 0;

        rows.forEach(function (r) {
            var cb  = r.querySelector('.br-tick');
            var amt = parseFloat(r.dataset.amount) || 0;
            var dir = r.dataset.dir;
            if (r.dataset.date > asAt) {
                r.classList.add('is-later');
                if (cb) cb.disabled = true;
                later++;
                return;
            }
            r.classList.remove('is-later');
            if (cb) cb.disabled = !CAN_EDIT;
            book += dir === 'in' ? amt : -amt;
            var ticked = cb && cb.checked;
            r.classList.toggle('is-ticked', !!ticked);
            if (ticked) { if (dir === 'in') clrIn += amt; else clrOut += amt; }
            else if (dir === 'in') { outIn += amt; nIn++; }
            else { outOut += amt; nOut++; }
        });

        var adjusted = (stmt || 0) + outIn - outOut;
        var diff = Math.round((adjusted - book) * 100) / 100;

        set('sStatement', stmt === null ? '—' : money(stmt));
        set('sOutIn', money(outIn));
        set('sOutOut', money(-outOut));
        set('nIn', nIn);
        set('nOut', nOut);
        set('sAdjusted', money(adjusted));
        set('sBook', money(book));
        set('sDate', dmy(asAt));
        set('sClrIn', money(clrIn));
        set('sClrOut', money(clrOut));
        set('sLater', later ? later + ' later line' + (later === 1 ? '' : 's') + ' (after the statement date) hidden.' : '');

        var ok = stmt !== null && Math.abs(diff) < 0.005;
        var box = document.getElementById('sDiffBox');
        box.className = 'br-diff ' + (ok ? 'ok' : 'bad');
        set('sDiffLabel', stmt === null ? 'Enter the statement balance' : (ok ? 'Balanced — difference nil' : 'Unexplained difference'));
        set('sDiff', stmt === null ? '' : money(diff));

        var hint = '', canDone = ok;
        if (asAt > TODAY) { canDone = false; hint = 'The statement date cannot be in the future.'; }
        else if (MIN_DATE && asAt < MIN_DATE) { canDone = false; hint = 'The statement date must be after ' + dmy(MIN_DATE) + ', the last reconciled statement.'; }
        else if (!ok && stmt !== null) hint = 'Complete becomes available once the difference is nil.';
        var btn = document.getElementById('brComplete');
        if (btn) btn.disabled = !canDone;
        set('brCompleteHint', hint);
        applyFilter();
    }

    function applyFilter() {
        var q = (document.getElementById('brSearch').value || '').toLowerCase().trim();
        rows.forEach(function (r) {
            var cb = r.querySelector('.br-tick');
            var show = filter === 'all' || (filter === 'in' && r.dataset.dir === 'in') || (filter === 'out' && r.dataset.dir === 'out')
                    || (filter === 'open' && !(cb && cb.checked));
            if (show && q) show = r.dataset.search.indexOf(q) !== -1;
            r.style.display = show ? '' : 'none';
        });
    }

    document.querySelectorAll('.br-tab').forEach(function (b) {
        b.addEventListener('click', function () {
            filter = b.dataset.filter;
            document.querySelectorAll('.br-tab').forEach(function (x) { x.classList.toggle('on', x === b); });
            applyFilter();
        });
    });
    document.getElementById('brSearch').addEventListener('input', applyFilter);
    asAtEl.addEventListener('change', recalc);
    stEl.addEventListener('input', recalc);
    rows.forEach(function (r) { var cb = r.querySelector('.br-tick'); if (cb) cb.addEventListener('change', recalc); });

    function tickVisible(on) {
        rows.forEach(function (r) {
            var cb = r.querySelector('.br-tick');
            if (cb && !cb.disabled && r.style.display !== 'none' && !r.classList.contains('is-later')) cb.checked = on;
        });
        recalc();
    }
    var all = document.getElementById('brChkAll');
    if (all) all.addEventListener('change', function () { tickVisible(all.checked); });
    var ta = document.getElementById('brTickAll');
    if (ta) ta.addEventListener('click', function () {
        rows.forEach(function (r) { var cb = r.querySelector('.br-tick'); if (cb && !cb.disabled) cb.checked = true; });
        recalc();
    });
    var ua = document.getElementById('brUntickAll');
    if (ua) ua.addEventListener('click', function () {
        rows.forEach(function (r) { var cb = r.querySelector('.br-tick'); if (cb && !cb.disabled) cb.checked = false; });
        if (all) all.checked = false;
        recalc();
    });

    // ── The bank entry form ──────────────────────────────────────────
    var catEl = document.getElementById('brEntryCat');
    function fillCats() {
        if (!catEl) return;
        var dir = (form.querySelector('input[name="entry_dir"]:checked') || {}).value || 'out';
        catEl.innerHTML = '';
        CATS[dir].forEach(function (c) { var o = document.createElement('option'); o.value = c; o.textContent = c; catEl.appendChild(o); });
        toggleCounter();
    }
    function toggleCounter() {
        var transfer = catEl && /^Transfer/.test(catEl.value);
        var dir = (form.querySelector('input[name="entry_dir"]:checked') || {}).value || 'out';
        document.getElementById('brCounterWrap').style.display = transfer ? '' : 'none';
        set('brCounterLabel', dir === 'out' ? 'Transferred to' : 'Transferred from');
    }
    if (catEl) {
        form.querySelectorAll('input[name="entry_dir"]').forEach(function (r) { r.addEventListener('change', fillCats); });
        catEl.addEventListener('change', toggleCounter);
        fillCats();
        document.getElementById('brEntrySubmit').addEventListener('click', function (ev) {
            var amt = num(document.getElementById('brEntryAmount').value);
            if (amt === null || amt <= 0) { ev.preventDefault(); alert('Enter the amount of the bank entry.'); return; }
            if (/^Transfer/.test(catEl.value) && !document.getElementById('brEntryCounter').value) {
                ev.preventDefault(); alert('Choose the other account for the transfer.');
            }
        });
    }

    // Unsaved ticks are easy to lose: warn before leaving
    var dirty = false;
    form.addEventListener('change', function () { dirty = true; });
    form.addEventListener('submit', function () { dirty = false; });
    window.addEventListener('beforeunload', function (ev) { if (dirty) { ev.preventDefault(); ev.returnValue = ''; } });

    recalc();
})();
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
