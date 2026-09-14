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

    if (isset($_GET['type']) && $_GET['type'] !== '') {
        $where[] = 's.type = ?';
        $params[] = (int)$_GET['type'];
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

    $sql = "SELECT s.id AS sponsor_id, s.name, s.type, s.blacklisted, s.article_price, s.link_price,
            c.id AS contact_id, c.contact_name, c.status AS contact_status,
            " . effStatusSql() . " AS status,
            (SELECT GROUP_CONCAT(email_address SEPARATOR ', ') FROM sponsor_contact_emails e WHERE e.contact_id = c.id) AS emails,
            (SELECT COUNT(*) FROM sponsor_orders o WHERE o.sponsor_id = s.id) AS order_count,
            (SELECT COUNT(*) FROM sponsor_articles a WHERE a.sponsor_id = s.id) AS article_count,
            (SELECT COUNT(*) FROM sponsor_notes n WHERE n.sponsor_id = s.id) AS note_count,
            (SELECT COUNT(*) FROM sponsor_contacts cc WHERE cc.sponsor_id = s.id) AS contact_count
            FROM sponsors s
            JOIN sponsor_contacts c ON c.sponsor_id = s.id
            WHERE " . implode(' AND ', $where) . "
            ORDER BY FIELD(" . effStatusSql() . ", 'Pending', 'Active', 'Inactive', 'No Reply', 'Blacklist') ASC,
                     s.name ASC, c.contact_name ASC";

    $stmt = $db->prepare($sql);
    $stmt->execute($params);
    respond($stmt->fetchAll());
}

function getSponsor(PDO $db, int $id): void {
    $stmt = $db->prepare("SELECT * FROM sponsors WHERE id = ?");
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

    $stmt = $db->prepare("SELECT * FROM sponsor_orders WHERE sponsor_id = ? ORDER BY order_date DESC, id DESC");
    $stmt->execute([$id]);
    $sponsor['orders'] = $stmt->fetchAll();

    $stmt = $db->prepare("SELECT * FROM sponsor_articles WHERE sponsor_id = ? ORDER BY date_live DESC, id DESC");
    $stmt->execute([$id]);
    $sponsor['articles'] = $stmt->fetchAll();

    respond($sponsor);
}

