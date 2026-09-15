<?php
require_once __DIR__ . '/config.php';
requireAuth();

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
    case 'GET':
        $stmt = $db->query("
            SELECT ts.*, s.name AS status_name, s.slug AS status_slug, s.color AS status_color, pt.name AS type_name
            FROM type_statuses ts
            JOIN statuses s ON ts.status_id = s.id
            JOIN project_types pt ON ts.type_id = pt.id
            ORDER BY ts.type_id, ts.sort_order
        ");
        respond($stmt->fetchAll());
        break;

    case 'POST':
        requireSuperAdmin();
        $data = getJSON();
        if (empty($data['type_id']) || empty($data['status_id'])) error('type_id and status_id required');
        $stmt = $db->prepare("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM type_statuses WHERE type_id = ?");
        $stmt->execute([(int)$data['type_id']]);
        $nextOrder = (int)$stmt->fetchColumn();
        $stmt = $db->prepare("INSERT IGNORE INTO type_statuses (type_id, status_id, sort_order) VALUES (?, ?, ?)");
        $stmt->execute([(int)$data['type_id'], (int)$data['status_id'], $nextOrder]);
        respond(['message' => 'Added']);
        break;

    case 'PUT':
        requireSuperAdmin();
        $data = getJSON();
        $typeId = isset($_GET['type_id']) ? (int)$_GET['type_id'] : 0;
        if (!$typeId || empty($data['order']) || !is_array($data['order'])) error('type_id and order array required');
        $stmt = $db->prepare("UPDATE type_statuses SET sort_order = ? WHERE type_id = ? AND status_id = ?");
        $db->beginTransaction();
        foreach ($data['order'] as $i => $statusId) {
            $stmt->execute([$i, $typeId, (int)$statusId]);
        }
        $db->commit();
        respond(['message' => 'Reordered']);
        break;

    case 'DELETE':
        requireSuperAdmin();
        $typeId = isset($_GET['type_id']) ? (int)$_GET['type_id'] : 0;
        $statusId = isset($_GET['status_id']) ? (int)$_GET['status_id'] : 0;
        if (!$typeId || !$statusId) error('type_id and status_id required');
        $stmt = $db->prepare("DELETE FROM type_statuses WHERE type_id = ? AND status_id = ?");
        $stmt->execute([$typeId, $statusId]);
        respond(['message' => 'Removed']);
        break;

    default:
        error('Method not allowed', 405);
}
