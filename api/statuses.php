<?php
require_once __DIR__ . '/config.php';
requireAuth();

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
    case 'GET':
        $stmt = $db->query("SELECT * FROM statuses ORDER BY sort_order ASC");
        respond($stmt->fetchAll());
        break;

    case 'POST':
        requireSuperAdmin();
        $data = getJSON();
        if (empty($data['name'])) error('Name is required');
        $slug = $data['slug'] ?? strtolower(preg_replace('/[^a-z0-9]+/', '-', trim($data['name'])));
        $stmt = $db->query("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM statuses");
        $nextOrder = (int)$stmt->fetchColumn();
        $stmt = $db->prepare("INSERT INTO statuses (name, slug, sort_order, color, is_active) VALUES (?, ?, ?, ?, ?)");
        $stmt->execute([$data['name'], $slug, $nextOrder, $data['color'] ?? null, 1]);
        $stmt = $db->prepare("SELECT * FROM statuses WHERE id = ?");
        $stmt->execute([$db->lastInsertId()]);
        respond($stmt->fetch());
        break;

    case 'PUT':
        requireSuperAdmin();
        $data = getJSON();
        $id = isset($_GET['id']) ? (int)$_GET['id'] : null;

        if ($id) {
            // Update single status (name or is_active)
            $fields = [];
            $params = [];
            foreach (['name', 'slug', 'color', 'is_active'] as $f) {
                if (array_key_exists($f, $data)) {
                    $fields[] = "$f = ?";
                    $params[] = $data[$f];
                }
            }
            if (empty($fields)) error('No fields to update');
            $params[] = $id;
            $stmt = $db->prepare("UPDATE statuses SET " . implode(', ', $fields) . " WHERE id = ?");
            $stmt->execute($params);
            $stmt = $db->prepare("SELECT * FROM statuses WHERE id = ?");
            $stmt->execute([$id]);
            respond($stmt->fetch());
        } elseif (!empty($data['order']) && is_array($data['order'])) {
            // Reorder
            $stmt = $db->prepare("UPDATE statuses SET sort_order = ? WHERE id = ?");
            foreach ($data['order'] as $i => $id) {
                $stmt->execute([$i + 1, (int)$id]);
            }
            $stmt = $db->query("SELECT * FROM statuses ORDER BY sort_order ASC");
            respond($stmt->fetchAll());
        } else {
            error('No id or order provided');
        }
        break;

    case 'DELETE':
        requireSuperAdmin();
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        if (!$id) error('ID required');
        $moveTo = $_GET['move_to'] ?? null;

        $stmt = $db->prepare("SELECT * FROM statuses WHERE id = ?");
        $stmt->execute([$id]);
        $status = $stmt->fetch();
        if (!$status) error('Status not found', 404);

        if ($moveTo === 'prev' || $moveTo === 'next') {
            $orderCol = $moveTo === 'prev' ? 'sort_order <' : 'sort_order >';
            $orderDir = $moveTo === 'prev' ? 'DESC' : 'ASC';
            $stmt = $db->prepare("SELECT id FROM statuses WHERE $orderCol (SELECT sort_order FROM statuses WHERE id = ?) ORDER BY sort_order $orderDir LIMIT 1");
            $stmt->execute([$id]);
            $targetId = $stmt->fetchColumn();
            if (!$targetId) error('No adjacent status found to move projects to', 400);

            $stmt = $db->prepare("UPDATE projects SET status_id = ? WHERE status_id = ?");
            $stmt->execute([$targetId, $id]);
        } else {
            $stmt = $db->prepare("SELECT COUNT(*) FROM projects WHERE status_id = ?");
            $stmt->execute([$id]);
            $count = (int)$stmt->fetchColumn();
            if ($count > 0) error("$count projects are in this status. Use move_to=prev or move_to=next to move them.", 400);
        }

        $db->prepare("DELETE FROM type_statuses WHERE status_id = ?")->execute([$id]);
        $db->prepare("DELETE FROM statuses WHERE id = ?")->execute([$id]);
        respond(['message' => 'Deleted']);
        break;

    default:
        error('Method not allowed', 405);
}
