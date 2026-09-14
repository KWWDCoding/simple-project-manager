<?php
// Simple Project Manager - Entry Point
// Routes API requests or serves the SPA
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$base = dirname($_SERVER['SCRIPT_NAME']);

// Route API requests
if (preg_match('#^' . preg_quote($base, '#') . '/api/(.+)$#', $uri, $m)) {
    $endpoint = $m[1];
    $file = __DIR__ . '/api/' . basename($endpoint, '.php') . '.php';
    if (file_exists($file)) {
        require $file;
        return;
    }
    http_response_code(404);
    echo json_encode(['success' => false, 'error' => 'Endpoint not found']);
    return;
}

// Serve the SPA
include __DIR__ . '/api/config.php';

// First check: are DB credentials configured?
if (DB_HOST === '' || DB_NAME === '' || DB_USER === '') {
    if (file_exists(__DIR__ . '/install.php')) {
        header('Location: install.php');
        exit;
    }
    http_response_code(500);
    echo '<h1>Installation incomplete</h1><p>Database not configured and install.php is missing.</p>';
    exit;
}

// DB details exist — check if super_admin user exists
$hasAdmin = false;
try {
    $dsn = "mysql:host=" . DB_HOST . ";charset=utf8mb4";
    $checkPdo = new PDO($dsn, DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $checkPdo->exec("USE `" . str_replace('`', '', DB_NAME) . "`");
    $stmt = $checkPdo->query("SELECT COUNT(*) FROM users WHERE role = 'super_admin'");
    $hasAdmin = $stmt->fetchColumn() > 0;
} catch (Exception $e) {
    $hasAdmin = false;
}

if (!$hasAdmin) {
    if (file_exists(__DIR__ . '/install.php')) {
        header('Location: install.php');
        exit;
    }
    http_response_code(500);
    echo '<h1>Installation incomplete</h1><p>No admin user found and install.php is missing.</p>';
    exit;
}

header('Content-Type: text/html; charset=utf-8');
require __DIR__ . '/public/index.html';
