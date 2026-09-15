<?php
require_once __DIR__ . '/config.php';
requireAuth();

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : null;

const FIELD_TYPES = ['date', 'text', 'textarea', 'url', 'number', 'select', 'catalog'];
const SYNC_SOURCES = ['project_title', 'project_notes', 'project_publish_date'];

function slugifyTrackKind(string $s): string {
    return strtolower(preg_replace('/[^a-z0-9]+/', '-', $s));
}

function uniqueKindSlug(PDO $db, string $slug): string {
    $base = $slug !== '' ? $slug : 'kind';
    $candidate = $base;
    $i = 2;
    $stmt = $db->prepare("SELECT id FROM track_kinds WHERE slug = ?");
    while (true) {
        $stmt->execute([$candidate]);
        if (!$stmt->fetch()) return $candidate;
        $candidate = $base . '-' . $i++;
    }
}

function fetchTrackKinds(PDO $db, ?int $id = null): array {
    $sql = "SELECT k.*,
            (SELECT COUNT(*) FROM sponsor_kind_records r WHERE r.track_kind_id = k.id) AS record_count,
            (SELECT COUNT(*) FROM entity_type_track_kinds t WHERE t.track_kind_id = k.id) AS entity_type_count
            FROM track_kinds k";
    if ($id) $sql .= " WHERE k.id = ?";
    $sql .= " ORDER BY k.sort_order ASC, k.id ASC";
    $stmt = $db->prepare($sql);
    $stmt->execute($id ? [$id] : []);
    $rows = $stmt->fetchAll();

    $stmt = $db->query("SELECT f.* FROM track_kind_fields f ORDER BY f.track_kind_id ASC, f.sort_order ASC, f.id ASC");
    $fieldsByKind = [];
    foreach ($stmt->fetchAll() as $field) {
        $fieldsByKind[$field['track_kind_id']][] = [
            'id' => (int)$field['id'],
            'field_key' => $field['field_key'],
            'label' => $field['label'],
            'field_type' => $field['field_type'],
            'options' => $field['options'],
            'catalog_id' => $field['catalog_id'] !== null ? (int)$field['catalog_id'] : null,
            'sync_from' => $field['sync_from'],
            'sort_order' => (int)$field['sort_order'],
        ];
    }

    foreach ($rows as &$row) {
        $row['id'] = (int)$row['id'];
        $row['link_to_project'] = (int)$row['link_to_project'];
        $row['is_active'] = (int)$row['is_active'];
        $row['record_count'] = (int)$row['record_count'];
        $row['entity_type_count'] = (int)$row['entity_type_count'];
        $row['fields'] = $fieldsByKind[$row['id']] ?? [];
    }
    return $id ? ($rows[0] ?? null) : $rows;
}

