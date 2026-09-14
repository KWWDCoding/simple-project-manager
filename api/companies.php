<?php
require_once __DIR__ . '/config.php';
requireAuth();

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : null;

switch ($method) {
    case 'GET':
        [$accessWhere, $accessParams] = getCompanyAccessFilter($db, (int)$_SESSION['user_id'], 'c.id');
        $stmt = $db->prepare("SELECT c.* FROM companies c WHERE {$accessWhere} ORDER BY c.sort_order ASC");
        $stmt->execute($accessParams);
        $companies = $stmt->fetchAll();

        if (isSuperAdmin()) {
            foreach ($companies as &$company) {
                $stmt2 = $db->prepare("SELECT user_id FROM user_companies WHERE company_id = ?");
                $stmt2->execute([$company['id']]);
                $company['company_user_ids'] = array_map('intval', $stmt2->fetchAll(PDO::FETCH_COLUMN));
            }
        }

        respond($companies);
        break;
    case 'POST':
        requireSuperAdmin();
        $data = getJSON();
        if (empty($data['name'])) error('Name required');
        $slug = $data['slug'] ?? strtolower(preg_replace('/[^a-z0-9]+/', '-', trim($data['name'])));
        $stmt = $db->prepare("INSERT INTO companies (name, slug, color, sort_order) VALUES (?, ?, ?, ?)");
        $stmt->execute([$data['name'], $slug, $data['color'] ?? '#6b7280', $data['sort_order'] ?? 0]);
        $newId = (int)$db->lastInsertId();

        $companyIds = $data['company_ids'] ?? [];
        if (!empty($companyIds)) {
            $stmt = $db->prepare("INSERT INTO user_companies (user_id, company_id) VALUES (?, ?)");
            foreach ($companyIds as $uid) {
                $stmt->execute([(int)$uid, $newId]);
            }
        }

        $stmt = $db->prepare("SELECT * FROM companies WHERE id = ?");
        $stmt->execute([$newId]);
        respond($stmt->fetch());
        break;
    case 'PUT':
        if (!$id) error('ID required');
        requireSuperAdmin();
        $data = getJSON();
        $fields = []; $params = [];
        foreach (['name', 'slug', 'color', 'sort_order'] as $f) {
            if (array_key_exists($f, $data)) { $fields[] = "$f = ?"; $params[] = $data[$f]; }
        }
        if (!empty($fields)) {
            $params[] = $id;
            $db->prepare("UPDATE companies SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);
        }

        if (array_key_exists('company_user_ids', $data)) {
            $db->prepare("DELETE FROM user_companies WHERE company_id = ?")->execute([$id]);
            $userIds = $data['company_user_ids'];
            if (!empty($userIds)) {
                $stmt = $db->prepare("INSERT INTO user_companies (user_id, company_id) VALUES (?, ?)");
                foreach ($userIds as $uid) {
                    $stmt->execute([(int)$uid, (int)$id]);
                }
            }
        }

        $stmt = $db->prepare("SELECT * FROM companies WHERE id = ?");
        $stmt->execute([$id]);
        respond($stmt->fetch());
        break;
    case 'DELETE':
        if (!$id) error('ID required');
        requireSuperAdmin();
        $db->prepare("DELETE FROM companies WHERE id = ?")->execute([$id]);
        respond(['message' => 'Deleted']);
        break;
    default:
        error('Method not allowed', 405);
}
