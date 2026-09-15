<?php
require_once __DIR__ . '/config.php';

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'POST') {
    $data = getJSON();
    if (empty($data['username']) || empty($data['password'])) {
        error('Username and password required');
    }

    $db = getDB();
    // Login via email (email IS the username)
    $stmt = $db->prepare("SELECT id, email, password_hash, display_name, role FROM users WHERE email = ?");
    $stmt->execute([$data['username']]);
    $user = $stmt->fetch();

    if (!$user) {
        error('Invalid credentials', 401);
    }
    if (!$user['password_hash']) {
        error('Account not yet set up. Check your email for the setup link.', 401);
    }
    if (!password_verify($data['password'], $user['password_hash'])) {
        error('Invalid credentials', 401);
    }

    // Keep me logged in: persist the session cookie for 30 days when requested.
    // Set explicitly (session_set_cookie_params() after session_start() is unreliable).
    if (!empty($data['remember'])) {
        $params = session_get_cookie_params();
        setcookie(session_name(), session_id(), [
            'expires'  => time() + 60 * 60 * 24 * 30,
            'path'     => $params['path'],
            'domain'   => $params['domain'],
            'secure'   => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }

    $_SESSION['user_id'] = $user['id'];
    $_SESSION['username'] = $user['email'];
    $_SESSION['display_name'] = $user['display_name'];
    $_SESSION['user_role'] = $user['role'];

    $companyIds = [];
    if ($user['role'] !== 'super_admin') {
        $companyIds = getUserCompanyIds($db, $user['id']);
    }
    $_SESSION['company_ids'] = $companyIds;

    respond([
        'id' => $user['id'],
        'username' => $user['email'],
        'display_name' => $user['display_name'],
        'role' => $user['role'],
        'company_ids' => $companyIds,
    ]);
}

if ($method === 'PUT') {
    requireAuth();
    $data = getJSON();
    try {
        $db = getDB();
        $userId = (int)$_SESSION['user_id'];

        $fields = [];
        $params = [];

        if (!empty($data['new_password'])) {
            // Current password required only when changing password
            if (empty($data['current_password'])) {
                error('Current password is required to set a new password');
            }
            $stmt = $db->prepare("SELECT password_hash FROM users WHERE id = ?");
            $stmt->execute([$userId]);
            $user = $stmt->fetch();
            if (!$user || !password_verify($data['current_password'], $user['password_hash'])) {
                error('Current password is incorrect');
            }
            $fields[] = 'password_hash = ?';
            $params[] = password_hash($data['new_password'], PASSWORD_DEFAULT);
        }

        if (array_key_exists('email', $data) && $data['email'] !== null) {
            if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) error('Invalid email format');
            $stmt = $db->prepare("SELECT id FROM users WHERE email = ? AND id != ?");
            $stmt->execute([$data['email'], $userId]);
            if ($stmt->fetch()) error('Email already in use');
            $fields[] = 'email = ?';
            $params[] = $data['email'];
            $_SESSION['username'] = $data['email'];
        }

        if (array_key_exists('display_name', $data) && $data['display_name'] !== null) {
            $fields[] = 'display_name = ?';
            $params[] = $data['display_name'];
            $_SESSION['display_name'] = $data['display_name'];
        }

        if (empty($fields)) error('No fields to update');

        $params[] = $userId;
        $db->prepare("UPDATE users SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);

        // Return updated user
        $stmt = $db->prepare("SELECT id, email, display_name, role FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $updated = $stmt->fetch();
        $updated['username'] = $updated['email'];
        respond($updated);
    } catch (PDOException $e) {
        error('Database error: ' . $e->getMessage(), 500);
    }
}

if ($method === 'DELETE') {
    $_SESSION = [];
    session_destroy();
    if (isset($_COOKIE[session_name()])) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $params['path'],
            'domain'   => $params['domain'],
            'secure'   => $params['secure'],
            'httponly' => $params['httponly'],
            'samesite' => $params['samesite'] ?? 'Lax',
        ]);
    }
    respond(['message' => 'Logged out']);
}

if ($method === 'GET') {
    if (empty($_SESSION['user_id'])) {
        respond(null);
    }
    $companyIds = $_SESSION['company_ids'] ?? [];
    if (empty($companyIds) && $_SESSION['user_role'] !== 'super_admin') {
        $db = getDB();
        $companyIds = getUserCompanyIds($db, (int)$_SESSION['user_id']);
        $_SESSION['company_ids'] = $companyIds;
    }
    respond([
        'id' => $_SESSION['user_id'],
        'username' => $_SESSION['username'],
        'display_name' => $_SESSION['display_name'],
        'role' => $_SESSION['user_role'],
        'company_ids' => $companyIds,
    ]);
}
