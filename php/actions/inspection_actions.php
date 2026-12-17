<?php
/**
 * Inspection actions — Primelink Management System
 *
 *   create      start a move-in, move-out or routine inspection for a lease
 *   save        ratings, notes, damage, meter readings, photos; add or remove lines
 *   complete    lock the report (every line rated), with the tenant's acknowledgement
 *   reopen      unlock a completed report (admins)
 *   delete      a draft, with its photos
 */

require_once __DIR__ . '/../includes/auth.php';
requireRole(['admin', 'staff']);
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/inspections.php';
ensureInspectionSchema($pdo);

function inBack(string $url, string $type, string $msg): void {
    header('Location: ' . $url . (str_contains($url, '?') ? '&' : '?') . $type . '=' . urlencode($msg));
    exit();
}
function inPost(string $k): string { return trim((string)($_POST[$k] ?? '')); }

// Photos too big to send together arrive as an empty request
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
    $back = !empty($_GET['id']) ? '../inspection.php?id=' . urlencode((string)$_GET['id']) : '../inspections.php';
    inBack($back, 'error', 'The photos were too large to send in one go. Add fewer at a time.');
}
if (!inspectionCanEdit($pdo)) inBack('../inspections.php', 'error', 'Changing inspections needs the Leases edit permission.');

$action = inPost('action');
$userId = $_SESSION['user_id'] ?? null;

/* ── Start an inspection ───────────────────────────────────────────────── */
if ($action === 'create') {
    $kind = array_key_exists(inPost('kind'), INSPECTION_KINDS) ? inPost('kind') : 'move_in';
    $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', inPost('inspection_date')) ? inPost('inspection_date') : date('Y-m-d');
    $st = $pdo->prepare("SELECT l.*, u.unit_type, u.property_id AS unit_property, t.full_name
                         FROM leases l LEFT JOIN units u ON u.id = l.unit_id LEFT JOIN tenants t ON t.id = l.tenant_id WHERE l.id = ?");
    $st->execute([inPost('lease_id')]);
    $lease = $st->fetch();
    if (!$lease) inBack('../inspections.php', 'error', 'Choose the lease to inspect.');

    // One move-in and one move-out per tenancy: open the one already started
    if ($kind !== 'routine') {
        $ex = $pdo->prepare("SELECT id FROM unit_inspections WHERE lease_id = ? AND kind = ? LIMIT 1");
        $ex->execute([$lease['id'], $kind]);
        if ($id = $ex->fetchColumn()) inBack('../inspection.php?id=' . urlencode((string)$id), 'success', 'This tenancy already has a ' . strtolower(INSPECTION_KINDS[$kind]) . ' — opened it.');
    }

    $baseline = $kind === 'move_in' ? null : inspectionBaseline($pdo, $lease['id'], $lease['unit_id']);
    $rows = [];
    if ($baseline) {
        foreach (inspectionItems($pdo, $baseline['id']) as $b) $rows[] = [$b['area'], $b['item']];
    }
    if (!$rows) $rows = inspectionTemplate($lease['unit_type'] ?? '');

    $id = generateUUID();
    $pdo->beginTransaction();
    try {
        $pdo->prepare("INSERT INTO unit_inspections (id, lease_id, unit_id, property_id, tenant_id, kind, inspection_date, baseline_id, inspector_name, created_by)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$id, $lease['id'], $lease['unit_id'], $lease['property_id'] ?: $lease['unit_property'], $lease['tenant_id'], $kind, $date,
                       $baseline['id'] ?? null, auditActorName($pdo), $userId]);
        $ins = $pdo->prepare("INSERT INTO unit_inspection_items (id, inspection_id, area, item, sort_order) VALUES (?, ?, ?, ?, ?)");
        foreach ($rows as $i => [$area, $item]) $ins->execute([generateUUID(), $id, $area, $item, $i]);
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        inBack('../inspections.php', 'error', 'The inspection could not be started: ' . $ex->getMessage());
    }
    logAction($pdo, 'inspection_started', 'Inspections', $id, INSPECTION_KINDS[$kind] . " started for {$lease['full_name']}");
    inBack('../inspection.php?id=' . urlencode($id), 'success', INSPECTION_KINDS[$kind] . ' started' . ($baseline ? ', with the move-in report alongside for comparison.' : '. Rate each line, add photos, then complete it.'));
}

/* Everything else works on one report */
$insp = inspectionFind($pdo, inPost('id'));
if (!$insp) inBack('../inspections.php', 'error', 'Inspection not found.');
$back = '../inspection.php?id=' . urlencode($insp['id']);
$locked = $insp['status'] === 'Completed';

