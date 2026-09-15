<?php
require_once __DIR__ . '/config.php';
requireAuth();

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : null;

switch ($method) {
    case 'GET':
        if ($id) {
            getProject($db, $id);
        } else {
            finalizeCompletedProjects($db);
            listProjects($db);
        }
        break;
    case 'POST':
        requireEditor();
        $action = $_GET['action'] ?? '';
        if ($action === 'archive') { archiveProject($db, $id); break; }
        if ($action === 'restore') { restoreProject($db, $id); break; }
        createProject($db);
        break;
    case 'PUT':
        if ($id) { requireEditor(); updateProject($db, $id); }
        else error('ID required');
        break;
    case 'DELETE':
        if ($id) { requireEditor(); deleteProject($db, $id); }
        else error('ID required');
        break;
    default:
        error('Method not allowed', 405);
}

function listProjects(PDO $db): void {
    $where = ['1=1'];
    $params = [];

    [$accessWhere, $accessParams] = getCompanyAccessFilter($db, (int)$_SESSION['user_id']);
    $where[] = $accessWhere;
    $params = array_merge($params, $accessParams);

    $showArchived = ($_GET['archived'] ?? '') === '1';
    $where[] = $showArchived ? 'p.archived_at IS NOT NULL' : 'p.archived_at IS NULL';

    if (!empty($_GET['company_id'])) {
        $where[] = 'p.company_id = ?';
        $params[] = (int)$_GET['company_id'];
    }
    if (!empty($_GET['type_id'])) {
        $where[] = 'p.project_type_id = ?';
        $params[] = (int)$_GET['type_id'];
    }
    if (!empty($_GET['status_id'])) {
        $where[] = 'p.status_id = ?';
        $params[] = (int)$_GET['status_id'];
    }
    if (!empty($_GET['sponsor_id'])) {
        $where[] = 'p.sponsor_id = ?';
        $params[] = (int)$_GET['sponsor_id'];
    }
    if (!empty($_GET['search'])) {
        $where[] = '(p.title LIKE ? OR p.notes LIKE ? OR sp.name LIKE ?)';
        $params[] = '%' . $_GET['search'] . '%';
        $params[] = '%' . $_GET['search'] . '%';
        $params[] = '%' . $_GET['search'] . '%';
    }

    $select = "SELECT p.*, c.name AS company_name, c.color AS company_color,
            t.name AS type_name, t.color AS type_color, s.name AS status_name, s.color AS status_color,
            u.display_name AS created_by_name, a.display_name AS assigned_to_name,
            sp.name AS sponsor_name, sp.entity_type_id AS sponsor_type, et.name AS sponsor_type_name, et.name_plural AS sponsor_type_name_plural
            FROM projects p
            LEFT JOIN companies c ON c.id = p.company_id
            LEFT JOIN project_types t ON t.id = p.project_type_id
            LEFT JOIN statuses s ON s.id = p.status_id
            LEFT JOIN users u ON u.id = p.created_by
            LEFT JOIN users a ON a.id = p.assigned_to
            LEFT JOIN sponsors sp ON sp.id = p.sponsor_id
            LEFT JOIN entity_types et ON et.id = sp.entity_type_id
            WHERE " . implode(' AND ', $where);

    if (!empty($_GET['count'])) {
        $countSql = "SELECT COUNT(*)
            FROM projects p
            LEFT JOIN project_types t ON t.id = p.project_type_id
            LEFT JOIN statuses s ON s.id = p.status_id
            LEFT JOIN sponsors sp ON sp.id = p.sponsor_id
            WHERE " . implode(' AND ', $where);
        $countStmt = $db->prepare($countSql);
        $countStmt->execute($params);
        respond(['count' => (int)$countStmt->fetchColumn()]);
    }

    $order = $showArchived ? "ORDER BY p.archived_at DESC, p.title ASC" : "ORDER BY p.sort_position ASC, p.updated_at DESC";
    $stmt = $db->prepare($select . " " . $order);
    $stmt->execute($params);
    $projects = $stmt->fetchAll();

    foreach ($projects as &$project) {
        $project['parts'] = getProjectParts($db, $project['id']);
    }

    respond($projects);
}

