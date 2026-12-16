<?php
/**
 * Performance review — Primelink Management System
 *
 * Score each KPI from 1 to 5; weights decide how much each counts. The
 * weighted result is a score out of 100 and a rating, Unsatisfactory to
 * Outstanding. Draft → Submitted (shared with the employee) → Acknowledged.
 */

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'staff']);
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/payroll_extras.php';
ensurePayrollExtras($pdo);

$id = trim((string)($_GET['id'] ?? ''));
$st = $pdo->prepare("SELECT a.*, e.full_name, e.staff_no, e.role AS role_title, e.department, e.hire_date
                     FROM staff_appraisals a JOIN employees e ON e.id = a.employee_id WHERE a.id = ?");
$st->execute([$id]);
$a = $st->fetch();
if (!$a) { header('Location: payroll.php?tab=performance&error=' . urlencode('Review not found.')); exit(); }

$k = $pdo->prepare("SELECT * FROM staff_appraisal_kpis WHERE appraisal_id = ? ORDER BY sort_order, kpi");
$k->execute([$id]);
$kpis = $k->fetchAll();

$canEdit = payrollCan($pdo, 'edit');
$locked  = $a['status'] === 'Acknowledged';
$rating  = $a['rating'] !== null ? (int)$a['rating'] : null;
$e       = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$msg     = (string)($_GET['success'] ?? '');
$err     = (string)($_GET['error'] ?? '');
$company = getSetting($pdo, 'company_name', 'Primelink Management System');

// History: this employee's earlier scored reviews
$hist = array_values(array_filter(staffAppraisals($pdo, $a['employee_id']), fn($r) => $r['id'] !== $a['id'] && $r['score'] !== null));

$pageTitle = 'Review — ' . $a['full_name'];
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/sidebar.php';
?>

<style>
.ap-head { border-radius:16px; padding:20px 22px; color:#e2e8f0; background:linear-gradient(135deg, #0f172a, #1e1b4b 60%, #13233a); }
.ap-score { width:112px; height:112px; border-radius:50%; display:flex; align-items:center; justify-content:center; flex-direction:column;
            background:conic-gradient(var(--ring-c) calc(var(--p) * 1%), rgba(255,255,255,.08) 0); position:relative; }
.ap-score::before { content:""; position:absolute; inset:9px; border-radius:50%; background:#141b33; }
.ap-score b, .ap-score span { position:relative; }
.ap-score b { font-size:26px; color:#fff; font-weight:800; }
.ap-score span { font-size:10px; color:#a5b4fc; letter-spacing:.08em; text-transform:uppercase; }
.ap-kpi { width:100%; border-collapse:collapse; font-size:12.5px; }
.ap-kpi th { text-align:left; font-size:10px; font-weight:700; letter-spacing:.06em; text-transform:uppercase; color:var(--text-subtle);
             padding:9px 8px; border-bottom:1px solid var(--border); background:var(--surface-sunk); }
.ap-kpi td { padding:7px 8px; border-bottom:1px solid var(--border); vertical-align:top; }
.ap-kpi input, .ap-kpi select, .ap-kpi textarea { width:100%; font:inherit; font-size:12.5px; padding:5px 7px; border-radius:6px;
             border:1px solid var(--border); background:var(--surface); color:var(--text); }
.ap-kpi input[readonly], .ap-kpi select[disabled] { background:transparent; border-color:transparent; }
.ap-stars { display:flex; gap:3px; }
.ap-stars button { width:26px; height:26px; border-radius:6px; border:1px solid var(--border); background:var(--surface); color:var(--text-muted);
                   font-weight:800; font-size:11.5px; cursor:pointer; }
.ap-stars button.on { background:#4f46e5; border-color:#4f46e5; color:#fff; }
.ap-box label { display:block; font-size:11.5px; font-weight:700; color:var(--text-muted); margin-bottom:4px; }
.ap-box textarea { width:100%; min-height:84px; font:inherit; font-size:12.5px; padding:8px 10px; border-radius:8px; border:1px solid var(--border);
                   background:var(--surface); color:var(--text); }
@media print {
  aside, header, nav, .no-print, .ap-stars button:not(.on) { display:none !important; }
  .ap-head { -webkit-print-color-adjust:exact; print-color-adjust:exact; }
  main, body { background:#fff !important; }
}
</style>

<div class="space-y-5 animate-in">
    <?php if ($msg !== ''): ?><div class="p-3 rounded-xl text-sm font-semibold no-print" style="background:rgba(22,163,74,.09);color:var(--positive);border:1px solid rgba(22,163,74,.22)"><?php echo $e($msg); ?></div><?php endif; ?>
    <?php if ($err !== ''): ?><div class="p-3 rounded-xl text-sm font-semibold no-print" style="background:rgba(220,38,38,.08);color:var(--danger);border:1px solid rgba(220,38,38,.22)"><?php echo $e($err); ?></div><?php endif; ?>

    <div class="ap-head flex flex-col md:flex-row md:items-center justify-between gap-5">
        <div>
            <a href="payroll.php?tab=performance" class="text-[11.5px] font-semibold no-print" style="color:#a5b4fc">← Performance</a>
            <div class="text-[11px] font-bold uppercase tracking-[.14em] mt-1" style="color:#a5b4fc"><?php echo $e($company); ?> · Performance review</div>
            <div class="text-[24px] font-extrabold text-white"><?php echo $e($a['full_name']); ?></div>
            <div class="text-[12.5px]" style="color:#94a3b8">
                <?php echo $e(trim(($a['role_title'] ?? '') . ' · ' . ($a['department'] ?? '') . ' · ' . ($a['staff_no'] ?? ''), ' ·')); ?>
            </div>
            <div class="text-[12.5px] mt-2" style="color:#cbd5e1">
                <b><?php echo $e($a['title']); ?></b>
                <?php if ($a['period_start']): ?> · <?php echo $e(date('d M Y', strtotime($a['period_start']))); ?> – <?php echo $e(date('d M Y', strtotime((string)$a['period_end']))); ?><?php endif; ?>
                · Reviewer <?php echo $e($a['reviewer'] ?: '—'); ?> · <span style="color:#fcd34d"><?php echo $e($a['status']); ?></span>
            </div>
        </div>
        <div class="flex items-center gap-5">
            <?php $p = $a['score'] !== null ? (float)$a['score'] : 0; $ringC = ['green' => '#22c55e', 'blue' => '#60a5fa', 'slate' => '#94a3b8', 'orange' => '#f59e0b', 'red' => '#f87171'][ratingTone($rating)]; ?>
            <div class="ap-score" style="--p:<?php echo $p; ?>;--ring-c:<?php echo $ringC; ?>">
                <b><?php echo $a['score'] !== null ? $e(rtrim(rtrim((string)$a['score'], '0'), '.')) : '—'; ?></b>
                <span><?php echo $a['score'] !== null ? 'out of 100' : 'not scored'; ?></span>
            </div>
            <div>
                <div class="text-[11px] uppercase tracking-wider" style="color:#94a3b8">Rating</div>
                <div class="text-[17px] font-extrabold text-white"><?php echo $rating ? $e(APPRAISAL_RATINGS[$rating]) : '—'; ?></div>
                <div class="text-[11px]" style="color:#94a3b8"><?php echo $rating ? $rating . ' of 5' : 'score the KPIs to rate'; ?></div>
                <button onclick="window.print()" class="no-print mt-2 text-[11.5px] font-semibold px-3 py-1.5 rounded-lg" style="background:rgba(255,255,255,.1);color:#e2e8f0">Print</button>
            </div>
        </div>
    </div>

    <form method="POST" action="actions/payroll_actions.php" id="apForm" class="space-y-5">
        <input type="hidden" name="action" value="save_appraisal">
        <input type="hidden" name="appraisal_id" value="<?php echo $e($a['id']); ?>">
        <?php $ro = (!$canEdit || $locked) ? 'readonly' : ''; ?>

        <div class="glass-card p-4 grid grid-cols-1 md:grid-cols-4 gap-3 no-print">
            <div><label class="form-label">Review</label><input name="title" class="field-input" value="<?php echo $e($a['title']); ?>" <?php echo $ro; ?>></div>
            <div><label class="form-label">From</label><input type="date" name="period_start" class="field-input" value="<?php echo $e($a['period_start']); ?>" <?php echo $ro; ?>></div>
            <div><label class="form-label">To</label><input type="date" name="period_end" class="field-input" value="<?php echo $e($a['period_end']); ?>" <?php echo $ro; ?>></div>
            <div><label class="form-label">Reviewer</label><input name="reviewer" class="field-input" value="<?php echo $e($a['reviewer']); ?>" <?php echo $ro; ?>></div>
        </div>

        <div class="glass-card overflow-hidden">
            <div class="px-5 py-3 flex items-center justify-between" style="border-bottom:1px solid var(--border)">
                <div>
                    <div class="text-[13.5px] font-bold" style="color:var(--text)">Key performance indicators</div>
                    <div class="text-[11.5px]" style="color:var(--text-subtle)">1 Unsatisfactory · 2 Needs improvement · 3 Meets · 4 Exceeds · 5 Outstanding</div>
                </div>
                <div class="text-right">
                    <div class="text-[11px]" style="color:var(--text-subtle)">Weights total <b id="apWeights">0</b>% · live score</div>
                    <div class="text-[20px] font-extrabold" style="color:var(--text)" id="apLive">—</div>
                </div>
            </div>
            <div class="overflow-x-auto">
                <table class="ap-kpi" id="apTable">
                    <thead>
                        <tr><th style="width:12%">Area</th><th style="width:24%">KPI</th><th style="width:7%">Weight %</th><th style="width:14%">Target</th><th style="width:14%">Achieved</th><th style="width:16%">Score</th><th>Comment</th><th class="no-print"></th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($kpis ?: [['category' => '', 'kpi' => '', 'weight' => 10, 'target' => '', 'actual' => '', 'score' => null, 'comment' => '']] as $row): ?>
                        <tr>
                            <td><input name="category[]" value="<?php echo $e($row['category']); ?>" <?php echo $ro; ?>></td>
                            <td><input name="kpi[]" value="<?php echo $e($row['kpi']); ?>" <?php echo $ro; ?>></td>
                            <td><input name="weight[]" type="number" min="0" max="100" step="0.5" value="<?php echo $e((float)$row['weight']); ?>" oninput="apCalc()" <?php echo $ro; ?>></td>
                            <td><input name="target[]" value="<?php echo $e($row['target']); ?>" <?php echo $ro; ?>></td>
                            <td><input name="actual[]" value="<?php echo $e($row['actual']); ?>" <?php echo $ro; ?>></td>
                            <td>
                                <input type="hidden" name="score[]" value="<?php echo $e($row['score']); ?>">
                                <div class="ap-stars">
                                    <?php for ($s = 1; $s <= 5; $s++): ?>
                                    <button type="button" class="<?php echo (int)$row['score'] === $s ? 'on' : ''; ?>" <?php echo $ro ? 'disabled' : ''; ?> onclick="apScore(this, <?php echo $s; ?>)"><?php echo $s; ?></button>
                                    <?php endfor; ?>
                                </div>
                            </td>
                            <td><input name="comment[]" value="<?php echo $e($row['comment']); ?>" <?php echo $ro; ?>></td>
                            <td class="no-print"><?php if (!$ro): ?><button type="button" onclick="apRemove(this)" style="color:var(--text-subtle)" aria-label="Remove KPI">✕</button><?php endif; ?></td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php if (!$ro): ?>
            <div class="px-5 py-3 no-print"><button type="button" class="btn-ghost" onclick="apAdd()">+ Add KPI</button></div>
            <?php endif; ?>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-3 gap-5">
            <?php foreach ([['strengths', 'Strengths'], ['improvements', 'Areas to improve'], ['goals', 'Goals for the next period']] as [$f, $l]): ?>
            <div class="glass-card p-4 ap-box"><label><?php echo $l; ?></label><textarea name="<?php echo $f; ?>" <?php echo $ro; ?>><?php echo $e($a[$f]); ?></textarea></div>
            <?php endforeach; ?>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
            <div class="glass-card p-4 ap-box"><label>Reviewer's summary</label><textarea name="reviewer_comment" <?php echo $ro; ?>><?php echo $e($a['reviewer_comment']); ?></textarea></div>
            <div class="glass-card p-4 ap-box"><label>Employee's comments</label><textarea name="employee_comment" <?php echo $locked ? 'readonly' : ''; ?>><?php echo $e($a['employee_comment']); ?></textarea></div>
        </div>

        <?php if ($canEdit && !$locked): ?>
        <div class="glass-card p-4 flex flex-wrap items-center justify-between gap-3 no-print">
            <div class="flex items-center gap-3">
                <label class="form-label" style="margin:0">Status</label>
                <select name="status" class="field-input" style="width:auto">
                    <?php foreach (['Draft' => 'Draft — still being written', 'Submitted' => 'Submitted — shared with the employee', 'Acknowledged' => 'Acknowledged — discussed and signed off'] as $sk => $sl): ?>
                    <option value="<?php echo $sk; ?>" <?php echo $a['status'] === $sk ? 'selected' : ''; ?>><?php echo $sl; ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="flex gap-2">
                <?php if ($a['status'] === 'Draft'): ?>
                <button type="submit" form="apDelete" class="btn-ghost" style="color:var(--danger)">Delete draft</button>
                <?php endif; ?>
                <button class="btn-primary">Save review</button>
            </div>
        </div>
        <?php endif; ?>
    </form>
    <form id="apDelete" method="POST" action="actions/payroll_actions.php" onsubmit="return confirm('Delete this draft review?')">
        <input type="hidden" name="action" value="delete_appraisal">
        <input type="hidden" name="appraisal_id" value="<?php echo $e($a['id']); ?>">
    </form>

    <!-- Sign-off, for the printed copy -->
    <div class="glass-card p-5 grid grid-cols-3 gap-6 text-[11px]" style="color:var(--text-muted)">
        <?php foreach (['Employee', 'Reviewer', 'HR / Management'] as $who): ?>
        <div><div style="border-top:1px solid var(--text);padding-top:4px;margin-top:26px" class="uppercase tracking-wider font-bold"><?php echo $who; ?> · signature &amp; date</div></div>
        <?php endforeach; ?>
    </div>

    <?php if ($hist): ?>
    <div class="glass-card p-4 no-print">
        <div class="text-[13.5px] font-bold mb-3" style="color:var(--text)">Earlier reviews</div>
        <div class="flex flex-wrap gap-3">
            <?php foreach ($hist as $h): ?>
            <a href="appraisal.php?id=<?php echo $e($h['id']); ?>" class="px-3 py-2 rounded-lg text-[12px]" style="border:1px solid var(--border)">
                <b style="color:var(--text)"><?php echo $e($h['score']); ?>%</b>
                <span style="color:var(--text-muted)"> · <?php echo $e($h['title']); ?></span>
            </a>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
</div>

<script>
function apScore(btn, s) {
    var cell = btn.closest('td');
    var input = cell.querySelector('input[type=hidden]');
    input.value = (input.value === String(s)) ? '' : s;
    cell.querySelectorAll('button').forEach(function (b, i) { b.classList.toggle('on', String(i + 1) === input.value); });
    apCalc();
}
function apCalc() {
    var rows = document.querySelectorAll('#apTable tbody tr'), w = 0, tw = 0, s = 0;
    rows.forEach(function (r) {
        var wt = parseFloat(r.querySelector('input[name="weight[]"]').value) || 0;
        var sc = parseInt(r.querySelector('input[name="score[]"]').value, 10);
        tw += wt;
        if (sc >= 1) { w += wt; s += wt * sc / 5; }
    });
    document.getElementById('apWeights').textContent = Math.round(tw * 10) / 10;
    document.getElementById('apWeights').style.color = Math.abs(tw - 100) < 0.01 ? '' : '#d97706';
    document.getElementById('apLive').textContent = w > 0 ? (Math.round(s / w * 1000) / 10) + '%' : '—';
}
function apAdd() {
    var tb = document.querySelector('#apTable tbody'), tr = tb.rows[0].cloneNode(true);
    tr.querySelectorAll('input').forEach(function (i) { i.value = i.name === 'weight[]' ? 10 : ''; });
    tr.querySelectorAll('.ap-stars button').forEach(function (b) { b.classList.remove('on'); });
    tb.appendChild(tr);
    apCalc();
}
function apRemove(btn) {
    var tb = document.querySelector('#apTable tbody');
    if (tb.rows.length > 1) { btn.closest('tr').remove(); apCalc(); }
}
apCalc();
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
