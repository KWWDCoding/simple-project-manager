<?php
/**
 * Standalone migration sync script for Simple Project Manager.
 * Upload alongside your existing install and visit it in the browser.
 *
 * Applies any pending database migrations and records them, exactly like the
 * migration step of the in-app updater, but WITHOUT pulling files from GitHub
 * or gating on version numbers. Useful when the normal update path cannot run
 * (e.g. the local version is ahead of the released version).
 *
 * Safe to run multiple times — only applies pending migrations.
 * Will NOT overwrite user_config.php, .htaccess, or any application files.
 */
header('Content-Type: text/html; charset=utf-8');

@include __DIR__ . '/api/user_config.php';

$dbHost = $DB_HOST ?? getenv('DB_HOST') ?: 'localhost';
$dbName = $DB_NAME ?? getenv('DB_NAME') ?: 'publication_calendar';
$dbUser = $DB_USER ?? getenv('DB_USER') ?: 'root';
$dbPass = $DB_PASS ?? getenv('DB_PASS') ?: '';

require_once __DIR__ . '/api/version.php';
require_once __DIR__ . '/api/migrations.php';

$error    = '';
$success  = '';
$results  = [];

function getSyncDB(string $host, string $name, string $user, string $pass): ?PDO {
    try {
        return new PDO(
            "mysql:host=" . $host . ";dbname=" . $name . ";charset=utf8mb4",
            $user, $pass,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
        );
    } catch (PDOException $e) {
        return null;
    }
}

function writeBackup(PDO $db): string {
    $tables = $db->query("SHOW TABLES")->fetchAll(PDO::FETCH_NUM);
    $sql  = "-- Pre-migration backup\n-- Generated: " . date('Y-m-d H:i:s') . "\n\nSET FOREIGN_KEY_CHECKS = 0;\n\n";
    foreach ($tables as [$table]) {
        $sql .= "DROP TABLE IF EXISTS `$table`;\n";
        $rowCreate = $db->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM);
        $sql .= $rowCreate[1] . ";\n\n";
        $stmtRows = $db->query("SELECT * FROM `$table`");
        while ($row = $stmtRows->fetch()) {
            $fields = $values = [];
            foreach ($row as $f => $v) { $fields[] = "`$f`"; $values[] = ($v === null) ? 'NULL' : $db->quote($v); }
            $sql .= "INSERT INTO `$table` (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $values) . ");\n";
        }
        $sql .= "\n";
    }
    $sql .= "SET FOREIGN_KEY_CHECKS = 1;\n";

    $dir = __DIR__ . '/backups';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $file = $dir . '/backup-pre-migrate-' . date('Y-m-d_H-i-s') . '.sql';
    file_put_contents($file, $sql);
    return basename($file);
}

$backupFile = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $db = getSyncDB($dbHost, $dbName, $dbUser, $dbPass);
    if (!$db) {
        $error = 'Could not connect to database. Please check api/user_config.php.';
    } else {
        try {
            if (!empty($_POST['backup'])) {
                $backupFile = writeBackup($db);
            }
            $mig = new Migrations($db, __DIR__ . '/migrations');
            $results = $mig->runPending();
            $okCount = count(array_filter($results, fn($r) => $r['ok']));
            $failCount = count($results) - $okCount;
            $success = "$okCount migration(s) applied successfully.";
            if ($failCount > 0) {
                $success .= " $failCount failed — see below.";
            }
        } catch (Throwable $e) {
            $error = 'Migration failed: ' . $e->getMessage();
        }
    }
}