function getProject(PDO $db, int $id): void {
    $stmt = $db->prepare("SELECT p.*, c.name AS company_name, c.color AS company_color,
            t.name AS type_name, t.color AS type_color, s.name AS status_name, s.color AS status_color,
            u.display_name AS created_by_name, a.display_name AS assigned_to_name,
            sp.name AS sponsor_name, sp.entity_type_id AS sponsor_type, et.name AS sponsor_type_name, et.name_plural AS sponsor_type_name_plural
            FROM projects p
            LEFT JOIN companies c ON c.id = p.company_id
            LEFT JOIN project_types t ON t.id = p.project_type_id
            LEFT JOIN statuses s ON s.id = p.status_id
            LEFT JOIN users u ON u.id = p.created_by
            LEFT JOIN users a ON a.id = p.assigned_to
            LEFT JOIN sponsors sp ON sp.id = p.sponsor_id
            LEFT JOIN entity_types et ON et.id = sp.entity_type_id
            WHERE p.id = ?");
    $stmt->execute([$id]);
    $project = $stmt->fetch();
    if (!$project) error('Project not found', 404);

    $project['parts'] = getProjectParts($db, $project['id']);
    respond($project);
}

function createProject(PDO $db): void {
    $data = getJSON();
    if (empty($data['title'])) error('Title is required');
    if (empty($data['project_type_id'])) error('Project type is required');

    $status_id = $data['status_id'] ?? (getStatusIdBySlug($db, 'idea') ?: 1);
    $company_id = $data['company_id'] ?? null;

    if ($company_id && !isSuperAdmin()) {
        if (!userHasCompanyAccess($db, (int)$_SESSION['user_id'], (int)$company_id)) {
            error('You do not have access to this company');
        }
    }

    $stmt = $db->prepare("INSERT INTO projects (title, company_id, project_type_id, status_id, sponsor_id, planned_publish_date, notes, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $stmt->execute([
        $data['title'],
        $company_id ?: null,
        $data['project_type_id'],
        $status_id,
        $data['sponsor_id'] ?? null,
        $data['planned_publish_date'] ?? null,
        $data['notes'] ?? null,
        $_SESSION['user_id'],
    ]);
    $projectId = (int)$db->lastInsertId();

    logActivity($db, [
        'company_id' => $company_id ? (int)$company_id : null,
        'entity_type' => 'project',
        'entity_id' => $projectId,
        'entity_name' => $data['title'],
        'action' => 'created',
    ]);

    syncProjectSponsorHistory($db, $projectId);

    getProject($db, $projectId);
}

