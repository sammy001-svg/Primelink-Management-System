<?php
/**
 * Leave — Primelink Management System
 *
 *   leave_types          what leave there is: entitlement a year, paid or not,
 *                        carried forward, needs approval
 *   leave_applications   requests: Pending → Approved | Rejected; Cancelled
 *   leave_balances       entitlement and days used, per employee, type and year
 *
 * Leave is counted in working days: Monday to Friday, less Kenyan public
 * holidays (a holiday on a Sunday is observed on the Monday) and any extra
 * days the company records, such as the Idd holidays, which move each year.
 *
 * A request is checked against what is left after approved and pending leave,
 * and against the employee's other leave on the same days, when it is made
 * and again when it is approved.
 */

require_once __DIR__ . '/settings.php';

/** Colours a leave type can take, as [chip background, text, solid]. */
const LEAVE_COLORS = [
    'green'  => ['rgba(22,163,74,.1)',   '#15803d', '#16a34a'],
    'orange' => ['rgba(217,119,6,.1)',   '#b45309', '#d97706'],
    'blue'   => ['rgba(37,99,235,.1)',   '#1d4ed8', '#2563eb'],
    'red'    => ['rgba(220,38,38,.1)',   '#b91c1c', '#dc2626'],
    'purple' => ['rgba(124,58,237,.1)',  '#6d28d9', '#7c3aed'],
    'pink'   => ['rgba(219,39,119,.1)',  '#be185d', '#db2777'],
    'indigo' => ['rgba(79,70,229,.1)',   '#4338ca', '#4f46e5'],
    'teal'   => ['rgba(13,148,136,.1)',  '#0f766e', '#0d9488'],
    'slate'  => ['rgba(100,116,139,.12)','#475569', '#64748b'],
];

const LEAVE_STATUSES = ['Pending', 'Approved', 'Rejected', 'Cancelled'];

/* ═══════════════════════════════════════════════════════════════════════
   SCHEMA
   ═══════════════════════════════════════════════════════════════════════ */

