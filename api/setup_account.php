<?php
require_once __DIR__ . '/config.php';

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $token = trim($_GET['token'] ?? '');
    if (strlen($token) !== 64) error('Invalid token', 400);

    $stmt = $db->prepare("SELECT email FROM users WHERE setup_token = ? AND setup_expires > NOW()");
    $stmt->execute([$token]);
    $user = $stmt->fetch();

    if (!$user) error('Invalid or expired setup link', 400);
    respond(['valid' => true, 'email' => $user['email']]);
}

if ($method === 'PUT') {
    $data = getJSON();
    $token = trim($data['token'] ?? '');
    $password = $data['password'] ?? '';
    $confirm = $data['confirm'] ?? '';
    $displayName = trim($data['display_name'] ?? '');

    if (strlen($token) !== 64) error('Invalid token', 400);
    if (strlen($password) < 4) error('Password must be at least 4 characters');
    if ($password !== $confirm) error('Passwords do not match');
    if (empty($displayName)) error('Display name is required');

    $stmt = $db->prepare("SELECT id FROM users WHERE setup_token = ? AND setup_expires > NOW()");
    $stmt->execute([$token]);
    $user = $stmt->fetch();

    if (!$user) error('Invalid or expired setup link', 400);

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $db->prepare("UPDATE users SET password_hash = ?, display_name = ?, setup_token = NULL, setup_expires = NULL WHERE id = ?");
    $stmt->execute([$hash, $displayName, $user['id']]);

    respond(['message' => 'Account set up successfully']);
}
