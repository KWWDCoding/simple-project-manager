<?php
require_once __DIR__ . '/config.php';
requireAuth();

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : null;

switch ($method) {
    case 'GET':
        $types = $db->query("SELECT * FROM project_types ORDER BY sort_order ASC")->fetchAll();
        $tsMap = $db->query("SELECT type_id, GROUP_CONCAT(status_id) FROM type_statuses GROUP BY type_id")->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($types as &$t) {
            $t['status_ids'] = isset($tsMap[$t['id']]) ? array_map('intval', explode(',', $tsMap[$t['id']])) : [];
        }
        respond($types);
        break;
    case 'POST':
        requireSuperAdmin();
        $data = getJSON();
        if (empty($data['name'])) error('Name required');
        $slug = $data['slug'] ?? strtolower(preg_replace('/[^a-z0-9]+/', '-', trim($data['name'])));
        if (!empty($data['is_default'])) {
            $db->exec("UPDATE project_types SET is_default = 0");
        }
        $stmt = $db->prepare("INSERT INTO project_types (name, slug, sort_order, is_default, color) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$data['name'], $slug, $data['sort_order'] ?? 0, $data['is_default'] ?? 0, $data['color'] ?? null]);
        $stmt = $db->prepare("SELECT * FROM project_types WHERE id = ?");
        $stmt->execute([$db->lastInsertId()]);
        respond($stmt->fetch());
        break;
    case 'PUT':
        if (!$id) error('ID required');
        requireSuperAdmin();
        $data = getJSON();
        $fields = []; $params = [];
        foreach (['name', 'slug', 'color', 'sort_order', 'is_default', 'is_active'] as $f) {
            if (array_key_exists($f, $data)) { $fields[] = "$f = ?"; $params[] = $data[$f]; }
        }
        if (empty($fields)) error('No fields');
        if (array_key_exists('is_default', $data) && $data['is_default']) {
            $db->exec("UPDATE project_types SET is_default = 0");
        }
        $params[] = $id;
        $db->prepare("UPDATE project_types SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);
        $stmt = $db->prepare("SELECT * FROM project_types WHERE id = ?");
        $stmt->execute([$id]);
        respond($stmt->fetch());
        break;
    case 'DELETE':
        if (!$id) error('ID required');
        requireSuperAdmin();
        $moveTo = isset($_GET['move_to']) ? (int)$_GET['move_to'] : 0;
        if ($moveTo) {
            $stmt = $db->prepare("SELECT COUNT(*) FROM projects WHERE project_type_id = ?");
            $stmt->execute([$id]);
            $count = (int)$stmt->fetchColumn();
            if ($count > 0) {
                $db->prepare("UPDATE projects SET project_type_id = ? WHERE project_type_id = ?")->execute([$moveTo, $id]);
            }
        } else {
            $stmt = $db->prepare("SELECT COUNT(*) FROM projects WHERE project_type_id = ?");
            $stmt->execute([$id]);
            $count = (int)$stmt->fetchColumn();
            if ($count > 0) error("$count projects are in this type. Use move_to to migrate them.", 400);
        }
        $db->prepare("DELETE FROM project_types WHERE id = ?")->execute([$id]);
        respond(['message' => 'Deleted']);
        break;
    default:
        error('Method not allowed', 405);
}
