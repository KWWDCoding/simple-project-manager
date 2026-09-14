<?php
require_once __DIR__ . '/config.php';
requireSuperAdmin();

$method = $_SERVER['REQUEST_METHOD'];
$filePath = __DIR__ . '/user_config.php';

if ($method === 'GET') {
    $settings = file_exists($filePath) ? _readUserConfig($filePath) : _defaultMailSettings();
    respond($settings);
}

if ($method === 'PUT') {
    $data = getJSON();
    if ($data === null) error('No data provided');
    _writeUserConfig($data, $filePath, 'mail');
    respond(['message' => 'Mail settings saved']);
}

if ($method === 'POST') {
    $data = getJSON();
    $action = $data['action'] ?? '';
    if ($action !== 'test') error('Unknown action');

    $to = trim($data['to'] ?? '');
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) error('Valid recipient email required');

    _writeUserConfig($data, $filePath, 'mail');
    include $filePath;

    $appName = 'Simple Project Manager';
    try {
        $t = getDB()->query("SELECT term_value FROM terminology WHERE term_key = 'app_name' AND term_value != ''")->fetchColumn();
        if ($t) $appName = $t;
    } catch (\Exception $e) {}

    $ok = sendEmail($to, 'Test Email - ' . $appName,
        '<h2>Mail Configuration Test</h2><p>If you are reading this, the email settings are working correctly.</p>');

    if ($ok) {
        respond(['message' => 'Test email sent to ' . $to]);
    } else {
        error('Failed to send test email. Check the error log for details.');
    }
}

function _readUserConfig(string $filePath): array {
    include $filePath;
    return [
        'smtp_host'    => $SMTP_HOST    ?? '',
        'smtp_port'    => $SMTP_PORT    ?? '',
        'smtp_user'    => $SMTP_USER    ?? '',
        'smtp_pass'    => $SMTP_PASS    ?? '',
        'smtp_encrypt' => $SMTP_ENCRYPT ?? '',
        'mail_from'    => $MAIL_FROM    ?? '',
        'mail_from_name' => $MAIL_FROM_NAME ?? '',
    ];
}

function _defaultMailSettings(): array {
    return [
        'smtp_host'    => '',
        'smtp_port'    => (string)SMTP_PORT,
        'smtp_user'    => '',
        'smtp_pass'    => '',
        'smtp_encrypt' => SMTP_ENCRYPT,
        'mail_from'    => MAIL_FROM,
        'mail_from_name' => '',
    ];
}

function _writeUserConfig(array $data, string $filePath, string $section = 'all'): void {
    $current = [];
    if (file_exists($filePath)) {
        include $filePath;
        $current = [
            'DB_HOST'        => $DB_HOST        ?? '',
            'DB_NAME'        => $DB_NAME        ?? '',
            'DB_USER'        => $DB_USER        ?? '',
            'DB_PASS'        => $DB_PASS        ?? '',
            'SMTP_HOST'      => $SMTP_HOST      ?? '',
            'SMTP_PORT'      => $SMTP_PORT      ?? '',
            'SMTP_USER'      => $SMTP_USER      ?? '',
            'SMTP_PASS'      => $SMTP_PASS      ?? '',
            'SMTP_ENCRYPT'   => $SMTP_ENCRYPT   ?? '',
            'MAIL_FROM'      => $MAIL_FROM      ?? '',
            'MAIL_FROM_NAME' => $MAIL_FROM_NAME ?? '',
        ];
    }

    if ($section === 'mail') {
        $map = [
            'SMTP_HOST'      => $data['smtp_host']    ?? '',
            'SMTP_PORT'      => $data['smtp_port']    ?? '',
            'SMTP_USER'      => $data['smtp_user']    ?? '',
            'SMTP_PASS'      => $data['smtp_pass']    ?? '',
            'SMTP_ENCRYPT'   => $data['smtp_encrypt'] ?? '',
            'MAIL_FROM'      => $data['mail_from']    ?? '',
            'MAIL_FROM_NAME' => $data['mail_from_name'] ?? '',
        ];
        foreach ($map as $var => $val) {
            $current[$var] = trim((string)$val);
        }
    }

    $content = "<?php\n";
    $dbKeys = ['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASS'];
    $smtpKeys = ['SMTP_HOST', 'SMTP_PORT', 'SMTP_USER', 'SMTP_PASS', 'SMTP_ENCRYPT', 'MAIL_FROM', 'MAIL_FROM_NAME'];

    foreach ($dbKeys as $var) {
        $val = $current[$var] ?? '';
        $content .= "\$$var = " . var_export($val, true) . ";\n";
    }
    $content .= "\n";
    foreach ($smtpKeys as $var) {
        $val = $current[$var] ?? '';
        $content .= "\$$var = " . var_export($val, true) . ";\n";
    }

    $tmp = $filePath . '.tmp';
    if (file_put_contents($tmp, $content) === false) {
        error('Failed to write user config file', 500);
    }
    if (!rename($tmp, $filePath)) {
        @unlink($tmp);
        error('Failed to save user config file', 500);
    }
}