/* ── Save: details, lines, photos ──────────────────────────────────────── */
if ($action === 'save' || $action === 'complete') {
    if ($locked) inBack($back, 'error', 'This report is completed and locked.');
    $items   = inspectionItems($pdo, $insp['id']);
    $byId    = array_column($items, null, 'id');
    $posted  = (array)($_POST['items'] ?? []);
    $charges = $insp['kind'] !== 'move_in';
    $notes   = [];

    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE unit_inspections SET inspection_date = ?, inspector_name = ?, tenant_present = ?, electricity_reading = ?, water_reading = ?,
                              keys_note = ?, overall_condition = ?, general_notes = ?, tenant_ack_name = ?, tenant_comment = ? WHERE id = ?")
            ->execute([preg_match('/^\d{4}-\d{2}-\d{2}$/', inPost('inspection_date')) ? inPost('inspection_date') : $insp['inspection_date'],
                       mb_substr(inPost('inspector_name'), 0, 150) ?: null, inPost('tenant_present') === '1' ? 1 : 0,
                       mb_substr(inPost('electricity_reading'), 0, 60) ?: null, mb_substr(inPost('water_reading'), 0, 60) ?: null,
                       mb_substr(inPost('keys_note'), 0, 255) ?: null, array_key_exists(inPost('overall_condition'), INSPECTION_RATINGS) ? inPost('overall_condition') : null,
                       inPost('general_notes') ?: null, mb_substr(inPost('tenant_ack_name'), 0, 150) ?: null, inPost('tenant_comment') ?: null, $insp['id']]);

        $upd = $pdo->prepare("UPDATE unit_inspection_items SET condition_rating = ?, notes = ?, damage_cost = ?, charge_tenant = ? WHERE id = ? AND inspection_id = ?");
        foreach ($posted as $itemId => $v) {
            if (!isset($byId[$itemId]) || !is_array($v)) continue;
            $rating = array_key_exists((string)($v['rating'] ?? ''), INSPECTION_RATINGS) ? (string)$v['rating'] : null;
            $cost   = $charges ? max(0.0, round((float)($v['cost'] ?? 0), 2)) : 0.0;
            $charge = $charges && !empty($v['charge']) && $cost > 0 ? 1 : 0;
            $upd->execute([$rating, trim((string)($v['notes'] ?? '')) ?: null, $cost, $charge, $itemId, $insp['id']]);
        }

        // A new line
        if (inPost('new_item') !== '') {
            $area = inPost('new_area') !== '' ? mb_substr(inPost('new_area'), 0, 80) : 'Other';
            $max  = $items ? max(array_column($items, 'sort_order')) + 1 : 0;
            // Keep it with its area
            foreach ($items as $it) if ($it['area'] === $area) $max = max($max, (int)$it['sort_order']);
            $pdo->prepare("UPDATE unit_inspection_items SET sort_order = sort_order + 1 WHERE inspection_id = ? AND sort_order > ?")->execute([$insp['id'], $max]);
            $pdo->prepare("INSERT INTO unit_inspection_items (id, inspection_id, area, item, sort_order) VALUES (?, ?, ?, ?, ?)")
                ->execute([generateUUID(), $insp['id'], $area, mb_substr(inPost('new_item'), 0, 120), $max + 1]);
            $notes[] = 'line added';
        }
        // A line removed
        if (inPost('delete_item') !== '' && isset($byId[inPost('delete_item')])) {
            $ph = $pdo->prepare("SELECT file_name FROM unit_inspection_photos WHERE item_id = ?");
            $ph->execute([inPost('delete_item')]);
            $gone = $ph->fetchAll(PDO::FETCH_COLUMN);
            $pdo->prepare("DELETE FROM unit_inspection_photos WHERE item_id = ?")->execute([inPost('delete_item')]);
            $pdo->prepare("DELETE FROM unit_inspection_items WHERE id = ? AND inspection_id = ?")->execute([inPost('delete_item'), $insp['id']]);
            foreach ($gone as $f) inspectionDeletePhotoFiles($f);
            $notes[] = 'line removed';
        }
        // A photo removed
        if (inPost('delete_photo') !== '') {
            $ph = $pdo->prepare("SELECT file_name FROM unit_inspection_photos WHERE id = ? AND inspection_id = ?");
            $ph->execute([inPost('delete_photo'), $insp['id']]);
            if ($f = $ph->fetchColumn()) {
                $pdo->prepare("DELETE FROM unit_inspection_photos WHERE id = ?")->execute([inPost('delete_photo')]);
                inspectionDeletePhotoFiles((string)$f);
                $notes[] = 'photo removed';
            }
        }

        // New photos: photos[<item id>][] and photos[general][]
        $failed = [];
        $added  = 0;
        if (!empty($_FILES['photos']['name']) && is_array($_FILES['photos']['name'])) {
            $phIns = $pdo->prepare("INSERT INTO unit_inspection_photos (id, inspection_id, item_id, file_name, caption, width, height, uploaded_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            foreach ($_FILES['photos']['name'] as $key => $names) {
                $itemId = $key === 'general' ? null : (string)$key;
                if ($itemId !== null && !isset($byId[$itemId])) continue;
                $list = inspectionFileList([
                    'name' => $_FILES['photos']['name'][$key], 'type' => $_FILES['photos']['type'][$key], 'tmp_name' => $_FILES['photos']['tmp_name'][$key],
                    'error' => $_FILES['photos']['error'][$key], 'size' => $_FILES['photos']['size'][$key],
                ]);
                foreach ($list as $f) {
                    $r = inspectionStorePhoto($f);
                    if (is_string($r)) { $failed[] = mb_substr((string)$f['name'], 0, 40) . ' ' . $r; continue; }
                    $caption = $itemId ? $byId[$itemId]['area'] . ' — ' . $byId[$itemId]['item'] : 'General';
                    $phIns->execute([generateUUID(), $insp['id'], $itemId, $r[0], $caption, $r[1], $r[2], $userId]);
                    $added++;
                }
            }
        }
        if ($added) $notes[] = $added . ' photo' . ($added === 1 ? '' : 's') . ' added';

        $fresh = inspectionItems($pdo, $insp['id']);
        $pdo->prepare("UPDATE unit_inspections SET damages_total = ? WHERE id = ?")->execute([inspectionDamageTotal($fresh), $insp['id']]);
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        inBack($back, 'error', 'The inspection was not saved: ' . $ex->getMessage());
    }

    if ($action === 'complete') {
        $unrated = array_filter(inspectionItems($pdo, $insp['id']), fn($i) => empty($i['condition_rating']));
        if ($unrated) inBack($back, 'error', 'Saved, but ' . count($unrated) . ' line' . (count($unrated) === 1 ? ' is' : 's are') . ' not rated yet. Rate every line (N/A where it does not apply) to complete the report.');
        $ack = inPost('tenant_ack') === '1' && inPost('tenant_ack_name') !== '';
        $pdo->prepare("UPDATE unit_inspections SET status = 'Completed', completed_at = NOW(), completed_by = ?, tenant_ack_at = " . ($ack ? 'NOW()' : 'NULL') . " WHERE id = ?")
            ->execute([$userId, $insp['id']]);
        $again = inspectionFind($pdo, $insp['id']);
        logAction($pdo, 'inspection_completed', 'Inspections', $insp['id'], INSPECTION_KINDS[$insp['kind']] . " completed for {$insp['tenant_name']}, unit {$insp['unit_number']}"
            . ((float)$again['damages_total'] > 0 ? ' — damages charged KSh ' . number_format((float)$again['damages_total'], 2) : ''));
        inBack($back, 'success', 'Report completed and locked.' . ($insp['kind'] === 'move_out' && (float)$again['damages_total'] > 0
            ? ' Damages of KSh ' . number_format((float)$again['damages_total'], 2) . ' will be offered as the damages deduction when the deposit refund is processed.' : ''));
    }
    if ($failed) inBack($back, 'error', 'Saved, but some photos were not added: ' . implode('; ', array_slice($failed, 0, 4)) . (count($failed) > 4 ? '…' : '') . '.');
    inBack($back, 'success', 'Saved' . ($notes ? ' — ' . implode(', ', $notes) : '') . '.');
}

