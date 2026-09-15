<?php
require_once __DIR__ . '/config.php';

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];
$projectId = isset($_GET['project_id']) ? (int)$_GET['project_id'] : null;
$id = isset($_GET['id']) ? (int)$_GET['id'] : null;

switch ($method) {
    case 'GET':
        requireAuth();
        if (!$projectId) error('project_id required');
        if (!userHasProjectAccess($db, (int)$_SESSION['user_id'], $projectId)) {
            error('Access denied', 403);
        }
        $stmt = $db->prepare("SELECT * FROM project_parts WHERE project_id = ? ORDER BY sort_order ASC");
        $stmt->execute([$projectId]);
        respond($stmt->fetchAll());
        break;
    case 'POST':
        requireEditor();
        $data = getJSON();
        if (empty($data['project_id'])) error('project_id required');
        if (empty($data['title'])) error('title required');
        if (!userHasProjectAccess($db, (int)$_SESSION['user_id'], (int)$data['project_id'])) {
            error('Access denied', 403);
        }
        $maxSort = $db->prepare("SELECT MAX(sort_order) FROM project_parts WHERE project_id = ?");
        $maxSort->execute([$data['project_id']]);
        $next = isset($data['sort_order']) ? (int)$data['sort_order'] : ((int)$maxSort->fetchColumn()) + 1;
        $stmt = $db->prepare("INSERT INTO project_parts (project_id, title, planned_publish_date, sort_order) VALUES (?, ?, ?, ?)");
        $stmt->execute([$data['project_id'], $data['title'], $data['planned_publish_date'] ?? null, $next]);
        $partId = (int)$db->lastInsertId();
        $stmt2 = $db->prepare("SELECT * FROM project_parts WHERE id = ?");
        $stmt2->execute([$partId]);
        $part = $stmt2->fetch();

        // Log part creation
        $projStmt = $db->prepare("SELECT p.title AS project_name, p.company_id FROM projects p WHERE p.id = ?");
        $projStmt->execute([$data['project_id']]);
        $projInfo = $projStmt->fetch();
        logActivity($db, [
            'company_id' => $projInfo ? (int)$projInfo['company_id'] : null,
            'entity_type' => 'part',
            'entity_id' => $partId,
            'entity_name' => $data['title'],
            'action' => 'created',
            'changes' => ['project' => $projInfo ? $projInfo['project_name'] : ''],
        ]);

        restoreProjectIfNotCompleted($db, (int)$data['project_id']);

        respond($part);
        break;
    case 'PUT':
        requireEditor();
        if (!$id) error('id required');
        $data = getJSON();
        $stmt = $db->prepare("SELECT pp.project_id, pp.title, pp.planned_publish_date FROM project_parts pp WHERE pp.id = ?");
        $stmt->execute([$id]);
        $partRow = $stmt->fetch();
        if (!$partRow) error('Part not found', 404);
        $partProjectId = $partRow['project_id'];
        if ($partProjectId && !userHasProjectAccess($db, (int)$_SESSION['user_id'], (int)$partProjectId)) {
            error('Access denied', 403);
        }
        $fields = []; $params = [];
        foreach (['title', 'planned_publish_date', 'sort_order'] as $f) {
            if (array_key_exists($f, $data)) { $fields[] = "$f = ?"; $params[] = $data[$f]; }
        }
        if (empty($fields)) error('No fields');
        $params[] = $id;
        $db->prepare("UPDATE project_parts SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);

        // Log part changes
        $changes = [];
        foreach (['title', 'planned_publish_date'] as $f) {
            if (!array_key_exists($f, $data)) continue;
            $newVal = $data[$f] === '' ? null : $data[$f];
            $oldVal = $partRow[$f] ?? null;
            if ($newVal == $oldVal) continue;
            $changes[$f] = ['old' => $oldVal, 'new' => $newVal];
        }
        if (!empty($changes)) {
            $projStmt = $db->prepare("SELECT p.title AS project_name, p.company_id FROM projects p WHERE p.id = ?");
            $projStmt->execute([$partProjectId]);
            $projInfo = $projStmt->fetch();
            logActivity($db, [
                'company_id' => $projInfo ? (int)$projInfo['company_id'] : null,
                'entity_type' => 'part',
                'entity_id' => $id,
                'entity_name' => $data['title'] ?? $partRow['title'],
                'action' => 'updated',
                'changes' => array_merge($changes, ['project' => $projInfo ? $projInfo['project_name'] : '']),
            ]);
        }

        restoreProjectIfNotCompleted($db, (int)$partProjectId);

        $stmt = $db->prepare("SELECT * FROM project_parts WHERE id = ?");
        $stmt->execute([$id]);
        respond($stmt->fetch());
        break;
    case 'DELETE':
        requireEditor();
        if (!$id) error('id required');
        $stmt = $db->prepare("SELECT pp.project_id, pp.title FROM project_parts pp WHERE pp.id = ?");
        $stmt->execute([$id]);
        $partRow = $stmt->fetch();
        if (!$partRow) error('Part not found', 404);
        $partProjectId = $partRow['project_id'];
        if ($partProjectId && !userHasProjectAccess($db, (int)$_SESSION['user_id'], (int)$partProjectId)) {
            error('Access denied', 403);
        }

        // Log part deletion
        $projStmt = $db->prepare("SELECT p.title AS project_name, p.company_id FROM projects p WHERE p.id = ?");
        $projStmt->execute([$partProjectId]);
        $projInfo = $projStmt->fetch();
        logActivity($db, [
            'company_id' => $projInfo ? (int)$projInfo['company_id'] : null,
            'entity_type' => 'part',
            'entity_id' => $id,
            'entity_name' => $partRow['title'],
            'action' => 'deleted',
            'changes' => ['project' => $projInfo ? $projInfo['project_name'] : ''],
        ]);

        $db->prepare("DELETE FROM project_parts WHERE id = ?")->execute([$id]);

        restoreProjectIfNotCompleted($db, (int)$partProjectId);

        respond(['message' => 'Deleted']);
        break;
    default:
        error('Method not allowed', 405);
}
