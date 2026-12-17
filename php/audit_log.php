<?php
/**
 * Audit Log — Primelink Management System
 *
 * Every recorded action with the person who did it: their name, the login
 * they used and their role. Names are read from the user's profile, so
 * entries written before names were stored with each event still show who
 * made them. Filter by person, module, dates or text; download as CSV.
 */

require_once __DIR__ . '/includes/auth.php';
requireRole(['admin']);

$pageTitle = "Audit Log";

// Self-heal: create audit_logs if it doesn't exist yet
try {
    $pdo->exec("CREATE TABLE IF NOT EXISTS audit_logs (
        id          VARCHAR(36)  NOT NULL PRIMARY KEY,
        user_id     VARCHAR(36)  DEFAULT NULL,
        user_name   VARCHAR(120) DEFAULT NULL,
        action      VARCHAR(100) NOT NULL,
        module      VARCHAR(60)  DEFAULT NULL,
        record_id   VARCHAR(36)  DEFAULT NULL,
        description TEXT         DEFAULT NULL,
        ip_address  VARCHAR(45)  DEFAULT NULL,
        created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP
    )");
} catch (PDOException $e) {}

$perPage = 30;
$page    = max(1, (int)($_GET['page'] ?? 1));
$offset  = ($page - 1) * $perPage;
$module  = trim((string)($_GET['module'] ?? ''));
$search  = trim((string)($_GET['q'] ?? ''));
$userId  = trim((string)($_GET['user'] ?? ''));
$from    = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['from'] ?? '')) ? $_GET['from'] : '';
$to      = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_GET['to'] ?? '')) ? $_GET['to'] : '';

// Who did it: the profile name, else the login, else what was stored with the event
$who = "COALESCE(NULLIF(p.full_name, ''), NULLIF(u.email, ''), NULLIF(a.user_name, ''), 'System')";
$join = "FROM audit_logs a LEFT JOIN users u ON u.id = a.user_id LEFT JOIN profiles p ON p.id = a.user_id";

$where  = [];
$params = [];
if ($module !== '') { $where[] = 'a.module = ?'; $params[] = $module; }
if ($userId === 'system') { $where[] = 'a.user_id IS NULL'; }
elseif ($userId !== '')   { $where[] = 'a.user_id = ?'; $params[] = $userId; }
if ($from !== '') { $where[] = 'a.created_at >= ?'; $params[] = $from . ' 00:00:00'; }
if ($to !== '')   { $where[] = 'a.created_at <= ?'; $params[] = $to . ' 23:59:59'; }
if ($search !== '') {
    $where[] = "({$who} LIKE ? OR u.email LIKE ? OR a.description LIKE ? OR a.action LIKE ? OR a.record_id LIKE ?)";
    $like = '%' . $search . '%';
    array_push($params, $like, $like, $like, $like, $like);
}
$whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$select = "SELECT a.*, {$who} AS who, u.email AS login, COALESCE(u.role, p.role) AS user_role {$join} {$whereClause}";

// ── CSV of everything that matches ────────────────────────────────────
if (($_GET['export'] ?? '') === 'csv') {
    $st = $pdo->prepare($select . " ORDER BY a.created_at DESC LIMIT 50000");
    $st->execute($params);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="audit-log-' . date('Ymd-His') . '.csv"');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    $cell = fn($v) => preg_match('/^[=+\-@\t\r]/', (string)$v) ? "'" . $v : (string)$v;
    fputcsv($out, ['Date', 'Time', 'User', 'Login', 'Role', 'Action', 'Module', 'Record', 'Description', 'IP address']);
    foreach ($st->fetchAll() as $r) {
        fputcsv($out, [date('Y-m-d', strtotime($r['created_at'])), date('H:i:s', strtotime($r['created_at'])), $cell($r['who']),
                       $cell((string)$r['login']), (string)$r['user_role'], str_replace('_', ' ', (string)$r['action']), (string)$r['module'],
                       (string)$r['record_id'], $cell((string)$r['description']), (string)$r['ip_address']]);
    }
    fclose($out);
    exit();
}

$total = $pdo->prepare("SELECT COUNT(*) {$join} {$whereClause}");
$total->execute($params);
$totalRows  = (int)$total->fetchColumn();
$totalPages = max(1, (int)ceil($totalRows / $perPage));

$stmt = $pdo->prepare($select . " ORDER BY a.created_at DESC LIMIT {$perPage} OFFSET {$offset}");
$stmt->execute($params);
$logs = $stmt->fetchAll();

