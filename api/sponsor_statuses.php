<?php
require_once __DIR__ . '/config.php';
requireAuth();

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
    case 'GET':
        $stmt = $db->query("SELECT * FROM sponsor_statuses ORDER BY sort_order ASC");
        respond($stmt->fetchAll());
        break;

    case 'PUT':
        requireAdmin();
        $data = getJSON();
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        if (!$id) error('ID required');

        $fields = [];
        $params = [];
        foreach (['name', 'color'] as $f) {
            if (array_key_exists($f, $data)) {
                if ($f === 'color' && $data[$f] !== null && !preg_match('/^#[0-9a-fA-F]{6}$/', $data[$f])) {
                    error('Invalid color format');
                }
                $fields[] = "$f = ?";
                $params[] = $data[$f];
            }
        }
        if (empty($fields)) error('No fields to update');
        $params[] = $id;
        $stmt = $db->prepare("UPDATE sponsor_statuses SET " . implode(', ', $fields) . " WHERE id = ?");
        $stmt->execute($params);
        $stmt = $db->prepare("SELECT * FROM sponsor_statuses WHERE id = ?");
        $stmt->execute([$id]);
        respond($stmt->fetch());
        break;

    default:
        error('Method not allowed', 405);
}