$db = getSyncDB($dbHost, $dbName, $dbUser, $dbPass);
$pendingMigrations = [];
$appliedMigrations = [];
$dbOk = $db !== null;
if ($db) {
    try {
        $mig = new Migrations($db, __DIR__ . '/migrations');
        $pendingMigrations = $mig->getPending();
        $appliedMigrations = $mig->getApplied();
    } catch (Throwable $e) {
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Migration Sync — Simple Project Manager</title>
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: #f1f5f9; min-height: 100vh; display: flex; flex-direction: column; align-items: center; }
.header { width: 100%; background: #32cd32; color: #fff; padding: 16px 20px; text-align: center; }
.header h1 { font-size: 20px; font-weight: 700; }
.header p { font-size: 13px; opacity: 0.85; margin-top: 2px; }
.container { width: 100%; max-width: 560px; padding: 24px 16px; }
.card { background: #fff; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,.1); padding: 28px 24px; }
.card h2 { font-size: 17px; margin-bottom: 4px; color: #1e293b; }
.card .subtitle { font-size: 13px; color: #64748b; margin-bottom: 20px; }
.btn { display: inline-flex; align-items: center; justify-content: center; padding: 9px 20px; border: none; border-radius: 4px; font-size: 14px; font-weight: 500; cursor: pointer; transition: all .15s; }
.btn-primary { background: #32cd32; color: #fff; }
.btn-primary:hover { background: #239d23; }
.btn-ghost { background: transparent; color: #64748b; border: 1px solid #e2e8f0; }
.btn-ghost:hover { background: #f1f5f9; color: #1e293b; }
.btn-skip { background: transparent; color: #94a3b8; border: 1px solid #e2e8f0; }
.btn-skip:hover { background: #f1f5f9; color: #64748b; }
.error { background: #fef2f2; color: #991b1b; padding: 10px 14px; border-radius: 4px; font-size: 13px; margin-bottom: 16px; border: 1px solid #fecaca; }
.success-box { background: #f0fdf4; color: #166534; padding: 10px 14px; border-radius: 4px; font-size: 13px; margin-bottom: 16px; border: 1px solid #bbf7d0; }
.info-row { display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #f1f5f9; font-size: 13px; }
.info-row:last-child { border-bottom: none; }
.info-label { color: #64748b; }
.info-value { font-weight: 600; color: #1e293b; }
.migration-list { margin: 12px 0; padding: 0; list-style: none; }
.migration-list li { padding: 6px 10px; margin-bottom: 4px; border-radius: 4px; font-size: 13px; font-family: monospace; }
.migration-list li.pending { background: #fef3c7; color: #92400e; }
.migration-list li.applied { background: #f0fdf4; color: #166534; }
.migration-list li.error { background: #fef2f2; color: #991b1b; }
.footer { display: flex; gap: 10px; margin-top: 20px; justify-content: flex-end; flex-wrap: wrap; }
.spinner { display: inline-block; width: 14px; height: 14px; border: 2px solid #fff; border-top-color: transparent; border-radius: 50%; animation: spin .6s linear infinite; margin-right: 6px; vertical-align: middle; }
@keyframes spin { to { transform: rotate(360deg); } }
.warning-box { background: #fef3c7; border: 1px solid #fbbf24; border-radius: 6px; padding: 12px 16px; margin-bottom: 16px; font-size: 13px; color: #92400e; }
</style>
</head>
<body>
<div class="header">
    <h1>Simple Project Manager</h1>
    <p>Migration Sync Tool</p>
</div>
<div class="container">

<?php if (!$dbOk): ?>
    <div class="card">
        <h2>Cannot Connect to Database</h2>
        <p class="subtitle">Could not connect using the settings in <code>api/user_config.php</code>.</p>
        <div class="error">Please verify that your database settings are correct before running the sync.</div>
        <div class="footer">
            <a href="./" class="btn btn-primary">Open Application</a>
        </div>
    </div>

<?php elseif ($error): ?>
    <div class="card">
        <h2>Migration Sync Error</h2>
        <div class="error"><?php echo htmlspecialchars($error); ?></div>
        <div class="footer">
            <a href="migrate.php" class="btn btn-primary">Try Again</a>
            <a href="./" class="btn btn-ghost">Open Application</a>
        </div>
    </div>

<?php elseif (!empty($results)): ?>
    <div class="card">
        <h2>Sync Complete</h2>
        <p class="subtitle"><?php echo htmlspecialchars($success); ?></p>
        <?php if (!empty($results)): ?>
        <ul class="migration-list">
            <?php foreach ($results as $r): ?>
            <li class="<?php echo $r['ok'] ? 'applied' : 'error'; ?>">
                <?php echo htmlspecialchars($r['file']); ?>
                <?php if (!$r['ok']): ?> &mdash; <?php echo htmlspecialchars($r['error'] ?? 'Unknown error'); ?><?php endif; ?>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>
        <?php if ($backupFile): ?>
        <div style="font-size:13px;color:#64748b;margin-top:8px">Backup saved: <code><?php echo htmlspecialchars($backupFile); ?></code></div>
        <?php endif; ?>
        <div class="footer">
            <a href="migrate.php" class="btn btn-ghost">Check Again</a>
            <a href="./" class="btn btn-primary">Open Application</a>
        </div>
    </div>

<?php else: ?>
    <div class="card">
        <h2>Current Status</h2>
        <p class="subtitle">Apply pending database migrations without touching application files.</p>

        <div class="warning-box">This tool only runs database migrations recorded in <code>migrations/</code>. It does not download code from GitHub or change any files.</div>

        <div class="info-row">
            <span class="info-label">Current version</span>
            <span class="info-value"><code><?php echo htmlspecialchars(APP_VERSION); ?></code></span>
        </div>
        <div class="info-row">
            <span class="info-label">Database</span>
            <span class="info-value" style="color:#16a34a">Connected</span>
        </div>
        <div class="info-row">
            <span class="info-label">Applied migrations</span>
            <span class="info-value"><?php echo count($appliedMigrations); ?></span>
        </div>

        <?php if (count($pendingMigrations) > 0): ?>
        <div style="margin-top:16px">
            <strong style="font-size:13px;color:#1e293b">Pending migrations (<?php echo count($pendingMigrations); ?>):</strong>
            <ul class="migration-list">
                <?php foreach ($pendingMigrations as $m): ?>
                <li class="pending"><?php echo htmlspecialchars($m); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php else: ?>
        <div class="success-box">No pending migrations. Your database is already up to date.</div>
        <?php endif; ?>

        <?php if (count($pendingMigrations) > 0): ?>
        <div class="footer">
            <form method="post" style="display:inline">
                <input type="hidden" name="backup" value="0">
                <button type="submit" class="btn btn-skip" onclick="this.innerHTML='<span class=\'spinner\'></span> Syncing...'">Skip Backup &amp; Sync</button>
            </form>
            <form method="post" style="display:inline">
                <input type="hidden" name="backup" value="1">
                <button type="submit" class="btn btn-primary" onclick="this.innerHTML='<span class=\'spinner\'></span> Backing up...'">Backup &amp; Sync</button>
            </form>
        </div>
        <?php else: ?>
        <div class="footer">
            <a href="./" class="btn btn-primary">Open Application</a>
        </div>
        <?php endif; ?>
    </div>

<?php endif; ?>

</div>
</body>
</html>