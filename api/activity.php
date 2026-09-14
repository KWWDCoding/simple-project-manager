<?php
require_once __DIR__ . '/config.php';
requireAdmin();

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : null;

if ($method === 'GET') {
    $limit = min((int)($_GET['limit'] ?? 50), 200);
    $offset = (int)($_GET['offset'] ?? 0);

    [$accessWhere, $accessParams] = getCompanyAccessFilter($db, (int)$_SESSION['user_id'], 'al.company_id');

    $where = [$accessWhere];
    $params = $accessParams;

    if (!empty($_GET['entity_type'])) {
        $where[] = 'al.entity_type = ?';
        $params[] = $_GET['entity_type'];
    }
    if (!empty($_GET['user_id'])) {
        $where[] = 'al.user_id = ?';
        $params[] = (int)$_GET['user_id'];
    }

    $whereClause = implode(' AND ', $where);

    $stmt = $db->prepare("SELECT COUNT(*) FROM activity_log al WHERE {$whereClause}");
    $stmt->execute($params);
    $total = (int)$stmt->fetchColumn();

    $params[] = $limit;
    $params[] = $offset;
    $stmt = $db->prepare("SELECT al.*, u.display_name AS user_name, u.role AS user_role
            FROM activity_log al
            LEFT JOIN users u ON u.id = al.user_id
            WHERE {$whereClause}
            ORDER BY al.created_at DESC
            LIMIT ? OFFSET ?");
    $stmt->execute($params);
    $entries = $stmt->fetchAll();

    foreach ($entries as &$entry) {
        $entry['changes'] = $entry['changes'] ? json_decode($entry['changes'], true) : null;
    }

    respond(['entries' => $entries, 'total' => $total]);
}

if ($method === 'DELETE' && $id) {
    if (!isSuperAdmin()) error('Super Admin access required', 403);
    $stmt = $db->prepare("DELETE FROM activity_log WHERE id = ?");
    $stmt->execute([$id]);
    respond(['message' => 'Deleted']);
}

error('Method not allowed', 405);
