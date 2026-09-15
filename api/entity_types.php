<?php
require_once __DIR__ . '/config.php';
requireAuth();

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];

const CATEGORIES = ['fee', 'general'];

function fetchTrackKindMap(PDO $db): array {
    // returns [kindId => track_kind row-with-fields] for all kinds
    $stmt = $db->query("SELECT id, slug, name_singular, name_plural, link_to_project, sort_order, is_active FROM track_kinds");
    $kinds = [];
    foreach ($stmt->fetchAll() as $k) {
        $kinds[(int)$k['id']] = [
            'id' => (int)$k['id'],
            'slug' => $k['slug'],
            'name_singular' => $k['name_singular'],
            'name_plural' => $k['name_plural'],
            'link_to_project' => (int)$k['link_to_project'],
            'sort_order' => (int)$k['sort_order'],
            'is_active' => (int)$k['is_active'],
            'fields' => [],
        ];
    }
    if ($kinds) {
        $stmt = $db->query("SELECT track_kind_id, id, field_key, label, field_type, options, catalog_id, sync_from, sort_order
                            FROM track_kind_fields ORDER BY sort_order ASC, id ASC");
        foreach ($stmt->fetchAll() as $f) {
            if (!isset($kinds[(int)$f['track_kind_id']])) continue;
            $kinds[(int)$f['track_kind_id']]['fields'][] = [
                'id' => (int)$f['id'],
                'field_key' => $f['field_key'],
                'label' => $f['label'],
                'field_type' => $f['field_type'],
                'options' => $f['options'],
                'catalog_id' => $f['catalog_id'] !== null ? (int)$f['catalog_id'] : null,
                'sync_from' => $f['sync_from'],
                'sort_order' => (int)$f['sort_order'],
            ];
        }
    }
    return $kinds;
}

function saveTrackKinds(PDO $db, int $entityTypeId, array $kindIds): void {
    $db->prepare("DELETE FROM entity_type_track_kinds WHERE entity_type_id = ?")->execute([$entityTypeId]);
    if (empty($kindIds)) return;
    $stmt = $db->query("SELECT id FROM track_kinds");
    $valid = array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);
    $stmt = $db->prepare("INSERT INTO entity_type_track_kinds (entity_type_id, track_kind_id, sort_order) VALUES (?, ?, ?)");
    $seen = [];
    $sort = 0;
    foreach (array_map('intval', $kindIds) as $kindId) {
        if (isset($seen[$kindId])) continue;
        $seen[$kindId] = true;
        if (isset($valid[$kindId])) {
            $sort++;
            $stmt->execute([$entityTypeId, $kindId, $sort]);
        }
    }
}

