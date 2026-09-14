<?php
require_once __DIR__ . '/config.php';

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $token = trim($_GET['token'] ?? '');
    if (strlen($token) !== 64) error('Invalid token', 400);

    $stmt = $db->prepare("SELECT email FROM users WHERE reset_token = ? AND reset_expires > NOW()");
    $stmt->execute([$token]);
    $user = $stmt->fetch();

    if (!$user) error('Invalid or expired reset link', 400);
    respond(['valid' => true, 'email' => $user['email']]);
}

if ($method === 'POST') {
    $data = getJSON();
    $email = trim($data['email'] ?? '');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) error('Valid email required');

    $stmt = $db->prepare("SELECT id FROM users WHERE email = ?");
    $stmt->execute([$email]);
    $user = $stmt->fetch();

    $message = 'If that email address is registered, you will receive a password reset link shortly.';

    if ($user) {
        $token = bin2hex(random_bytes(32));
        $expires = date('Y-m-d H:i:s', strtotime('+1 hour'));

        $stmt = $db->prepare("UPDATE users SET reset_token = ?, reset_expires = ? WHERE id = ?");
        $stmt->execute([$token, $expires, $user['id']]);

        $resetUrl = APP_URL . '/?reset=' . urlencode($token);
        $appName = 'Simple Project Manager';
        try {
            $t = $db->query("SELECT term_value FROM terminology WHERE term_key = 'app_name' AND term_value != ''")->fetchColumn();
            if ($t) $appName = $t;
        } catch (\Exception $e) {}

        $html = '<p>You requested a password reset for ' . htmlspecialchars($appName) . '.</p>'
              . '<p>Click the link below to reset your password. This link expires in 1 hour.</p>'
              . '<p><a href="' . htmlspecialchars($resetUrl) . '">' . htmlspecialchars($resetUrl) . '</a></p>'
              . '<p>If you did not request this, you can safely ignore this email.</p>';

        sendEmail($email, 'Password Reset - ' . $appName, $html);
    }

    respond(['message' => $message]);
}

if ($method === 'PUT') {
    $data = getJSON();
    $token = trim($data['token'] ?? '');
    $password = $data['password'] ?? '';
    $confirm = $data['confirm'] ?? '';

    if (strlen($token) !== 64) error('Invalid token', 400);
    if (strlen($password) < 4) error('Password must be at least 4 characters');
    if ($password !== $confirm) error('Passwords do not match');

    $stmt = $db->prepare("SELECT id FROM users WHERE reset_token = ? AND reset_expires > NOW()");
    $stmt->execute([$token]);
    $user = $stmt->fetch();

    if (!$user) error('Invalid or expired reset link', 400);

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $stmt = $db->prepare("UPDATE users SET password_hash = ?, reset_token = NULL, reset_expires = NULL WHERE id = ?");
    $stmt->execute([$hash, $user['id']]);

    respond(['message' => 'Password updated successfully']);
}
