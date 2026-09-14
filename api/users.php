<?php
require_once __DIR__ . '/config.php';
requireAdmin();

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];
$id = isset($_GET['id']) ? (int)$_GET['id'] : null;
$isAdmin = $_SESSION['user_role'] === 'admin';

switch ($method) {
    case 'GET':
        if ($isAdmin) {
            $stmt = $db->query("SELECT id, username, email, display_name, role, password_hash != '' as is_active, created_at FROM users WHERE role IN ('editor', 'viewer') ORDER BY display_name ASC");
        } else {
            $stmt = $db->query("SELECT id, username, email, display_name, role, password_hash != '' as is_active, created_at FROM users WHERE role != 'system' ORDER BY FIELD(role, 'super_admin', 'admin', 'editor', 'viewer'), display_name ASC");
        }
        $users = $stmt->fetchAll();

        foreach ($users as &$user) {
            $user['company_ids'] = getUserCompanyIds($db, (int)$user['id']);
        }

        respond($users);
        break;

    case 'POST':
        $data = getJSON();
        $email = trim($data['email'] ?? '');
        $role = trim($data['role'] ?? 'editor');
        if (empty($email)) error('Email is required');
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) error('Invalid email format');

        if ($isAdmin) {
            if (!in_array($role, ['editor', 'viewer'])) error('Admin can only create Editor or Viewer users');
        } else {
            if (!in_array($role, ['super_admin', 'admin', 'editor', 'viewer'])) error('Invalid role');
        }

        $stmt = $db->prepare("SELECT id FROM users WHERE email = ?");
        $stmt->execute([$email]);
        if ($stmt->fetch()) error('Email already in use');

        $token = bin2hex(random_bytes(32));
        $expires = date('Y-m-d H:i:s', strtotime('+7 days'));

        $stmt = $db->prepare("INSERT INTO users (username, email, display_name, role, setup_token, setup_expires) VALUES (?, ?, ?, ?, ?, ?)");
        $stmt->execute([$email, $email, $email, $role, $token, $expires]);
        $userId = (int)$db->lastInsertId();

        $companyIds = $data['company_ids'] ?? [];
        if ($isAdmin) {
            $allowedIds = getUserCompanyIds($db, (int)$_SESSION['user_id']);
            $companyIds = array_values(array_intersect($companyIds, $allowedIds));
        }
        if (!empty($companyIds)) {
            $stmt = $db->prepare("INSERT INTO user_companies (user_id, company_id) VALUES (?, ?)");
            foreach ($companyIds as $cid) {
                $stmt->execute([$userId, (int)$cid]);
            }
        }

        $setupUrl = APP_URL . '/?setup=' . urlencode($token);
        $appName = 'Simple Project Manager';
        try {
            $t = $db->query("SELECT term_value FROM terminology WHERE term_key = 'app_name' AND term_value != ''")->fetchColumn();
            if ($t) $appName = $t;
        } catch (\Exception $e) {}

        $html = '<p>You have been invited to ' . htmlspecialchars($appName) . '.</p>'
              . '<p>Click the link below to set your password and complete your account setup. This link expires in 7 days.</p>'
              . '<p><a href="' . htmlspecialchars($setupUrl) . '">' . htmlspecialchars($setupUrl) . '</a></p>'
              . '<p>If you did not expect this invitation, you can safely ignore this email.</p>';

        sendEmail($email, 'Complete your ' . $appName . ' account setup', $html);

        $stmt = $db->prepare("SELECT id, username, email, display_name, role FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $newUser = $stmt->fetch();
        $newUser['company_ids'] = $companyIds;

        logActivity($db, [
            'company_id' => null,
            'entity_type' => 'user',
            'entity_id' => $userId,
            'entity_name' => $email,
            'action' => 'created',
            'changes' => ['role' => $role],
        ]);

        respond($newUser);
        break;

    case 'PUT':
        if (!$id) error('ID required');
        $data = getJSON();

        $stmt = $db->prepare("SELECT role FROM users WHERE id = ?");
        $stmt->execute([$id]);
        $current = $stmt->fetch();
        if (!$current) error('User not found');

        if ($isAdmin && !in_array($current['role'], ['editor', 'viewer'])) {
            error('Admin cannot modify this user');
        }

        if (array_key_exists('role', $data)) {
            if ($isAdmin) {
                if (!in_array($data['role'], ['editor', 'viewer'])) error('Admin can only assign Editor or Viewer roles');
            } else {
                if (!in_array($data['role'], ['super_admin', 'admin', 'editor', 'viewer'])) error('Invalid role');
            }
            if ($current && $current['role'] === 'super_admin' && $data['role'] !== 'super_admin') {
                $stmt = $db->query("SELECT COUNT(*) FROM users WHERE role = 'super_admin'");
                if ((int)$stmt->fetchColumn() <= 1) error('Cannot remove the last Super Admin');
            }
        }

        if (!empty($data['resend_setup'])) {
            $token = bin2hex(random_bytes(32));
            $expires = date('Y-m-d H:i:s', strtotime('+7 days'));
            $stmt = $db->prepare("UPDATE users SET setup_token = ?, setup_expires = ? WHERE id = ?");
            $stmt->execute([$token, $expires, $id]);

            $stmt = $db->prepare("SELECT email FROM users WHERE id = ?");
            $stmt->execute([$id]);
            $email = $stmt->fetchColumn();
            if (!$email) error('User not found');

            $setupUrl = APP_URL . '/?setup=' . urlencode($token);
            $appName = 'Simple Project Manager';
            try {
                $t = $db->query("SELECT term_value FROM terminology WHERE term_key = 'app_name' AND term_value != ''")->fetchColumn();
                if ($t) $appName = $t;
            } catch (\Exception $e) {}

            $html = '<p>You have been invited to ' . htmlspecialchars($appName) . '.</p>'
                  . '<p>Click the link below to set your password and complete your account setup. This link expires in 7 days.</p>'
                  . '<p><a href="' . htmlspecialchars($setupUrl) . '">' . htmlspecialchars($setupUrl) . '</a></p>'
                  . '<p>If you did not expect this invitation, you can safely ignore this email.</p>';

            sendEmail($email, 'Complete your ' . $appName . ' account setup', $html);
            respond(['message' => 'Setup email resent']);
        }

        $fields = []; $params = [];
        foreach (['email', 'display_name', 'role'] as $f) {
            if (array_key_exists($f, $data)) { $fields[] = "$f = ?"; $params[] = $data[$f]; }
        }
        if (!empty($fields)) {
            $params[] = $id;
            $db->prepare("UPDATE users SET " . implode(', ', $fields) . " WHERE id = ?")->execute($params);
        }

        if (array_key_exists('company_ids', $data)) {
            $companyIds = $data['company_ids'];
            if ($isAdmin) {
                $allowedIds = getUserCompanyIds($db, (int)$_SESSION['user_id']);
                $companyIds = array_values(array_intersect($companyIds, $allowedIds));
            }
            $db->prepare("DELETE FROM user_companies WHERE user_id = ?")->execute([$id]);
            if (!empty($companyIds)) {
                $stmt = $db->prepare("INSERT INTO user_companies (user_id, company_id) VALUES (?, ?)");
                foreach ($companyIds as $cid) {
                    $stmt->execute([$id, (int)$cid]);
                }
            }
        }

        $stmt = $db->prepare("SELECT id, username, email, display_name, role FROM users WHERE id = ?");
        $stmt->execute([$id]);
        $updated = $stmt->fetch();
        $updated['company_ids'] = getUserCompanyIds($db, (int)$id);
        respond($updated);
        break;

    case 'DELETE':
        if (!$id) error('ID required');
        if ($id === (int)$_SESSION['user_id']) error('Cannot delete yourself');

        if ($isAdmin) {
            $stmt = $db->prepare("SELECT role FROM users WHERE id = ?");
            $stmt->execute([$id]);
            $target = $stmt->fetch();
            if (!$target || $target['role'] === 'system' || !in_array($target['role'], ['editor', 'viewer'])) {
                error('Admin cannot delete this user');
            }
        }

        $db->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
        respond(['message' => 'Deleted']);
        break;

    default:
        error('Method not allowed', 405);
}