function fetchEntityTypes(PDO $db, ?int $id = null): array {
    $sql = "SELECT et.*,
            (SELECT COUNT(*) FROM sponsors s WHERE s.entity_type_id = et.id) AS entity_count
            FROM entity_types et";
    if ($id) {
        $sql .= " WHERE et.id = ?";
    }
    $sql .= " ORDER BY et.sort_order ASC, et.id ASC";
    $stmt = $db->prepare($sql);
    $stmt->execute($id ? [$id] : []);
    $rows = $stmt->fetchAll();

    $stmt = $db->query("SELECT ef.id, ef.entity_type_id, ef.name, ef.default_value, ef.sort_order
                        FROM entity_type_fees ef ORDER BY ef.entity_type_id ASC, ef.sort_order ASC, ef.id ASC");
    $feesByType = [];
    foreach ($stmt->fetchAll() as $fee) {
        $feesByType[$fee['entity_type_id']][] = [
            'id' => (int)$fee['id'],
            'name' => $fee['name'],
            'default_value' => $fee['default_value'],
            'sort_order' => (int)$fee['sort_order'],
        ];
    }

    $kindMap = fetchTrackKindMap($db);
    $stmt = $db->query("SELECT entity_type_id, track_kind_id FROM entity_type_track_kinds ORDER BY sort_order ASC, track_kind_id ASC");
    $kindsByType = [];
    foreach ($stmt->fetchAll() as $row) {
        if (isset($kindMap[(int)$row['track_kind_id']])) {
            $kindsByType[(int)$row['entity_type_id']][] = $kindMap[(int)$row['track_kind_id']];
        }
    }

    foreach ($rows as &$row) {
        $row['entity_count'] = (int)$row['entity_count'];
        $row['category'] = $row['category'] === 'fee' ? 'fee' : 'general';
        $row['fees'] = $feesByType[$row['id']] ?? [];
        $row['track_kinds'] = $kindsByType[$row['id']] ?? [];
    }
    return $id ? ($rows[0] ?? null) : $rows;
}

function saveFees(PDO $db, int $entityTypeId, array $fees): void {
    $existingStmt = $db->prepare("SELECT id FROM entity_type_fees WHERE entity_type_id = ?");
    $existingStmt->execute([$entityTypeId]);
    $existingIds = array_map('intval', $existingStmt->fetchAll(PDO::FETCH_COLUMN));

    $insert = $db->prepare("INSERT INTO entity_type_fees (entity_type_id, name, default_value, sort_order) VALUES (?, ?, ?, ?)");
    $update = $db->prepare("UPDATE entity_type_fees SET name = ?, default_value = ?, sort_order = ? WHERE id = ? AND entity_type_id = ?");

    $submittedIds = [];
    $seen = [];
    $sort = 0;
    foreach ($fees as $fee) {
        if (!is_array($fee)) continue;
        $name = trim((string)($fee['name'] ?? ''));
        if ($name === '' || isset($seen[$name])) continue;
        $seen[$name] = true;
        $sort++;
        $defaultValue = isset($fee['default_value']) && trim((string)$fee['default_value']) !== ''
            ? trim((string)$fee['default_value'])
            : null;
        $id = isset($fee['id']) ? (int)$fee['id'] : 0;
        if ($id && in_array($id, $existingIds, true)) {
            $update->execute([$name, $defaultValue, $sort, $id, $entityTypeId]);
            $submittedIds[] = $id;
        } else {
            $insert->execute([$entityTypeId, $name, $defaultValue, $sort]);
            $submittedIds[] = (int)$db->lastInsertId();
        }
    }

    $removed = array_diff($existingIds, $submittedIds);
    if (!empty($removed)) {
        $placeholders = implode(',', array_fill(0, count($removed), '?'));
        $stmt = $db->prepare("DELETE FROM entity_type_fees WHERE id IN ($placeholders)");
        $stmt->execute($removed);
    }
}

switch ($method) {
    case 'GET':
        respond(fetchEntityTypes($db, isset($_GET['id']) ? (int)$_GET['id'] : null));
        break;

    case 'POST':
        requireAdmin();
        $data = getJSON();
        $name = trim($data['name'] ?? '');
        if ($name === '') error('Name is required');
        $stmt = $db->query("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM entity_types");
        $nextOrder = (int)$stmt->fetchColumn();
        $slug = $data['slug'] ?? strtolower(preg_replace('/[^a-z0-9]+/', '-', $name));
        $category = in_array($data['category'] ?? null, CATEGORIES, true) ? $data['category'] : 'general';
        $namePlural = trim($data['name_plural'] ?? '') !== '' ? trim($data['name_plural']) : $name;

        $stmt = $db->prepare("INSERT INTO entity_types (name, name_plural, slug, category, tracks, sort_order, is_active)
                              VALUES (?, ?, ?, ?, 'articles', ?, 1)");
        $stmt->execute([$name, $namePlural, $slug, $category, $nextOrder]);
        $entityTypeId = (int)$db->lastInsertId();

        if (isset($data['fees']) && is_array($data['fees']) && $category === 'fee') {
            saveFees($db, $entityTypeId, $data['fees']);
        }
        if (isset($data['track_kind_ids']) && is_array($data['track_kind_ids'])) {
            saveTrackKinds($db, $entityTypeId, $data['track_kind_ids']);
        }
        respond(fetchEntityTypes($db, $entityTypeId));
        break;

    case 'PUT':
        requireAdmin();
        $data = getJSON();
        $id = isset($_GET['id']) ? (int)$_GET['id'] : null;

        if ($id) {
            $stmt = $db->prepare("SELECT * FROM entity_types WHERE id = ?");
            $stmt->execute([$id]);
            if (!$stmt->fetch()) error('Entity type not found', 404);

            $fields = [];
            $params = [];
            if (array_key_exists('name', $data)) {
                $name = trim($data['name']);
                if ($name === '') error('Name cannot be empty');
                $fields[] = 'name = ?';
                $params[] = $name;
                if (!isset($data['slug'])) {
                    $fields[] = 'slug = ?';
                    $params[] = strtolower(preg_replace('/[^a-z0-9]+/', '-', $name));
                }
            }
            foreach (['name_plural', 'slug', 'is_active'] as $f) {
                if (array_key_exists($f, $data)) {
                    $fields[] = "$f = ?";
                    $params[] = $data[$f];
                }
            }
            if (array_key_exists('category', $data)) {
                if (!in_array($data['category'], CATEGORIES, true)) error('Invalid category');
                $fields[] = 'category = ?';
                $params[] = $data['category'];
            }

            if (!empty($fields)) {
                $params[] = $id;
                $db->prepare("UPDATE entity_types SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);
            }

            if (isset($data['fees']) && is_array($data['fees'])) {
                saveFees($db, $id, $data['fees']);
            }
            if (isset($data['track_kind_ids']) && is_array($data['track_kind_ids'])) {
                saveTrackKinds($db, $id, $data['track_kind_ids']);
            }
            respond(fetchEntityTypes($db, $id));
        } elseif (!empty($data['order']) && is_array($data['order'])) {
            $stmt = $db->prepare("UPDATE entity_types SET sort_order = ? WHERE id = ?");
            foreach ($data['order'] as $i => $entityTypeId) {
                $stmt->execute([$i + 1, (int)$entityTypeId]);
            }
            respond(fetchEntityTypes($db));
        } else {
            error('No id or order provided');
        }
        break;

    case 'DELETE':
        requireAdmin();
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        if (!$id) error('ID required');
        $moveTo = isset($_GET['move_to']) && $_GET['move_to'] !== '' ? (int)$_GET['move_to'] : null;

        $stmt = $db->prepare("SELECT * FROM entity_types WHERE id = ?");
        $stmt->execute([$id]);
        $entityType = $stmt->fetch();
        if (!$entityType) error('Entity type not found', 404);

        if ($moveTo !== null) {
            if ($moveTo === $id) error('Cannot move entities to the type being deleted');
            $stmt = $db->prepare("SELECT 1 FROM entity_types WHERE id = ?");
            $stmt->execute([$moveTo]);
            if (!$stmt->fetch()) error('Target entity type not found', 404);
            // Move entities and drop fee values that don't belong to the target type
            $stmt = $db->prepare("SELECT id FROM entity_type_fees WHERE entity_type_id = ?");
            $stmt->execute([$id]);
            $oldFeeIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            if (!empty($oldFeeIds)) {
                $placeholders = implode(',', array_fill(0, count($oldFeeIds), '?'));
                $stmt = $db->prepare("DELETE FROM sponsor_fees WHERE fee_type_id IN ($placeholders)");
                $stmt->execute($oldFeeIds);
            }
            $db->prepare("UPDATE sponsors SET entity_type_id = ? WHERE entity_type_id = ?")->execute([$moveTo, $id]);
        } elseif (isset($_GET['delete_entities']) && $_GET['delete_entities'] == 1) {
            // Delete the type together with all of its entities and their cascaded data
            $db->prepare("UPDATE projects SET sponsor_id = NULL WHERE sponsor_id IN (SELECT id FROM sponsors WHERE entity_type_id = ?)")->execute([$id]);
            $db->prepare("DELETE FROM sponsors WHERE entity_type_id = ?")->execute([$id]);
        } else {
            $stmt = $db->prepare("SELECT COUNT(*) FROM sponsors WHERE entity_type_id = ?");
            $stmt->execute([$id]);
            $count = (int)$stmt->fetchColumn();
            if ($count > 0) {
                error("$count entities are assigned to this type. Use move_to=<id> to move them before deleting.", 400);
            }
        }

        $db->prepare("DELETE FROM entity_type_fees WHERE entity_type_id = ?")->execute([$id]);
        $db->prepare("DELETE FROM entity_types WHERE id = ?")->execute([$id]);
        respond(['message' => 'Deleted']);
        break;

    default:
        error('Method not allowed', 405);
}