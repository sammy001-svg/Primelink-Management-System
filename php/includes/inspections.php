<?php
/**
 * Unit condition inspections — Primelink Management System
 *
 * The condition a unit is handed over in, and handed back in:
 *
 *   move_in    before the tenant takes occupation: every room and fitting
 *              rated, with photos, meter readings and keys handed over, and
 *              the tenant's acknowledgement
 *   move_out   when the tenant vacates: the same checklist, side by side with
 *              the move-in report, so damage beyond fair wear is plain —
 *              each with photos and a repair cost to charge to the tenant;
 *              the total feeds the deposit refund on the lease
 *   routine    a check during the tenancy
 *
 *   unit_inspections         one report
 *   unit_inspection_items    the checklist: area, item, condition, notes, damage
 *   unit_inspection_photos   pictures, per item or for the report as a whole
 *
 * Photos are kept outside the public web path's reach (the folder refuses
 * direct requests) and served by inspection_photo.php to staff, the tenant
 * and the landlord of the property only.
 */

require_once __DIR__ . '/settings.php';

const INSPECTION_KINDS = [
    'move_in'  => 'Move-in inspection',
    'move_out' => 'Move-out inspection',
    'routine'  => 'Routine inspection',
];

/** Condition ratings: label, tone, whether it counts as a problem. */
const INSPECTION_RATINGS = [
    'Good'    => ['Good',     'green',  false],
    'Fair'    => ['Fair',     'blue',   false],
    'Poor'    => ['Poor',     'orange', true],
    'Damaged' => ['Damaged',  'red',    true],
    'Missing' => ['Missing',  'red',    true],
    'NA'      => ['N/A',      'slate',  false],
];

const INSPECTION_PHOTO_MAX_BYTES = 15 * 1024 * 1024;
const INSPECTION_PHOTO_TYPES     = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];

/* ═══════════════════════════════════════════════════════════════════════
   SCHEMA
   ═══════════════════════════════════════════════════════════════════════ */