$modules = $pdo->query("SELECT DISTINCT module FROM audit_logs WHERE module IS NOT NULL ORDER BY module")->fetchAll(PDO::FETCH_COLUMN);
$people  = $pdo->query("SELECT a.user_id AS id, {$who} AS who, COUNT(*) AS n {$join} WHERE a.user_id IS NOT NULL GROUP BY a.user_id, who ORDER BY who")->fetchAll();

$actionBadge = [
    'payment_recorded'          => 'badge-green',
    'payment_submitted'         => 'badge-blue',
    'invoice_generated'         => 'badge-orange',
    'maintenance_created'       => 'badge-orange',
    'maintenance_status_updated'=> 'badge-blue',
    'maintenance_assigned'      => 'badge-blue',
    'lease_created'             => 'badge-green',
    'lease_renewed'             => 'badge-green',
    'lease_terminated'          => 'badge-red',
    'document_uploaded'         => 'badge-primary',
    'document_deleted'          => 'badge-red',
    'receipt_corrected'         => 'badge-orange',
    'receipt_reallocated'       => 'badge-orange',
    'receipt_cancelled'         => 'badge-red',
    'delete'                    => 'badge-red',
    'approve'                   => 'badge-green',
];
$roleBadge = ['admin' => 'badge-red', 'staff' => 'badge-blue', 'landlord' => 'badge-purple', 'tenant' => 'badge-green'];
$filters   = array_filter(['module' => $module, 'q' => $search, 'user' => $userId, 'from' => $from, 'to' => $to]);
$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

include __DIR__ . '/includes/header.php';
include __DIR__ . '/includes/sidebar.php';
?>

