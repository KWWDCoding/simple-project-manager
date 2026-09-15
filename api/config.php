<?php
// User-specific settings (DB, SMTP) — gitignored, never overwritten by updates
@include __DIR__ . '/user_config.php';

define('DB_HOST', $DB_HOST ?? getenv('DB_HOST') ?: 'localhost');
define('DB_NAME', $DB_NAME ?? getenv('DB_NAME') ?: 'publication_calendar');
define('DB_USER', $DB_USER ?? getenv('DB_USER') ?: 'root');
define('DB_PASS', $DB_PASS ?? getenv('DB_PASS') ?: '');

define('SMTP_HOST',    $SMTP_HOST    ?? getenv('SMTP_HOST')    ?: '');
define('SMTP_PORT',    $SMTP_PORT    ?? getenv('SMTP_PORT')    ?: 587);
define('SMTP_USER',    $SMTP_USER    ?? getenv('SMTP_USER')    ?: '');
define('SMTP_PASS',    $SMTP_PASS    ?? getenv('SMTP_PASS')    ?: '');
define('SMTP_ENCRYPT', $SMTP_ENCRYPT ?? getenv('SMTP_ENCRYPT') ?: 'tls');
define('MAIL_FROM',    $MAIL_FROM    ?? getenv('MAIL_FROM')    ?: 'noreply@' . ($_SERVER['HTTP_HOST'] ?? 'localhost'));
define('MAIL_FROM_NAME', $MAIL_FROM_NAME ?? '');

define('APP_URL', getenv('APP_URL') ?: (function() {
    $scheme = isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] === 'on' ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    // Extract base path by stripping /api/ or /index.php suffix
    if (preg_match('#^(/.+?)(?:/api/|/index\.php|/?$)#', $path, $m)) {
        return $scheme . '://' . $host . rtrim($m[1], '/');
    }
    return $scheme . '://' . $host . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
})());

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, PATCH, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');

// Only force JSON for API requests. Standalone HTML tools (e.g. upgrade.php, migrate.php)
// that include config.php must render as text/html instead of raw source.
if (strpos($_SERVER['SCRIPT_NAME'] ?? '', '/api/') !== false) {
    header('Content-Type: application/json; charset=utf-8');
}

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

if (session_status() === PHP_SESSION_NONE) {
    // Keep server-side sessions alive long enough for "Keep me logged in"
    // (30 days), otherwise PHP would GC the file after ~24 min of inactivity.
    ini_set('session.gc_maxlifetime', 60 * 60 * 24 * 30);
    session_start();
}

function getDB(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        try {
            $pdo = new PDO(
                "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
                DB_USER,
                DB_PASS,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]
            );
        } catch (PDOException $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => 'Database connection failed']);
            exit;
        }
    }
    return $pdo;
}

function requireAuth(): void {
    if (empty($_SESSION['user_id'])) {
        http_response_code(401);
        echo json_encode(['success' => false, 'error' => 'Unauthorized']);
        exit;
    }
}

function isSuperAdmin(): bool {
    return ($_SESSION['user_role'] ?? '') === 'super_admin';
}

function requireSuperAdmin(): void {
    requireAuth();
    if (!isSuperAdmin()) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Super Admin access required']);
        exit;
    }
}

function requireAdmin(): void {
    requireAuth();
    if (!in_array($_SESSION['user_role'], ['super_admin', 'admin'])) {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Admin access required']);
        exit;
    }
}

function requireEditor(): void {
    requireAuth();
    if ($_SESSION['user_role'] === 'viewer') {
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => 'Viewers cannot modify data']);
        exit;
    }
}

function getUserCompanyIds(PDO $db, int $userId): array {
    $stmt = $db->prepare("SELECT company_id FROM user_companies WHERE user_id = ?");
    $stmt->execute([$userId]);
    return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
}

