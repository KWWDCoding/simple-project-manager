<?php
require_once __DIR__ . '/config.php';
requireAuth();

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : null;

switch ($method) {
    case 'GET':
        if (!empty($_GET['type_id'])) {
            $stmt = $db->prepare("SELECT st.*, s.name AS status_name FROM stage_templates st
                    JOIN statuses s ON s.id = st.status_id
                    WHERE st.project_type_id = ? ORDER BY st.sort_order ASC");
            $stmt->execute([(int)$_GET['type_id']]);
        } else {
            $stmt = $db->query("SELECT st.*, pt.name AS type_name, s.name AS status_name
                    FROM stage_templates st
                    JOIN project_types pt ON pt.id = st.project_type_id
                    JOIN statuses s ON s.id = st.status_id
                    ORDER BY pt.sort_order, st.sort_order ASC");
        }
        respond($stmt->fetchAll());
        break;
    case 'POST':
        requireSuperAdmin();
        $data = getJSON();
        if (empty($data['project_type_id']) || empty($data['name']) || empty($data['status_id'])) {
            error('project_type_id, name, and status_id required');
        }
        $stmt = $db->prepare("INSERT INTO stage_templates (project_type_id, name, description, status_id, sort_order) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([
            $data['project_type_id'], $data['name'], $data['description'] ?? null, $data['status_id'], $data['sort_order'] ?? 0,
        ]);
        $stmt = $db->prepare("SELECT * FROM stage_templates WHERE id = ?");
        $stmt->execute([$db->lastInsertId()]);
        respond($stmt->fetch());
        break;
    case 'PUT':
        if (!$id) error('ID required');
        requireSuperAdmin();
        $data = getJSON();
        $fields = []; $params = [];
        foreach (['name', 'description', 'status_id', 'sort_order', 'project_type_id'] as $f) {
            if (array_key_exists($f, $data)) { $fields[] = "$f = ?"; $params[] = $data[$f]; }
        }
        if (empty($fields)) error('No fields');
        $params[] = $id;
        $db->prepare("UPDATE stage_templates SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);
        $stmt = $db->prepare("SELECT * FROM stage_templates WHERE id = ?");
        $stmt->execute([$id]);
        respond($stmt->fetch());
        break;
    case 'DELETE':
        if (!$id) error('ID required');
        requireSuperAdmin();
        $db->prepare("DELETE FROM stage_templates WHERE id = ?")->execute([$id]);
        respond(['message' => 'Deleted']);
        break;
    default:
        error('Method not allowed', 405);
}