<div class="space-y-6 animate-in">

    <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4">
        <div>
            <h1 class="text-3xl font-black text-slate-900 dark:text-white tracking-tight">Audit Log</h1>
            <p class="text-slate-500 dark:text-slate-400 font-medium text-sm">Every recorded action — what was done, to which record, when, and by whom.</p>
        </div>
        <div class="flex items-center gap-2">
            <span class="badge badge-primary"><?php echo number_format($totalRows); ?> events</span>
            <a href="audit_log.php?<?php echo $e(http_build_query($filters + ['export' => 'csv'])); ?>" class="btn-ghost">Download CSV</a>
        </div>
    </div>

    <!-- Filters -->
    <form method="GET" class="glass-card p-5 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-4 items-end">
        <div class="lg:col-span-2">
            <label class="form-label" for="al_q">Search</label>
            <input type="text" name="q" id="al_q" value="<?php echo $e($search); ?>" placeholder="Name, login, action, record or description…" class="field-input">
        </div>
        <div>
            <label class="form-label" for="al_user">Person</label>
            <select name="user" id="al_user" class="field-input">
                <option value="">Everyone</option>
                <option value="system" <?php echo $userId === 'system' ? 'selected' : ''; ?>>System (automatic)</option>
                <?php foreach ($people as $pp): ?>
                <option value="<?php echo $e($pp['id']); ?>" <?php echo $userId === $pp['id'] ? 'selected' : ''; ?>><?php echo $e($pp['who']); ?> (<?php echo (int)$pp['n']; ?>)</option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="form-label" for="al_module">Module</label>
            <select name="module" id="al_module" class="field-input">
                <option value="">All modules</option>
                <?php foreach ($modules as $m): ?>
                <option value="<?php echo $e($m); ?>" <?php echo $module === $m ? 'selected' : ''; ?>><?php echo $e($m); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label class="form-label">From – to</label>
            <div class="flex gap-1.5">
                <input type="date" name="from" value="<?php echo $e($from); ?>" class="field-input" aria-label="From">
                <input type="date" name="to" value="<?php echo $e($to); ?>" class="field-input" aria-label="To">
            </div>
        </div>
        <div class="flex gap-2">
            <button type="submit" class="btn-primary">Filter</button>
            <?php if ($filters): ?><a href="audit_log.php" class="btn-ghost">Clear</a><?php endif; ?>
        </div>
    </form>

    <div class="glass-card overflow-hidden">
        <?php if (empty($logs)): ?>
        <div class="py-20 text-center">
            <p class="text-slate-400 font-medium"><?php echo $filters ? 'Nothing matches these filters.' : 'No audit events yet. Actions will appear here once recorded.'; ?></p>
        </div>
        <?php else: ?>
        <div class="overflow-x-auto">
            <table class="data-table">
                <thead>
                    <tr><th>When</th><th>Done by</th><th>Action</th><th>Details</th><th class="hidden lg:table-cell">IP address</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($logs as $log):
                        $isSystem = empty($log['user_id']);
                        $name     = $isSystem ? 'System' : (string)$log['who'];
                        $initials = $isSystem ? 'SY' : strtoupper(implode('', array_map(fn($w) => mb_substr($w, 0, 1), array_slice(preg_split('/\s+/', trim($name)), 0, 2))));
                    ?>
                    <tr>
                        <td class="whitespace-nowrap">
                            <p class="text-[12.5px] font-semibold" style="color:var(--text)"><?php echo date('d M Y', strtotime($log['created_at'])); ?></p>
                            <p class="text-[11px]" style="color:var(--text-subtle)"><?php echo date('H:i:s', strtotime($log['created_at'])); ?></p>
                        </td>
                        <td class="whitespace-nowrap">
                            <div class="flex items-center gap-2.5">
                                <div class="w-8 h-8 rounded-full flex items-center justify-center text-[11px] font-bold shrink-0"
                                     style="background:<?php echo $isSystem ? 'var(--surface-hover)' : 'rgba(5,150,105,.12)'; ?>;color:<?php echo $isSystem ? 'var(--text-subtle)' : '#047857'; ?>">
                                    <?php echo $e($initials); ?>
                                </div>
                                <div>
                                    <a href="audit_log.php?<?php echo $e(http_build_query(['user' => $isSystem ? 'system' : $log['user_id']])); ?>" class="text-[13px] font-semibold hover:underline" style="color:var(--text)" title="Everything this person did"><?php echo $e($name); ?></a>
                                    <div class="flex items-center gap-1.5 mt-0.5">
                                        <?php if (!$isSystem && !empty($log['login'])): ?><span class="text-[11px]" style="color:var(--text-subtle)"><?php echo $e($log['login']); ?></span><?php endif; ?>
                                        <?php if (!$isSystem && !empty($log['user_role'])): ?><span class="badge <?php echo $roleBadge[$log['user_role']] ?? 'badge-primary'; ?>" style="font-size:9.5px;padding:1px 6px"><?php echo $e(ucfirst($log['user_role'])); ?></span><?php endif; ?>
                                        <?php if ($isSystem): ?><span class="text-[11px]" style="color:var(--text-subtle)">automatic</span><?php endif; ?>
                                    </div>
                                </div>
                            </div>
                        </td>
                        <td class="whitespace-nowrap">
                            <span class="badge <?php echo $actionBadge[$log['action']] ?? 'badge-primary'; ?> text-[10px]"><?php echo $e(str_replace('_', ' ', (string)$log['action'])); ?></span>
                            <p class="text-[11px] mt-1" style="color:var(--text-subtle)"><?php echo $e($log['module'] ?? '—'); ?></p>
                        </td>
                        <td style="min-width:280px;max-width:520px">
                            <p class="text-[12.5px]" style="color:var(--text-muted);white-space:normal"><?php echo $e($log['description'] ?? ''); ?></p>
                            <?php if (!empty($log['record_id'])): ?><p class="text-[10.5px] mt-0.5" style="color:var(--text-subtle);font-family:var(--font-mono)">Record <?php echo $e(strtoupper(substr((string)$log['record_id'], 0, 8))); ?></p><?php endif; ?>
                        </td>
                        <td class="hidden lg:table-cell whitespace-nowrap"><span class="text-[11px]" style="color:var(--text-subtle);font-family:var(--font-mono)"><?php echo $e($log['ip_address'] ?? ''); ?></span></td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php if ($totalPages > 1): ?>
        <div class="px-6 py-4 flex items-center justify-between" style="border-top:1px solid var(--border)">
            <p class="text-xs" style="color:var(--text-subtle)">
                Showing <?php echo number_format($offset + 1); ?>–<?php echo number_format(min($offset + $perPage, $totalRows)); ?> of <?php echo number_format($totalRows); ?>
            </p>
            <div class="flex gap-1.5">
                <?php for ($p = max(1, $page - 2); $p <= min($totalPages, $page + 2); $p++): ?>
                <a href="?<?php echo $e(http_build_query($filters + ['page' => $p])); ?>"
                   class="w-8 h-8 rounded-lg flex items-center justify-center text-xs font-bold transition-colors"
                   style="<?php echo $p === $page ? 'background:var(--text);color:var(--surface)' : 'background:var(--surface-hover);color:var(--text-muted)'; ?>"><?php echo $p; ?></a>
                <?php endfor; ?>
            </div>
        </div>
        <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<?php include __DIR__ . '/includes/footer.php'; ?>
