<?php
require_once __DIR__ . '/config.php';

function getSystemUserId(PDO $db): int {
    $row = $db->query("SELECT id FROM users WHERE role = 'system' LIMIT 1")->fetch();
    if ($row) return (int)$row['id'];
    $db->exec("INSERT INTO users (username, email, display_name, role, password_hash) VALUES ('system', 'system@simpleprojectmanager.local', 'System', 'system', '')");
    return (int)$db->lastInsertId();
}

function insertSystemMessage(PDO $db, int $toUserId, string $subject, string $body): int {
    $systemId = getSystemUserId($db);
    $stmt = $db->prepare("INSERT INTO messages (from_user_id, to_user_id, subject, body) VALUES (?, ?, ?, ?)");
    $stmt->execute([$systemId, $toUserId, $subject, $body]);
    return (int)$db->lastInsertId();
}

function hasSystemMessage(PDO $db, int $toUserId, string $subject): bool {
    $systemId = getSystemUserId($db);
    $stmt = $db->prepare("SELECT 1 FROM messages WHERE from_user_id = ? AND to_user_id = ? AND subject = ?");
    $stmt->execute([$systemId, $toUserId, $subject]);
    return (bool)$stmt->fetch();
}