function userHasCompanyAccess(PDO $db, int $userId, int $companyId): bool {
    if (isSuperAdmin()) return true;
    $stmt = $db->prepare("SELECT 1 FROM user_companies WHERE user_id = ? AND company_id = ?");
    $stmt->execute([$userId, $companyId]);
    return (bool)$stmt->fetch();
}

function getCompanyAccessFilter(PDO $db, int $userId, string $col = 'p.company_id'): array {
    if (isSuperAdmin()) return ['1=1', []];
    $companyIds = getUserCompanyIds($db, $userId);
    if (empty($companyIds)) return ['1=0', []];
    $placeholders = implode(',', array_fill(0, count($companyIds), '?'));
    return ["{$col} IN ({$placeholders})", $companyIds];
}

function userHasProjectAccess(PDO $db, int $userId, int $projectId): bool {
    if (isSuperAdmin()) return true;
    $stmt = $db->prepare("SELECT p.company_id FROM projects p WHERE p.id = ?");
    $stmt->execute([$projectId]);
    $companyId = $stmt->fetchColumn();
    if (!$companyId) return true;
    return userHasCompanyAccess($db, $userId, (int)$companyId);
}

function getJSON(): ?array {
    $body = file_get_contents('php://input');
    if (empty($body)) return null;
    $data = json_decode($body, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
        error('Invalid JSON: ' . json_last_error_msg());
    }
    return $data;
}

