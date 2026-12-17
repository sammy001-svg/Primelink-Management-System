<?php
/**
 * Audit Log Helper
 * Primelink Management System
 */

/**
 * The signed-in person's name for the audit trail. The session may hold only
 * the user id (older sign-ins), so the name is read from their profile, then
 * their login, once per request.
 */
function auditActorName(PDO $pdo): string {
    if (!empty($_SESSION['full_name'])) return (string)$_SESSION['full_name'];
    if (empty($_SESSION['user_id'])) return 'System';
    static $name = null;
    if ($name !== null) return $name;
    try {
        $st = $pdo->prepare("SELECT COALESCE(NULLIF(p.full_name, ''), u.email) FROM users u LEFT JOIN profiles p ON p.id = u.id WHERE u.id = ?");
        $st->execute([$_SESSION['user_id']]);
        $name = (string)($st->fetchColumn() ?: ($_SESSION['email'] ?? 'Unknown user'));
    } catch (PDOException $e) {
        $name = (string)($_SESSION['email'] ?? 'Unknown user');
    }
    return $name;
}

/**
 * Record an auditable action.
 *
 * @param PDO    $pdo
 * @param string $action      Short verb, e.g. "payment_recorded", "lease_created"
 * @param string $module      e.g. "Financials", "Maintenance", "Leases"
 * @param string $recordId    The primary key of the affected record (can be empty)
 * @param string $description Human-readable summary
 */
function logAction(PDO $pdo, string $action, string $module, string $recordId = '', string $description = ''): void {
    try {
        $userId   = $_SESSION['user_id'] ?? null;
        $userName = mb_substr(auditActorName($pdo), 0, 120);
        $ip       = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';

        $stmt = $pdo->prepare(
            "INSERT INTO audit_logs (id, user_id, user_name, action, module, record_id, description, ip_address, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())"
        );
        $stmt->execute([generateUUID(), $userId, $userName, $action, $module, $recordId ?: null, $description, $ip]);
    } catch (PDOException $e) {
        // Non-fatal — audit must never break a transaction
    }
}
