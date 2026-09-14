<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/version.php';
require_once __DIR__ . '/system_message.php';
requireAuth();
requireSuperAdmin();

$userId = (int)$_SESSION['user_id'];
$db = getDB();

$prefs = [];
$stmt = $db->prepare("SELECT pref_key, pref_value FROM user_preferences WHERE user_id = ?");
$stmt->execute([$userId]);
while ($row = $stmt->fetch()) {
    $prefs[$row['pref_key']] = $row['pref_value'];
}

$repo = 'KWWDCoding/simple-project-manager';

$ch = curl_init("https://api.github.com/repos/{$repo}/releases/latest");
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 10,
    CURLOPT_HTTPHEADER => [
        'Accept: application/vnd.github.v3+json',
        'User-Agent: Simple-Project-Manager/' . APP_VERSION,
    ],
]);

$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($response === false || $httpCode !== 200) {
    respond([
        'has_update' => false,
        'current_version' => APP_VERSION,
        'latest_version' => null,
        'release_url' => null,
        'release_notes' => null,
        'error' => 'Unable to check for updates',
    ]);
}

$release = json_decode($response, true);
$latestTag = ltrim($release['tag_name'] ?? '', 'v.');
$hasUpdate = version_compare($latestTag, APP_VERSION, '>');

if ($hasUpdate && empty($prefs['update_notifications_disabled'])) {
    $subject = 'Update available: v' . $latestTag;
    if (!hasSystemMessage($db, $userId, $subject)) {
        $body = "A new version of Simple Project Manager is available.<br><br>"
            . "Current version: " . APP_VERSION . "<br>"
            . "Latest version: " . $latestTag . "<br><br>"
            . ($release['body'] ? "Release notes:<br>" . nl2br(htmlspecialchars($release['body'])) . "<br><br>" : '')
            . "<a href=\"#\" onclick=\"APP.openAdmin();setTimeout(()=>document.querySelector('[data-tab=updates]').click(),200);return false;\">Upgrade Now</a>"
            . " &nbsp; <a href=\"" . htmlspecialchars($release['html_url'] ?? "https://github.com/{$repo}/releases/latest") . "\" style=\"font-size:12px\">View on GitHub</a>";
        insertSystemMessage($db, $userId, $subject, $body);
    }
}

respond([
    'has_update' => $hasUpdate,
    'current_version' => APP_VERSION,
    'latest_version' => $latestTag ?: null,
    'release_url' => $release['html_url'] ?? null,
    'release_notes' => $release['body'] ?? null,
]);
