<?php
require_once __DIR__ . '/config.php';
requireAuth();

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : null;

$STATUSES = ['Pending', 'Active', 'Inactive', 'No Reply', 'Blacklist'];

switch ($method) {
    case 'GET':
        if ($id) {
            getSponsor($db, $id);
        } else {
            listSponsors($db);
        }
        break;
    case 'POST':
        requireEditor();
        createSponsor($db);
        break;
    case 'PUT':
        if ($id) { requireEditor(); updateSponsor($db, $id); }
        else error('ID required');
        break;
    case 'DELETE':
        if ($id) { requireEditor(); deleteSponsor($db, $id); }
        else error('ID required');
        break;
    default:
        error('Method not allowed', 405);
}

// Effective status: company-wide blacklist (or a blacklisted contact) overrides everything
function effStatusSql(): string {
    return "CASE WHEN s.blacklisted = 1 OR c.status = 'Blacklist' THEN 'Blacklist' ELSE c.status END";
}

function listSponsors(PDO $db): void {
    $where = ['1=1'];
    $params = [];

    if (isset($_GET['entity_type_id']) && $_GET['entity_type_id'] !== '') {
        $where[] = 's.entity_type_id = ?';
        $params[] = (int)$_GET['entity_type_id'];
    }
    if (!empty($_GET['status'])) {
        $where[] = effStatusSql() . ' = ?';
        $params[] = $_GET['status'];
    }
    if (!empty($_GET['search'])) {
        $where[] = "(s.name LIKE ? OR c.contact_name LIKE ? OR EXISTS (
            SELECT 1 FROM sponsor_contact_emails e WHERE e.contact_id = c.id AND e.email_address LIKE ?))";
        $q = '%' . $_GET['search'] . '%';
        $params[] = $q;
        $params[] = $q;
        $params[] = $q;
    }

    $sql = "SELECT s.id AS sponsor_id, s.name, s.entity_type_id, s.blacklisted,
            et.name AS entity_type_name, et.name_plural AS entity_type_name_plural,
            et.category AS entity_category,
            c.id AS contact_id, c.contact_name, c.status AS contact_status,
            " . effStatusSql() . " AS status,
            (SELECT GROUP_CONCAT(email_address SEPARATOR ', ') FROM sponsor_contact_emails e WHERE e.contact_id = c.id) AS emails,
            (SELECT GROUP_CONCAT(CONCAT(f.fee_type_id, '=', COALESCE(f.value, '')) SEPARATOR '|') FROM sponsor_fees f WHERE f.sponsor_id = s.id) AS fees_raw,
            COALESCE(kr.records_raw, '') AS records_raw,
            (SELECT COUNT(*) FROM sponsor_notes n WHERE n.sponsor_id = s.id) AS note_count,
            (SELECT COUNT(*) FROM sponsor_contacts cc WHERE cc.sponsor_id = s.id) AS contact_count
            FROM sponsors s
            JOIN entity_types et ON et.id = s.entity_type_id
            JOIN sponsor_contacts c ON c.sponsor_id = s.id
            LEFT JOIN (
                SELECT sponsor_id,
                       GROUP_CONCAT(CONCAT(track_kind_id, '=', cnt) SEPARATOR '|') AS records_raw
                FROM (SELECT sponsor_id, track_kind_id, COUNT(*) AS cnt
                      FROM sponsor_kind_records
                      GROUP BY sponsor_id, track_kind_id) t
                GROUP BY sponsor_id
            ) kr ON kr.sponsor_id = s.id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY FIELD(" . effStatusSql() . ", 'Pending', 'Active', 'Inactive', 'No Reply', 'Blacklist') ASC,
                     s.name ASC, c.contact_name ASC";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    foreach ($rows as &$row) {
        $row['fees'] = parseFeesRaw($row['fees_raw'] ?? null);
        unset($row['fees_raw']);
        $row['records'] = parseRecordsRaw($row['records_raw'] ?? null);
        unset($row['records_raw']);
    }
    respond($rows);
}

function parseRecordsRaw(?string $raw): array {
    $records = [];
    foreach (array_filter(explode('|', (string)$raw)) as $pair) {
        if (strpos($pair, '=') === false) continue;
        [$kindId, $count] = explode('=', $pair, 2);
        $records[(int)$kindId] = (int)$count;
    }
    return $records;
}

function parseFeesRaw(?string $raw): array {
    $fees = [];
    foreach (array_filter(explode('|', (string)$raw)) as $pair) {
        if (strpos($pair, '=') === false) continue;
        [$feeId, $value] = explode('=', $pair, 2);
        $fees[(int)$feeId] = $value;
    }
    return $fees;
}

