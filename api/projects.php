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
            listProjects($db);
        }
        break;
    case 'POST':
        requireEditor();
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

    $sql = "SELECT p.*, c.name AS company_name, c.color AS company_color,
            t.name AS type_name, s.name AS status_name,
            u.display_name AS created_by_name, a.display_name AS assigned_to_name,
            sp.name AS sponsor_name, sp.type AS sponsor_type
            FROM projects p
            LEFT JOIN companies c ON c.id = p.company_id
            LEFT JOIN project_types t ON t.id = p.project_type_id
            LEFT JOIN statuses s ON s.id = p.status_id
            LEFT JOIN users u ON u.id = p.created_by
            LEFT JOIN users a ON a.id = p.assigned_to
            LEFT JOIN sponsors sp ON sp.id = p.sponsor_id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY p.sort_position ASC, p.updated_at DESC";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $projects = $stmt->fetchAll();

    foreach ($projects as &$project) {
        $project['parts'] = getProjectParts($db, $project['id']);
    }

    respond($projects);
}

function getProject(PDO $db, int $id): void {
    $stmt = $db->prepare("SELECT p.*, c.name AS company_name, c.color AS company_color,
            t.name AS type_name, s.name AS status_name,
            u.display_name AS created_by_name, a.display_name AS assigned_to_name,
            sp.name AS sponsor_name, sp.type AS sponsor_type
            FROM projects p
            LEFT JOIN companies c ON c.id = p.company_id
            LEFT JOIN project_types t ON t.id = p.project_type_id
            LEFT JOIN statuses s ON s.id = p.status_id
            LEFT JOIN users u ON u.id = p.created_by
            LEFT JOIN users a ON a.id = p.assigned_to
            LEFT JOIN sponsors sp ON sp.id = p.sponsor_id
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
            p.planned_publish_date, p.notes,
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

function getProjectParts(PDO $db, int $projectId): array {
    $stmt = $db->prepare("SELECT * FROM project_parts WHERE project_id = ? ORDER BY sort_order ASC");
    $stmt->execute([$projectId]);
    return $stmt->fetchAll();
}