function saveKindFields(PDO $db, int $kindId, array $submitted): void {
    $stmt = $db->prepare("SELECT id FROM track_kind_fields WHERE track_kind_id = ?");
    $stmt->execute([$kindId]);
    $existingIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    $stmt = $db->query("SELECT id FROM catalogs");
    $validCatalogIds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    $stmt = $db->prepare("SELECT field_key FROM track_kind_fields WHERE track_kind_id = ?");
    $stmt->execute([$kindId]);
    $usedKeys = array_fill_keys($stmt->fetchAll(PDO::FETCH_COLUMN), true);

    $stmt = $db->prepare("SELECT link_to_project FROM track_kinds WHERE id = ?");
    $stmt->execute([$kindId]);
    $linksToProject = (int)$stmt->fetchColumn() === 1;

    $insert = $db->prepare("INSERT INTO track_kind_fields (track_kind_id, field_key, label, field_type, options, catalog_id, sync_from, sort_order)
                            VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
    $update = $db->prepare("UPDATE track_kind_fields SET label = ?, field_type = ?, options = ?, catalog_id = ?, sync_from = ?, sort_order = ?
                            WHERE id = ? AND track_kind_id = ?");

    $submittedIds = [];
    $seen = [];
    $sort = 0;
    foreach ($submitted as $f) {
        if (!is_array($f)) continue;
        $label = trim((string)($f['label'] ?? ''));
        if ($label === '' || isset($seen[$label])) continue;
        $seen[$label] = true;
        $sort++;

        $fieldType = in_array($f['field_type'] ?? null, FIELD_TYPES, true) ? $f['field_type'] : 'text';
        $catalogId = ($fieldType === 'catalog' && isset($f['catalog_id'])) ? (int)$f['catalog_id'] : 0;
        if ($fieldType !== 'catalog' || !in_array($catalogId, $validCatalogIds, true)) $catalogId = null;

        $options = null;
        if ($fieldType === 'select' && isset($f['options']) && is_string($f['options'])) {
            $options = trim($f['options']);
            if ($options === '') $options = null;
        } elseif ($fieldType === 'select' && isset($f['options']) && is_array($f['options'])) {
            $options = json_encode(array_values(array_filter(array_map(
                fn($o) => trim((string)$o),
                $f['options']
            ), fn($o) => $o !== '')), JSON_UNESCAPED_UNICODE);
        }

        $syncFrom = null;
        if ($linksToProject) {
            $maybeSync = $f['sync_from'] ?? null;
            if (in_array($maybeSync, SYNC_SOURCES, true)) $syncFrom = $maybeSync;
        }

        $fid = isset($f['id']) ? (int)$f['id'] : 0;
        if ($fid && in_array($fid, $existingIds, true)) {
            $update->execute([$label, $fieldType, $options, $catalogId, $syncFrom, $sort, $fid, $kindId]);
            $submittedIds[] = $fid;
        } else {
            $fieldKey = trim((string)($f['field_key'] ?? ''));
            if ($fieldKey === '') $fieldKey = slugifyTrackKind($label);
            if ($fieldKey === '') $fieldKey = 'field-' . $sort;
            while (isset($usedKeys[$fieldKey])) $fieldKey .= '-' . $sort;
            $usedKeys[$fieldKey] = true;
            $insert->execute([$kindId, $fieldKey, $label, $fieldType, $options, $catalogId, $syncFrom, $sort]);
            $submittedIds[] = (int)$db->lastInsertId();
        }
    }

    $removed = array_diff($existingIds, $submittedIds);
    if (!empty($removed)) {
        $placeholders = implode(',', array_fill(0, count($removed), '?'));
        $db->prepare("DELETE FROM track_kind_fields WHERE id IN ($placeholders)")->execute($removed);
    }
}

switch ($method) {
    case 'GET':
        respond(fetchTrackKinds($db, $id));
        break;

    case 'POST':
        requireAdmin();
        $data = getJSON();
        $name = trim($data['name_singular'] ?? '');
        if ($name === '') error('Name is required');
        $namePlural = trim($data['name_plural'] ?? '') !== '' ? trim($data['name_plural']) : $name;
        $slug = uniqueKindSlug($db, slugifyTrackKind($data['slug'] ?? $name));
        $linkToProject = !empty($data['link_to_project']) ? 1 : 0;
        $stmt = $db->query("SELECT COALESCE(MAX(sort_order), 0) + 1 FROM track_kinds");
        $nextOrder = (int)$stmt->fetchColumn();
        $stmt = $db->prepare("INSERT INTO track_kinds (slug, name_singular, name_plural, link_to_project, sort_order, is_active)
                              VALUES (?, ?, ?, ?, ?, 1)");
        $stmt->execute([$slug, $name, $namePlural, $linkToProject, $nextOrder]);
        $kindId = (int)$db->lastInsertId();
        if (isset($data['fields']) && is_array($data['fields'])) {
            saveKindFields($db, $kindId, $data['fields']);
        }
        respond(fetchTrackKinds($db, $kindId));
        break;

    case 'PUT':
        requireAdmin();
        $data = getJSON();

        if ($id) {
            $stmt = $db->prepare("SELECT * FROM track_kinds WHERE id = ?");
            $stmt->execute([$id]);
            if (!$stmt->fetch()) error('Track kind not found', 404);

            $fields = [];
            $params = [];
            if (array_key_exists('name_singular', $data)) {
                $name = trim($data['name_singular']);
                if ($name === '') error('Name cannot be empty');
                $fields[] = 'name_singular = ?';
                $params[] = $name;
            }
            foreach (['name_plural', 'slug', 'is_active'] as $f) {
                if (array_key_exists($f, $data)) {
                    $fields[] = "$f = ?";
                    $params[] = $data[$f];
                }
            }
            if (array_key_exists('link_to_project', $data)) {
                $fields[] = 'link_to_project = ?';
                $params[] = !empty($data['link_to_project']) ? 1 : 0;
            }
            if (!empty($fields)) {
                $params[] = $id;
                $db->prepare("UPDATE track_kinds SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);
            }
            if (isset($data['fields']) && is_array($data['fields'])) {
                saveKindFields($db, $id, $data['fields']);
            }
            respond(fetchTrackKinds($db, $id));
        } elseif (!empty($data['order']) && is_array($data['order'])) {
            $stmt = $db->prepare("UPDATE track_kinds SET sort_order = ? WHERE id = ?");
            foreach ($data['order'] as $i => $kindId) {
                $stmt->execute([$i + 1, (int)$kindId]);
            }
            respond(fetchTrackKinds($db));
        } else {
            error('No id or order provided');
        }
        break;

    case 'DELETE':
        requireAdmin();
        if (!$id) error('ID required');
        $stmt = $db->prepare("SELECT * FROM track_kinds WHERE id = ?");
        $stmt->execute([$id]);
        $kind = $stmt->fetch();
        if (!$kind) error('Track kind not found', 404);

        $stmt = $db->prepare("SELECT COUNT(*) FROM sponsor_kind_records WHERE track_kind_id = ?");
        $stmt->execute([$id]);
        $recordCount = (int)$stmt->fetchColumn();

        $db->prepare("DELETE FROM entity_type_track_kinds WHERE track_kind_id = ?")->execute([$id]);
        $db->prepare("DELETE FROM track_kind_fields WHERE track_kind_id = ?")->execute([$id]);
        $db->prepare("DELETE FROM sponsor_kind_records WHERE track_kind_id = ?")->execute([$id]);
        $db->prepare("DELETE FROM track_kinds WHERE id = ?")->execute([$id]);
        respond(['message' => 'Deleted', 'records_removed' => $recordCount]);
        break;

    default:
        error('Method not allowed', 405);
}