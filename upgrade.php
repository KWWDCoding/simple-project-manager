<?php
/**
 * Standalone upgrade script for Simple Project Manager.
 * Upload this file alongside your existing install and visit it in the browser.
 * It will back up your database, run any pending migrations, and report results.
 *
 * Safe to run multiple times — only applies pending migrations.
 * Will NOT overwrite user_config.php or .htaccess.
 */
session_start();

require_once __DIR__ . '/api/version.php';
require_once __DIR__ . '/api/config.php';
require_once __DIR__ . '/api/migrations.php';

$step     = 1;
$error    = '';
$success  = '';
$results  = [];
$previous = APP_VERSION;

// ── Load DB ───────────────────────────────────────────────────────
function getUpgradeDB(): ?PDO {
    try {
        return new PDO(
            "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4",
            DB_USER, DB_PASS,
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]
        );
    } catch (PDOException $e) {
        return null;
    }
}

// ── Handle actions ────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $db = getUpgradeDB();

    if (!$db) {
        $error = 'Could not connect to database. Please check api/user_config.php.';
    } elseif ($action === 'backup') {
        try {
            $tables = $db->query("SHOW TABLES")->fetchAll(PDO::FETCH_NUM);
            $sql  = "-- Pre-upgrade backup\n-- Generated: " . date('Y-m-d H:i:s') . "\n\nSET FOREIGN_KEY_CHECKS = 0;\n\n";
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
            $file = $dir . '/backup-pre-upgrade-' . date('Y-m-d_H-i-s') . '.sql';
            file_put_contents($file, $sql);
            $_SESSION['upgrade_backup'] = basename($file);
            $step = 2;
        } catch (Throwable $e) {
            $error = 'Backup failed: ' . $e->getMessage();
        }

    } elseif ($action === 'migrate') {
        try {
            $mig = new Migrations($db, __DIR__ . '/migrations');
            $pendingBefore = $mig->getPending();
            $results = $mig->runPending();
            $success = count($results) . ' migration(s) applied successfully.';
            $step = 3;
        } catch (Throwable $e) {
            $error = 'Migration failed: ' . $e->getMessage();
        }

    } elseif ($action === 'skip_backup') {
        $step = 2;
    }
}

