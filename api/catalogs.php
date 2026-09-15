<?php
require_once __DIR__ . '/config.php';
requireAuth();

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : null;
$action = $_GET['action'] ?? null;

function slugifyCatalog(string $s): string {
    return strtolower(preg_replace('/[^a-z0-9]+/', '-', $s));
}

function fetchCatalogs(PDO $db, ?int $id = null): array {
    $sql = "SELECT c.*,
            (SELECT COUNT(*) FROM track_kind_fields f WHERE f.catalog_id = c.id) AS field_count
            FROM catalogs c";
    if ($id) $sql .= " WHERE c.id = ?";
    $sql .= " ORDER BY c.sort_order ASC, c.id ASC";
    $stmt = $db->prepare($sql);
    $stmt->execute($id ? [$id] : []);
    $rows = $stmt->fetchAll();

    $stmt = $db->query("SELECT co.*,
                        GROUP_CONCAT(cost.sponsor_type ORDER BY cost.sponsor_type SEPARATOR ',') AS sponsor_types_raw
                        FROM catalog_options co
                        LEFT JOIN catalog_option_sponsor_types cost ON cost.catalog_option_id = co.id
                        GROUP BY co.id
                        ORDER BY co.sort_order ASC, co.id ASC");
    $optionsByCatalog = [];
    foreach ($stmt->fetchAll() as $option) {
        $optionsByCatalog[$option['catalog_id']][] = [
            'id' => (int)$option['id'],
            'name' => $option['name'],
            'slug' => $option['slug'],
            'sort_order' => (int)$option['sort_order'],
            'is_active' => (int)$option['is_active'],
            'sponsor_types' => $option['sponsor_types_raw'] !== null
                ? array_map('intval', explode(',', $option['sponsor_types_raw']))
                : [],
        ];
    }

    foreach ($rows as &$row) {
        $row['id'] = (int)$row['id'];
        $row['sort_order'] = (int)$row['sort_order'];
        $row['is_active'] = (int)$row['is_active'];
        $row['field_count'] = (int)$row['field_count'];
        $row['options'] = $optionsByCatalog[$row['id']] ?? [];
    }
    return $id ? ($rows[0] ?? null) : $rows;
}

function saveSponsorTypesForOption(PDO $db, int $optionId, array $sponsorTypes): void {
    $db->prepare("DELETE FROM catalog_option_sponsor_types WHERE catalog_option_id = ?")->execute([$optionId]);
    if (empty($sponsorTypes)) return;
    $stmt = $db->query("SELECT id FROM entity_types");
    $valid = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    $stmt = $db->prepare("INSERT INTO catalog_option_sponsor_types (catalog_option_id, sponsor_type) VALUES (?, ?)");
    $seen = [];
    foreach (array_map('intval', $sponsorTypes) as $st) {
        if (isset($seen[$st])) continue;
        $seen[$st] = true;
        if (in_array($st, $valid, true)) {
            $stmt->execute([$optionId, $st]);
        }
    }
}

switch ($method) {
    case 'GET':
        respond(fetchCatalogs($db, $id));
        break;

    case 'POST':
        requireAdmin();
        $data = getJSON();
        if ($action === 'option') {
            $catalogId = isset($_GET['catalog_id']) ? (int)$_GET['catalog_id'] : 0;
            $stmt = $db->prepare("SELECT id FROM catalogs WHERE id = ?");
            $stmt->execute([$catalogId]);
            if (!$stmt->fetch()) error('Catalog not found', 404);
            if (empty($data['name'])) error('Name is required');
            $name = trim($data['name']);
            $slug = slugifyCatalog($data['slug'] ?? $name);
            $stmt = $db->query("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM catalog_options WHERE catalog_id = ?");
            $stmt->execute([$catalogId]);
            $nextOrder = (int)$stmt->fetchColumn();
            $stmt = $db->prepare("INSERT INTO catalog_options (catalog_id, name, slug, sort_order, is_active) VALUES (?, ?, ?, ?, 1)");
            $stmt->execute([$catalogId, $name, $slug, $nextOrder]);
            $optionId = (int)$db->lastInsertId();
            if (isset($data['sponsor_types']) && is_array($data['sponsor_types'])) {
                saveSponsorTypesForOption($db, $optionId, $data['sponsor_types']);
            }
            respond(fetchCatalogs($db, $catalogId));
        } else {
            if (empty($data['name'])) error('Name is required');
            $name = trim($data['name']);
            $slug = slugifyCatalog($data['slug'] ?? $name);
            $stmt = $db->query("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM catalogs");
            $nextOrder = (int)$stmt->fetchColumn();
            $stmt = $db->prepare("INSERT INTO catalogs (name, slug, sort_order, is_active) VALUES (?, ?, ?, 1)");
            $stmt->execute([$name, $slug, $nextOrder]);
            $catalogId = (int)$db->lastInsertId();
            respond(fetchCatalogs($db, $catalogId));
        }
        break;

    case 'PUT':
        requireAdmin();
        $data = getJSON();

        if ($action === 'option') {
            if (isset($data['order']) && is_array($data['order'])) {
                $catalogId = isset($data['catalog_id']) ? (int)$data['catalog_id'] : 0;
                $stmt = $db->prepare("UPDATE catalog_options SET sort_order = ? WHERE id = ? AND catalog_id = ?");
                foreach ($data['order'] as $i => $optionId) {
                    $stmt->execute([$i + 1, (int)$optionId, $catalogId]);
                }
                respond(fetchCatalogs($db, $catalogId));
            }
            if (!$id) error('ID required');

            $stmt = $db->prepare("SELECT * FROM catalog_options WHERE id = ?");
            $stmt->execute([$id]);
            $option = $stmt->fetch();
            if (!$option) error('Catalog option not found', 404);

            $fields = [];
            $params = [];
            if (array_key_exists('name', $data)) {
                $name = trim($data['name']);
                if ($name === '') error('Name cannot be empty');
                $fields[] = 'name = ?';
                $params[] = $name;
            }
            foreach (['slug', 'is_active'] as $f) {
                if (array_key_exists($f, $data)) {
                    $fields[] = "$f = ?";
                    $params[] = $data[$f];
                }
            }
            if (!empty($fields)) {
                $params[] = $id;
                $db->prepare("UPDATE catalog_options SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);
            }
            if (isset($data['sponsor_types']) && is_array($data['sponsor_types'])) {
                saveSponsorTypesForOption($db, $id, $data['sponsor_types']);
            }
            respond(fetchCatalogs($db, (int)$option['catalog_id']));
        } elseif ($id) {
            $stmt = $db->prepare("SELECT * FROM catalogs WHERE id = ?");
            $stmt->execute([$id]);
            if (!$stmt->fetch()) error('Catalog not found', 404);

            $fields = [];
            $params = [];
            if (array_key_exists('name', $data)) {
                $name = trim($data['name']);
                if ($name === '') error('Name cannot be empty');
                $fields[] = 'name = ?';
                $params[] = $name;
            }
            foreach (['slug', 'is_active'] as $f) {
                if (array_key_exists($f, $data)) {
                    $fields[] = "$f = ?";
                    $params[] = $data[$f];
                }
            }
            if (!empty($fields)) {
                $params[] = $id;
                $db->prepare("UPDATE catalogs SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);
            }
            respond(fetchCatalogs($db, $id));
        } elseif (!empty($data['order']) && is_array($data['order'])) {
            $stmt = $db->prepare("UPDATE catalogs SET sort_order = ? WHERE id = ?");
            foreach ($data['order'] as $i => $catalogId) {
                $stmt->execute([$i + 1, (int)$catalogId]);
            }
            respond(fetchCatalogs($db));
        } else {
            error('No id or order provided');
        }
        break;

    case 'DELETE':
        requireAdmin();
        if (!$id) error('ID required');
        if ($action === 'option') {
            $stmt = $db->prepare("SELECT catalog_id FROM catalog_options WHERE id = ?");
            $stmt->execute([$id]);
            $catalogId = (int)$stmt->fetchColumn();
            if (!$catalogId) error('Catalog option not found', 404);
            $db->prepare("DELETE FROM catalog_option_sponsor_types WHERE catalog_option_id = ?")->execute([$id]);
            $db->prepare("DELETE FROM catalog_options WHERE id = ?")->execute([$id]);
            respond(fetchCatalogs($db, $catalogId));
        } else {
            $stmt = $db->prepare("SELECT * FROM catalogs WHERE id = ?");
            $stmt->execute([$id]);
            if (!$stmt->fetch()) error('Catalog not found', 404);
            $db->prepare("DELETE FROM catalog_options WHERE catalog_id = ?")->execute([$id]);
            $db->prepare("DELETE FROM catalogs WHERE id = ?")->execute([$id]);
            respond(['message' => 'Deleted']);
        }
        break;

    default:
        error('Method not allowed', 405);
}