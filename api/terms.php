<?php
require_once __DIR__ . '/config.php';

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    respond(loadTerms());
}

if ($method === 'PUT') {
    requireSuperAdmin();
    $data = getJSON();
    if (!$data || !isset($data['terms']) || !is_array($data['terms'])) {
        error('terms object required');
    }
    $db = getDB();
    $stmt = $db->prepare("INSERT INTO terminology (term_key, term_value) VALUES (?, ?) ON DUPLICATE KEY UPDATE term_value = VALUES(term_value)");
    foreach ($data['terms'] as $key => $value) {
        if (is_string($key) && is_string($value)) {
            $stmt->execute([$key, $value]);
        }
    }
    respond(loadTerms());
}

error('Method not allowed', 405);
