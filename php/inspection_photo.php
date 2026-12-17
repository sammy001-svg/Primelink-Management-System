<?php
/**
 * An inspection photo — Primelink Management System
 *
 *   ?id=<photo id>            the picture
 *   ?id=<photo id>&thumb=1    its thumbnail
 *
 * Only staff, the tenant and the landlord of the property see it.
 */

require_once __DIR__ . '/includes/auth.php';
requireLogin();
require_once __DIR__ . '/includes/inspections.php';

$st = $pdo->prepare("SELECT * FROM unit_inspection_photos WHERE id = ?");
try {
    $st->execute([(string)($_GET['id'] ?? '')]);
    $photo = $st->fetch();
} catch (PDOException $e) {
    $photo = null;
}
$insp = $photo ? inspectionFind($pdo, (string)$photo['inspection_id']) : null;
if (!$photo || !$insp || !inspectionCanView($pdo, $insp)) { http_response_code(404); exit('Not found'); }

$dir  = inspectionPhotoDir();
$file = basename((string)$photo['file_name']);
$path = $dir . '/' . $file;
if (!empty($_GET['thumb'])) {
    $thumb = $dir . '/' . pathinfo($file, PATHINFO_FILENAME) . '_t.jpg';
    if (is_file($thumb)) $path = $thumb;
}
if (!is_file($path)) { http_response_code(404); exit('Not found'); }

$types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
header('Content-Type: ' . ($types[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
header('Content-Length: ' . filesize($path));
header_remove('Pragma');   // the session's no-cache would stop the browser keeping the picture
header_remove('Expires');
header('Cache-Control: private, max-age=86400');
header('X-Content-Type-Options: nosniff');
header('Content-Disposition: inline; filename="' . inspectionRef($insp) . '-' . substr($file, 0, 8) . '.' . pathinfo($path, PATHINFO_EXTENSION) . '"');
readfile($path);
