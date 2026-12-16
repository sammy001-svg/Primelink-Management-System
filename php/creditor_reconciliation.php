<?php
/**
 * Creditor Statement Reconciliation — Primelink Management System
 *
 * A landlord's or supplier's own statement of what we owe them, reconciled
 * to our books. Starting from their balance, each reconciling item (a
 * payment of ours not yet on their statement, an invoice of theirs not yet
 * in our books, an error…) moves it towards ours; the reconciliation is
 * complete when nothing is left unexplained.
 *
 *   ?type=landlord|supplier&subject=ID   reconcile a creditor (opens their draft if one is open)
 *   ?id=REC                              open a reconciliation; a completed one reads as a report
 *   ?id=REC&print=1                      the report on its own page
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
    if (!$rec || $rec['rec_type'] !== 'creditor') {
        header('Location: reconciliations.php?tab=creditors&error=' . urlencode('That reconciliation could not be found.'));
        exit();
    }
    $type = $rec['subject_type'] === 'supplier' ? 'supplier' : 'landlord';
    $sid  = (string)$rec['subject_id'];
} else {
    $type = ($_GET['type'] ?? '') === 'supplier' ? 'supplier' : 'landlord';
    $sid  = trim((string)($_GET['subject'] ?? ''));
    $rec  = $sid !== '' ? reconciliationDraft($pdo, 'creditor', $sid) : null;
}

$today = date('Y-m-d');
$asAt  = $rec ? (string)$rec['as_at'] : (recDate($_GET['as_at'] ?? '') ?? $today);
if ($asAt > $today) $asAt = $today;

$ours = $sid !== '' ? creditorAccount($pdo, $type, $sid, $asAt) : ['ok' => false];
if (!$ours['ok']) {
    header('Location: reconciliations.php?tab=creditors&error=' . urlencode('That creditor could not be found.'));
    exit();
}

$company     = statementCompany($pdo);
$cur         = $company['currency'];
$canPrepare  = canDo($pdo, 'reconciliations', 'create');
$canComplete = canDo($pdo, 'reconciliations', 'edit');
$isAdmin     = ($_SESSION['role'] ?? '') === 'admin';
$flash       = (string)($_GET['success'] ?? '');
$flashErr    = (string)($_GET['error'] ?? '');
$items       = $rec ? reconciliationItems($pdo, $rec['id']) : [];
$e           = 'sdEsc';
$kindLabel   = $type === 'landlord' ? 'Landlord' : 'Supplier';
$history     = reconciliationHistory($pdo, 'creditor', $sid, 12);

// ── Completed, or printed ─────────────────────────────────────────────
$isCompleted = $rec && $rec['status'] === 'Completed';
if ($rec && ($isCompleted || ($_GET['print'] ?? '') === '1')) {
    $report = renderCreditorRecReport($pdo, $rec, $items);
    if (($_GET['print'] ?? '') === '1') {
        recPrintPage('Creditor reconciliation — ' . $rec['subject_name'] . ' — ' . stmtDate($rec['as_at']),
                     'creditor_reconciliation.php?id=' . urlencode($rec['id']), $report);
        exit();
    }
}

$pageTitle = 'Creditor Reconciliation';
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/sidebar.php';
?>

<style>
.cr-sum td { padding:7px 12px; border-bottom:1px solid var(--border); font-size:13px; }
.cr-sum td.a { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; font-weight:700; }
.cr-sum tr.sub td { font-weight:800; border-top:1px solid var(--text-muted); }
.cr-diff { border-radius:12px; padding:12px 14px; display:flex; justify-content:space-between; align-items:center; gap:12px; font-weight:800; }
.cr-diff.ok  { background:color-mix(in srgb, #16a34a 12%, transparent); color:#15803d; }
.cr-diff.bad { background:color-mix(in srgb, #dc2626 10%, transparent); color:#b91c1c; }
.cr-items td { padding:6px 6px; vertical-align:top; }
.cr-items th { font-size:10px; text-transform:uppercase; letter-spacing:.06em; color:var(--text-muted); text-align:left; padding:6px; }
td.m { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; }
</style>

<div class="space-y-5 animate-in">

    <div class="flex flex-col md:flex-row justify-between items-start md:items-end gap-4">
        <div>
            <div class="flex items-center gap-3 mb-1">
                <a href="reconciliations.php?tab=creditors" class="p-2 bg-slate-100 dark:bg-slate-800 rounded-xl text-slate-500 hover:text-slate-900 transition-all" aria-label="Back">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="m15 18-6-6 6-6"/></svg>
                </a>
                <h1 class="text-3xl font-black text-slate-900 dark:text-white tracking-tight">Creditor Reconciliation</h1>
                <?php if ($rec && !$isCompleted): ?><span class="badge badge-orange">Draft</span><?php endif; ?>
                <?php if ($isCompleted): ?><span class="badge badge-green">Completed</span><?php endif; ?>
            </div>
            <p class="text-slate-500 font-medium ml-11 text-sm">
                <?php echo $e($kindLabel . ' · ' . $ours['name']); ?> &middot; <?php echo $e($ours['detail']); ?>
            </p>
        </div>
        <div class="flex flex-wrap gap-2">
            <?php if ($rec): ?>
            <a href="creditor_reconciliation.php?id=<?php echo urlencode($rec['id']); ?>&print=1" class="<?php echo $isCompleted ? 'btn-primary' : 'btn-ghost'; ?>">
                <?php echo $isCompleted ? 'Print / PDF' : 'Print draft'; ?>
            </a>
            <?php endif; ?>
            <?php if ($type === 'landlord'): ?>
            <a href="landlord_statement.php?landlord_id=<?php echo urlencode($sid); ?>&view=ledger" class="btn-ghost">Landlord statement</a>
            <?php endif; ?>
            <?php if ($isCompleted): ?>
            <a href="creditor_reconciliation.php?<?php echo $e(http_build_query(['type' => $type, 'subject' => $sid])); ?>" class="btn-ghost">New reconciliation</a>
            <?php if ($isAdmin): ?>
            <form method="POST" action="actions/reconciliation_actions.php" onsubmit="return confirm('Reopen this reconciliation as a draft?')">
                <input type="hidden" name="action" value="creditor_reopen">
                <input type="hidden" name="rec_id" value="<?php echo $e($rec['id']); ?>">
                <button type="submit" class="btn-ghost" style="color:var(--danger)">Reopen</button>
            </form>
            <?php endif; ?>
            <?php elseif ($rec && $canPrepare): ?>
            <button type="submit" form="crDelete" class="btn-ghost" style="color:var(--danger)">Delete draft</button>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($flash !== ''): ?><div class="glass-card px-4 py-3 text-sm font-semibold" style="color:var(--positive)"><?php echo $e($flash); ?></div><?php endif; ?>
    <?php if ($flashErr !== ''): ?><div class="glass-card px-4 py-3 text-sm font-semibold" style="color:var(--danger)"><?php echo $e($flashErr); ?></div><?php endif; ?>

    <?php if ($isCompleted): ?>
    <div class="rr-paper"><?php echo $report; ?></div>

    <?php else: ?>
    <form method="POST" action="actions/reconciliation_actions.php" id="crForm" class="space-y-5">
        <input type="hidden" name="action" value="creditor_save">
        <input type="hidden" name="subject_type" value="<?php echo $e($type); ?>">
        <input type="hidden" name="subject_id" value="<?php echo $e($sid); ?>">
        <input type="hidden" name="rec_id" value="<?php echo $e($rec['id'] ?? ''); ?>">
        <button type="submit" name="do" value="save" tabindex="-1" aria-hidden="true"
                style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden"></button>

        <div class="grid grid-cols-1 xl:grid-cols-5 gap-5">
            <div class="glass-card p-5 xl:col-span-3 space-y-4">
                <h2 class="text-sm font-black uppercase tracking-widest" style="color:var(--text)">Their statement</h2>
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                    <div class="space-y-1.5">
                        <label for="crAsAt" class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Statement date</label>
                        <input type="date" name="as_at" id="crAsAt" class="field-input w-full" value="<?php echo $e($asAt); ?>" max="<?php echo $e($today); ?>"
                               <?php echo $canPrepare ? '' : 'disabled'; ?>>
                    </div>
                    <div class="space-y-1.5">
                        <label for="crTheirs" class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Balance they show (<?php echo $e($cur); ?>)</label>
                        <input type="text" inputmode="decimal" name="statement_balance" id="crTheirs" class="field-input w-full" autocomplete="off" placeholder="0.00"
                               value="<?php echo $rec ? $e(number_format((float)$rec['statement_balance'], 2, '.', '')) : ''; ?>" <?php echo $canPrepare ? '' : 'disabled'; ?>>
                    </div>
                    <div class="space-y-1.5">
                        <label for="crRef" class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Their reference</label>
                        <input type="text" name="statement_ref" id="crRef" class="field-input w-full" maxlength="80" placeholder="Statement / letter ref."
                               value="<?php echo $e($rec['statement_ref'] ?? ''); ?>" <?php echo $canPrepare ? '' : 'disabled'; ?>>
                    </div>
                </div>
                <p class="text-[11px]" style="color:var(--text-muted)">
                    Our balance is worked out as at the statement date. Change the date and it is saved and recalculated.
                    Amounts are what we owe them; a balance they show in our favour is entered as a negative figure.
                </p>

                <div>
                    <div class="flex items-center justify-between mb-2">
                        <h3 class="text-xs font-black uppercase tracking-widest" style="color:var(--text)">Reconciling items</h3>
                        <?php if ($canPrepare): ?><button type="button" class="btn-ghost" id="crAdd">+ Add item</button><?php endif; ?>
                    </div>
                    <div class="overflow-x-auto">
                        <table class="w-full cr-items">
                            <thead><tr><th style="min-width:210px">Item</th><th>Date</th><th style="min-width:160px">Description</th><th>Reference</th><th class="m">Amount</th><th></th></tr></thead>
                            <tbody id="crItems"></tbody>
                        </table>
                    </div>
                    <p class="text-[11px] mt-2" style="color:var(--text-muted)" id="crNoItems">
                        No reconciling items. If their balance and ours differ, add what explains it — for example a remittance
                        we made that is not yet on their statement.
                    </p>
                </div>

                <div class="space-y-1.5">
                    <label for="crNotes" class="text-[10px] font-black text-slate-400 uppercase tracking-widest">Notes</label>
                    <textarea name="notes" id="crNotes" rows="2" class="field-input w-full resize-y" <?php echo $canPrepare ? '' : 'disabled'; ?>
                              placeholder="Agreed with the creditor on…, follow-up needed on…"><?php echo $e($rec['notes'] ?? ''); ?></textarea>
                </div>
            </div>

            <div class="glass-card p-5 xl:col-span-2 space-y-3">
                <h2 class="text-sm font-black uppercase tracking-widest" style="color:var(--text)">Reconciliation</h2>
                <table class="w-full cr-sum">
                    <tr><td>Balance per their statement</td><td class="a" id="cTheirs">-</td></tr>
                    <tr><td>Reconciling items (<span id="cN">0</span>)</td><td class="a" id="cItems">-</td></tr>
                    <tr class="sub"><td>Adjusted balance per their statement</td><td class="a" id="cAdjusted">-</td></tr>
                    <tr><td>Balance per our books at <?php echo $e(stmtDate($asAt)); ?></td><td class="a"><?php echo $e(recMoney($ours['balance'])); ?></td></tr>
                </table>
                <div class="cr-diff bad" id="cDiffBox"><span id="cDiffLabel">Difference</span><span id="cDiff">-</span></div>
                <?php if ($canPrepare): ?>
                <div class="flex flex-wrap justify-end gap-2 pt-1">
                    <button type="submit" name="do" value="save" class="btn-ghost">Save draft</button>
                    <?php if ($canComplete): ?>
                    <button type="submit" name="do" value="complete" class="btn-green" id="crComplete"
                            onclick="return confirm('Complete this reconciliation?')">Complete</button>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </form>

    <?php if ($rec && $canPrepare): ?>
    <form method="POST" action="actions/reconciliation_actions.php" id="crDelete" onsubmit="return confirm('Delete this draft?')">
        <input type="hidden" name="action" value="rec_delete">
        <input type="hidden" name="rec_id" value="<?php echo $e($rec['id']); ?>">
    </form>
    <?php endif; ?>

    <!-- Our side of the account -->
    <div class="glass-card overflow-hidden">
        <div class="p-5 flex items-center justify-between" style="border-bottom:1px solid var(--border)">
            <h2 class="text-sm font-black uppercase tracking-widest" style="color:var(--text)">Our books — <?php echo $e($ours['name']); ?></h2>
            <span class="text-sm font-black" style="color:var(--text)"><?php echo $e($cur . ' ' . recMoney($ours['balance'])); ?></span>
        </div>
        <?php if (!$ours['rows']): ?>
        <p class="p-6 text-sm" style="color:var(--text-muted)">Nothing on this account up to <?php echo $e(stmtDate($asAt)); ?>.</p>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="data-table">
                <thead><tr><th>Date</th><th>Document</th><th>Details</th><th class="text-right">Amount</th><th class="text-right">Balance</th></tr></thead>
                <tbody>
                    <?php foreach ($ours['rows'] as $r): ?>
                    <tr>
                        <td class="whitespace-nowrap text-sm"><?php echo $e(stmtDate($r['date'])); ?></td>
                        <td class="text-xs font-mono"><?php echo $e($r['doc']); ?></td>
                        <td class="text-sm"><?php echo $e($r['narration']); ?></td>
                        <td class="m text-sm"><?php echo $r['amount'] === null ? '' : $e(recMoney((float)$r['amount'])); ?></td>
                        <td class="m text-sm font-bold"><?php echo $e(recMoney((float)$r['balance'])); ?></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($history): ?>
    <div class="glass-card overflow-hidden">
        <div class="p-5" style="border-bottom:1px solid var(--border)">
            <h2 class="text-sm font-black uppercase tracking-widest" style="color:var(--text)">Earlier reconciliations with <?php echo $e($ours['name']); ?></h2>
        </div>
        <div class="overflow-x-auto">
            <table class="data-table">
                <thead><tr><th>As at</th><th class="text-right">Their balance</th><th class="text-right">Our balance</th><th class="text-right">Difference</th><th>Status</th><th>Prepared by</th><th></th></tr></thead>
                <tbody>
                    <?php foreach ($history as $h): ?>
                    <tr>
                        <td class="text-sm font-bold"><?php echo $e(stmtDate($h['as_at'])); ?></td>
                        <td class="m text-sm"><?php echo $e(recMoney((float)$h['statement_balance'])); ?></td>
                        <td class="m text-sm"><?php echo $e(recMoney((float)$h['book_balance'])); ?></td>
                        <td class="m text-sm"><?php echo $e(recMoney((float)$h['difference'])); ?></td>
                        <td><span class="badge <?php echo $h['status'] === 'Completed' ? 'badge-green' : 'badge-orange'; ?>"><?php echo $e($h['status']); ?></span></td>
                        <td class="text-sm"><?php echo $e($h['prepared_name'] ?? ''); ?></td>
                        <td class="text-right"><a href="<?php echo $e(reconciliationUrl($h)); ?>" class="text-xs font-bold" style="color:var(--positive)">Open</a></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php endif; ?>
</div>

<?php if (!$isCompleted): ?>
<script>
(function () {
    var OURS     = <?php echo json_encode(round($ours['balance'], 2)); ?>;
    var KINDS    = <?php echo json_encode(CREDITOR_ITEM_KINDS); ?>;
    var ITEMS    = <?php echo json_encode(array_map(fn($i) => [
                        'kind' => $i['item_kind'], 'date' => (string)($i['item_date'] ?? ''), 'desc' => $i['description'],
                        'ref' => (string)($i['reference'] ?? ''), 'amount' => (float)$i['amount']], $items)); ?>;
    var CAN_EDIT = <?php echo json_encode($canPrepare); ?>;
    var form     = document.getElementById('crForm');
    var body     = document.getElementById('crItems');
    var theirsEl = document.getElementById('crTheirs');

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
    function set(id, v) { var el = document.getElementById(id); if (el) el.textContent = v; }
    function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }

    function signed(kind, amount) {
        var sign = (KINDS[kind] || [null, 0])[1];
        if (amount === null) return 0;
        return sign === 0 ? amount : sign * Math.abs(amount);
    }

    function addRow(it) {
        it = it || { kind: 'payment_transit', date: '', desc: '', ref: '', amount: '' };
        var tr = document.createElement('tr');
        var opts = Object.keys(KINDS).map(function (k) {
            return '<option value="' + k + '"' + (k === it.kind ? ' selected' : '') + '>' + esc(KINDS[k][0]) + '</option>';
        }).join('');
        // Fixed-direction items are shown as positive figures; signed ones as entered
        var amt = it.amount === '' ? '' : ((KINDS[it.kind] || [0, 0])[1] === 0 ? it.amount : Math.abs(it.amount));
        var dis = CAN_EDIT ? '' : ' disabled';
        tr.innerHTML =
            '<td><select name="item_kind[]" class="field-input w-full"' + dis + '>' + opts + '</select></td>' +
            '<td><input type="date" name="item_date[]" class="field-input" value="' + esc(it.date) + '"' + dis + '></td>' +
            '<td><input type="text" name="item_desc[]" class="field-input w-full" maxlength="255" value="' + esc(it.desc) + '"' + dis + '></td>' +
            '<td><input type="text" name="item_ref[]" class="field-input" style="width:120px" maxlength="80" value="' + esc(it.ref) + '"' + dis + '></td>' +
            '<td><input type="text" inputmode="decimal" name="item_amount[]" class="field-input text-right" style="width:120px" value="' + esc(amt) + '"' + dis + '></td>' +
            '<td>' + (CAN_EDIT ? '<button type="button" class="text-xs font-bold cr-del" style="color:var(--danger)" aria-label="Remove item">Remove</button>' : '') + '</td>';
        body.appendChild(tr);
        tr.querySelectorAll('input, select').forEach(function (el) { el.addEventListener('input', recalc); el.addEventListener('change', recalc); });
        var del = tr.querySelector('.cr-del');
        if (del) del.addEventListener('click', function () { tr.remove(); recalc(); });
        recalc();
    }

    function recalc() {
        var theirs = num(theirsEl.value), total = 0, n = 0;
        body.querySelectorAll('tr').forEach(function (tr) {
            var kind = tr.querySelector('select').value;
            var a = num(tr.querySelector('input[name="item_amount[]"]').value);
            if (a !== null && Math.abs(a) >= 0.005) { total += signed(kind, a); n++; }
        });
        var adjusted = (theirs || 0) + total;
        var diff = Math.round((adjusted - OURS) * 100) / 100;
        set('cTheirs', theirs === null ? '—' : money(theirs));
        set('cItems', money(total));
        set('cN', n);
        set('cAdjusted', money(adjusted));
        var ok = theirs !== null && Math.abs(diff) < 0.005;
        document.getElementById('cDiffBox').className = 'cr-diff ' + (ok ? 'ok' : 'bad');
        set('cDiffLabel', theirs === null ? 'Enter their balance' : (ok ? 'Agreed — difference nil' : 'Unexplained difference'));
        set('cDiff', theirs === null ? '' : money(diff));
        var btn = document.getElementById('crComplete');
        if (btn) btn.disabled = !ok;
        document.getElementById('crNoItems').style.display = body.children.length ? 'none' : '';
    }

    ITEMS.forEach(addRow);
    var add = document.getElementById('crAdd');
    if (add) add.addEventListener('click', function () { addRow(); });
    theirsEl.addEventListener('input', recalc);

    // A new date changes our balance: save and recalculate
    var asAt = document.getElementById('crAsAt');
    asAt.addEventListener('change', function () {
        if (!asAt.value) return;
        var b = document.createElement('input');
        b.type = 'hidden'; b.name = 'do'; b.value = 'save';
        form.appendChild(b);
        form.submit();
    });
    recalc();
})();
</script>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