function updateProject(PDO $db, int $id): void {
    $data = getJSON();
    if (!$data) error('No data provided');

    if (!isSuperAdmin()) {
        $companyCheck = $data['company_id'] ?? null;
        if ($companyCheck) {
            if (!userHasCompanyAccess($db, (int)$_SESSION['user_id'], (int)$companyCheck)) {
                error('You do not have access to this company');
            }
        } else {
            $stmt = $db->prepare("SELECT company_id FROM projects WHERE id = ?");
            $stmt->execute([$id]);
            $currentCompanyId = $stmt->fetchColumn();
            if ($currentCompanyId && !userHasCompanyAccess($db, (int)$_SESSION['user_id'], (int)$currentCompanyId)) {
                error('You do not have access to this project');
            }
        }
    }

    // Fetch old state for logging
    $stmt = $db->prepare("SELECT p.title, p.company_id, p.project_type_id, p.status_id,
            p.planned_publish_date, p.notes, p.archived_at,
            c.name AS company_name, t.name AS type_name, s.name AS status_name
            FROM projects p
            LEFT JOIN companies c ON c.id = p.company_id
            LEFT JOIN project_types t ON t.id = p.project_type_id
            LEFT JOIN statuses s ON s.id = p.status_id
            WHERE p.id = ?");
    $stmt->execute([$id]);
    $old = $stmt->fetch();
    if (!$old) error('Project not found', 404);

    $fields = [];
    $params = [];

    foreach (['title', 'company_id', 'project_type_id', 'status_id', 'sponsor_id', 'planned_publish_date', 'notes', 'assigned_to', 'sort_position'] as $f) {
        if (array_key_exists($f, $data)) {
            $fields[] = "$f = ?";
            $params[] = $data[$f] === '' ? null : $data[$f];
        }
    }

    if (empty($fields)) error('No fields to update');

    $params[] = $id;
    $stmt = $db->prepare("UPDATE projects SET " . implode(', ', $fields) . " WHERE id = ?");
    $stmt->execute($params);

    // Log changes
    $tracked = ['title', 'company_id', 'project_type_id', 'status_id', 'sponsor_id', 'planned_publish_date', 'notes'];
    $changes = [];
    foreach ($tracked as $f) {
        if (!array_key_exists($f, $data)) continue;
        $newVal = $data[$f] === '' ? null : $data[$f];
        $oldVal = $old[$f] ?? null;
        if ($newVal == $oldVal) continue;

        $change = ['old' => $oldVal, 'new' => $newVal];
        if ($f === 'company_id') {
            $change['old_label'] = $old['company_name'] ?? null;
            $stmt2 = $db->prepare("SELECT name FROM companies WHERE id = ?");
            $stmt2->execute([$newVal]);
            $change['new_label'] = $stmt2->fetchColumn();
        } elseif ($f === 'project_type_id') {
            $change['old_label'] = $old['type_name'] ?? null;
            $stmt2 = $db->prepare("SELECT name FROM project_types WHERE id = ?");
            $stmt2->execute([$newVal]);
            $change['new_label'] = $stmt2->fetchColumn();
        } elseif ($f === 'status_id') {
            $change['old_label'] = $old['status_name'] ?? null;
            $stmt2 = $db->prepare("SELECT name FROM statuses WHERE id = ?");
            $stmt2->execute([$newVal]);
            $change['new_label'] = $stmt2->fetchColumn();
        } elseif ($f === 'sponsor_id') {
            $change['old_label'] = $old['sponsor_name'] ?? null;
            $stmt2 = $db->prepare("SELECT name FROM sponsors WHERE id = ?");
            $stmt2->execute([$newVal]);
            $change['new_label'] = $stmt2->fetchColumn();
        }
        $changes[$f] = $change;
    }

    if (!empty($changes)) {
        $companyId = $data['company_id'] ?? $old['company_id'];
        logActivity($db, [
            'company_id' => $companyId ? (int)$companyId : null,
            'entity_type' => 'project',
            'entity_id' => $id,
            'entity_name' => $data['title'] ?? $old['title'],
            'action' => 'updated',
            'changes' => $changes,
        ]);
    }

    syncProjectSponsorHistory($db, $id);
    restoreProjectIfNotCompleted($db, $id);

    getProject($db, $id);
}

function deleteProject(PDO $db, int $id): void {
    // Fetch project info before deletion for logging
    $stmt = $db->prepare("SELECT title, company_id FROM projects WHERE id = ?");
    $stmt->execute([$id]);
    $project = $stmt->fetch();
    if (!$project) error('Project not found', 404);

    if (!isSuperAdmin()) {
        if ($project['company_id'] && !userHasCompanyAccess($db, (int)$_SESSION['user_id'], (int)$project['company_id'])) {
            error('You do not have access to this project');
        }
    }

    logActivity($db, [
        'company_id' => $project['company_id'] ? (int)$project['company_id'] : null,
        'entity_type' => 'project',
        'entity_id' => $id,
        'entity_name' => $project['title'],
        'action' => 'deleted',
    ]);

    $stmt = $db->prepare("DELETE FROM projects WHERE id = ?");
    $stmt->execute([$id]);
    respond(['message' => 'Deleted']);
}

function archiveProject(PDO $db, int $id): void {
    $p = requireProjectAccess($db, $id);
    if ($p['archived_at'] === null) {
        $db->prepare("UPDATE projects SET archived_at = NOW() WHERE id = ?")->execute([$id]);
        logActivity($db, [
            'company_id' => $p['company_id'] ? (int)$p['company_id'] : null,
            'entity_type' => 'project',
            'entity_id' => $id,
            'entity_name' => $p['title'],
            'action' => 'archived',
        ]);
    }
    getProject($db, $id);
}

function restoreProject(PDO $db, int $id): void {
    $p = requireProjectAccess($db, $id);
    if ($p['archived_at'] !== null) {
        $db->prepare("UPDATE projects SET archived_at = NULL WHERE id = ?")->execute([$id]);
        logActivity($db, [
            'company_id' => $p['company_id'] ? (int)$p['company_id'] : null,
            'entity_type' => 'project',
            'entity_id' => $id,
            'entity_name' => $p['title'],
            'action' => 'restored',
        ]);
    }
    getProject($db, $id);
}

function requireProjectAccess(PDO $db, int $id): array {
    $stmt = $db->prepare("SELECT id, title, company_id, archived_at, status_id, project_type_id FROM projects WHERE id = ?");
    $stmt->execute([$id]);
    $p = $stmt->fetch();
    if (!$p) error('Project not found', 404);
    if (!isSuperAdmin() && $p['company_id'] && !userHasCompanyAccess($db, (int)$_SESSION['user_id'], (int)$p['company_id'])) {
        error('You do not have access to this project');
    }
    return $p;
}

function getProjectParts(PDO $db, int $projectId): array {
    $stmt = $db->prepare("SELECT * FROM project_parts WHERE project_id = ? ORDER BY sort_order ASC");
    $stmt->execute([$projectId]);
    return $stmt->fetchAll();
}

/**
 * Auto-finalize projects whose live date has passed.
 * Mirrors the client's isProjectCompleted() date rule (excluding the
 * status==published shortcut), then moves such projects to the final status
 * of their project type (last active status in the type's pipeline, falling
 * back to the last active status in the global order). Idempotent — only
 * projects whose status differs are touched, and each move is logged.
 */
function finalizeCompletedProjects(PDO $db): void {
    $finalByType = [];
    $rows = $db->query("SELECT ts.type_id, ts.status_id
                        FROM type_statuses ts
                        JOIN statuses s ON s.id = ts.status_id AND s.is_active = 1
                        ORDER BY ts.type_id ASC, ts.sort_order ASC, ts.status_id ASC")->fetchAll();
    foreach ($rows as $r) {
        $finalByType[(int)$r['type_id']] = (int)$r['status_id'];
    }

    $statusNames = [];
    $nameRows = $db->query("SELECT id, name FROM statuses")->fetchAll();
    foreach ($nameRows as $r) {
        $statusNames[(int)$r['id']] = $r['name'];
    }

    $globalRows = $db->query("SELECT id FROM statuses WHERE is_active = 1 ORDER BY sort_order ASC, id ASC")->fetchAll();
    $globalFinal = $globalRows ? (int)$globalRows[count($globalRows) - 1]['id'] : null;
    if (!$globalFinal) return;

    [$accessWhere, $accessParams] = getCompanyAccessFilter($db, (int)$_SESSION['user_id']);
    $stmt = $db->prepare("SELECT p.id, p.company_id, p.title, p.project_type_id, p.status_id, p.planned_publish_date,
                s.name AS status_name,
                (SELECT COUNT(*) FROM project_parts pp WHERE pp.project_id = p.id) AS part_count,
                (SELECT COUNT(*) FROM project_parts pp WHERE pp.project_id = p.id
                    AND pp.planned_publish_date IS NOT NULL AND pp.planned_publish_date < CURDATE()) AS passed_parts
                FROM projects p
                LEFT JOIN statuses s ON s.id = p.status_id
                WHERE $accessWhere
                AND p.archived_at IS NULL");
    $stmt->execute($accessParams);
    $projects = $stmt->fetchAll();

    $update = $db->prepare("UPDATE projects SET status_id = ? WHERE id = ?");
    foreach ($projects as $p) {
        $partCount = (int)$p['part_count'];
        $completed = $partCount > 0
            ? ((int)$p['passed_parts'] === $partCount)
            : ($p['planned_publish_date'] !== null && $p['planned_publish_date'] < date('Y-m-d'));
        if (!$completed) continue;

        $typeId = (int)$p['project_type_id'];
        $finalId = $finalByType[$typeId] ?? $globalFinal;
        if (!$finalId || (int)$p['status_id'] === $finalId) continue;

        $update->execute([$finalId, (int)$p['id']]);
        logActivity($db, [
            'company_id' => $p['company_id'] ? (int)$p['company_id'] : null,
            'entity_type' => 'project',
            'entity_id' => (int)$p['id'],
            'entity_name' => $p['title'],
            'action' => 'auto-finalized',
            'changes' => [
                'status_id' => [
                    'old' => (int)$p['status_id'],
                    'new' => $finalId,
                    'old_label' => $p['status_name'] ?? null,
                    'new_label' => $statusNames[$finalId] ?? null,
                ],
            ],
        ]);
    }
}