function createSponsor(PDO $db): void {
    $data = getJSON();
    $contacts = array_filter($data['contacts'] ?? [], 'is_array');
    if (count($contacts) === 0) error('At least one contact is required');

    $name = nullOrString($data['name'] ?? null);
    $type = isset($data['type']) && (int)$data['type'] === 1 ? 1 : 0;
    $blacklisted = !empty($data['blacklisted']) ? 1 : 0;

    $stmt = $db->prepare("INSERT INTO sponsors (name, type, blacklisted, article_price, link_price)
                          VALUES (?, ?, ?, ?, ?)");
    $stmt->execute([
        $name,
        $type,
        $blacklisted,
        nullOrString($data['article_price'] ?? null),
        nullOrString($data['link_price'] ?? null),
    ]);
    $sponsorId = (int)$db->lastInsertId();

    saveContacts($db, $sponsorId, $contacts, []);
    saveNotes($db, $sponsorId, $data['notes'] ?? [], []);
    saveOrders($db, $sponsorId, $data['orders'] ?? [], []);
    saveArticles($db, $sponsorId, $data['articles'] ?? [], []);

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
    $tracked = ['name', 'type', 'blacklisted', 'article_price', 'link_price'];

    foreach ($tracked as $f) {
        if (!array_key_exists($f, $data)) continue;
        $fields[] = "$f = ?";
        if ($f === 'type') {
            $params[] = (int)$data[$f] === 1 ? 1 : 0;
        } elseif ($f === 'blacklisted') {
            $params[] = !empty($data[$f]) ? 1 : 0;
        } else {
            $params[] = ($f === 'name') ? nullOrString($data[$f]) : nullOrString($data[$f]);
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
    if (array_key_exists('orders', $data) || array_key_exists('delete_orders', $data)) {
        saveOrders($db, $id, $data['orders'] ?? [], $data['delete_orders'] ?? []);
    }
    if (array_key_exists('articles', $data) || array_key_exists('delete_articles', $data)) {
        saveArticles($db, $id, $data['articles'] ?? [], $data['delete_articles'] ?? []);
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

function saveOrders(PDO $db, int $sponsorId, array $orders, array $deleteIds): void {
    foreach ($deleteIds as $delId) {
        $stmt = $db->prepare("DELETE FROM sponsor_orders WHERE id = ? AND sponsor_id = ?");
        $stmt->execute([(int)$delId, $sponsorId]);
    }
    foreach ($orders as $order) {
        if (!is_array($order)) continue;
        $orderId = isset($order['id']) ? (int)$order['id'] : null;
        $vals = [
            nullOrString($order['order_date'] ?? null),
            nullOrString($order['order_reference'] ?? null),
            nullOrString($order['order_destination'] ?? null),
            nullOrString($order['order_article_url'] ?? null),
            nullOrString($order['order_content'] ?? null),
        ];
        if (array_filter($vals) === []) continue;
        if ($orderId) {
            // Linked to a project: order_reference/order_content are synced from the project, keep them
            $stmt = $db->prepare("SELECT project_id FROM sponsor_orders WHERE id = ? AND sponsor_id = ?");
            $stmt->execute([$orderId, $sponsorId]);
            $projectId = $stmt->fetchColumn();
            if ($projectId) {
                $stmt = $db->prepare("UPDATE sponsor_orders SET order_date = ?, order_destination = ?, order_article_url = ? WHERE id = ? AND sponsor_id = ?");
                $stmt->execute([$vals[0], $vals[2], $vals[3], $orderId, $sponsorId]);
            } else {
                $stmt = $db->prepare("UPDATE sponsor_orders SET order_date = ?, order_reference = ?, order_destination = ?, order_article_url = ?, order_content = ? WHERE id = ? AND sponsor_id = ?");
                $stmt->execute([...$vals, $orderId, $sponsorId]);
            }
        } else {
            $stmt = $db->prepare("INSERT INTO sponsor_orders (sponsor_id, order_date, order_reference, order_destination, order_article_url, order_content) VALUES (?, ?, ?, ?, ?, ?)");
            $stmt->execute([$sponsorId, ...$vals]);
        }
    }
}

function saveArticles(PDO $db, int $sponsorId, array $articles, array $deleteIds): void {
    foreach ($deleteIds as $delId) {
        $stmt = $db->prepare("DELETE FROM sponsor_articles WHERE id = ? AND sponsor_id = ?");
        $stmt->execute([(int)$delId, $sponsorId]);
    }
    foreach ($articles as $article) {
        if (!is_array($article)) continue;
        $articleId = isset($article['id']) ? (int)$article['id'] : null;
        $vals = [
            nullOrString($article['date_received'] ?? null),
            nullOrString($article['date_live'] ?? null),
            nullOrString($article['article_title'] ?? null),
            nullOrString($article['article_url'] ?? null),
        ];
        if ($articleId) {
            // Linked to a project: article_title/date_live are synced from the project, keep them
            $stmt = $db->prepare("SELECT project_id FROM sponsor_articles WHERE id = ? AND sponsor_id = ?");
            $stmt->execute([$articleId, $sponsorId]);
            $projectId = $stmt->fetchColumn();
            if ($projectId) {
                $stmt = $db->prepare("UPDATE sponsor_articles SET date_received = ?, article_url = ? WHERE id = ? AND sponsor_id = ?");
                $stmt->execute([$vals[0], $vals[3], $articleId, $sponsorId]);
            } else {
                $stmt = $db->prepare("UPDATE sponsor_articles SET date_received = ?, date_live = ?, article_title = ?, article_url = ? WHERE id = ? AND sponsor_id = ?");
                $stmt->execute([...$vals, $articleId, $sponsorId]);
            }
        } else {
            $stmt = $db->prepare("INSERT INTO sponsor_articles (sponsor_id, date_received, date_live, article_title, article_url) VALUES (?, ?, ?, ?, ?)");
            $stmt->execute([$sponsorId, ...$vals]);
        }
    }
}

function nullOrString(mixed $val): ?string {
    $val = trim((string)$val);
    return $val === '' ? null : $val;
}