function ensureLeaveTables(PDO $pdo): void {
    static $done = false;
    if ($done) return;
    $done = true;

    $sqls = [
        "CREATE TABLE IF NOT EXISTS leave_types (
            id                VARCHAR(36)  NOT NULL PRIMARY KEY,
            name              VARCHAR(100) NOT NULL,
            days_per_year     INT          NOT NULL DEFAULT 21,
            color             VARCHAR(20)  NOT NULL DEFAULT 'green',
            carry_forward     TINYINT(1)   NOT NULL DEFAULT 0,
            requires_approval TINYINT(1)   NOT NULL DEFAULT 1,
            sort_order        INT          NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS leave_applications (
            id              VARCHAR(36)  NOT NULL PRIMARY KEY,
            employee_id     VARCHAR(36)  NOT NULL,
            leave_type_id   VARCHAR(36)  NOT NULL,
            start_date      DATE         NOT NULL,
            end_date        DATE         NOT NULL,
            days_requested  INT          NOT NULL,
            reason          TEXT         NULL,
            status          VARCHAR(20)  NOT NULL DEFAULT 'Pending',
            applied_at      TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            reviewed_by     VARCHAR(255) NULL,
            reviewed_at     TIMESTAMP    NULL,
            review_notes    TEXT         NULL,
            FOREIGN KEY (employee_id)   REFERENCES employees(id)    ON DELETE CASCADE,
            FOREIGN KEY (leave_type_id) REFERENCES leave_types(id)  ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS leave_balances (
            id              VARCHAR(36) NOT NULL PRIMARY KEY,
            employee_id     VARCHAR(36) NOT NULL,
            leave_type_id   VARCHAR(36) NOT NULL,
            year            SMALLINT    NOT NULL,
            entitlement     INT         NOT NULL DEFAULT 0,
            used            INT         NOT NULL DEFAULT 0,
            UNIQUE KEY uniq_bal (employee_id, leave_type_id, year),
            FOREIGN KEY (employee_id)   REFERENCES employees(id)   ON DELETE CASCADE,
            FOREIGN KEY (leave_type_id) REFERENCES leave_types(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    foreach ($sqls as $sql) { try { $pdo->exec($sql); } catch (PDOException $e) {} }

    if (empty($_SESSION['pl_leave_schema_v2'])) {
        foreach ([
            ['leave_types',        'is_paid',            'TINYINT(1) NOT NULL DEFAULT 1'],
            ['leave_types',        'description',        'VARCHAR(255) NULL'],
            ['leave_applications', 'relief_employee_id', 'VARCHAR(36) NULL'],
            ['leave_applications', 'contact_while_away', 'VARCHAR(120) NULL'],
            ['leave_applications', 'applied_by',         'VARCHAR(36) NULL'],
            ['leave_applications', 'cancelled_at',       'TIMESTAMP NULL'],
        ] as [$t, $c, $d]) {
            try {
                $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ? AND column_name = ?");
                $st->execute([$t, $c]);
                if ((int)$st->fetchColumn() === 0) {
                    $pdo->exec("ALTER TABLE `{$t}` ADD COLUMN `{$c}` {$d}");
                    if ($t === 'leave_types' && $c === 'is_paid') $pdo->exec("UPDATE leave_types SET is_paid = 0 WHERE LOWER(name) LIKE '%unpaid%'");
                }
            } catch (PDOException $e) {}
        }
        $_SESSION['pl_leave_schema_v2'] = 1;
    }

    // A first install starts with the leave the Employment Act provides for
    try {
        if ((int)$pdo->query("SELECT COUNT(*) FROM leave_types")->fetchColumn() === 0) {
            $ins = $pdo->prepare("INSERT INTO leave_types (id, name, days_per_year, color, carry_forward, requires_approval, sort_order, is_paid, description)
                                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            foreach ([
                ['Annual Leave',        21, 'green',  1, 1, 1, 1, 'At least 21 working days a year with full pay (Employment Act s.28)'],
                ['Sick Leave',          14, 'orange', 0, 1, 2, 1, '7 days full pay and 7 days half pay a year after two months\' service (s.30)'],
                ['Maternity Leave',     90, 'pink',   0, 1, 3, 1, 'Three months with full pay (s.29)'],
                ['Paternity Leave',     14, 'blue',   0, 1, 4, 1, 'Two weeks with full pay (s.29)'],
                ['Compassionate Leave',  5, 'purple', 0, 1, 5, 1, 'Bereavement and family emergencies'],
                ['Study Leave',          7, 'indigo', 0, 1, 6, 1, 'Examinations and approved courses'],
                ['Unpaid Leave',         0, 'slate',  0, 1, 7, 0, 'Deducted from basic pay by payroll'],
            ] as [$n, $d, $c, $cf, $ra, $so, $paid, $desc]) {
                $ins->execute([generateUUID(), $n, $d, $c, $cf, $ra, $so, $paid, $desc]);
            }
        }
    } catch (PDOException $e) {}
}

/* ═══════════════════════════════════════════════════════════════════════
   PUBLIC HOLIDAYS & WORKING DAYS
   ═══════════════════════════════════════════════════════════════════════ */

/** Easter Sunday (Gregorian), without the calendar extension. */
function leaveEaster(int $y): string {
    $a = $y % 19; $b = intdiv($y, 100); $c = $y % 100; $d = intdiv($b, 4); $e = $b % 4;
    $f = intdiv($b + 8, 25); $g = intdiv($b - $f + 1, 3); $h = (19 * $a + $b - $d - $g + 15) % 30;
    $i = intdiv($c, 4); $k = $c % 4; $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7; $m = intdiv($a + 11 * $h + 22 * $l, 451);
    $month = intdiv($h + $l - 7 * $m + 114, 31); $day = (($h + $l - 7 * $m + 114) % 31) + 1;
    return sprintf('%04d-%02d-%02d', $y, $month, $day);
}

/**
 * Public holidays in a year, date => name. The fixed holidays of the Public
 * Holidays Act, Good Friday and Easter Monday, a Sunday holiday observed on
 * the Monday, and the extra days recorded in settings ("2026-03-20 Idd-ul-Fitr",
 * one a line).
 */
function leavePublicHolidays(PDO $pdo, int $year): array {
    static $cache = [];
    if (isset($cache[$year])) return $cache[$year];
    $out = [
        "$year-01-01" => "New Year's Day",
        "$year-05-01" => 'Labour Day',
        "$year-06-01" => 'Madaraka Day',
        "$year-10-10" => 'Mazingira Day',
        "$year-10-20" => 'Mashujaa Day',
        "$year-12-12" => 'Jamhuri Day',
        "$year-12-25" => 'Christmas Day',
        "$year-12-26" => 'Boxing Day',
    ];
    $easter = leaveEaster($year);
    $out[date('Y-m-d', strtotime($easter . ' -2 days'))] = 'Good Friday';
    $out[date('Y-m-d', strtotime($easter . ' +1 day'))]  = 'Easter Monday';

    foreach (preg_split('/\R/', getSetting($pdo, 'leave_extra_holidays', '')) as $line) {
        if (preg_match('/^\s*(\d{4}-\d{2}-\d{2})\s*(.*)$/', $line, $m) && (int)substr($m[1], 0, 4) === $year && strtotime($m[1])) {
            $out[$m[1]] = trim($m[2]) !== '' ? trim($m[2]) : 'Public holiday';
        }
    }
    // A holiday falling on a Sunday is observed on the Monday after
    foreach ($out as $d => $name) {
        if ((int)date('N', strtotime($d)) === 7) {
            $mon = date('Y-m-d', strtotime($d . ' +1 day'));
            if (!isset($out[$mon])) $out[$mon] = $name . ' (observed)';
        }
    }
    ksort($out);
    return $cache[$year] = $out;
}

/** Working days from one date to another, inclusive: Monday–Friday, not public holidays. */
function leaveWorkingDays(PDO $pdo, string $from, string $to): int {
    $d = strtotime($from); $end = strtotime($to);
    if ($d === false || $end === false || $d > $end) return 0;
    $n = 0;
    while ($d <= $end) {
        $ymd = date('Y-m-d', $d);
        if ((int)date('N', $d) < 6 && !isset(leavePublicHolidays($pdo, (int)date('Y', $d))[$ymd])) $n++;
        $d = strtotime('+1 day', $d);
    }
    return $n;
}

/** The first working day after a date — when someone is back from leave. */
function leaveNextWorkingDay(PDO $pdo, string $date): string {
    $d = strtotime($date . ' +1 day');
    for ($i = 0; $i < 30; $i++, $d = strtotime('+1 day', $d)) {
        if ((int)date('N', $d) < 6 && !isset(leavePublicHolidays($pdo, (int)date('Y', $d))[date('Y-m-d', $d)])) break;
    }
    return date('Y-m-d', $d);
}

/** Kept for older callers: working days between two dates, at least one. */
function workingDays(string $from, string $to): int {
    return max(1, leaveWorkingDays($GLOBALS['pdo'], $from, $to));
}

/* ═══════════════════════════════════════════════════════════════════════
   BALANCES
   ═══════════════════════════════════════════════════════════════════════ */

/**
 * Make sure an employee has a balance for every leave type in a year. Leave
 * that carries forward starts the year with what was left of last year.
 */
function seedBalances(PDO $pdo, string $empId, int $year): void {
    try {
        $types = $pdo->query("SELECT id, days_per_year, carry_forward FROM leave_types")->fetchAll();
        $have  = $pdo->prepare("SELECT leave_type_id FROM leave_balances WHERE employee_id = ? AND year = ?");
        $have->execute([$empId, $year]);
        $have  = array_flip($have->fetchAll(PDO::FETCH_COLUMN));
        $prev  = $pdo->prepare("SELECT entitlement - used FROM leave_balances WHERE employee_id = ? AND leave_type_id = ? AND year = ?");
        $ins   = $pdo->prepare("INSERT IGNORE INTO leave_balances (id, employee_id, leave_type_id, year, entitlement, used) VALUES (?, ?, ?, ?, ?, 0)");
        foreach ($types as $t) {
            if (isset($have[$t['id']])) continue;
            $ent = (int)$t['days_per_year'];
            if ((int)$t['carry_forward'] === 1 && $ent > 0) {
                $prev->execute([$empId, $t['id'], $year - 1]);
                $ent += max(0, (int)$prev->fetchColumn());
            }
            $ins->execute([generateUUID(), $empId, $t['id'], $year, $ent]);
        }
    } catch (PDOException $e) {
        error_log('seedBalances: ' . $e->getMessage());
    }
}

/**
 * Where an employee stands on one type of leave in a year: entitled, taken,
 * waiting for approval, and what is still free to book.
 */
function leaveBalance(PDO $pdo, string $empId, string $typeId, int $year, ?string $excludeApp = null): array {
    seedBalances($pdo, $empId, $year);
    $st = $pdo->prepare("SELECT entitlement, used FROM leave_balances WHERE employee_id = ? AND leave_type_id = ? AND year = ?");
    $st->execute([$empId, $typeId, $year]);
    $b = $st->fetch() ?: ['entitlement' => 0, 'used' => 0];
    $p = $pdo->prepare("SELECT COALESCE(SUM(days_requested), 0) FROM leave_applications
                        WHERE employee_id = ? AND leave_type_id = ? AND status = 'Pending' AND YEAR(start_date) = ?"
                        . ($excludeApp ? " AND id <> ?" : ''));
    $p->execute($excludeApp ? [$empId, $typeId, $year, $excludeApp] : [$empId, $typeId, $year]);
    $pending = (int)$p->fetchColumn();
    $ent = (int)$b['entitlement']; $used = (int)$b['used'];
    return ['entitlement' => $ent, 'used' => $used, 'pending' => $pending,
            'remaining' => $ent - $used, 'available' => $ent - $used - $pending];
}

/** Another request of the employee's, pending or approved, on any of the same days. */
function leaveOverlap(PDO $pdo, string $empId, string $from, string $to, ?string $excludeApp = null): ?array {
    $st = $pdo->prepare("SELECT la.*, lt.name AS lt_name FROM leave_applications la JOIN leave_types lt ON lt.id = la.leave_type_id
                         WHERE la.employee_id = ? AND la.status IN ('Pending', 'Approved') AND la.start_date <= ? AND la.end_date >= ?"
                         . ($excludeApp ? " AND la.id <> ?" : '') . " LIMIT 1");
    $st->execute($excludeApp ? [$empId, $to, $from, $excludeApp] : [$empId, $to, $from]);
    return $st->fetch() ?: null;
}

/* ═══════════════════════════════════════════════════════════════════════
   WHO MAY DO WHAT
   ═══════════════════════════════════════════════════════════════════════ */

/** Admins, and staff with the Leave edit permission, approve leave and manage types and balances. */
function leaveCanApprove(PDO $pdo): bool {
    $role = $_SESSION['role'] ?? '';
    if ($role === 'admin') return true;
    if ($role !== 'staff') return false;
    require_once __DIR__ . '/permissions.php';
    return canDo($pdo, 'leave', 'edit');
}

/** The employee record of the signed-in user (matched on email), if there is one. */
function leaveMyEmployeeId(PDO $pdo): ?string {
    try {
        $st = $pdo->prepare("SELECT e.id FROM employees e JOIN users u ON LOWER(u.email) = LOWER(e.email) WHERE u.id = ? LIMIT 1");
        $st->execute([$_SESSION['user_id'] ?? '']);
        $id = $st->fetchColumn();
        return $id ? (string)$id : null;
    } catch (PDOException $e) {
        return null;
    }
}

/** The signed-in user's name, for "reviewed by". */
function leaveUserName(PDO $pdo): string {
    try {
        $st = $pdo->prepare("SELECT COALESCE(NULLIF(p.full_name, ''), u.email) FROM users u LEFT JOIN profiles p ON p.id = u.id WHERE u.id = ?");
        $st->execute([$_SESSION['user_id'] ?? '']);
        return (string)($st->fetchColumn() ?: 'Administrator');
    } catch (PDOException $e) {
        return 'Administrator';
    }
}

/** Inline style for a leave type's chip. */
function leaveChipStyle(?string $color): string {
    [$bg, $fg] = LEAVE_COLORS[$color] ?? LEAVE_COLORS['slate'];
    return "background:{$bg};color:{$fg};border-color:transparent";
}
