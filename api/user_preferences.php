<?php
require_once __DIR__ . '/config.php';

$method = $_SERVER['REQUEST_METHOD'];
requireAuth();
$userId = (int)$_SESSION['user_id'];

try {
    $db = getDB();

    if ($method === 'GET') {
        $stmt = $db->prepare("SELECT pref_key, pref_value FROM user_preferences WHERE user_id = ?");
        $stmt->execute([$userId]);
        $prefs = [];
        while ($row = $stmt->fetch()) {
            $prefs[$row['pref_key']] = $row['pref_value'];
        }
        respond($prefs);
    }

    if ($method === 'PUT') {
        $data = getJSON();
        if (!$data || !isset($data['prefs']) || !is_array($data['prefs'])) {
            error('prefs object required');
        }
        $stmt = $db->prepare("INSERT INTO user_preferences (user_id, pref_key, pref_value) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE pref_value = VALUES(pref_value)");
        foreach ($data['prefs'] as $key => $value) {
            if (is_string($key)) {
                $stmt->execute([$userId, $key, is_string($value) ? $value : '']);
            }
        }
        // Return updated prefs
        $stmt2 = $db->prepare("SELECT pref_key, pref_value FROM user_preferences WHERE user_id = ?");
        $stmt2->execute([$userId]);
        $prefs = [];
        while ($row = $stmt2->fetch()) {
            $prefs[$row['pref_key']] = $row['pref_value'];
        }
        respond($prefs);
    }

    error('Method not allowed', 405);
} catch (PDOException $e) {
    error('Database error: ' . $e->getMessage(), 500);
}
