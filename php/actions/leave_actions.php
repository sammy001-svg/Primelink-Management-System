<?php
/**
 * Leave actions — Primelink Management System
 *
 *   apply_leave · approve_leave · reject_leave · cancel_leave
 *   adjust_balance · save_leave_type · delete_leave_type · save_holidays
 *
 * Pages that include this file (leave.php, hr_employee.php) get the leave
 * functions and tables; actions run only when the form posts here.
 */

require_once __DIR__ . '/../includes/auth.php';
requireRole(['admin', 'staff']);
require_once __DIR__ . '/../includes/audit.php';
require_once __DIR__ . '/../includes/leave_lib.php';

ensureLeaveTables($pdo);

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') !== realpath(__FILE__) || $_SERVER['REQUEST_METHOD'] !== 'POST') return;

function leavePost(string $k, string $def = ''): string { return trim((string)($_POST[$k] ?? $def)); }

/**
 * Back to the page the form came from. Forms give it relative to php/
 * ("leave.php?tab=…"); only pages of this app are accepted.
 */
function leaveBack(): string {
    $r = preg_replace('#^(\.\./)+#', '', trim((string)($_POST['_redirect'] ?? '')));
    if (!preg_match('/^[a-z0-9_]+\.php(\?[^\s<>"\'\\\\]*)?$/i', (string)$r)) $r = 'leave.php';
    return '../' . $r;
}

/**
 * Redirect with a message. A page that names its own success code (the HR
 * record does) keeps it; an error replaces it.
 */
function leaveFlash(string $url, string $type, string $msg): void {
    if ($type === 'success' && preg_match('/[?&]success=/', $url)) { header('Location: ' . $url); exit(); }
    $url = rtrim(preg_replace('/([?&])(success|error)=[^&]*&?/', '$1', $url), '?&');
    header('Location: ' . $url . (str_contains($url, '?') ? '&' : '?') . $type . '=' . urlencode($msg));
    exit();
}

$redirect   = leaveBack();
$action     = leavePost('action');
$canApprove = leaveCanApprove($pdo);
$myEmp      = leaveMyEmployeeId($pdo);
$pluralDays = fn(int $n) => $n . ' working day' . ($n === 1 ? '' : 's');

