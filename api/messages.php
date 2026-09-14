<?php
require_once __DIR__ . '/config.php';
requireAuth();

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : null;
$userId = (int)$_SESSION['user_id'];
$role = $_SESSION['user_role'];

switch ($method) {
    case 'GET':
        $box = $_GET['box'] ?? 'inbox';
        $unreadOnly = !empty($_GET['unread_only']);

        if ($box === 'unread_count') {
            $stmt = $db->prepare("SELECT COUNT(*) FROM messages WHERE to_user_id = ? AND is_read = 0");
            $stmt->execute([$userId]);
            respond(['unread_count' => (int)$stmt->fetchColumn()]);
            break;
        }

        if ($box === 'recipients') {
            $stmt = $db->prepare("SELECT id, display_name, email, role FROM users WHERE id != ? ORDER BY FIELD(role, 'super_admin', 'admin', 'editor', 'viewer'), display_name ASC");
            $stmt->execute([$userId]);
            $allUsers = $stmt->fetchAll();

            $allowed = [];
            foreach ($allUsers as $u) {
                switch ($role) {
                    case 'super_admin':
                        $allowed[] = $u;
                        break;
                    case 'admin':
                        if (in_array($u['role'], ['admin', 'super_admin'])) $allowed[] = $u;
                        break;
                    case 'editor':
                    case 'viewer':
                        if ($u['role'] === 'admin') $allowed[] = $u;
                        break;
                }
            }
            respond($allowed);
            break;
        }

        if ($box === 'sent') {
            $sql = "SELECT m.*, u.display_name AS recipient_name, u.email AS recipient_email, u.role AS recipient_role
                    FROM messages m JOIN users u ON u.id = m.to_user_id
                    WHERE m.from_user_id = ? ORDER BY m.created_at DESC";
            $stmt = $db->prepare($sql);
            $stmt->execute([$userId]);
        } else {
            $sql = "SELECT m.*, u.display_name AS sender_name, u.email AS sender_email, u.role AS sender_role
                    FROM messages m LEFT JOIN users u ON u.id = m.from_user_id
                    WHERE m.to_user_id = ?";
            $params = [$userId];
            if ($unreadOnly) {
                $sql .= " AND m.is_read = 0";
            }
            $sql .= " ORDER BY m.created_at DESC";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
        }

        $messages = $stmt->fetchAll();
        respond($messages);
        break;

    case 'POST':
        $data = getJSON();
        $toUserId = (int)($data['to_user_id'] ?? 0);
        $subject = trim($data['subject'] ?? '');
        $body = trim($data['body'] ?? '');

        if (!$toUserId) error('Recipient is required');
        if (empty($subject)) error('Subject is required');
        if (empty($body)) error('Message body is required');

        $stmt = $db->prepare("SELECT id, role FROM users WHERE id = ?");
        $stmt->execute([$toUserId]);
        $recipient = $stmt->fetch();
        if (!$recipient) error('Recipient not found');

        // Role-based access rules
        $allowed = false;
        switch ($role) {
            case 'super_admin':
                $allowed = true;
                break;
            case 'admin':
                if (in_array($recipient['role'], ['admin', 'super_admin'])) {
                    $allowed = true;
                }
                break;
            case 'editor':
            case 'viewer':
                if ($recipient['role'] === 'admin') {
                    $allowed = true;
                }
                break;
        }

        if (!$allowed) error('You cannot send messages to this user');

        $stmt = $db->prepare("INSERT INTO messages (from_user_id, to_user_id, subject, body) VALUES (?, ?, ?, ?)");
        $stmt->execute([$userId, $toUserId, $subject, $body]);
        $msgId = (int)$db->lastInsertId();

        $stmt = $db->prepare("SELECT m.*, u.display_name AS recipient_name, u.email AS recipient_email, u.role AS recipient_role
                FROM messages m JOIN users u ON u.id = m.to_user_id WHERE m.id = ?");
        $stmt->execute([$msgId]);
        respond($stmt->fetch());
        break;

    case 'PATCH':
        if (!$id) error('ID required');
        $data = getJSON();

        if (isset($data['is_read'])) {
            $stmt = $db->prepare("UPDATE messages SET is_read = ? WHERE id = ? AND to_user_id = ?");
            $stmt->execute([$data['is_read'] ? 1 : 0, $id, $userId]);
        }
        respond(['message' => 'Updated']);
        break;

    case 'DELETE':
        if (!$id) error('ID required');
        $stmt = $db->prepare("DELETE FROM messages WHERE id = ? AND (from_user_id = ? OR to_user_id = ?)");
        $stmt->execute([$id, $userId, $userId]);
        if ($stmt->rowCount() === 0) error('Message not found', 404);
        respond(['message' => 'Deleted']);
        break;

    default:
        error('Method not allowed', 405);
}