// ── Get current state ─────────────────────────────────────────────
$db = getUpgradeDB();
$pendingMigrations = [];
$appliedMigrations = [];
$dbOk = $db !== null;
if ($db) {
    try {
        $mig = new Migrations($db, __DIR__ . '/migrations');
        $pendingMigrations = $mig->getPending();
        $appliedMigrations = $mig->getApplied();
    } catch (Throwable $e) {
        // Migration table might not exist yet
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Upgrade — Simple Project Manager</title>
<style>
*, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
body { font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif; background: #f1f5f9; min-height: 100vh; display: flex; flex-direction: column; align-items: center; }
.header { width: 100%; background: #32cd32; color: #fff; padding: 16px 20px; text-align: center; }
.header h1 { font-size: 20px; font-weight: 700; }
.header p { font-size: 13px; opacity: 0.85; margin-top: 2px; }
.container { width: 100%; max-width: 560px; padding: 24px 16px; }
.steps { display: flex; align-items: center; justify-content: center; gap: 8px; margin-bottom: 24px; }
.step-dot { width: 10px; height: 10px; border-radius: 50%; background: #cbd5e1; }
.step-dot.active { background: #32cd32; box-shadow: 0 0 0 3px rgba(50,205,50,.25); }
.step-dot.done { background: #16a34a; }
.step-line { width: 24px; height: 2px; background: #cbd5e1; }
.step-line.done { background: #16a34a; }
.card { background: #fff; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,.1); padding: 28px 24px; }
.card h2 { font-size: 17px; margin-bottom: 4px; color: #1e293b; }
.card .subtitle { font-size: 13px; color: #64748b; margin-bottom: 20px; }
.btn { display: inline-flex; align-items: center; justify-content: center; padding: 9px 20px; border: none; border-radius: 4px; font-size: 14px; font-weight: 500; cursor: pointer; transition: all .15s; }
.btn-primary { background: #32cd32; color: #fff; }
.btn-primary:hover { background: #239d23; }
.btn-danger { background: #ef4444; color: #fff; }
.btn-danger:hover { background: #dc2626; }
.btn-ghost { background: transparent; color: #64748b; border: 1px solid #e2e8f0; }
.btn-ghost:hover { background: #f1f5f9; color: #1e293b; }
.btn-skip { background: transparent; color: #94a3b8; border: 1px solid #e2e8f0; }
.btn-skip:hover { background: #f1f5f9; color: #64748b; }
.error { background: #fef2f2; color: #991b1b; padding: 10px 14px; border-radius: 4px; font-size: 13px; margin-bottom: 16px; border: 1px solid #fecaca; }
.success-box { background: #f0fdf4; color: #166534; padding: 10px 14px; border-radius: 4px; font-size: 13px; margin-bottom: 16px; border: 1px solid #bbf7d0; }
.checklist { list-style: none; margin: 16px 0; }
.checklist li { padding: 6px 0; font-size: 14px; color: #1e293b; }
.checklist li::before { content: '\2713 '; color: #16a34a; font-weight: 700; }
.footer { display: flex; gap: 10px; margin-top: 20px; justify-content: flex-end; }
.info-row { display: flex; justify-content: space-between; padding: 8px 0; border-bottom: 1px solid #f1f5f9; font-size: 13px; }
.info-row:last-child { border-bottom: none; }
.info-label { color: #64748b; }
.info-value { font-weight: 600; color: #1e293b; }
.migration-list { margin: 12px 0; padding: 0; list-style: none; }
.migration-list li { padding: 6px 10px; margin-bottom: 4px; border-radius: 4px; font-size: 13px; font-family: monospace; }
.migration-list li.pending { background: #fef3c7; color: #92400e; }
.migration-list li.applied { background: #f0fdf4; color: #166534; }
.migration-list li.error { background: #fef2f2; color: #991b1b; }
.spinner { display: inline-block; width: 14px; height: 14px; border: 2px solid #fff; border-top-color: transparent; border-radius: 50%; animation: spin .6s linear infinite; margin-right: 6px; vertical-align: middle; }
@keyframes spin { to { transform: rotate(360deg); } }
.warning-box { background: #fef3c7; border: 1px solid #fbbf24; border-radius: 6px; padding: 12px 16px; margin-bottom: 16px; font-size: 13px; color: #92400e; }
.nocard-box { background: #fff; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,.1); padding: 28px 24px; text-align: center; }
.nocard-box p { font-size: 14px; color: #64748b; margin: 8px 0 16px; }
</style>
</head>
<body>
<div class="header">
    <h1>Simple Project Manager</h1>
    <p>Upgrade Tool</p>
</div>
<div class="container">

<?php if (!$dbOk): ?>
    <!-- Cannot connect to database -->
    <div class="card">
        <h2>Cannot Connect to Database</h2>
        <p class="subtitle">Could not connect using the settings in <code>api/user_config.php</code>.</p>
        <div class="error">Please verify that your database settings are correct before running the upgrade.</div>
        <div class="footer">
            <a href="./" class="btn btn-primary">Open Application</a>
        </div>
    </div>

<?php elseif ($error): ?>
    <!-- Error -->
    <div class="card">
        <h2>Upgrade Error</h2>
        <div class="error"><?php echo htmlspecialchars($error); ?></div>
        <div class="footer">
            <a href="upgrade.php" class="btn btn-primary">Try Again</a>
            <a href="./" class="btn btn-ghost">Open Application</a>
        </div>
    </div>

<?php elseif ($step === 3 && $success): ?>
    <!-- Done -->
    <div class="steps">
        <div class="step-dot done"></div><div class="step-line done"></div>
        <div class="step-dot done"></div><div class="step-line done"></div>
        <div class="step-dot done"></div>
    </div>
    <div class="card">
        <h2>Upgrade Complete</h2>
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
        <?php if (!empty($_SESSION['upgrade_backup'])): ?>
        <div style="font-size:13px;color:#64748b;margin-top:8px">Backup saved: <code><?php echo htmlspecialchars($_SESSION['upgrade_backup']); ?></code></div>
        <?php unset($_SESSION['upgrade_backup']); endif; ?>
        <div class="footer">
            <a href="./" class="btn btn-primary">Open Application</a>
        </div>
    </div>

<?php else: ?>
    <!-- Step 1: Status + Backup -->
    <div class="steps">
        <div class="step-dot <?php echo $step >= 1 ? ($step > 1 ? 'done' : 'active') : ''; ?>"></div>
        <div class="step-line <?php echo $step > 1 ? 'done' : ''; ?>"></div>
        <div class="step-dot <?php echo $step >= 2 ? ($step > 2 ? 'done' : 'active') : ''; ?>"></div>
        <div class="step-line <?php echo $step > 2 ? 'done' : ''; ?>"></div>
        <div class="step-dot <?php echo $step >= 3 ? 'done' : ''; ?>"></div>
    </div>

    <?php if ($step === 1): ?>
    <div class="card">
        <h2>Current Status</h2>
        <p class="subtitle">Review your current installation before upgrading.</p>

        <div class="info-row">
            <span class="info-label">Current version</span>
            <span class="info-value"><code><?php echo htmlspecialchars(APP_VERSION); ?></code></span>
        </div>
        <div class="info-row">
            <span class="info-label">Database</span>
            <span class="info-value" style="color:#16a34a">Connected</span>
        </div>

        <?php if (count($appliedMigrations) > 0): ?>
        <div class="info-row">
            <span class="info-label">Applied migrations</span>
            <span class="info-value"><?php echo count($appliedMigrations); ?></span>
        </div>
        <?php endif; ?>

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
        <div style="margin-top:16px;font-size:13px;color:#64748b">No pending migrations.</div>
        <?php endif; ?>

        <div class="footer" style="flex-wrap:wrap">
            <form method="post" style="display:inline">
                <input type="hidden" name="action" value="skip_backup">
                <button type="submit" class="btn btn-skip">Skip Backup</button>
            </form>
            <form method="post" style="display:inline">
                <input type="hidden" name="action" value="backup">
                <button type="submit" class="btn btn-primary" onclick="this.innerHTML='<span class=\'spinner\'></span> Backing up...'">Backup & Continue</button>
            </form>
        </div>
    </div>

    <?php elseif ($step === 2): ?>
    <div class="card">
        <h2>Run Migrations</h2>
        <p class="subtitle">Apply pending database changes.</p>

        <?php if (!empty($_SESSION['upgrade_backup'])): ?>
        <div class="success-box">Backup saved: <code><?php echo htmlspecialchars($_SESSION['upgrade_backup']); ?></code></div>
        <?php endif; ?>

        <?php if (count($pendingMigrations) > 0): ?>
        <div style="margin-bottom:16px">
            <strong style="font-size:13px">Migrations to run:</strong>
            <ul class="migration-list">
                <?php foreach ($pendingMigrations as $m): ?>
                <li class="pending"><?php echo htmlspecialchars($m); ?></li>
                <?php endforeach; ?>
            </ul>
        </div>
        <?php else: ?>
        <div class="success-box">No pending migrations. Your database is already up to date.</div>
        <?php endif; ?>

        <div class="footer">
            <a href="upgrade.php" class="btn btn-ghost">Start Over</a>
            <?php if (count($pendingMigrations) > 0): ?>
            <form method="post" style="display:inline">
                <input type="hidden" name="action" value="migrate">
                <button type="submit" class="btn btn-primary" onclick="this.innerHTML='<span class=\'spinner\'></span> Running...'">Run Migrations</button>
            </form>
            <?php else: ?>
            <a href="./" class="btn btn-primary">Open Application</a>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>

<?php endif; ?>

</div>
</body>
</html>
<?php
unset($_SESSION['upgrade_backup']);