function leaveLoad(PDO $pdo, string $id): ?array {
    $st = $pdo->prepare("SELECT la.*, lt.name AS lt_name, lt.days_per_year, lt.requires_approval, e.full_name
                         FROM leave_applications la JOIN leave_types lt ON lt.id = la.leave_type_id JOIN employees e ON e.id = la.employee_id
                         WHERE la.id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/* ── Apply ─────────────────────────────────────────────────────────────── */
if ($action === 'apply_leave') {
    $empId  = leavePost('employee_id');
    $typeId = leavePost('leave_type_id');
    $from   = leavePost('start_date');
    $to     = leavePost('end_date');

    // Someone who cannot approve leave applies only for themselves
    if (!$canApprove) {
        if (!$myEmp) leaveFlash($redirect, 'error', 'Your login is not linked to an employee record (the email addresses must match). Ask HR to apply for you.');
        $empId = $myEmp;
    }
    if (!$empId || !$typeId || !strtotime($from) || !strtotime($to)) leaveFlash($redirect, 'error', 'Choose the employee, the type of leave and the dates.');
    if ($to < $from) leaveFlash($redirect, 'error', 'The last day is before the first.');

    $emp = $pdo->prepare("SELECT id, full_name, status FROM employees WHERE id = ?");
    $emp->execute([$empId]);
    $emp = $emp->fetch();
    if (!$emp || $emp['status'] === 'Terminated') leaveFlash($redirect, 'error', 'That employee is not on the staff list.');

    $lt = $pdo->prepare("SELECT * FROM leave_types WHERE id = ?");
    $lt->execute([$typeId]);
    $lt = $lt->fetch();
    if (!$lt) leaveFlash($redirect, 'error', 'Leave type not found.');

    $days = leaveWorkingDays($pdo, $from, $to);
    if ($days < 1) leaveFlash($redirect, 'error', 'Those dates are all weekends or public holidays — there are no working days to take.');
    if ((int)date('Y', strtotime($from)) !== (int)date('Y', strtotime($to))) {
        leaveFlash($redirect, 'error', 'Leave crossing into a new year is recorded as two requests, one for each year, so each comes off the right year\'s balance.');
    }
    if ($clash = leaveOverlap($pdo, $empId, $from, $to)) {
        leaveFlash($redirect, 'error', "{$emp['full_name']} already has {$clash['lt_name']} ({$clash['status']}) from " . date('j M', strtotime($clash['start_date']))
            . ' to ' . date('j M Y', strtotime($clash['end_date'])) . ' — the dates overlap.');
    }

    $year = (int)date('Y', strtotime($from));
    if ((int)$lt['days_per_year'] > 0) {
        $bal = leaveBalance($pdo, $empId, $typeId, $year);
        if ($days > $bal['available']) {
            leaveFlash($redirect, 'error', "Not enough {$lt['name']}: " . $pluralDays(max(0, $bal['available'])) . ' free'
                . ($bal['pending'] ? " ({$bal['pending']} waiting for approval)" : '') . ', ' . $pluralDays($days) . ' asked for.');
        }
    }

    $relief = leavePost('relief_employee_id');
    $auto   = !(int)$lt['requires_approval'];
    $id     = generateUUID();
    $pdo->prepare("INSERT INTO leave_applications (id, employee_id, leave_type_id, start_date, end_date, days_requested, reason, status,
                          relief_employee_id, contact_while_away, applied_by, reviewed_by, reviewed_at)
                   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
        ->execute([$id, $empId, $typeId, $from, $to, $days, leavePost('reason') ?: null, $auto ? 'Approved' : 'Pending',
                   $relief !== '' && $relief !== $empId ? $relief : null, mb_substr(leavePost('contact_while_away'), 0, 120) ?: null,
                   $_SESSION['user_id'] ?? null, $auto ? 'Approved automatically' : null, $auto ? date('Y-m-d H:i:s') : null]);
    if ($auto && (int)$lt['days_per_year'] > 0) {
        $pdo->prepare("UPDATE leave_balances SET used = used + ? WHERE employee_id = ? AND leave_type_id = ? AND year = ?")
            ->execute([$days, $empId, $typeId, $year]);
    }
    logAction($pdo, 'create', 'hr', $empId, "{$lt['name']} requested: {$from} to {$to} ({$days} days)");
    leaveFlash($redirect, 'success', "{$lt['name']} for {$emp['full_name']}: " . $pluralDays($days) . ($auto ? ' — approved.' : ' — waiting for approval.'));
}

/* ── Approve ───────────────────────────────────────────────────────────── */
if ($action === 'approve_leave') {
    if (!$canApprove) leaveFlash($redirect, 'error', 'Approving leave needs the Leave edit permission.');
    $app = leaveLoad($pdo, leavePost('application_id'));
    if (!$app || $app['status'] !== 'Pending') leaveFlash($redirect, 'error', 'That request is no longer waiting for approval.');

    if ($clash = leaveOverlap($pdo, $app['employee_id'], $app['start_date'], $app['end_date'], $app['id'])) {
        if ($clash['status'] === 'Approved') {
            leaveFlash($redirect, 'error', "{$app['full_name']} already has approved {$clash['lt_name']} on some of these days.");
        }
    }
    $year = (int)date('Y', strtotime($app['start_date']));
    if ((int)$app['days_per_year'] > 0) {
        $bal = leaveBalance($pdo, $app['employee_id'], $app['leave_type_id'], $year, $app['id']);
        if ((int)$app['days_requested'] > $bal['remaining']) {
            leaveFlash($redirect, 'error', "{$app['full_name']} has only " . $pluralDays(max(0, $bal['remaining'])) . " of {$app['lt_name']} left. "
                . 'Adjust the entitlement on the Balances tab, or reject and ask for fewer days.');
        }
    }

    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE leave_applications SET status = 'Approved', reviewed_by = ?, reviewed_at = NOW(), review_notes = ? WHERE id = ? AND status = 'Pending'")
            ->execute([leaveUserName($pdo), leavePost('review_notes') ?: null, $app['id']]);
        if ((int)$app['days_per_year'] > 0) {
            $pdo->prepare("UPDATE leave_balances SET used = used + ? WHERE employee_id = ? AND leave_type_id = ? AND year = ?")
                ->execute([$app['days_requested'], $app['employee_id'], $app['leave_type_id'], $year]);
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        leaveFlash($redirect, 'error', 'The approval could not be saved.');
    }
    logAction($pdo, 'approve', 'hr', $app['id'], "Leave approved: {$app['full_name']}, {$app['days_requested']} days {$app['lt_name']}");
    leaveFlash($redirect, 'success', "{$app['lt_name']} approved for {$app['full_name']} — " . $pluralDays((int)$app['days_requested']) . '.');
}

/* ── Reject ────────────────────────────────────────────────────────────── */
if ($action === 'reject_leave') {
    if (!$canApprove) leaveFlash($redirect, 'error', 'Rejecting leave needs the Leave edit permission.');
    $app = leaveLoad($pdo, leavePost('application_id'));
    if (!$app || $app['status'] !== 'Pending') leaveFlash($redirect, 'error', 'That request is no longer waiting for approval.');
    $pdo->prepare("UPDATE leave_applications SET status = 'Rejected', reviewed_by = ?, reviewed_at = NOW(), review_notes = ? WHERE id = ? AND status = 'Pending'")
        ->execute([leaveUserName($pdo), leavePost('review_notes') ?: null, $app['id']]);
    logAction($pdo, 'reject', 'hr', $app['id'], "Leave rejected: {$app['full_name']}");
    leaveFlash($redirect, 'success', "Request from {$app['full_name']} rejected.");
}

/* ── Cancel: the employee themselves, or an approver ───────────────────── */
if ($action === 'cancel_leave') {
    $app = leaveLoad($pdo, leavePost('application_id'));
    if (!$app || !in_array($app['status'], ['Pending', 'Approved'], true)) leaveFlash($redirect, 'error', 'That request cannot be cancelled.');
    if (!$canApprove && $app['employee_id'] !== $myEmp) leaveFlash($redirect, 'error', 'Only HR or the employee can cancel this leave.');

    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE leave_applications SET status = 'Cancelled', cancelled_at = NOW() WHERE id = ?")->execute([$app['id']]);
        if ($app['status'] === 'Approved' && (int)$app['days_per_year'] > 0) {
            $pdo->prepare("UPDATE leave_balances SET used = GREATEST(0, used - ?) WHERE employee_id = ? AND leave_type_id = ? AND year = ?")
                ->execute([$app['days_requested'], $app['employee_id'], $app['leave_type_id'], (int)date('Y', strtotime($app['start_date']))]);
        }
        $pdo->commit();
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        leaveFlash($redirect, 'error', 'The leave could not be cancelled.');
    }
    logAction($pdo, 'cancel', 'hr', $app['id'], "Leave cancelled: {$app['full_name']}");
    leaveFlash($redirect, 'success', "{$app['lt_name']} for {$app['full_name']} cancelled" . ($app['status'] === 'Approved' && (int)$app['days_per_year'] > 0 ? ' and the days returned to the balance.' : '.'));
}

/* ── Entitlement for a year ────────────────────────────────────────────── */
if ($action === 'adjust_balance') {
    if (!$canApprove) leaveFlash($redirect, 'error', 'Changing balances needs the Leave edit permission.');
    $empId  = leavePost('employee_id');
    $typeId = leavePost('leave_type_id');
    $year   = (int)leavePost('year', date('Y'));
    $ent    = max(0, min(366, (int)leavePost('entitlement')));
    if (!$empId || !$typeId || $year < 2000) leaveFlash($redirect, 'error', 'Choose the employee and the type of leave.');
    seedBalances($pdo, $empId, $year);
    $pdo->prepare("UPDATE leave_balances SET entitlement = ? WHERE employee_id = ? AND leave_type_id = ? AND year = ?")
        ->execute([$ent, $empId, $typeId, $year]);
    logAction($pdo, 'adjust', 'hr', $empId, "Leave entitlement set to {$ent} days for {$year}" . (leavePost('note') !== '' ? ': ' . leavePost('note') : ''));
    leaveFlash($redirect, 'success', "Entitlement set to {$ent} days for {$year}.");
}

/* ── Leave types ───────────────────────────────────────────────────────── */
if ($action === 'save_leave_type') {
    if (!$canApprove) leaveFlash($redirect, 'error', 'Managing leave types needs the Leave edit permission.');
    $id    = leavePost('type_id');
    $name  = mb_substr(leavePost('name'), 0, 100);
    $color = array_key_exists(leavePost('color'), LEAVE_COLORS) ? leavePost('color') : 'green';
    if ($name === '') leaveFlash($redirect, 'error', 'Give the leave type a name.');
    $vals = [$name, max(0, (int)leavePost('days_per_year')), $color, leavePost('carry_forward') === '1' ? 1 : 0,
             leavePost('requires_approval') === '1' ? 1 : 0, (int)leavePost('sort_order', '0'), leavePost('is_paid') === '1' ? 1 : 0,
             mb_substr(leavePost('description'), 0, 255) ?: null];
    if ($id !== '') {
        $pdo->prepare("UPDATE leave_types SET name = ?, days_per_year = ?, color = ?, carry_forward = ?, requires_approval = ?, sort_order = ?, is_paid = ?, description = ? WHERE id = ?")
            ->execute(array_merge($vals, [$id]));
    } else {
        $pdo->prepare("INSERT INTO leave_types (name, days_per_year, color, carry_forward, requires_approval, sort_order, is_paid, description, id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute(array_merge($vals, [generateUUID()]));
    }
    leaveFlash($redirect, 'success', "{$name} saved. New entitlements apply to balances not yet started; adjust existing ones on the Balances tab.");
}

if ($action === 'delete_leave_type') {
    if (!$canApprove) leaveFlash($redirect, 'error', 'Managing leave types needs the Leave edit permission.');
    $id = leavePost('type_id');
    $used = $pdo->prepare("SELECT COUNT(*) FROM leave_applications WHERE leave_type_id = ?");
    $used->execute([$id]);
    if ((int)$used->fetchColumn() > 0) leaveFlash($redirect, 'error', 'This leave type has requests on record, so it cannot be deleted — that would erase leave history.');
    $pdo->prepare("DELETE FROM leave_balances WHERE leave_type_id = ?")->execute([$id]);
    $pdo->prepare("DELETE FROM leave_types WHERE id = ?")->execute([$id]);
    leaveFlash($redirect, 'success', 'Leave type deleted.');
}

/* ── Public holidays that move (Idd) or are declared ───────────────────── */
if ($action === 'save_holidays') {
    if (!$canApprove) leaveFlash($redirect, 'error', 'Managing holidays needs the Leave edit permission.');
    $lines = [];
    foreach (preg_split('/\R/', (string)($_POST['holidays'] ?? '')) as $line) {
        if (preg_match('/^\s*(\d{4}-\d{2}-\d{2})\s*(.{0,60})/', $line, $m) && strtotime($m[1])) $lines[] = $m[1] . ' ' . trim($m[2]);
    }
    sort($lines);
    setSetting($pdo, 'leave_extra_holidays', implode("\n", array_unique($lines)));
    leaveFlash($redirect, 'success', count($lines) . ' extra holiday' . (count($lines) === 1 ? '' : 's') . ' saved. Leave requests from now on leave them out.');
}

leaveFlash($redirect, 'error', 'Unknown action.');