function logActivity(PDO $db, array $data): void {
    try {
        $stmt = $db->prepare("INSERT INTO activity_log (user_id, company_id, entity_type, entity_id, entity_name, action, changes)
                              VALUES (?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([
            $_SESSION['user_id'],
            $data['company_id'] ?? null,
            $data['entity_type'],
            $data['entity_id'],
            $data['entity_name'],
            $data['action'],
            isset($data['changes']) ? json_encode($data['changes']) : null,
        ]);
    } catch (\Exception $e) {
        error_log("Activity log failed: " . $e->getMessage());
    }
}

function isProjectDateCompleted(PDO $db, int $projectId): bool {
    $stmt = $db->prepare("SELECT COUNT(*) FROM project_parts WHERE project_id = ?");
    $stmt->execute([$projectId]);
    $partCount = (int)$stmt->fetchColumn();
    if ($partCount > 0) {
        $stmt = $db->prepare("SELECT COUNT(*) FROM project_parts WHERE project_id = ? AND planned_publish_date IS NOT NULL AND planned_publish_date < CURDATE()");
        $stmt->execute([$projectId]);
        return (int)$stmt->fetchColumn() === $partCount;
    }
    $stmt = $db->prepare("SELECT planned_publish_date FROM projects WHERE id = ?");
    $stmt->execute([$projectId]);
    $date = $stmt->fetchColumn();
    return $date !== null && $date !== false && $date < date('Y-m-d');
}

function restoreProjectIfNotCompleted(PDO $db, int $projectId): void {
    $stmt = $db->prepare("SELECT title, company_id, archived_at FROM projects WHERE id = ?");
    $stmt->execute([$projectId]);
    $p = $stmt->fetch();
    if (!$p || $p['archived_at'] === null) return;
    if (isProjectDateCompleted($db, $projectId)) return;
    $db->prepare("UPDATE projects SET archived_at = NULL WHERE id = ?")->execute([$projectId]);
    logActivity($db, [
        'company_id' => $p['company_id'] ? (int)$p['company_id'] : null,
        'entity_type' => 'project',
        'entity_id' => $projectId,
        'entity_name' => $p['title'],
        'action' => 'restored',
    ]);
}

function respond(mixed $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode(['success' => true, 'data' => $data], JSON_UNESCAPED_UNICODE);
    exit;
}

function error(string $msg, int $status = 400): void {
    http_response_code($status);
    echo json_encode(['success' => false, 'error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

function getNextStatusId(PDO $db, int $currentStatusId): ?int {
    $stmt = $db->prepare("SELECT id FROM statuses WHERE sort_order > (SELECT sort_order FROM statuses WHERE id = ?) ORDER BY sort_order ASC LIMIT 1");
    $stmt->execute([$currentStatusId]);
    return $stmt->fetchColumn() ?: null;
}

function getStatusIdBySlug(PDO $db, string $slug): ?int {
    $stmt = $db->prepare("SELECT id FROM statuses WHERE slug = ?");
    $stmt->execute([$slug]);
    return $stmt->fetchColumn() ?: null;
}

/**
 * Keep a project's sponsor history records in sync with the project.
 * Every track kind that is enabled for the project's sponsor entity type and
 * supports project linking gets one record per project. Fields whose schema
 * declares a sync source are always rewritten from the project; other fields
 * are preserved.
 */
function syncProjectSponsorHistory(PDO $db, int $projectId): void {
    $stmt = $db->prepare("SELECT id, sponsor_id, title, notes, planned_publish_date FROM projects WHERE id = ?");
    $stmt->execute([$projectId]);
    $p = $stmt->fetch();
    if (!$p) return;

    $sponsorId = $p['sponsor_id'] ? (int)$p['sponsor_id'] : null;

    // kinds => [field_key => sync_source] for the sponsor's entity type
    $kinds = [];
    if ($sponsorId) {
        $stmt = $db->prepare("SELECT tk.id
                              FROM sponsors s
                              JOIN entity_type_track_kinds ettk ON ettk.entity_type_id = s.entity_type_id
                              JOIN track_kinds tk ON tk.id = ettk.track_kind_id
                              WHERE s.id = ? AND tk.link_to_project = 1");
        $stmt->execute([$sponsorId]);
        foreach ($stmt->fetchAll() as $k) {
            $kinds[(int)$k['id']] = [];
        }
        if ($kinds) {
            $stmt = $db->query("SELECT track_kind_id, field_key, sync_from FROM track_kind_fields WHERE sync_from IS NOT NULL");
            foreach ($stmt->fetchAll() as $f) {
                $kindId = (int)$f['track_kind_id'];
                if (isset($kinds[$kindId])) {
                    $kinds[$kindId][$f['field_key']] = $f['sync_from'];
                }
            }
        }
    }

    $stmt = $db->prepare("SELECT id, track_kind_id, data FROM sponsor_kind_records WHERE project_id = ?");
    $stmt->execute([$projectId]);
    $linked = [];
    foreach ($stmt->fetchAll() as $row) {
        $linked[(int)$row['track_kind_id']] = $row;
    }

    foreach ($kinds as $kindId => $sourceMap) {
        $synced = [];
        foreach ($sourceMap as $fieldKey => $source) {
            $value = match ($source) {
                'project_title' => $p['title'],
                'project_notes' => $p['notes'],
                'project_publish_date' => $p['planned_publish_date'],
                default => null,
            };
            $synced[$fieldKey] = ($value !== null && $value !== '') ? (string)$value : null;
        }

        if (isset($linked[$kindId])) {
            $row = $linked[$kindId];
            $data = json_decode((string)$row['data'], true) ?: [];
            foreach ($synced as $k => $v) {
                $data[$k] = $v; // non-synced fields are preserved
            }
            $db->prepare("UPDATE sponsor_kind_records SET data = ?, sponsor_id = ? WHERE id = ?")
                ->execute([json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $sponsorId, (int)$row['id']]);
        } else {
            $db->prepare("INSERT INTO sponsor_kind_records (sponsor_id, track_kind_id, project_id, data, created_at, updated_at)
                          VALUES (?, ?, ?, ?, NOW(), NOW())")
                ->execute([$sponsorId, $kindId, $projectId, json_encode($synced, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
        }
    }

    // Drop records whose kind is no longer enabled for the project's sponsor
    foreach ($linked as $kindId => $row) {
        if (!isset($kinds[$kindId])) {
            $db->prepare("DELETE FROM sponsor_kind_records WHERE id = ?")->execute([(int)$row['id']]);
        }
    }
}

function loadTerms(): array {
    $defaults = [
        'app_name' => 'Simple Project Manager',
        'project_singular' => 'Project',
        'project_plural' => 'Projects',
        'part_singular' => 'Part',
        'part_plural' => 'Parts',
        'company_singular' => 'Company',
        'company_plural' => 'Companies',
        'type_singular' => 'Type',
        'type_plural' => 'Types',
        'status_singular' => 'Status',
        'status_plural' => 'Statuses',
        'stage_singular' => 'Stage',
        'stage_plural' => 'Stages',
        'track_kind_singular' => 'Track Kind',
        'track_kind_plural' => 'Track Kinds',
        'catalog_singular' => 'Catalog',
        'catalog_plural' => 'Catalogs',
        'entity_type_singular' => 'Entity Type',
        'entity_type_plural' => 'Entity Types',
        'view_board' => 'Board',
        'view_table' => 'Table',
        'view_calendar' => 'Calendar',
        'part_date_label' => 'Scheduled Live Date',
        'hide_completed' => 'Hide Completed',
        'project_complete' => 'Project Complete',
        'view_archive' => 'Archive',
        'restore' => 'Restore',
    ];
    try {
        $db = getDB();
        $stmt = $db->query("SELECT term_key, term_value FROM terminology");
        while ($row = $stmt->fetch()) {
            if ($row['term_value'] !== '') {
                $defaults[$row['term_key']] = $row['term_value'];
            }
        }
    } catch (PDOException $e) {
        // Table may not exist yet
    }
    return $defaults;
}

function sendEmail(string $to, string $subject, string $htmlBody): bool {
    global $SMTP_HOST, $SMTP_PORT, $SMTP_USER, $SMTP_PASS, $SMTP_ENCRYPT, $MAIL_FROM, $MAIL_FROM_NAME;

    $host    = !empty($SMTP_HOST)    ? $SMTP_HOST    : SMTP_HOST;
    $port    = !empty($SMTP_PORT)    ? (int)$SMTP_PORT : (int)SMTP_PORT;
    $user    = !empty($SMTP_USER)    ? $SMTP_USER    : SMTP_USER;
    $pass    = !empty($SMTP_PASS)    ? $SMTP_PASS    : SMTP_PASS;
    $encrypt = !empty($SMTP_ENCRYPT) ? $SMTP_ENCRYPT : SMTP_ENCRYPT;
    $from    = !empty($MAIL_FROM)    ? $MAIL_FROM    : MAIL_FROM;
    $fromName = !empty($MAIL_FROM_NAME) ? $MAIL_FROM_NAME : '';

    if ($host && $host !== '') {
        require_once __DIR__ . '/../public/inc/PHPMailer/src/Exception.php';
        require_once __DIR__ . '/../public/inc/PHPMailer/src/PHPMailer.php';
        require_once __DIR__ . '/../public/inc/PHPMailer/src/SMTP.php';
        try {
            $mail = new \PHPMailer\PHPMailer\PHPMailer(true);
            $mail->isSMTP();
            $mail->Host       = $host;
            $mail->SMTPAuth   = true;
            $mail->Username   = $user;
            $mail->Password   = $pass;
            $mail->SMTPSecure = $encrypt;
            $mail->Port       = $port;
            $mail->CharSet    = 'UTF-8';
            $mail->setFrom($from, $fromName);
            $mail->addAddress($to);
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body    = $htmlBody;
            $mail->AltBody = strip_tags($htmlBody);
            $mail->send();
            return true;
        } catch (\Exception $e) {
            error_log("PHPMailer SMTP failed: " . $e->getMessage());
            return false;
        }
    }
    $fromHeader = $from;
    if ($fromName) {
        $fromHeader = '=?UTF-8?B?' . base64_encode($fromName) . '?= <' . $from . '>';
    }
    $headers = "MIME-Version: 1.0\r\nContent-type: text/html; charset=UTF-8\r\nFrom: " . $fromHeader . "\r\n";
    return mail($to, $subject, $htmlBody, $headers);
}