function getSponsor(PDO $db, int $id): void {
    $stmt = $db->prepare("SELECT s.*, et.id AS entity_type_id,
            et.name AS entity_type_name, et.name_plural AS entity_type_name_plural,
            et.category AS entity_category, et.tracks AS entity_tracks
            FROM sponsors s
            LEFT JOIN entity_types et ON et.id = s.entity_type_id
            WHERE s.id = ?");
    $stmt->execute([$id]);
    $sponsor = $stmt->fetch();
    if (!$sponsor) error('Sponsor not found', 404);

    $stmt = $db->prepare("SELECT id, contact_name, status FROM sponsor_contacts WHERE sponsor_id = ? ORDER BY id ASC");
    $stmt->execute([$id]);
    $contacts = $stmt->fetchAll();
    foreach ($contacts as &$contact) {
        $stmt = $db->prepare("SELECT email_address FROM sponsor_contact_emails WHERE contact_id = ? ORDER BY id ASC");
        $stmt->execute([$contact['id']]);
        $contact['emails'] = array_map(fn($r) => $r['email_address'], $stmt->fetchAll());
    }
    $sponsor['contacts'] = $contacts;

    $stmt = $db->prepare("SELECT id, note_date, note_content FROM sponsor_notes WHERE sponsor_id = ? ORDER BY note_date DESC, id DESC");
    $stmt->execute([$id]);
    $sponsor['notes'] = $stmt->fetchAll();

    $stmt = $db->prepare("SELECT skr.id, skr.track_kind_id, skr.project_id, skr.data,
                          p.title AS project_title
                          FROM sponsor_kind_records skr
                          LEFT JOIN projects p ON p.id = skr.project_id
                          WHERE skr.sponsor_id = ?
                          ORDER BY skr.track_kind_id ASC, skr.id DESC");
    $stmt->execute([$id]);
    $sponsor['kind_records'] = [];
    foreach ($stmt->fetchAll() as $rec) {
        $kindId = (int)$rec['track_kind_id'];
        $sponsor['kind_records'][$kindId][] = [
            'id' => (int)$rec['id'],
            'track_kind_id' => $kindId,
            'project_id' => $rec['project_id'] !== null ? (int)$rec['project_id'] : null,
            'project_title' => $rec['project_title'],
            'data' => json_decode((string)$rec['data'], true) ?: [],
        ];
    }

    $sponsor['track_kinds'] = trackKindsForSponsor($db, (int)$sponsor['entity_type_id']);

    $sponsor['fees'] = [];
    if (!empty($sponsor['entity_type_id'])) {
        $stmt = $db->prepare("SELECT ef.id AS fee_type_id, ef.name, sf.value
                              FROM entity_type_fees ef
                              LEFT JOIN sponsor_fees sf ON sf.fee_type_id = ef.id AND sf.sponsor_id = ?
                              WHERE ef.entity_type_id = ?
                              ORDER BY ef.sort_order ASC, ef.id ASC");
        $stmt->execute([$id, $sponsor['entity_type_id']]);
        $sponsor['fees'] = $stmt->fetchAll();
    }

    respond($sponsor);
}

function trackKindsForSponsor(PDO $db, int $entityTypeId): array {
    $stmt = $db->prepare("SELECT tk.id, tk.slug, tk.name_singular, tk.name_plural, tk.link_to_project,
                          (SELECT COUNT(*) FROM entity_type_track_kinds eo WHERE eo.track_kind_id = tk.id) AS entity_type_count
                          FROM entity_type_track_kinds ettk
                          JOIN track_kinds tk ON tk.id = ettk.track_kind_id
                          WHERE ettk.entity_type_id = ?
                          ORDER BY ettk.sort_order ASC, tk.id ASC");
    $stmt->execute([$entityTypeId]);
    $kinds = $stmt->fetchAll();

    foreach ($kinds as &$kind) {
        $kind['id'] = (int)$kind['id'];
        $kind['entity_type_count'] = (int)$kind['entity_type_count'];
        $stmt = $db->prepare("SELECT id, field_key, label, field_type, options, catalog_id, sync_from, sort_order
                              FROM track_kind_fields WHERE track_kind_id = ? ORDER BY sort_order ASC, id ASC");
        $stmt->execute([$kind['id']]);
        $kind['fields'] = $stmt->fetchAll();
        foreach ($kind['fields'] as &$field) {
            $field['id'] = (int)$field['id'];
            $field['catalog_id'] = $field['catalog_id'] !== null ? (int)$field['catalog_id'] : null;
            $field['sort_order'] = (int)$field['sort_order'];
        }
        unset($field);
        $recordsStmt = $db->prepare("SELECT COUNT(*) FROM sponsor_kind_records WHERE track_kind_id = ?");
        $recordsStmt->execute([$kind['id']]);
        $kind['record_count'] = (int)$recordsStmt->fetchColumn();
    }
    unset($kind);
    return $kinds;
}

function createSponsor(PDO $db): void {
    $data = getJSON();
    $contacts = array_filter($data['contacts'] ?? [], 'is_array');
    if (count($contacts) === 0) error('At least one contact is required');

    $entityTypeId = isset($data['entity_type_id']) ? (int)$data['entity_type_id'] : 0;
    $stmt = $db->prepare("SELECT id FROM entity_types WHERE id = ? AND is_active = 1");
    $stmt->execute([$entityTypeId]);
    if (!$stmt->fetch()) error('A valid entity type is required');

    $name = nullOrString($data['name'] ?? null);
    $blacklisted = !empty($data['blacklisted']) ? 1 : 0;

    $stmt = $db->prepare("INSERT INTO sponsors (name, entity_type_id, blacklisted)
                          VALUES (?, ?, ?)");
    $stmt->execute([
        $name,
        $entityTypeId,
        $blacklisted,
    ]);
    $sponsorId = (int)$db->lastInsertId();

    saveContacts($db, $sponsorId, $contacts, []);
    saveNotes($db, $sponsorId, $data['notes'] ?? [], []);
    saveKindRecords($db, $sponsorId, $data['kind_records'] ?? [], []);
    saveSponsorFees($db, $sponsorId, $data['fees'] ?? []);

    logActivity($db, [
        'entity_type' => 'sponsor',
        'entity_id' => $sponsorId,
        'entity_name' => $name ?? ($contacts[0]['contact_name'] ?? ''),
        'action' => 'created',
    ]);

    getSponsor($db, $sponsorId);
}

function updateSponsor(PDO $db, int $id): void {
    $data = getJSON();
    if (!$data) error('No data provided');

    $stmt = $db->prepare("SELECT * FROM sponsors WHERE id = ?");
    $stmt->execute([$id]);
    $old = $stmt->fetch();
    if (!$old) error('Sponsor not found', 404);

    $fields = [];
    $params = [];
    $tracked = ['name', 'entity_type_id', 'blacklisted'];

    foreach ($tracked as $f) {
        if (!array_key_exists($f, $data)) continue;
        $fields[] = "$f = ?";
        if ($f === 'entity_type_id') {
            $entityTypeId = (int)$data[$f];
            $stmt = $db->prepare("SELECT id FROM entity_types WHERE id = ?");
            $stmt->execute([$entityTypeId]);
            if (!$stmt->fetch()) error('A valid entity type is required');
            $params[] = $entityTypeId;
        } elseif ($f === 'blacklisted') {
            $params[] = !empty($data[$f]) ? 1 : 0;
        } else {
            $params[] = nullOrString($data[$f]);
        }
    }

    if ($fields) {
        $params[] = $id;
        $stmt = $db->prepare("UPDATE sponsors SET " . implode(', ', $fields) . " WHERE id = ?");
        $stmt->execute($params);
    }

    if (array_key_exists('contacts', $data)) {
        saveContacts($db, $id, $data['contacts'] ?? [], $data['delete_contacts'] ?? []);
    }
    if (array_key_exists('notes', $data) || array_key_exists('delete_notes', $data)) {
        saveNotes($db, $id, $data['notes'] ?? [], $data['delete_notes'] ?? []);
    }
    if (array_key_exists('kind_records', $data) || array_key_exists('delete_kind_records', $data)) {
        saveKindRecords($db, $id, $data['kind_records'] ?? [], $data['delete_kind_records'] ?? []);
    }
    if (array_key_exists('fees', $data)) {
        saveSponsorFees($db, $id, $data['fees'] ?? []);
    }

    // Log changes
    $changes = [];
    foreach ($tracked as $f) {
        if (!array_key_exists($f, $data)) continue;
        $newVal = $data[$f];
        $oldVal = $old[$f] ?? null;
        if ((string)$newVal === (string)$oldVal) continue;
        $changes[$f] = ['old' => $oldVal, 'new' => $newVal === '' ? null : $newVal];
    }

    if (!empty($changes)) {
        logActivity($db, [
            'entity_type' => 'sponsor',
            'entity_id' => $id,
            'entity_name' => $data['name'] ?? $old['name'],
            'action' => 'updated',
            'changes' => $changes,
        ]);
    }

    getSponsor($db, $id);
}

function deleteSponsor(PDO $db, int $id): void {
    $stmt = $db->prepare("SELECT name FROM sponsors WHERE id = ?");
    $stmt->execute([$id]);
    $name = $stmt->fetchColumn();
    if (!$name) error('Sponsor not found', 404);

    $stmt = $db->prepare("UPDATE projects SET sponsor_id = NULL WHERE sponsor_id = ?");
    $stmt->execute([$id]);

    logActivity($db, [
        'entity_type' => 'sponsor',
        'entity_id' => $id,
        'entity_name' => $name,
        'action' => 'deleted',
    ]);

    $stmt = $db->prepare("DELETE FROM sponsors WHERE id = ?");
    $stmt->execute([$id]);
    respond(['message' => 'Deleted']);
}

function saveContacts(PDO $db, int $sponsorId, array $contacts, array $deleteIds): void {
    foreach ($deleteIds as $delId) {
        $stmt = $db->prepare("DELETE FROM sponsor_contacts WHERE id = ? AND sponsor_id = ?");
        $stmt->execute([(int)$delId, $sponsorId]);
    }
    foreach ($contacts as $contact) {
        if (!is_array($contact)) continue;
        $name = trim((string)($contact['contact_name'] ?? ''));
        if ($name === '') continue;
        $status = $contact['status'] ?? 'Pending';
        if (!in_array($status, ['Pending', 'Active', 'Inactive', 'No Reply', 'Blacklist'], true)) $status = 'Pending';
        $contactId = isset($contact['id']) ? (int)$contact['id'] : null;
        if ($contactId) {
            $stmt = $db->prepare("UPDATE sponsor_contacts SET contact_name = ?, status = ? WHERE id = ? AND sponsor_id = ?");
            $stmt->execute([$name, $status, $contactId, $sponsorId]);
        } else {
            $stmt = $db->prepare("INSERT INTO sponsor_contacts (sponsor_id, contact_name, status) VALUES (?, ?, ?)");
            $stmt->execute([$sponsorId, $name, $status]);
            $contactId = (int)$db->lastInsertId();
        }
        saveContactEmails($db, $contactId, $contact['emails'] ?? []);
    }
}

function saveContactEmails(PDO $db, int $contactId, array|string $emails): void {
    $stmt = $db->prepare("DELETE FROM sponsor_contact_emails WHERE contact_id = ?");
    $stmt->execute([$contactId]);

    if (is_string($emails)) $emails = preg_split('/[\r\n,]+/', $emails) ?: [];
    $seen = [];
    $stmt = $db->prepare("INSERT INTO sponsor_contact_emails (contact_id, email_address) VALUES (?, ?)");
    foreach ($emails as $email) {
        $email = trim((string)$email);
        if ($email === '' || strpos($email, '@') === false) continue;
        $key = strtolower($email);
        if (isset($seen[$key])) continue;
        $seen[$key] = true;
        $stmt->execute([$contactId, $email]);
    }
}

function saveSponsorFees(PDO $db, int $sponsorId, array $fees): void {
    $stmt = $db->prepare("SELECT entity_type_id FROM sponsors WHERE id = ?");
    $stmt->execute([$sponsorId]);
    $entityTypeId = (int)$stmt->fetchColumn();
    if (!$entityTypeId) return;

    $stmt = $db->prepare("SELECT id FROM entity_type_fees WHERE entity_type_id = ?");
    $stmt->execute([$entityTypeId]);
    $valid = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    $stmt = $db->prepare("DELETE FROM sponsor_fees WHERE sponsor_id = ?");
    $stmt->execute([$sponsorId]);

    $stmt = $db->prepare("INSERT INTO sponsor_fees (sponsor_id, fee_type_id, value) VALUES (?, ?, ?)");
    $seen = [];
    foreach ($fees as $fee) {
        if (!is_array($fee)) continue;
        $feeTypeId = isset($fee['fee_type_id']) ? (int)$fee['fee_type_id'] : 0;
        if (!in_array($feeTypeId, $valid, true) || isset($seen[$feeTypeId])) continue;
        $seen[$feeTypeId] = true;
        $stmt->execute([$sponsorId, $feeTypeId, nullOrString($fee['value'] ?? null)]);
    }
}

function saveNotes(PDO $db, int $sponsorId, array $notes, array $deleteIds): void {
    foreach ($deleteIds as $delId) {
        $stmt = $db->prepare("DELETE FROM sponsor_notes WHERE id = ? AND sponsor_id = ?");
        $stmt->execute([(int)$delId, $sponsorId]);
    }
    foreach ($notes as $note) {
        if (!is_array($note)) continue;
        $noteId = isset($note['id']) ? (int)$note['id'] : null;
        $date = nullOrString($note['note_date'] ?? null);
        $content = nullOrString($note['note_content'] ?? null);
        if ($content === null && $date === null) continue;
        if ($noteId) {
            $stmt = $db->prepare("UPDATE sponsor_notes SET note_date = ?, note_content = ? WHERE id = ? AND sponsor_id = ?");
            $stmt->execute([$date, $content, $noteId, $sponsorId]);
        } else {
            $stmt = $db->prepare("INSERT INTO sponsor_notes (sponsor_id, note_date, note_content) VALUES (?, ?, ?)");
            $stmt->execute([$sponsorId, $date, $content]);
        }
    }
}

function kindFieldsInfo(PDO $db, int $kindId): array {
    // field_key => sync_from (or null when the field is user-edited)
    $stmt = $db->prepare("SELECT field_key, sync_from FROM track_kind_fields WHERE track_kind_id = ?");
    $stmt->execute([$kindId]);
    return $stmt->fetchAll(PDO::FETCH_KEY_PAIR);
}

function saveKindRecords(PDO $db, int $sponsorId, array $records, array $deleteIds): void {
    foreach ($deleteIds as $delId) {
        $db->prepare("DELETE FROM sponsor_kind_records WHERE id = ? AND sponsor_id = ?")
            ->execute([(int)$delId, $sponsorId]);
    }

    $stmt = $db->prepare("SELECT ettk.track_kind_id FROM sponsors s
                          JOIN entity_type_track_kinds ettk ON ettk.entity_type_id = s.entity_type_id
                          WHERE s.id = ?");
    $stmt->execute([$sponsorId]);
    $validKinds = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));

    $stmt = $db->query("SELECT id FROM projects");
    $validProjects = array_fill_keys(array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)), true);

    $insert = $db->prepare("INSERT INTO sponsor_kind_records (sponsor_id, track_kind_id, project_id, data, created_at, updated_at)
                            VALUES (?, ?, ?, ?, NOW(), NOW())");
    $update = $db->prepare("UPDATE sponsor_kind_records SET data = ?, project_id = ?, updated_at = NOW()
                            WHERE id = ? AND sponsor_id = ? AND track_kind_id = ?");
    $read = $db->prepare("SELECT data FROM sponsor_kind_records WHERE id = ? AND sponsor_id = ?");

    foreach ($records as $rec) {
        if (!is_array($rec)) continue;
        $kindId = isset($rec['track_kind_id']) ? (int)$rec['track_kind_id'] : 0;
        if (!in_array($kindId, $validKinds, true)) continue;

        $recId = isset($rec['id']) ? (int)$rec['id'] : 0;
        $projectId = ($rec['project_id'] ?? '') !== '' && $rec['project_id'] !== null
            ? (int)$rec['project_id'] : null;
        if ($projectId !== null && !isset($validProjects[$projectId])) $projectId = null;

        $fieldInfo = kindFieldsInfo($db, $kindId);
        $data = [];
        if (!empty($rec['data']) && is_array($rec['data'])) {
            foreach ($rec['data'] as $key => $value) {
                if (array_key_exists($key, $fieldInfo)) {
                    $data[$key] = nullOrString($value);
                }
            }
        }

        if ($recId && $projectId) {
            // Linked to a project: project-synced fields are owned by the project, keep their values
            $read->execute([$recId, $sponsorId]);
            $existing = $read->fetchColumn();
            if ($existing !== false) {
                $existing = json_decode((string)$existing, true) ?: [];
                foreach ($fieldInfo as $key => $syncFrom) {
                    if ($syncFrom === null) continue;
                    if (array_key_exists($key, $existing)) {
                        $data[$key] = $existing[$key];
                    } else {
                        unset($data[$key]);
                    }
                }
            }
        }

        if (empty($data) && $projectId === null) continue;

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($recId) {
            $update->execute([$json, $projectId, $recId, $sponsorId, $kindId]);
        } else {
            $insert->execute([$sponsorId, $kindId, $projectId, $json]);
        }
    }
}

function nullOrString(mixed $val): ?string {
    $val = trim((string)$val);
    return $val === '' ? null : $val;
}