/* ── Unlock ────────────────────────────────────────────────────────────── */
if ($action === 'reopen') {
    if (($_SESSION['role'] ?? '') !== 'admin') inBack($back, 'error', 'Only an administrator can reopen a completed report.');
    $pdo->prepare("UPDATE unit_inspections SET status = 'Draft', completed_at = NULL, completed_by = NULL WHERE id = ?")->execute([$insp['id']]);
    logAction($pdo, 'inspection_reopened', 'Inspections', $insp['id'], INSPECTION_KINDS[$insp['kind']] . ' reopened for changes: ' . inPost('reason'));
    inBack($back, 'success', 'Report reopened for changes.');
}

/* ── Delete a draft ────────────────────────────────────────────────────── */
if ($action === 'delete') {
    if ($locked) inBack($back, 'error', 'A completed report cannot be deleted.');
    $ph = $pdo->prepare("SELECT file_name FROM unit_inspection_photos WHERE inspection_id = ?");
    $ph->execute([$insp['id']]);
    $files = $ph->fetchAll(PDO::FETCH_COLUMN);
    $pdo->prepare("DELETE FROM unit_inspections WHERE id = ?")->execute([$insp['id']]);
    foreach ($files as $f) inspectionDeletePhotoFiles((string)$f);
    logAction($pdo, 'inspection_deleted', 'Inspections', $insp['id'], 'Draft ' . strtolower(INSPECTION_KINDS[$insp['kind']]) . " deleted for {$insp['tenant_name']}");
    inBack('../inspections.php', 'success', 'Draft deleted.');
}

inBack($back, 'error', 'Unknown action.');
