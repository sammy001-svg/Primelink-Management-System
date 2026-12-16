<?php
/**
 * Landlord statement actions — Primelink Management System
 *
 * save_remarks  the notes staff type against each house on a monthly
 *               statement ("locked", "follow up", "send balance"…)
 */

require_once __DIR__ . '/../includes/auth.php';
requireLogin();
require_once __DIR__ . '/../includes/landlord_schedule.php';
require_once __DIR__ . '/../includes/audit.php';

if (!in_array($_SESSION['role'] ?? '', ['admin', 'staff'], true)) {
    header('Location: ../dashboard.php?error=unauthorized');
    exit();
}
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Location: ../landlords.php');
    exit();
}

// Only ever return to a page of this application
$redirect = (string)($_POST['_redirect'] ?? '');
if (!preg_match('/^[a-z_]+\.php(\?[^\s<>"\'\\\\]*)?$/i', $redirect)) $redirect = 'landlords.php';

$action = $_POST['action'] ?? '';

if ($action === 'save_remarks') {
    $period  = schedulePeriod($_POST['period'] ?? '')['code'];   // month, quarter or year
    $remarks = is_array($_POST['remarks'] ?? null) ? $_POST['remarks'] : [];

    try {
        $saved = saveScheduleRemarks($pdo, $remarks, $period, $_SESSION['user_id'] ?? null);
        logAction($pdo, 'statement_remarks_saved', 'Landlords', $period, $saved . ' remark(s) for ' . $period);
    } catch (PDOException $e) {
        error_log('landlord statement remarks: ' . $e->getMessage());
        header('Location: ../' . $redirect . (str_contains($redirect, '?') ? '&' : '?') . 'error=' . urlencode('Remarks could not be saved.'));
        exit();
    }

    header('Location: ../' . $redirect . (str_contains($redirect, '?') ? '&' : '?') . 'saved=1');
    exit();
}

header('Location: ../' . $redirect);
exit();
