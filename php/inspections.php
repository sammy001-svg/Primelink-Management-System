<?php
/**
 * Unit inspections register — Primelink Management System
 *
 * Every move-in (before occupation), move-out (on vacating) and routine
 * condition report, what still needs doing, and a pop-up to start one.
 *   ?new=<lease id>&as=move_in|move_out|routine   opens the pop-up ready filled
 */

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin', 'staff']);
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/inspections.php';
ensureInspectionSchema($pdo);

$e        = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$canEdit  = inspectionCanEdit($pdo);
$currency = getSetting($pdo, 'currency_symbol', 'KSh');

// ── Filters ───────────────────────────────────────────────────────────
$fKind   = array_key_exists($_GET['kind'] ?? '', INSPECTION_KINDS) ? (string)$_GET['kind'] : '';
$fStatus = in_array($_GET['status'] ?? '', ['Draft', 'Completed'], true) ? (string)$_GET['status'] : '';
$fProp   = trim((string)($_GET['property_id'] ?? ''));
$fSearch = trim((string)($_GET['q'] ?? ''));

$where = []; $args = [];
if ($fKind)   { $where[] = 'i.kind = ?';   $args[] = $fKind; }
if ($fStatus) { $where[] = 'i.status = ?'; $args[] = $fStatus; }
if ($fProp)   { $where[] = 'COALESCE(i.property_id, u.property_id) = ?'; $args[] = $fProp; }
if ($fSearch !== '') {
    $where[] = '(t.full_name LIKE ? OR u.unit_number LIKE ? OR p.title LIKE ? OR i.inspector_name LIKE ?)';
    array_push($args, "%$fSearch%", "%$fSearch%", "%$fSearch%", "%$fSearch%");
}
$st = $pdo->prepare("
    SELECT i.*, t.full_name AS tenant_name, u.unit_number, p.title AS property_title,
           (SELECT COUNT(*) FROM unit_inspection_items x WHERE x.inspection_id = i.id) AS line_count,
           (SELECT COUNT(*) FROM unit_inspection_items x WHERE x.inspection_id = i.id AND x.condition_rating IS NOT NULL) AS rated,
           (SELECT COUNT(*) FROM unit_inspection_items x WHERE x.inspection_id = i.id AND x.condition_rating IN ('Poor','Damaged','Missing')) AS issues,
           (SELECT COUNT(*) FROM unit_inspection_photos f WHERE f.inspection_id = i.id) AS photos
    FROM unit_inspections i
    LEFT JOIN tenants t    ON t.id = i.tenant_id
    LEFT JOIN units u      ON u.id = i.unit_id
    LEFT JOIN properties p ON p.id = COALESCE(i.property_id, u.property_id)
    " . ($where ? 'WHERE ' . implode(' AND ', $where) : '') . "
    ORDER BY i.inspection_date DESC, i.created_at DESC
    LIMIT 300");
$st->execute($args);
$rows = $st->fetchAll();

// ── Leases, and what each still needs ─────────────────────────────────
$leases = $pdo->query("
    SELECT l.id, l.tenant_id, l.unit_id, l.status, l.start_date, l.end_date, l.termination_date, t.full_name, u.unit_number, p.title AS property_title
    FROM leases l
    LEFT JOIN tenants t    ON t.id = l.tenant_id
    LEFT JOIN units u      ON u.id = l.unit_id
    LEFT JOIN properties p ON p.id = COALESCE(l.property_id, u.property_id)
    WHERE l.status = 'Active' OR COALESCE(l.termination_date, l.end_date) >= DATE_SUB(CURDATE(), INTERVAL 180 DAY)
    ORDER BY t.full_name")->fetchAll();
$byLease   = inspectionsByLease($pdo);
$byTenancy = inspectionsByTenancy($pdo);
$stillIn   = [];   // tenancies with a live lease: an expired lease that was renewed is not a move-out
foreach ($leases as $l) if ($l['status'] === 'Active') $stillIn[$l['tenant_id'] . '|' . $l['unit_id']] = true;
$needMoveIn = []; $needMoveOut = []; $leaseHas = [];
foreach ($leases as $l) {
    $leaseHas[$l['id']] = ['move_in' => inspectionForLease($l, $byLease, $byTenancy, 'move_in'), 'move_out' => inspectionForLease($l, $byLease, $byTenancy, 'move_out')];
    if ($l['status'] === 'Active' && !$leaseHas[$l['id']]['move_in']) $needMoveIn[] = $l;
    if ($l['status'] !== 'Active' && !$leaseHas[$l['id']]['move_out'] && empty($stillIn[$l['tenant_id'] . '|' . $l['unit_id']])) $needMoveOut[] = $l;
}
$properties = $pdo->query("SELECT id, title FROM properties ORDER BY title")->fetchAll();

// ── Headline figures ──────────────────────────────────────────────────
$k = $pdo->query("SELECT SUM(status = 'Draft') AS drafts,
                         SUM(status = 'Completed' AND YEAR(inspection_date) = YEAR(CURDATE())) AS done_year,
                         SUM(CASE WHEN kind = 'move_out' AND status = 'Completed' AND YEAR(inspection_date) = YEAR(CURDATE()) THEN damages_total ELSE 0 END) AS damages_year,
                         (SELECT COUNT(*) FROM unit_inspection_photos) AS photos
                  FROM unit_inspections")->fetch();

$kindChip = ['move_in' => ['chip-green', 'Move-in'], 'move_out' => ['chip-orange', 'Move-out'], 'routine' => ['chip-blue', 'Routine']];
$leaseLabel = fn(array $l) => ($l['full_name'] ?: 'Tenant') . ' — ' . (implode(', ', array_filter([$l['unit_number'] ? 'Unit ' . $l['unit_number'] : '', (string)$l['property_title']])) ?: 'no unit');

$pageTitle = 'Unit inspections';
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/sidebar.php';
include __DIR__ . '/includes/payroll_hub/styles.php';
?>
<div class="space-y-5 animate-in">

    <div class="ph-band">
        <div class="flex flex-col lg:flex-row lg:items-end justify-between gap-4 relative" style="z-index:1">
            <div>
                <div class="ph-kicker">Property management</div>
                <div class="ph-title">Unit inspections</div>
                <div class="ph-sub">Condition reports before occupation and on vacating, with photos as evidence of damage</div>
            </div>
            <?php if ($canEdit): ?>
            <div class="ph-actions">
                <button class="ph-act primary" onclick="openInspect()">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M12 5v14M5 12h14"/></svg>
                    Start an inspection
                </button>
                <a class="ph-act" href="leases.php">Leases</a>
            </div>
            <?php endif; ?>
        </div>
        <div class="ph-stats" style="grid-template-columns:repeat(2,minmax(0,1fr))">
            <?php foreach ([
                ['Drafts open', (string)(int)$k['drafts'], (int)$k['drafts'] ? 'to finish and complete' : 'none open'],
                ['Need a move-in report', (string)count($needMoveIn), 'active leases'],
                ['Need a move-out report', (string)count($needMoveOut), 'ended in the last 6 months'],
                ['Completed ' . date('Y'), (string)(int)$k['done_year'], number_format((int)$k['photos']) . ' photos on file'],
                ['Damages charged ' . date('Y'), $currency . ' ' . number_format((float)$k['damages_year']), 'move-out reports'],
            ] as [$l, $v, $s]): ?>
            <div class="ph-stat"><div class="ph-stat-l"><?php echo $e($l); ?></div><div class="ph-stat-v"><?php echo $e($v); ?></div><div class="ph-stat-s"><?php echo $e($s); ?></div></div>
            <?php endforeach; ?>
        </div>
    </div>
    <style>
    @media (min-width:1024px){ .ph-band .ph-stats { grid-template-columns:repeat(5,minmax(0,1fr)) !important; } }
    .in-todo { display:flex; align-items:center; justify-content:space-between; gap:10px; padding:11px 18px; border-bottom:1px solid var(--border); font-size:13px; }
    .in-todo:last-child { border-bottom:0; }
    .in-bar { height:5px; border-radius:99px; background:var(--surface-sunk); overflow:hidden; width:70px; display:inline-block; vertical-align:middle; margin-right:6px; }
    .in-bar i { display:block; height:100%; background:#059669; }
    </style>

    <?php if (!empty($_GET['success'])): ?><div class="ph-flash ok"><?php echo $e($_GET['success']); ?></div><?php endif; ?>
    <?php if (!empty($_GET['error'])): ?><div class="ph-flash bad"><?php echo $e($_GET['error']); ?></div><?php endif; ?>

    <?php if ($canEdit && ($needMoveIn || $needMoveOut)): ?>
    <div class="grid grid-cols-1 lg:grid-cols-2 gap-5">
        <?php foreach ([['move_in', 'Before occupation', 'Active leases with no move-in report. Record the unit’s condition before the tenant moves in.', $needMoveIn],
                        ['move_out', 'On vacating', 'Leases that ended with no move-out report. Inspect before the deposit is refunded.', $needMoveOut]] as [$kind, $t, $s, $list]):
            if (!$list) continue; ?>
        <div class="ph-card overflow-hidden">
            <div class="ph-card-h"><div><div class="ph-card-t"><?php echo $e($t); ?></div><div class="ph-card-s"><?php echo $e($s); ?></div></div><span class="ph-chip <?php echo $kind === 'move_in' ? 'chip-green' : 'chip-orange'; ?>"><?php echo count($list); ?></span></div>
            <?php foreach (array_slice($list, 0, 8) as $l): ?>
            <div class="in-todo">
                <div class="min-w-0">
                    <div class="font-semibold truncate" style="color:var(--text)"><?php echo $e($l['full_name'] ?: 'Tenant'); ?></div>
                    <div class="text-[11.5px] truncate" style="color:var(--text-muted)"><?php echo $e(trim(($l['unit_number'] ? 'Unit ' . $l['unit_number'] : '') . ($l['property_title'] ? ' · ' . $l['property_title'] : ''), ' ·')); ?>
                        · <?php echo $kind === 'move_in' ? 'from ' . $e(date('j M Y', strtotime($l['start_date']))) : 'ended ' . $e(date('j M Y', strtotime($l['termination_date'] ?: $l['end_date']))); ?></div>
                </div>
                <button class="btn-ghost text-[12px] whitespace-nowrap" onclick="openInspect('<?php echo $e($l['id']); ?>', '<?php echo $kind; ?>')">Start <?php echo $kind === 'move_in' ? 'move-in' : 'move-out'; ?></button>
            </div>
            <?php endforeach; ?>
            <?php if (count($list) > 8): ?><div class="in-todo" style="color:var(--text-muted);font-size:12px">and <?php echo count($list) - 8; ?> more — choose them in “Start an inspection”.</div><?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endif; ?>

    <!-- Register -->
    <div class="ph-card overflow-hidden">
        <div class="ph-card-h" style="flex-wrap:wrap;gap:10px">
            <div><div class="ph-card-t">All inspections</div><div class="ph-card-s"><?php echo count($rows); ?> shown<?php echo count($rows) === 300 ? ' (latest 300)' : ''; ?></div></div>
            <form method="GET" class="flex flex-wrap gap-2 items-center">
                <input name="q" value="<?php echo $e($fSearch); ?>" class="field-input" style="width:190px" placeholder="Tenant, unit, property…">
                <select name="kind" class="field-input" style="width:auto"><option value="">All kinds</option><?php foreach (INSPECTION_KINDS as $kk => $kl): ?><option value="<?php echo $kk; ?>" <?php echo $fKind === $kk ? 'selected' : ''; ?>><?php echo $e($kl); ?></option><?php endforeach; ?></select>
                <select name="status" class="field-input" style="width:auto"><option value="">Any status</option><?php foreach (['Draft', 'Completed'] as $s): ?><option <?php echo $fStatus === $s ? 'selected' : ''; ?>><?php echo $s; ?></option><?php endforeach; ?></select>
                <select name="property_id" class="field-input" style="width:auto;max-width:200px"><option value="">All properties</option><?php foreach ($properties as $p): ?><option value="<?php echo $e($p['id']); ?>" <?php echo $fProp === $p['id'] ? 'selected' : ''; ?>><?php echo $e($p['title']); ?></option><?php endforeach; ?></select>
                <button class="btn-ghost">Filter</button>
                <?php if ($fKind || $fStatus || $fProp || $fSearch !== ''): ?><a href="inspections.php" class="text-[12px] font-semibold" style="color:var(--text-muted)">Clear</a><?php endif; ?>
            </form>
        </div>
        <?php if (!$rows): ?>
        <div class="ph-empty" style="padding:40px 20px;text-align:center;color:var(--text-muted);font-size:13px">
            No inspections<?php echo $where ? ' match these filters' : ' yet'; ?>.
            <?php if ($canEdit && !$where): ?><br><button class="btn-primary mt-3" onclick="openInspect()">Start the first one</button><?php endif; ?>
        </div>
        <?php else: ?>
        <div class="overflow-x-auto">
        <table class="ph-table">
            <thead><tr><th>Report</th><th>Tenant</th><th>Unit</th><th>Date</th><th>Progress</th><th class="num">Issues</th><th class="num">Photos</th><th class="num">Damages</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($rows as $r): [$cc, $cl] = $kindChip[$r['kind']] ?? ['chip-slate', $r['kind']]; $pct = $r['line_count'] ? round($r['rated'] / $r['line_count'] * 100) : 0; ?>
            <tr>
                <td class="whitespace-nowrap"><span class="ph-chip <?php echo $cc; ?>"><?php echo $e($cl); ?></span><div class="mt-1"><a href="inspection.php?id=<?php echo $e(urlencode($r['id'])); ?>" class="font-mono text-[11px]" style="color:var(--text-muted)"><?php echo $e(inspectionRef($r)); ?></a></div></td>
                <td style="min-width:150px"><b style="font-weight:600"><?php echo $e($r['tenant_name'] ?: '—'); ?></b></td>
                <td><?php echo $e(trim(($r['unit_number'] ?: '') . ($r['property_title'] ? ' · ' . $r['property_title'] : ''), ' ·') ?: '—'); ?></td>
                <td class="whitespace-nowrap"><?php echo $e(date('j M Y', strtotime($r['inspection_date']))); ?></td>
                <td class="whitespace-nowrap"><span class="in-bar"><i style="width:<?php echo $pct; ?>%"></i></span><span class="text-[11.5px]" style="color:var(--text-muted)"><?php echo (int)$r['rated']; ?>/<?php echo (int)$r['line_count']; ?></span></td>
                <td class="num"><?php echo (int)$r['issues'] ? '<span style="color:#b45309;font-weight:700">' . (int)$r['issues'] . '</span>' : '0'; ?></td>
                <td class="num"><?php echo (int)$r['photos']; ?></td>
                <td class="num"><?php echo $r['kind'] !== 'move_in' && (float)$r['damages_total'] > 0 ? number_format((float)$r['damages_total'], 2) : '—'; ?></td>
                <td><span class="ph-chip <?php echo $r['status'] === 'Completed' ? 'chip-green' : 'chip-orange'; ?>"><?php echo $e($r['status']); ?></span></td>
                <td class="whitespace-nowrap text-right">
                    <a href="inspection.php?id=<?php echo $e(urlencode($r['id'])); ?>" class="btn-ghost text-[12px]"><?php echo $r['status'] === 'Draft' && $canEdit ? 'Continue' : 'Open'; ?></a>
                    <a href="inspection.php?id=<?php echo $e(urlencode($r['id'])); ?>&print=1" target="_blank" class="btn-ghost text-[12px]" title="Print report">Print</a>
                </td>
            </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <?php endif; ?>
    </div>
</div>

<?php if ($canEdit): ?>
<!-- ── Start an inspection ──────────────────────────────────────────── -->
<div id="inspectModal" class="modal-overlay hidden">
    <div class="modal-card" style="max-width:520px">
        <h3>Start an inspection</h3>
        <p>A checklist is made for the unit, room by room. A move-out copies the lines of the move-in report so the two can be compared.</p>
        <form method="POST" action="actions/inspection_actions.php" class="space-y-4">
            <input type="hidden" name="action" value="create">
            <div>
                <label class="ph-label">Tenancy</label>
                <select name="lease_id" id="in_lease" class="field-input" required onchange="inHint()">
                    <option value="">Choose the lease…</option>
                    <?php foreach (['Active' => 'Active leases', 'Ended' => 'Recently ended'] as $grp => $gl):
                        $list = array_filter($leases, fn($l) => ($l['status'] === 'Active') === ($grp === 'Active'));
                        if (!$list) continue; ?>
                    <optgroup label="<?php echo $e($gl); ?>">
                        <?php foreach ($list as $l): $has = $leaseHas[$l['id']]; ?>
                        <option value="<?php echo $e($l['id']); ?>" data-status="<?php echo $e($l['status']); ?>" data-in="<?php echo $e($has['move_in']['status'] ?? ''); ?>" data-out="<?php echo $e($has['move_out']['status'] ?? ''); ?>"><?php echo $e($leaseLabel($l)); ?></option>
                        <?php endforeach; ?>
                    </optgroup>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label class="ph-label">Kind of inspection</label>
                <div class="grid grid-cols-3 gap-2" id="in_kinds">
                    <?php foreach (['move_in' => ['Move-in', 'Before occupation'], 'move_out' => ['Move-out', 'On vacating'], 'routine' => ['Routine', 'During the tenancy']] as $kk => [$kl, $ks]): ?>
                    <label style="display:block;cursor:pointer;border:1px solid var(--border);border-radius:10px;padding:9px 11px">
                        <input type="radio" name="kind" value="<?php echo $kk; ?>" <?php echo $kk === 'move_in' ? 'checked' : ''; ?> onchange="inHint()">
                        <b style="font-size:13px;color:var(--text)"><?php echo $e($kl); ?></b><br><small style="color:var(--text-muted)"><?php echo $e($ks); ?></small>
                    </label>
                    <?php endforeach; ?>
                </div>
            </div>
            <div><label class="ph-label">Date of inspection</label><input type="date" name="inspection_date" class="field-input" value="<?php echo date('Y-m-d'); ?>" required></div>
            <div id="in_hint" class="text-[12px] font-semibold" style="display:none"></div>
            <div class="flex gap-2 justify-end">
                <button type="button" class="btn-ghost" onclick="closeModal('inspectModal')">Cancel</button>
                <button class="btn-primary" id="in_go">Start inspection</button>
            </div>
        </form>
    </div>
</div>
<script>
function openInspect(leaseId, kind) {
    var sel = document.getElementById('in_lease');
    sel.value = leaseId || '';
    var r = document.querySelector('#in_kinds input[value="' + (kind || 'move_in') + '"]');
    if (r) r.checked = true;
    inHint();
    openModal('inspectModal');
}
function inHint() {
    var opt = document.getElementById('in_lease').selectedOptions[0], hint = document.getElementById('in_hint'), go = document.getElementById('in_go');
    var kind = (document.querySelector('#in_kinds input:checked') || {}).value, msg = '', tone = '#b45309';
    if (opt && opt.value) {
        var done = kind === 'move_in' ? opt.getAttribute('data-in') : (kind === 'move_out' ? opt.getAttribute('data-out') : '');
        if (done) { msg = 'This tenancy already has a ' + (kind === 'move_in' ? 'move-in' : 'move-out') + ' report (' + done.toLowerCase() + ') — it will be opened.'; tone = '#1d4ed8'; }
        else if (kind === 'move_out' && !opt.getAttribute('data-in')) msg = 'There is no move-in report for this tenancy, so there is nothing to compare with. The standard checklist is used.';
        else if (kind === 'move_out' && opt.getAttribute('data-status') === 'Active') msg = 'This lease is still active. Do the move-out inspection when the tenant hands back the keys.';
    }
    hint.textContent = msg; hint.style.color = tone; hint.style.display = msg ? 'block' : 'none';
    go.textContent = (opt && opt.value && kind !== 'routine' && (kind === 'move_in' ? opt.getAttribute('data-in') : opt.getAttribute('data-out'))) ? 'Open report' : 'Start inspection';
    document.querySelectorAll('#in_kinds label').forEach(function (l) { var on = l.querySelector('input').checked; l.style.borderColor = on ? '#059669' : ''; l.style.background = on ? 'rgba(5,150,105,.06)' : ''; });
}
<?php if (!empty($_GET['new']) || isset($_GET['start'])): ?>
document.addEventListener('DOMContentLoaded', function () { openInspect(<?php echo json_encode((string)($_GET['new'] ?? '')); ?>, <?php echo json_encode(array_key_exists($_GET['as'] ?? '', INSPECTION_KINDS) ? $_GET['as'] : 'move_in'); ?>); });
<?php endif; ?>
</script>
<?php endif; ?>

<?php include __DIR__ . '/includes/footer.php'; ?>