function ensureInspectionSchema(PDO $pdo): void {
    static $done = false;
    if ($done || $pdo->inTransaction()) return;
    $done = true;
    if (!empty($_SESSION['pl_inspections_v1'])) return;

    $sqls = [
        "CREATE TABLE IF NOT EXISTS unit_inspections (
            id                  VARCHAR(36)   NOT NULL PRIMARY KEY,
            lease_id            VARCHAR(36)   NULL,
            unit_id             VARCHAR(36)   NULL,
            property_id         VARCHAR(36)   NULL,
            tenant_id           VARCHAR(36)   NULL,
            kind                VARCHAR(12)   NOT NULL DEFAULT 'move_in',
            inspection_date     DATE          NOT NULL,
            status              VARCHAR(20)   NOT NULL DEFAULT 'Draft',
            baseline_id         VARCHAR(36)   NULL,
            inspector_name      VARCHAR(150)  NULL,
            tenant_present      TINYINT(1)    NOT NULL DEFAULT 1,
            electricity_reading VARCHAR(60)   NULL,
            water_reading       VARCHAR(60)   NULL,
            keys_note           VARCHAR(255)  NULL,
            overall_condition   VARCHAR(12)   NULL,
            general_notes       TEXT          NULL,
            tenant_ack_name     VARCHAR(150)  NULL,
            tenant_ack_at       DATETIME      NULL,
            tenant_comment      TEXT          NULL,
            damages_total       DECIMAL(15,2) NOT NULL DEFAULT 0,
            completed_at        DATETIME      NULL,
            completed_by        VARCHAR(36)   NULL,
            created_by          VARCHAR(36)   NULL,
            created_at          TIMESTAMP     DEFAULT CURRENT_TIMESTAMP,
            updated_at          TIMESTAMP     NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
            INDEX idx_ui_lease (lease_id),
            INDEX idx_ui_unit (unit_id),
            INDEX idx_ui_tenant (tenant_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS unit_inspection_items (
            id               VARCHAR(36)   NOT NULL PRIMARY KEY,
            inspection_id    VARCHAR(36)   NOT NULL,
            area             VARCHAR(80)   NOT NULL,
            item             VARCHAR(120)  NOT NULL,
            condition_rating VARCHAR(12)   NULL,
            notes            TEXT          NULL,
            damage_cost      DECIMAL(15,2) NOT NULL DEFAULT 0,
            charge_tenant    TINYINT(1)    NOT NULL DEFAULT 0,
            sort_order       INT           NOT NULL DEFAULT 0,
            INDEX idx_uii_insp (inspection_id),
            FOREIGN KEY (inspection_id) REFERENCES unit_inspections(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",

        "CREATE TABLE IF NOT EXISTS unit_inspection_photos (
            id            VARCHAR(36)  NOT NULL PRIMARY KEY,
            inspection_id VARCHAR(36)  NOT NULL,
            item_id       VARCHAR(36)  NULL,
            file_name     VARCHAR(120) NOT NULL,
            caption       VARCHAR(255) NULL,
            width         INT          NULL,
            height        INT          NULL,
            uploaded_by   VARCHAR(36)  NULL,
            uploaded_at   TIMESTAMP    DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_uip_insp (inspection_id),
            INDEX idx_uip_item (item_id),
            FOREIGN KEY (inspection_id) REFERENCES unit_inspections(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
    ];
    foreach ($sqls as $sql) {
        try { $pdo->exec($sql); } catch (PDOException $e) { error_log('inspections schema: ' . $e->getMessage()); }
    }
    inspectionPhotoDir();   // creates the folder and its "no direct access" rule
    $_SESSION['pl_inspections_v1'] = 1;
}

/* ═══════════════════════════════════════════════════════════════════════
   THE CHECKLIST
   ═══════════════════════════════════════════════════════════════════════ */

/** How many bedrooms a unit type describes: "2 Bedroom" → 2, bedsitter/studio → 0. */
function inspectionBedrooms(?string $unitType): int {
    $t = strtolower((string)$unitType);
    if (preg_match('/(\d+)\s*(br|bed)/', $t, $m)) return max(0, min(8, (int)$m[1]));
    foreach (['one' => 1, 'two' => 2, 'three' => 3, 'four' => 4, 'five' => 5] as $w => $n) if (str_contains($t, $w . ' bed')) return $n;
    if (preg_match('/bedsit|studio|single room|shop|office|commercial/', $t)) return 0;
    return 1;
}

/** A starting checklist for a unit: [area, item] pairs. */
function inspectionTemplate(?string $unitType): array {
    $t = strtolower((string)$unitType);
    $commercial = (bool)preg_match('/shop|office|commercial|stall|warehouse/', $t);
    $rows = [];
    $add = function (string $area, array $items) use (&$rows) { foreach ($items as $i) $rows[] = [$area, $i]; };

    $add('Entrance & general', ['Main door, frame & locks', 'Keys & access cards', 'Windows, glass & grilles', 'Light fittings & bulbs', 'Switches & sockets', 'Walls & paintwork', 'Ceiling', 'Floor & skirting']);
    if ($commercial) {
        $add('Main space', ['Shop front / shutter', 'Walls & paintwork', 'Floor', 'Ceiling', 'Electrical fittings', 'Signage area']);
        $add('Washroom', ['Toilet & cistern', 'Wash basin & taps', 'Tiles', 'Drainage']);
    } else {
        $add('Living room', ['Walls & paintwork', 'Floor', 'Ceiling', 'Windows & curtain rails', 'Doors', 'Lights & switches', 'Sockets']);
        $add('Kitchen', ['Cabinets & worktops', 'Sink & taps', 'Cooker point / gas connection', 'Walls & tiles', 'Floor', 'Ventilation & extractor', 'Drainage']);
        $beds = inspectionBedrooms($unitType);
        for ($b = 1; $b <= $beds; $b++) {
            $add($beds === 1 ? 'Bedroom' : "Bedroom {$b}", ['Walls & paintwork', 'Floor', 'Wardrobe / built-in cupboards', 'Windows & curtain rails', 'Door & lock', 'Lights & sockets']);
        }
        if ($beds === 0) $add('Main room', ['Walls & paintwork', 'Floor', 'Windows & curtain rails', 'Wardrobe / storage']);
        $add('Bathroom & toilet', ['Toilet, seat & cistern', 'Shower / bathtub', 'Wash basin & taps', 'Water heater', 'Tiles & grout', 'Mirror & fittings', 'Drainage']);
    }
    $add('Utilities & outside', ['Electricity meter', 'Water meter', 'Balcony / yard', 'Parking & gate', 'Garbage area']);
    return $rows;
}

/* ═══════════════════════════════════════════════════════════════════════
   READING
   ═══════════════════════════════════════════════════════════════════════ */

/** One inspection with its tenant, unit, property and landlord. */
function inspectionFind(PDO $pdo, string $id): ?array {
    $st = $pdo->prepare("
        SELECT i.*, t.full_name AS tenant_name, t.user_id AS tenant_user_id, t.phone AS tenant_phone,
               u.unit_number, u.unit_type, p.title AS property_title, p.location AS property_location, p.landlord_id,
               l.start_date AS lease_start, l.end_date AS lease_end, l.status AS lease_status,
               COALESCE(l.deposit_amount, l.deposit, 0) AS lease_deposit
        FROM unit_inspections i
        LEFT JOIN tenants t    ON t.id = i.tenant_id
        LEFT JOIN units u      ON u.id = i.unit_id
        LEFT JOIN properties p ON p.id = COALESCE(i.property_id, u.property_id)
        LEFT JOIN leases l     ON l.id = i.lease_id
        WHERE i.id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

function inspectionItems(PDO $pdo, string $id): array {
    $st = $pdo->prepare("SELECT * FROM unit_inspection_items WHERE inspection_id = ? ORDER BY sort_order, area, item");
    $st->execute([$id]);
    return $st->fetchAll();
}

/** Photos keyed by item id ('' for photos of the report as a whole). */
function inspectionPhotos(PDO $pdo, string $id): array {
    $st = $pdo->prepare("SELECT * FROM unit_inspection_photos WHERE inspection_id = ? ORDER BY uploaded_at, id");
    $st->execute([$id]);
    $out = [];
    foreach ($st->fetchAll() as $p) $out[(string)($p['item_id'] ?? '')][] = $p;
    return $out;
}

/** Inspections on a lease, keyed by kind (the latest of each). */
function inspectionsForLease(PDO $pdo, string $leaseId): array {
    $out = [];
    try {
        $st = $pdo->prepare("SELECT * FROM unit_inspections WHERE lease_id = ? ORDER BY inspection_date, created_at");
        $st->execute([$leaseId]);
        foreach ($st->fetchAll() as $r) $out[$r['kind']] = $r;
    } catch (PDOException $e) {}
    return $out;
}

/** Inspections for many leases at once: lease id => kind => row. */
function inspectionsByLease(PDO $pdo): array {
    $out = [];
    try {
        foreach ($pdo->query("SELECT id, lease_id, kind, status, inspection_date, damages_total FROM unit_inspections WHERE lease_id IS NOT NULL ORDER BY inspection_date, created_at")->fetchAll() as $r) {
            $out[$r['lease_id']][$r['kind']] = $r;
        }
    } catch (PDOException $e) {}
    return $out;
}

/** The completed move-in report a move-out is compared with. */
/** The latest report of each kind per tenancy (tenant and unit), so a renewed lease keeps its move-in report. */
function inspectionsByTenancy(PDO $pdo): array {
    $out = [];
    try {
        foreach ($pdo->query("SELECT id, lease_id, tenant_id, unit_id, kind, status, inspection_date, damages_total FROM unit_inspections ORDER BY inspection_date, created_at")->fetchAll() as $r) {
            $out[$r['tenant_id'] . '|' . $r['unit_id']][$r['kind']] = $r;
        }
    } catch (PDOException $e) {}
    return $out;
}

/** The move-in or move-out report that belongs to a lease: its own, else its tenancy's (a move-out only from this lease's start). */
function inspectionForLease(array $lease, array $byLease, array $byTenancy, string $kind): ?array {
    if (!empty($byLease[$lease['id']][$kind])) return $byLease[$lease['id']][$kind];
    $both = $byTenancy[($lease['tenant_id'] ?? '') . '|' . ($lease['unit_id'] ?? '')] ?? [];
    $t    = $both[$kind] ?? null;
    if (!$t) return null;
    $start = (string)($lease['start_date'] ?? '');
    if ($kind === 'move_out' && $start !== '' && $t['inspection_date'] < $start) return null;
    // A tenant who left and came back starts a new tenancy: the old move-in does not carry over
    if ($kind === 'move_in' && !empty($both['move_out']) && $both['move_out']['inspection_date'] >= $t['inspection_date'] && $start !== '' && $start >= $both['move_out']['inspection_date']) return null;
    return $t;
}

function inspectionBaseline(PDO $pdo, ?string $leaseId, ?string $unitId): ?array {
    try {
        if ($leaseId) {
            $st = $pdo->prepare("SELECT * FROM unit_inspections WHERE lease_id = ? AND kind = 'move_in' ORDER BY (status = 'Completed') DESC, inspection_date DESC LIMIT 1");
            $st->execute([$leaseId]);
            if ($r = $st->fetch()) return $r;
        }
        if ($unitId) {
            $st = $pdo->prepare("SELECT * FROM unit_inspections WHERE unit_id = ? AND kind = 'move_in' AND status = 'Completed' ORDER BY inspection_date DESC LIMIT 1");
            $st->execute([$unitId]);
            if ($r = $st->fetch()) return $r;
        }
    } catch (PDOException $e) {}
    return null;
}

/** Damage charged to the tenant on a report. */
function inspectionDamageTotal(array $items): float {
    $t = 0.0;
    foreach ($items as $i) if ((int)$i['charge_tenant'] === 1) $t += (float)$i['damage_cost'];
    return round($t, 2);
}

/** The reference printed on a report: MI-1A2B3C4D / MO-… / RI-… */
function inspectionRef(array $i): string {
    $p = ['move_in' => 'MI', 'move_out' => 'MO', 'routine' => 'RI'][$i['kind']] ?? 'IN';
    return $p . '-' . strtoupper(substr(str_replace('-', '', (string)$i['id']), 0, 8));
}

/* ═══════════════════════════════════════════════════════════════════════
   WHO MAY SEE AND CHANGE
   ═══════════════════════════════════════════════════════════════════════ */

/** Staff with lease rights change reports; the tenant and the property's landlord may read their own. */
function inspectionCanEdit(PDO $pdo): bool {
    $role = $_SESSION['role'] ?? '';
    if ($role === 'admin') return true;
    if ($role !== 'staff') return false;
    require_once __DIR__ . '/permissions.php';
    return canDo($pdo, 'leases', 'edit') || canDo($pdo, 'leases', 'create');
}

function inspectionCanView(PDO $pdo, array $insp): bool {
    $role = $_SESSION['role'] ?? '';
    $uid  = (string)($_SESSION['user_id'] ?? '');
    if ($role === 'admin') return true;
    if ($role === 'staff') { require_once __DIR__ . '/permissions.php'; return canDo($pdo, 'leases', 'view'); }
    if ($role === 'tenant') return $uid !== '' && $uid === (string)($insp['tenant_user_id'] ?? '');
    if ($role === 'landlord' && !empty($insp['landlord_id'])) {
        $st = $pdo->prepare("SELECT COUNT(*) FROM landlords WHERE id = ? AND user_id = ?");
        $st->execute([$insp['landlord_id'], $uid]);
        return (int)$st->fetchColumn() > 0;
    }
    return false;
}

/* ═══════════════════════════════════════════════════════════════════════
   PHOTOS
   ═══════════════════════════════════════════════════════════════════════ */

/** Where inspection photos live; direct web requests to the folder are refused. */
function inspectionPhotoDir(): string {
    $dir = dirname(__DIR__) . '/uploads/inspections';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    if (is_dir($dir) && !is_file($dir . '/.htaccess')) {
        @file_put_contents($dir . '/.htaccess', "# Inspection photos are served by inspection_photo.php only\n"
            . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
            . "<IfModule !mod_authz_core.c>\n    Order deny,allow\n    Deny from all\n</IfModule>\n");
        @file_put_contents($dir . '/index.html', '');
    }
    return $dir;
}

/** Turn a phone photo the right way up, from its EXIF orientation. */
function inspectionOrient($img, string $file) {
    if (!function_exists('exif_read_data')) return $img;
    $exif = @exif_read_data($file);
    $o = (int)($exif['Orientation'] ?? 1);
    if ($o === 3) return imagerotate($img, 180, 0);
    if ($o === 6) return imagerotate($img, -90, 0);
    if ($o === 8) return imagerotate($img, 90, 0);
    return $img;
}

/**
 * Save one uploaded photo: checked to be a real image, turned the right way
 * up, kept at most 1600px wide as JPEG (and a 480px thumbnail). Returns
 * [file name, width, height] or an error message.
 *
 * @return array{0: string, 1: int, 2: int}|string
 */
function inspectionStorePhoto(array $file) {
    $err = (int)($file['error'] ?? UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) return 'is larger than the server accepts';
    if ($err !== UPLOAD_ERR_OK) return 'did not upload';
    if ((int)$file['size'] > INSPECTION_PHOTO_MAX_BYTES) return 'is larger than 15 MB';

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']) ?: '';
    if (!isset(INSPECTION_PHOTO_TYPES[$mime])) return 'is not a JPEG, PNG or WebP picture';
    $info = @getimagesize($file['tmp_name']);
    if (!$info) return 'is not a readable picture';

    $dir  = inspectionPhotoDir();
    $name = bin2hex(random_bytes(16));

    if (function_exists('imagecreatefromstring')) {
        $img = @imagecreatefromstring((string)file_get_contents($file['tmp_name']));
        if ($img) {
            if ($mime === 'image/jpeg') $img = inspectionOrient($img, $file['tmp_name']);
            $w = imagesx($img); $h = imagesy($img);
            $save = function ($src, int $max, string $path) use ($w, $h): array {
                $scale = min(1, $max / max($w, $h));
                $nw = max(1, (int)round($w * $scale)); $nh = max(1, (int)round($h * $scale));
                $dst = imagecreatetruecolor($nw, $nh);
                imagefill($dst, 0, 0, imagecolorallocate($dst, 255, 255, 255));   // transparent PNGs on white
                imagecopyresampled($dst, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
                imagejpeg($dst, $path, 82);
                imagedestroy($dst);
                return [$nw, $nh];
            };
            [$fw, $fh] = $save($img, 1600, "{$dir}/{$name}.jpg");
            $save($img, 480, "{$dir}/{$name}_t.jpg");
            imagedestroy($img);
            return [$name . '.jpg', $fw, $fh];
        }
    }
    // No image library: keep the original as it is
    $ext = INSPECTION_PHOTO_TYPES[$mime];
    if (!move_uploaded_file($file['tmp_name'], "{$dir}/{$name}.{$ext}")) return 'could not be saved';
    return [$name . '.' . $ext, (int)$info[0], (int)$info[1]];
}

/** Remove a photo's files. */
function inspectionDeletePhotoFiles(string $fileName): void {
    $dir  = inspectionPhotoDir();
    $base = pathinfo($fileName, PATHINFO_FILENAME);
    if (!preg_match('/^[a-f0-9]{32}$/', $base)) return;
    foreach (glob("{$dir}/{$base}*") ?: [] as $f) @unlink($f);
}

/** Uploaded files for one field, normalised to a list (single or multiple input). */
function inspectionFileList(array $f): array {
    if (!isset($f['name'])) return [];
    if (!is_array($f['name'])) return [$f];
    $out = [];
    foreach ($f['name'] as $i => $n) {
        if (($f['error'][$i] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) continue;
        $out[] = ['name' => $n, 'type' => $f['type'][$i], 'tmp_name' => $f['tmp_name'][$i], 'error' => $f['error'][$i], 'size' => $f['size'][$i]];
    }
    return $out;
}
