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
    $userId   = $_SESSION['user_id'] ?? null;
    $userName = mb_substr(auditActorName($pdo), 0, 120);
    $ip       = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? '';
    $row      = [generateUUID(), $userId, $userName, $action, $module, $recordId ?: null, $description, $ip];
    $sql      = "INSERT INTO audit_logs (id, user_id, user_name, action, module, record_id, description, ip_address, created_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())";
    try {
        $pdo->prepare($sql)->execute($row);
    } catch (PDOException $e) {
        // The table is made on first use, so nothing done before anyone opened the audit log is lost
        if (($e->errorInfo[1] ?? 0) !== 1146) return;   // non-fatal — audit must never break a transaction
        $write = function () use ($pdo, $sql, $row) {
            if ($pdo->inTransaction()) return;              // CREATE TABLE would commit someone else's work
            try { ensureAuditTable($pdo); $pdo->prepare($sql)->execute($row); } catch (PDOException $e2) {}
        };
        if ($pdo->inTransaction()) register_shutdown_function($write); else $write();
    }
}

/** The audit trail table. (DDL commits an open transaction, so it is only run when the table is missing.) */
function ensureAuditTable(PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS audit_logs (
        id          VARCHAR(36)  NOT NULL PRIMARY KEY,
        user_id     VARCHAR(36)  DEFAULT NULL,
        user_name   VARCHAR(255) DEFAULT NULL,
        action      VARCHAR(100) NOT NULL,
        module      VARCHAR(100) DEFAULT NULL,
        record_id   VARCHAR(36)  DEFAULT NULL,
        description TEXT         DEFAULT NULL,
        ip_address  VARCHAR(45)  DEFAULT NULL,
        created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_module (module), INDEX idx_user (user_id), INDEX idx_created (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}
