<?php
/**
 * One condition inspection — Primelink Management System
 *
 *   ?id=…           the report: rate each line, notes, photos, damage (move-out)
 *   ?id=…&print=1   the report to print or save as PDF, with photos and signatures
 *
 * Staff with lease rights fill it in; the tenant and the landlord may read it.
 */

require_once __DIR__ . '/includes/auth.php';
requireLogin();
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/inspections.php';
ensureInspectionSchema($pdo);

$insp = inspectionFind($pdo, (string)($_GET['id'] ?? ''));
if (!$insp || !inspectionCanView($pdo, $insp)) {
    header('Location: ' . (in_array($_SESSION['role'] ?? '', ['admin', 'staff'], true) ? 'inspections.php' : 'dashboard.php') . '?error=' . urlencode('Inspection not found.'));
    exit();
}

$e        = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$canEdit  = inspectionCanEdit($pdo);
$isTenant = ($_SESSION['role'] ?? '') === 'tenant';
$locked   = $insp['status'] === 'Completed';
$editable = $canEdit && !$locked;
$items    = inspectionItems($pdo, $insp['id']);
$photos   = inspectionPhotos($pdo, $insp['id']);
$isOut    = $insp['kind'] === 'move_out';
$charges  = $insp['kind'] !== 'move_in';
$currency = getSetting($pdo, 'currency_symbol', 'KSh');
$ref      = inspectionRef($insp);
$title    = INSPECTION_KINDS[$insp['kind']] ?? 'Inspection';
$where    = trim(($insp['unit_number'] ? 'Unit ' . $insp['unit_number'] : '') . ($insp['property_title'] ? ', ' . $insp['property_title'] : ''), ', ');

// The move-in report a move-out is compared with
$base = null; $baseItems = []; $basePhotos = [];
if ($charges && !empty($insp['baseline_id'])) {
    $base = inspectionFind($pdo, (string)$insp['baseline_id']);
    if ($base) {
        foreach (inspectionItems($pdo, $base['id']) as $b) $baseItems[mb_strtolower($b['area'] . '|' . $b['item'])] = $b;
        $basePhotos = inspectionPhotos($pdo, $base['id']);
    }
}

$areas = [];
foreach ($items as $it) $areas[$it['area']][] = $it;
$rated    = count(array_filter($items, fn($i) => !empty($i['condition_rating'])));
$problems = array_filter($items, fn($i) => !empty($i['condition_rating']) && INSPECTION_RATINGS[$i['condition_rating']][2]);
$damages  = inspectionDamageTotal($items);
$photoCount = array_sum(array_map('count', $photos));
$tone = ['green' => ['rgba(22,163,74,.1)', '#15803d'], 'blue' => ['rgba(37,99,235,.1)', '#1d4ed8'], 'orange' => ['rgba(217,119,6,.12)', '#b45309'],
         'red' => ['rgba(220,38,38,.1)', '#b91c1c'], 'slate' => ['rgba(100,116,139,.12)', '#475569']];
$chip = function (?string $r) use ($tone, $e): string {
    if (!$r || !isset(INSPECTION_RATINGS[$r])) return '<span style="color:var(--text-subtle,#94a3b8)">—</span>';
    [$label, $t] = INSPECTION_RATINGS[$r];
    return '<span class="iv-chip" style="background:' . $tone[$t][0] . ';color:' . $tone[$t][1] . '">' . $e($label) . '</span>';
};
$img = fn(array $p, bool $thumb = true) => 'inspection_photo.php?id=' . urlencode($p['id']) . ($thumb ? '&thumb=1' : '');

/* ═══════════════════════════════════════════════════════════════════════
   PRINTED REPORT
   ═══════════════════════════════════════════════════════════════════════ */
if (!empty($_GET['print'])) {
    $co = getSettings($pdo, ['company_name', 'company_address', 'company_phone', 'company_email']);
    ?><!DOCTYPE html>
<html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo $e($ref . ' — ' . $title . ' — ' . $where); ?></title>
<style>
* { box-sizing:border-box; margin:0; padding:0; }
body { font-family:Inter, "Segoe UI", Arial, sans-serif; font-size:11.5px; color:#111827; background:#e9edf2; padding:22px 12px 40px; }
.bar { max-width:860px; margin:0 auto 12px; display:flex; justify-content:space-between; }
.bar a, .bar button { font:inherit; font-weight:600; font-size:12.5px; padding:8px 14px; border-radius:9px; border:1px solid #cbd5e1; background:#fff; color:#1f2937; text-decoration:none; cursor:pointer; }
.bar .go { background:#059669; border-color:#059669; color:#fff; }
.sheet { max-width:860px; margin:0 auto; background:#fff; border-radius:12px; padding:30px 34px; box-shadow:0 18px 40px -18px rgba(15,23,42,.35); }
.head { display:flex; justify-content:space-between; gap:20px; padding-bottom:16px; border-bottom:3px solid #059669; }
.co { font-size:17px; font-weight:800; } .muted { color:#6b7280; } .small { font-size:10.5px; }
.doc { text-align:right; } .doc b { display:block; font-size:18px; text-transform:uppercase; letter-spacing:.04em; }
.grid { display:grid; grid-template-columns:repeat(4, 1fr); gap:10px 18px; margin:16px 0; }
.grid label { display:block; font-size:8.5px; font-weight:700; letter-spacing:.1em; text-transform:uppercase; color:#6b7280; }
.grid div div { font-weight:600; margin-top:2px; }
h3 { font-size:10px; font-weight:800; letter-spacing:.12em; text-transform:uppercase; margin:18px 0 6px; padding-bottom:4px; border-bottom:2px solid #111827; display:flex; justify-content:space-between; }
table { width:100%; border-collapse:collapse; }
th { text-align:left; font-size:8.5px; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:#6b7280; padding:5px 6px; border-bottom:1px solid #d1d5db; }
td { padding:6px; border-bottom:1px solid #f1f5f9; vertical-align:top; }
td.n { text-align:right; white-space:nowrap; font-variant-numeric:tabular-nums; }
.iv-chip { display:inline-block; padding:1px 7px; border-radius:6px; font-size:10px; font-weight:700; -webkit-print-color-adjust:exact; print-color-adjust:exact; }
.photos { display:grid; grid-template-columns:repeat(4, 1fr); gap:8px; margin-top:6px; }
.photos figure { break-inside:avoid; } .photos img { width:100%; height:120px; object-fit:cover; border-radius:6px; border:1px solid #e5e7eb; }
.photos figcaption { font-size:9px; color:#6b7280; margin-top:2px; }
.tot { display:flex; justify-content:space-between; padding:10px 12px; margin-top:10px; border-radius:8px; background:#fef2f2; border:1px solid #fecaca; font-weight:800; -webkit-print-color-adjust:exact; print-color-adjust:exact; }
.ack { margin-top:18px; padding:10px 12px; border-radius:8px; background:#f8fafc; font-size:11px; line-height:1.6; }
.sign { display:grid; grid-template-columns:repeat(3, 1fr); gap:24px; margin-top:42px; }
.sign div { border-top:1px solid #111827; padding-top:4px; font-size:9px; font-weight:700; letter-spacing:.08em; text-transform:uppercase; color:#4b5563; }
.draft { display:inline-block; margin-top:6px; padding:2px 8px; border-radius:6px; background:#f59e0b; color:#111; font-weight:800; font-size:10px; }
@media print { body { background:#fff; padding:0; } .bar { display:none; } .sheet { box-shadow:none; border-radius:0; max-width:none; padding:0; } }
</style></head><body>
<div class="bar"><a href="inspection.php?id=<?php echo $e(urlencode($insp['id'])); ?>">← Back</a><button class="go" onclick="window.print()">Print / save as PDF</button></div>
<div class="sheet">
    <div class="head">
        <div>
            <div class="co"><?php echo $e($co['company_name'] ?? 'Primelink Management System'); ?></div>
            <div class="muted small"><?php echo $e(implode(' · ', array_filter([$co['company_address'] ?? '', $co['company_phone'] ?? '', $co['company_email'] ?? '']))); ?></div>
        </div>
        <div class="doc">
            <b><?php echo $e($title); ?></b>
            <span class="muted small"><?php echo $e($ref); ?> · <?php echo $e(date('j M Y', strtotime($insp['inspection_date']))); ?></span>
            <?php if (!$locked): ?><div><span class="draft">DRAFT — NOT COMPLETED</span></div><?php endif; ?>
        </div>
    </div>
    <div class="grid">
        <?php foreach ([
            ['Property', $insp['property_title'] ?: '—'], ['Unit', ($insp['unit_number'] ?: '—') . ($insp['unit_type'] ? ' · ' . $insp['unit_type'] : '')],
            ['Tenant', $insp['tenant_name'] ?: '—'], ['Lease', ($insp['lease_start'] ? date('j M Y', strtotime($insp['lease_start'])) : '—') . ' – ' . ($insp['lease_end'] ? date('j M Y', strtotime($insp['lease_end'])) : '—')],
            ['Inspected by', $insp['inspector_name'] ?: '—'], ['Tenant present', (int)$insp['tenant_present'] ? 'Yes' : 'No'],
            ['Electricity meter', $insp['electricity_reading'] ?: '—'], ['Water meter', $insp['water_reading'] ?: '—'],
            ['Keys', $insp['keys_note'] ?: '—'], ['Overall condition', $insp['overall_condition'] ? INSPECTION_RATINGS[$insp['overall_condition']][0] : '—'],
            ['Lines', count($items) . ' (' . count($problems) . ' with issues)'], ['Photos', (string)$photoCount],
        ] as [$l, $v]): ?>
        <div><label><?php echo $e($l); ?></label><div><?php echo $e($v); ?></div></div>
        <?php endforeach; ?>
    </div>
    <?php if ($base): ?><p class="muted small">Compared with the move-in report <?php echo $e(inspectionRef($base)); ?> of <?php echo $e(date('j M Y', strtotime($base['inspection_date']))); ?>.</p><?php endif; ?>
    <?php if (!empty($insp['general_notes'])): ?><p style="margin-top:8px"><b>Notes:</b> <?php echo nl2br($e($insp['general_notes'])); ?></p><?php endif; ?>

    <?php foreach ($areas as $area => $list): ?>
    <h3><span><?php echo $e($area); ?></span><span><?php echo count($list); ?> item<?php echo count($list) === 1 ? '' : 's'; ?></span></h3>
    <table>
        <thead><tr><th style="width:28%">Item</th><?php if ($base): ?><th style="width:12%">At move-in</th><?php endif; ?><th style="width:12%">Condition</th><th>Notes</th><?php if ($charges): ?><th style="width:13%;text-align:right">Charged</th><?php endif; ?></tr></thead>
        <tbody>
        <?php foreach ($list as $it): $b = $baseItems[mb_strtolower($it['area'] . '|' . $it['item'])] ?? null; ?>
        <tr>
            <td><?php echo $e($it['item']); ?></td>
            <?php if ($base): ?><td><?php echo $chip($b['condition_rating'] ?? null); ?></td><?php endif; ?>
            <td><?php echo $chip($it['condition_rating']); ?></td>
            <td><?php echo $e($it['notes'] ?? ''); ?></td>
            <?php if ($charges): ?><td class="n"><?php echo (int)$it['charge_tenant'] ? number_format((float)$it['damage_cost'], 2) : '—'; ?></td><?php endif; ?>
        </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php
    $areaPhotos = [];
    foreach ($list as $it) foreach ($photos[$it['id']] ?? [] as $p) $areaPhotos[] = $p;
    if ($areaPhotos): ?>
    <div class="photos">
        <?php foreach ($areaPhotos as $p): ?><figure><img src="<?php echo $e($img($p)); ?>" alt=""><figcaption><?php echo $e(preg_replace('/^.*? — /', '', (string)$p['caption'])); ?></figcaption></figure><?php endforeach; ?>
    </div>
    <?php endif; ?>
    <?php endforeach; ?>

    <?php if (!empty($photos[''])): ?>
    <h3><span>General photos</span><span><?php echo count($photos['']); ?></span></h3>
    <div class="photos"><?php foreach ($photos[''] as $p): ?><figure><img src="<?php echo $e($img($p)); ?>" alt=""></figure><?php endforeach; ?></div>
    <?php endif; ?>

    <?php if ($charges && $damages > 0): ?>
    <div class="tot"><span>Damage charged to the tenant</span><span><?php echo $e($currency . ' ' . number_format($damages, 2)); ?></span></div>
    <?php endif; ?>

    <div class="ack">
        <?php if (!empty($insp['tenant_ack_at'])): ?>
        <b><?php echo $e($insp['tenant_ack_name']); ?></b> confirmed on <?php echo $e(date('j M Y, H:i', strtotime($insp['tenant_ack_at']))); ?> that this report is a true record of the unit's condition.
        <?php else: ?>
        The tenant has not yet confirmed this report.
        <?php endif; ?>
        <?php if (!empty($insp['tenant_comment'])): ?><br><b>Tenant's comments:</b> <?php echo nl2br($e($insp['tenant_comment'])); ?><?php endif; ?>
    </div>
    <div class="sign"><div>Inspected by · signature &amp; date</div><div>Tenant · signature &amp; date</div><div>Landlord / agent · signature &amp; date</div></div>
    <p class="muted small" style="margin-top:20px">Generated <?php echo date('d/m/Y H:i'); ?> · <?php echo $e($ref); ?></p>
</div>
</body></html>
<?php
    exit();
}

/* ═══════════════════════════════════════════════════════════════════════
   THE REPORT IN THE APP
   ═══════════════════════════════════════════════════════════════════════ */

$pageTitle = $title . ' — ' . $where;
include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/sidebar.php';
include __DIR__ . '/includes/payroll_hub/styles.php';
$areaNames = array_keys($areas);
?>
<style>
.iv-chip { display:inline-flex; align-items:center; padding:2px 8px; border-radius:6px; font-size:11px; font-weight:700; white-space:nowrap; }
.iv-area { scroll-margin-top:80px; }
.iv-row { display:grid; grid-template-columns:minmax(150px, 1.1fr) minmax(250px, 1.6fr) minmax(200px, 1.4fr); gap:14px; padding:14px 18px; border-bottom:1px solid var(--border); align-items:start; }
.iv-row:last-child { border-bottom:0; }
.iv-row.out { grid-template-columns:minmax(150px, 1fr) minmax(150px, .9fr) minmax(250px, 1.5fr) minmax(200px, 1.3fr); }
.iv-item { font-size:13px; font-weight:600; color:var(--text); }
.iv-rates { display:flex; flex-wrap:wrap; gap:4px; }
.iv-rates label { position:relative; cursor:pointer; }
.iv-rates input { position:absolute; opacity:0; pointer-events:none; }
.iv-rates span { display:inline-block; padding:5px 9px; border-radius:8px; font-size:11.5px; font-weight:600; border:1px solid var(--border); color:var(--text-muted); background:var(--surface); transition:all .12s; }
.iv-rates label:hover span { border-color:var(--border-strong); }
.iv-rates input:checked + span { color:#fff; border-color:transparent; }
.iv-rates input[value="Good"]:checked + span    { background:#16a34a; }
.iv-rates input[value="Fair"]:checked + span    { background:#2563eb; }
.iv-rates input[value="Poor"]:checked + span    { background:#d97706; }
.iv-rates input[value="Damaged"]:checked + span,
.iv-rates input[value="Missing"]:checked + span { background:#dc2626; }
.iv-rates input[value="NA"]:checked + span      { background:#64748b; }
.iv-rates input:focus-visible + span { box-shadow:0 0 0 3px rgba(5,150,105,.3); }
.iv-thumbs { display:flex; flex-wrap:wrap; gap:6px; margin-top:6px; }
.iv-thumb { position:relative; width:64px; height:64px; border-radius:8px; overflow:hidden; border:1px solid var(--border); background:var(--surface-sunk); }
.iv-thumb img { width:100%; height:100%; object-fit:cover; cursor:zoom-in; }
.iv-thumb button { position:absolute; top:2px; right:2px; width:18px; height:18px; border-radius:50%; border:0; background:rgba(15,23,42,.7); color:#fff; font-size:11px; line-height:18px; cursor:pointer; }
.iv-add { display:inline-flex; align-items:center; gap:6px; padding:6px 10px; border-radius:8px; border:1px dashed var(--border-strong); font-size:11.5px; font-weight:600; color:var(--text-muted); cursor:pointer; }
.iv-add:hover { color:var(--text); border-color:#059669; }
.iv-add input { display:none; }
.iv-ready { font-size:11px; color:#047857; font-weight:600; margin-left:6px; }
.iv-base { font-size:12px; color:var(--text-muted); }
.iv-dmg { display:flex; gap:8px; align-items:center; margin-top:8px; }
.iv-dmg[hidden] { display:none; }
.iv-del { border:0; background:none; color:var(--text-subtle); font-size:11px; cursor:pointer; padding:2px 0; }
.iv-del:hover { color:#dc2626; }
.iv-bar { position:sticky; bottom:12px; z-index:20; display:flex; justify-content:space-between; align-items:center; gap:12px; padding:12px 16px; border-radius:14px;
          background:var(--surface); border:1px solid var(--border); box-shadow:0 12px 30px -12px rgba(15,23,42,.35); }
#ivLightbox { position:fixed; inset:0; z-index:9999; background:rgba(2,6,23,.88); display:none; align-items:center; justify-content:center; padding:24px; cursor:zoom-out; }
#ivLightbox img { max-width:100%; max-height:100%; border-radius:10px; }
@media (max-width: 900px) { .iv-row, .iv-row.out { grid-template-columns:1fr; } }
</style>

<form method="POST" action="actions/inspection_actions.php?id=<?php echo $e(urlencode($insp['id'])); ?>" enctype="multipart/form-data" id="ivForm" class="space-y-5 animate-in">
    <input type="hidden" name="action" value="save">
    <input type="hidden" name="id" value="<?php echo $e($insp['id']); ?>">
    <fieldset <?php echo $editable ? '' : 'disabled'; ?> style="border:0;padding:0;margin:0;min-width:0" class="space-y-5">
    <!-- Enter in a field saves, rather than pressing the first photo's remove button -->
    <button type="submit" tabindex="-1" aria-hidden="true" style="position:absolute;left:-9999px;width:1px;height:1px;overflow:hidden">Save</button>

    <div class="ph-head">
        <div class="flex flex-col lg:flex-row lg:items-end justify-between gap-4 relative" style="z-index:1">
            <div>
                <a href="<?php echo in_array($_SESSION['role'] ?? '', ['admin', 'staff'], true) ? 'inspections.php' : 'leases.php'; ?>" class="back">← <?php echo in_array($_SESSION['role'] ?? '', ['admin', 'staff'], true) ? 'Inspections' : 'My lease'; ?></a>
                <h1><?php echo $e($title); ?></h1>
                <div class="meta">
                    <span class="ph-chip" style="background:<?php echo $locked ? '#16a34a' : '#f59e0b'; ?>;color:<?php echo $locked ? '#fff' : '#1c1917'; ?>"><?php echo $locked ? 'Completed' : 'Draft'; ?></span>
                    · <b><?php echo $e($where ?: 'Unit'); ?></b> · <?php echo $e($insp['tenant_name'] ?: 'No tenant'); ?> · <?php echo $e($ref); ?>
                </div>
            </div>
            <div class="ph-actions">
                <a class="ph-act" href="inspection.php?id=<?php echo $e(urlencode($insp['id'])); ?>&print=1" target="_blank">Print report</a>
                <?php if ($isOut && !empty($insp['lease_id']) && $canEdit): ?>
                <a class="ph-act" href="leases.php?deposit_lease=<?php echo $e(urlencode($insp['lease_id'])); ?>">Deposit refund</a>
                <?php endif; ?>
            </div>
        </div>
        <div class="ph-steps relative" style="z-index:1">
            <span class="ph-step <?php echo $rated === count($items) && $items ? 'done' : 'now'; ?>"><i><?php echo $rated === count($items) && $items ? '✓' : '1'; ?></i>Rated <?php echo $rated; ?> of <?php echo count($items); ?></span>
            <span class="ph-step <?php echo $photoCount ? 'done' : ''; ?>"><i><?php echo $photoCount ? '✓' : '2'; ?></i><?php echo $photoCount; ?> photo<?php echo $photoCount === 1 ? '' : 's'; ?></span>
            <span class="ph-step <?php echo !empty($insp['tenant_ack_at']) ? 'done' : ''; ?>"><i><?php echo !empty($insp['tenant_ack_at']) ? '✓' : '3'; ?></i>Tenant confirmed</span>
            <span class="ph-step <?php echo $locked ? 'done' : ''; ?>"><i><?php echo $locked ? '✓' : '4'; ?></i>Completed</span>
        </div>
    </div>

    <?php if (!empty($_GET['success'])): ?><div class="ph-flash ok"><?php echo $e($_GET['success']); ?></div><?php endif; ?>
    <?php if (!empty($_GET['error'])): ?><div class="ph-flash bad"><?php echo $e($_GET['error']); ?></div><?php endif; ?>

    <?php if ($base): ?>
    <div class="ph-flash" style="background:rgba(37,99,235,.07);color:#1d4ed8;border:1px solid rgba(37,99,235,.18)">
        Compared with the move-in report <a href="inspection.php?id=<?php echo $e(urlencode($base['id'])); ?>" target="_blank" style="text-decoration:underline"><?php echo $e(inspectionRef($base)); ?></a>
        of <?php echo $e(date('j M Y', strtotime($base['inspection_date']))); ?>. Its condition and photos are shown beside each line; charge only for damage beyond fair wear and tear.
    </div>
    <?php elseif ($isOut): ?>
    <div class="ph-flash" style="background:rgba(217,119,6,.08);color:#b45309;border:1px solid rgba(217,119,6,.22)">No move-in report was made for this tenancy, so there is nothing to compare with. Rate the unit as you find it and photograph any damage.</div>
    <?php endif; ?>

    <!-- Details -->
    <div class="ph-card">
        <div class="ph-card-h"><div><div class="ph-card-t">Details</div><div class="ph-card-s">When, who, meter readings and keys</div></div></div>
        <div class="p-5 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
            <div><label class="ph-label">Date of inspection</label><input type="date" name="inspection_date" class="field-input" value="<?php echo $e($insp['inspection_date']); ?>"></div>
            <div><label class="ph-label">Inspected by</label><input name="inspector_name" class="field-input" maxlength="150" value="<?php echo $e($insp['inspector_name']); ?>"></div>
            <div><label class="ph-label">Electricity meter reading</label><input name="electricity_reading" class="field-input" maxlength="60" value="<?php echo $e($insp['electricity_reading']); ?>" placeholder="<?php echo $base && $base['electricity_reading'] ? 'At move-in: ' . $e($base['electricity_reading']) : 'e.g. 04512.6 kWh'; ?>"></div>
            <div><label class="ph-label">Water meter reading</label><input name="water_reading" class="field-input" maxlength="60" value="<?php echo $e($insp['water_reading']); ?>" placeholder="<?php echo $base && $base['water_reading'] ? 'At move-in: ' . $e($base['water_reading']) : 'e.g. 00231 m³'; ?>"></div>
            <div class="sm:col-span-2"><label class="ph-label"><?php echo $isOut ? 'Keys returned' : 'Keys handed over'; ?></label><input name="keys_note" class="field-input" maxlength="255" value="<?php echo $e($insp['keys_note']); ?>" placeholder="<?php echo $base && $base['keys_note'] ? 'At move-in: ' . $e($base['keys_note']) : 'e.g. 2 door keys, 1 padlock key, 1 gate remote'; ?>"></div>
            <div>
                <label class="ph-label">Overall condition</label>
                <select name="overall_condition" class="field-input"><option value="">—</option><?php foreach (INSPECTION_RATINGS as $k => [$l]): if ($k === 'NA' || $k === 'Missing') continue; ?><option value="<?php echo $k; ?>" <?php echo $insp['overall_condition'] === $k ? 'selected' : ''; ?>><?php echo $e($l); ?></option><?php endforeach; ?></select>
            </div>
            <div class="flex items-end pb-2"><label class="flex items-center gap-2 text-[13px]" style="color:var(--text)"><input type="checkbox" name="tenant_present" value="1" <?php echo (int)$insp['tenant_present'] ? 'checked' : ''; ?>> Tenant present</label></div>
            <div class="sm:col-span-2 lg:col-span-4"><label class="ph-label">General notes</label><textarea name="general_notes" rows="2" class="field-input" placeholder="Anything that applies to the whole unit — cleanliness, smells, pests, appliances left"><?php echo $e($insp['general_notes']); ?></textarea></div>
            <div class="sm:col-span-2 lg:col-span-4">
                <div class="ph-label">General photos</div>
                <div class="iv-thumbs">
                    <?php foreach ($photos[''] ?? [] as $p): ?>
                    <div class="iv-thumb"><img src="<?php echo $e($img($p)); ?>" data-full="<?php echo $e($img($p, false)); ?>" alt="General photo" loading="lazy">
                        <?php if ($editable): ?><button type="submit" name="delete_photo" value="<?php echo $e($p['id']); ?>" formnovalidate data-confirm="Remove this photo?" title="Remove">×</button><?php endif; ?></div>
                    <?php endforeach; ?>
                    <?php if ($editable): ?><label class="iv-add"><input type="file" name="photos[general][]" accept="image/*" multiple onchange="ivReady(this)">+ Add photos</label><?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <!-- Checklist -->
    <?php foreach ($areas as $area => $list): ?>
    <div class="ph-card overflow-hidden iv-area" id="area-<?php echo $e(md5($area)); ?>">
        <div class="ph-card-h">
            <div class="ph-card-t"><?php echo $e($area); ?></div>
            <span class="ph-card-s"><?php echo count(array_filter($list, fn($i) => !empty($i['condition_rating']))); ?> of <?php echo count($list); ?> rated</span>
        </div>
        <?php foreach ($list as $it):
            $b = $baseItems[mb_strtolower($it['area'] . '|' . $it['item'])] ?? null;
            $key = 'items[' . $it['id'] . ']';
        ?>
        <div class="iv-row <?php echo $base ? 'out' : ''; ?>" id="item-<?php echo $e($it['id']); ?>">
            <div>
                <div class="iv-item"><?php echo $e($it['item']); ?></div>
                <?php if ($editable): ?><button type="submit" class="iv-del" name="delete_item" value="<?php echo $e($it['id']); ?>" formnovalidate data-confirm="Remove “<?php echo $e($it['item']); ?>” from this report?">Remove line</button><?php endif; ?>
            </div>
            <?php if ($base): ?>
            <div class="iv-base">
                <div class="ph-label" style="margin-bottom:4px">At move-in</div>
                <?php echo $chip($b['condition_rating'] ?? null); ?>
                <?php if (!empty($b['notes'])): ?><div class="mt-1"><?php echo $e($b['notes']); ?></div><?php endif; ?>
                <?php if ($b && !empty($basePhotos[$b['id']])): ?><div class="iv-thumbs"><?php foreach ($basePhotos[$b['id']] as $p): ?><div class="iv-thumb" style="width:48px;height:48px"><img src="<?php echo $e($img($p)); ?>" data-full="<?php echo $e($img($p, false)); ?>" alt="At move-in" loading="lazy"></div><?php endforeach; ?></div><?php endif; ?>
                <?php if (!$b): ?><div style="color:var(--text-subtle)">Not on the move-in report</div><?php endif; ?>
            </div>
            <?php endif; ?>
            <div>
                <div class="iv-rates" role="radiogroup" aria-label="Condition of <?php echo $e($it['item']); ?>">
                    <?php foreach (INSPECTION_RATINGS as $k => [$l]): ?>
                    <label><input type="radio" name="<?php echo $e($key); ?>[rating]" value="<?php echo $k; ?>" <?php echo $it['condition_rating'] === $k ? 'checked' : ''; ?> onchange="ivRated(this)"><span><?php echo $e($l); ?></span></label>
                    <?php endforeach; ?>
                </div>
                <input name="<?php echo $e($key); ?>[notes]" class="field-input mt-2" value="<?php echo $e($it['notes']); ?>" placeholder="Notes — e.g. scuff on left wall, tap drips">
                <?php if ($charges): ?>
                <div class="iv-dmg" data-dmg <?php echo (!$it['condition_rating'] || !INSPECTION_RATINGS[$it['condition_rating']][2]) && (float)$it['damage_cost'] <= 0 ? 'hidden' : ''; ?>>
                    <input type="number" step="0.01" min="0" name="<?php echo $e($key); ?>[cost]" class="field-input" style="max-width:150px" value="<?php echo (float)$it['damage_cost'] > 0 ? $e($it['damage_cost']) : ''; ?>" placeholder="Repair cost">
                    <label class="flex items-center gap-1.5 text-[12.5px] whitespace-nowrap" style="color:var(--text)"><input type="checkbox" name="<?php echo $e($key); ?>[charge]" value="1" <?php echo (int)$it['charge_tenant'] ? 'checked' : ''; ?>> Charge tenant</label>
                </div>
                <?php endif; ?>
            </div>
            <div>
                <div class="iv-thumbs" style="margin-top:0">
                    <?php foreach ($photos[$it['id']] ?? [] as $p): ?>
                    <div class="iv-thumb"><img src="<?php echo $e($img($p)); ?>" data-full="<?php echo $e($img($p, false)); ?>" alt="<?php echo $e($it['item']); ?>" loading="lazy">
                        <?php if ($editable): ?><button type="submit" name="delete_photo" value="<?php echo $e($p['id']); ?>" formnovalidate data-confirm="Remove this photo?" title="Remove">×</button><?php endif; ?></div>
                    <?php endforeach; ?>
                    <?php if ($editable): ?><label class="iv-add"><input type="file" name="photos[<?php echo $e($it['id']); ?>][]" accept="image/*" multiple onchange="ivReady(this)">+ Photo</label><?php endif; ?>
                    <?php if (!$editable && empty($photos[$it['id']])): ?><span style="font-size:11.5px;color:var(--text-subtle)">No photos</span><?php endif; ?>
                </div>
            </div>
        </div>
        <?php endforeach; ?>
    </div>
    <?php endforeach; ?>

    <?php if ($editable): ?>
    <div class="ph-card p-5">
        <div class="ph-card-t mb-3">Add a line</div>
        <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 items-end">
            <div><label class="ph-label">Area</label><input name="new_area" class="field-input" list="ivAreas" placeholder="e.g. Kitchen, Store, Garden"></div>
            <datalist id="ivAreas"><?php foreach ($areaNames as $a): ?><option value="<?php echo $e($a); ?>"><?php endforeach; ?></datalist>
            <div><label class="ph-label">Item</label><input name="new_item" class="field-input" placeholder="e.g. Fridge, Curtains, Water tank"></div>
            <div><button type="submit" class="btn-ghost w-full">Add line</button></div>
        </div>
    </div>
    <?php endif; ?>

    <?php if ($charges): ?>
    <!-- Damage -->
    <div class="ph-card overflow-hidden">
        <div class="ph-card-h">
            <div><div class="ph-card-t">Damage charged to the tenant</div><div class="ph-card-s">Lines marked “Charge tenant” with a repair cost. The total is offered as the damages deduction on the deposit refund.</div></div>
            <span class="ph-chip <?php echo $damages > 0 ? 'chip-red' : 'chip-green'; ?>"><?php echo $e($currency . ' ' . number_format($damages, 2)); ?></span>
        </div>
        <?php $charged = array_filter($items, fn($i) => (int)$i['charge_tenant'] === 1); ?>
        <?php if (!$charged): ?>
        <div class="p-5 text-[12.5px]" style="color:var(--text-muted)">Nothing charged. Rate a line Poor, Damaged or Missing to enter a repair cost.</div>
        <?php else: ?>
        <table class="ph-table">
            <thead><tr><th>Area</th><th>Item</th><th>Notes</th><th class="num">Cost</th></tr></thead>
            <tbody>
            <?php foreach ($charged as $c): ?>
            <tr><td><?php echo $e($c['area']); ?></td><td><b style="font-weight:600"><?php echo $e($c['item']); ?></b></td><td style="color:var(--text-muted)"><?php echo $e($c['notes']); ?></td><td class="num"><?php echo number_format((float)$c['damage_cost'], 2); ?></td></tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <!-- Tenant's confirmation (on the inspector's device; a tenant signed in confirms below) -->
    <?php if (!$isTenant): ?>
    <div class="ph-card">
        <div class="ph-card-h"><div><div class="ph-card-t">Tenant's confirmation</div><div class="ph-card-s">Hand the device to the tenant to check the report and confirm it, or note why they did not.</div></div></div>
        <div class="p-5 grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div><label class="ph-label">Tenant's full name</label><input name="tenant_ack_name" class="field-input" maxlength="150" value="<?php echo $e($insp['tenant_ack_name'] ?: ($editable ? '' : '')); ?>" placeholder="<?php echo $e($insp['tenant_name']); ?>"></div>
            <div class="flex items-end pb-2"><label class="flex items-start gap-2 text-[13px]" style="color:var(--text)"><input type="checkbox" name="tenant_ack" value="1" class="mt-0.5" <?php echo !empty($insp['tenant_ack_at']) ? 'checked' : ''; ?>> I have checked this report and it is a true record of the unit's condition.</label></div>
            <div class="sm:col-span-2"><label class="ph-label">Tenant's comments (optional)</label><textarea name="tenant_comment" rows="2" class="field-input" placeholder="Anything the tenant disagrees with or wants noted"><?php echo $e($insp['tenant_comment']); ?></textarea></div>
            <?php if (!empty($insp['tenant_ack_at'])): ?><div class="sm:col-span-2 text-[12px]" style="color:#15803d">Confirmed by <?php echo $e($insp['tenant_ack_name']); ?> on <?php echo $e(date('j M Y, H:i', strtotime($insp['tenant_ack_at']))); ?>.</div><?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
    </fieldset>

    <?php if ($editable): ?>
    <div class="iv-bar">
        <span class="text-[12.5px]" style="color:var(--text-muted)"><b style="color:var(--text)"><?php echo $rated; ?> of <?php echo count($items); ?></b> rated<?php echo $charges ? ' · damage ' . $e($currency . ' ' . number_format($damages, 2)) : ''; ?> · photos upload when you save</span>
        <div class="flex gap-2">
            <button type="submit" class="btn-ghost" name="action" value="delete" formnovalidate data-confirm="The draft and its photos are deleted." data-confirm-title="Delete this draft?" data-confirm-ok="Delete" style="color:#b91c1c">Delete draft</button>
            <button type="submit" class="btn-ghost">Save</button>
            <button type="submit" name="action" value="complete" class="btn-primary" data-confirm="The report is locked once completed. Every line must be rated." data-confirm-title="Complete this report?" data-confirm-ok="Complete" data-confirm-tone="primary">Complete report</button>
        </div>
    </div>
    <?php elseif ($locked && ($_SESSION['role'] ?? '') === 'admin'): ?>
    <div class="flex justify-end">
        <button type="submit" name="action" value="reopen" class="btn-ghost" data-confirm="It can then be changed and must be completed again." data-confirm-title="Reopen this completed report?" data-confirm-ok="Reopen">Reopen for changes</button>
    </div>
    <?php endif; ?>
</form>

<?php if ($isTenant): ?>
<!-- The tenant reviews the report from their own login -->
<div class="ph-card mt-5">
    <div class="ph-card-h"><div><div class="ph-card-t">Your confirmation</div><div class="ph-card-s">Check each room and the photos. Confirm the report, or tell us what you disagree with.</div></div></div>
    <div class="p-5">
        <?php if (!empty($insp['tenant_comment'])): ?><div class="text-[12.5px] mb-3" style="color:var(--text-muted)"><b style="color:var(--text)">Comments on file:</b><br><?php echo nl2br($e($insp['tenant_comment'])); ?></div><?php endif; ?>
        <?php if (!empty($insp['tenant_ack_at'])): ?>
        <div class="ph-flash ok">You confirmed this report on <?php echo $e(date('j M Y, H:i', strtotime($insp['tenant_ack_at']))); ?>.</div>
        <?php elseif (!$locked): ?>
        <div class="text-[13px]" style="color:var(--text-muted)">The inspector is still completing this report. You can confirm it once it is finished.</div>
        <?php else: ?>
        <form method="POST" action="actions/inspection_actions.php?id=<?php echo $e(urlencode($insp['id'])); ?>" class="space-y-3">
            <input type="hidden" name="action" value="tenant_ack">
            <input type="hidden" name="id" value="<?php echo $e($insp['id']); ?>">
            <div><label class="ph-label">Comments (needed if you disagree)</label><textarea name="tenant_comment" rows="3" class="field-input" maxlength="2000" placeholder="e.g. The crack in the bathroom tile was there when I moved in"></textarea></div>
            <div class="flex flex-wrap gap-2 justify-end">
                <button type="submit" name="decision" value="dispute" class="btn-ghost">I disagree — send my comments</button>
                <button type="submit" name="decision" value="agree" class="btn-primary" data-confirm="You confirm this report is a true record of the unit's condition." data-confirm-title="Confirm the report?" data-confirm-ok="Confirm" data-confirm-tone="primary">Confirm the report</button>
            </div>
        </form>
        <?php endif; ?>
    </div>
</div>
<?php endif; ?>

<div id="ivLightbox" onclick="this.style.display='none'"><img alt=""></div>
<script>
function ivReady(input) {
    var n = input.files ? input.files.length : 0, tag = input.parentNode.querySelector('.iv-ready');
    if (!tag) { tag = document.createElement('span'); tag.className = 'iv-ready'; input.parentNode.appendChild(tag); }
    tag.textContent = n ? n + ' ready' : '';
}
function ivRated(radio) {
    var row = radio.closest('.iv-row'), dmg = row && row.querySelector('[data-dmg]');
    if (dmg && ['Poor', 'Damaged', 'Missing'].indexOf(radio.value) !== -1) dmg.hidden = false;
}
document.addEventListener('click', function (e) {
    var img = e.target.closest && e.target.closest('.iv-thumb img');
    if (!img) return;
    var box = document.getElementById('ivLightbox');
    box.querySelector('img').src = img.getAttribute('data-full');
    box.style.display = 'flex';
});
document.addEventListener('keydown', function (e) { if (e.key === 'Escape') document.getElementById('ivLightbox').style.display = 'none'; });
</script>

<?php include __DIR__ . '/includes/footer.php'; ?>
