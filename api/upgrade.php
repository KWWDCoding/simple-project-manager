<?php
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/version.php';
require_once __DIR__ . '/migrations.php';
require_once __DIR__ . '/system_message.php';
requireSuperAdmin();

$repo    = 'KWWDCoding/simple-project-manager';
$db      = getDB();
$rootDir = dirname(__DIR__);

switch ($_SERVER['REQUEST_METHOD']) {

    // ── GET: Return current state ──────────────────────────────────
    case 'GET':
        $action = $_GET['action'] ?? '';

        if ($action === 'status') {
            $mig     = new Migrations($db, $rootDir . '/migrations');
            $pending = $mig->getPending();
            $applied = $mig->getApplied();

            respond([
                'current_version'        => APP_VERSION,
                'pending_migrations'     => $pending,
                'applied_migrations'     => $applied,
                'zip_support'            => class_exists('ZipArchive'),
                'write_access'           => is_writable($rootDir),
                'backup_dir_writable'    => is_writable($rootDir) || @mkdir($rootDir . '/backups', 0755, true),
            ]);
            break;
        }

        // Default: check for latest release from GitHub
        $ch = curl_init("https://api.github.com/repos/{$repo}/releases/latest");
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 10,
            CURLOPT_HTTPHEADER     => [
                'Accept: application/vnd.github.v3+json',
                'User-Agent: Simple-Project-Manager/' . APP_VERSION,
            ],
        ]);
        $response  = curl_exec($ch);
        $httpCode  = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($response === false || $httpCode !== 200) {
            respond([
                'has_update'    => false,
                'current_version' => APP_VERSION,
                'latest_version'  => null,
                'release_url'     => null,
                'release_notes'   => null,
                'error'           => 'Unable to check for updates',
            ]);
            break;
        }

        $release    = json_decode($response, true);
        $latestTag  = ltrim($release['tag_name'] ?? '', 'v.');
        $hasUpdate  = version_compare($latestTag, APP_VERSION, '>');
        $mig        = new Migrations($db, $rootDir . '/migrations');

        respond([
            'has_update'         => $hasUpdate,
            'current_version'    => APP_VERSION,
            'latest_version'     => $latestTag ?: null,
            'release_url'        => $release['html_url'] ?? null,
            'release_notes'      => $release['body'] ?? null,
            'pending_migrations' => $mig->getPending(),
        ]);
        break;

    // ── POST: Perform upgrade actions ──────────────────────────────
    case 'POST':
        $data   = getJSON();
        $action = $data['action'] ?? '';

        // ── Backup database (server-side) ──────────────────────────
        if ($action === 'backup') {
            $tables = $db->query("SHOW TABLES")->fetchAll(PDO::FETCH_NUM);

            $sql  = "-- Database Backup generated via PHP\n";
            $sql .= "-- Generated: " . date('Y-m-d H:i:s') . "\n\n";
            $sql .= "SET FOREIGN_KEY_CHECKS = 0;\n\n";

            foreach ($tables as [$table]) {
                $sql .= "DROP TABLE IF EXISTS `$table`;\n";
                $stmtCreate = $db->query("SHOW CREATE TABLE `$table`");
                $rowCreate  = $stmtCreate->fetch(PDO::FETCH_NUM);
                $sql .= $rowCreate[1] . ";\n\n";

                $stmtRows = $db->query("SELECT * FROM `$table`");
                while ($row = $stmtRows->fetch()) {
                    $fields = [];
                    $values = [];
                    foreach ($row as $field => $value) {
                        $fields[] = "`$field`";
                        $values[] = ($value === null) ? 'NULL' : $db->quote($value);
                    }
                    $sql .= "INSERT INTO `$table` (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $values) . ");\n";
                }
                $sql .= "\n";
            }
            $sql .= "SET FOREIGN_KEY_CHECKS = 1;\n";

            $backupDir = $rootDir . '/backups';
            if (!is_dir($backupDir)) {
                @mkdir($backupDir, 0755, true);
            }
            $backupFile = $backupDir . '/backup-' . date('Y-m-d_H-i-s') . '.sql';
            file_put_contents($backupFile, $sql);

            respond([
                'message' => 'Database backup created',
                'file'    => basename($backupFile),
                'size'    => strlen($sql),
            ]);
            break;
        }

        // ── Run pending migrations ─────────────────────────────────
        if ($action === 'migrate') {
            $mig    = new Migrations($db, $rootDir . '/migrations');
            $before = $mig->getPending();
            $results = $mig->runPending();

            respond([
                'message'  => count($results) . ' migration(s) applied',
                'pending'  => $before,
                'results'  => $results,
            ]);
            break;
        }

        // ── Full upgrade: download, extract, copy, migrate ─────────
        if ($action === 'upgrade') {
            $results = [
                'backup'    => null,
                'download'  => null,
                'migrate'   => null,
                'copy'      => null,
            ];
            $startVersion = APP_VERSION;

            // 1. Check prereqs
            if (!class_exists('ZipArchive')) {
                error('PHP ZipArchive extension is not installed. Please install it or upgrade manually.');
            }
            if (!is_writable($rootDir)) {
                error('Project directory is not writable. Check file permissions.');
            }

            // 2. Check GitHub for latest release
            $ch = curl_init("https://api.github.com/repos/{$repo}/releases/latest");
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_HTTPHEADER     => [
                    'Accept: application/vnd.github.v3+json',
                    'User-Agent: Simple-Project-Manager/' . APP_VERSION,
                ],
            ]);
            $response = curl_exec($ch);
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if ($response === false || $httpCode !== 200) {
                error('Unable to check for updates from GitHub.');
            }
            $release   = json_decode($response, true);
            $latestTag = ltrim($release['tag_name'] ?? '', 'v.');
            $zipUrl    = $release['zipball_url'] ?? null;

            if (!$zipUrl || !$latestTag) {
                error('No release found on GitHub.');
            }
            if (version_compare($latestTag, APP_VERSION, '<=')) {
                error('Already running the latest version (' . APP_VERSION . ').');
            }

            // 3. Auto-backup database
            try {
                $tables = $db->query("SHOW TABLES")->fetchAll(PDO::FETCH_NUM);
                $sql  = "-- Database Backup generated before upgrade to v{$latestTag}\n";
                $sql .= "-- Generated: " . date('Y-m-d H:i:s') . "\n\n";
                $sql .= "SET FOREIGN_KEY_CHECKS = 0;\n\n";
                foreach ($tables as [$table]) {
                    $sql .= "DROP TABLE IF EXISTS `$table`;\n";
                    $rowCreate = $db->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM);
                    $sql .= $rowCreate[1] . ";\n\n";
                    $stmtRows = $db->query("SELECT * FROM `$table`");
                    while ($row = $stmtRows->fetch()) {
                        $fields = [];
                        $values = [];
                        foreach ($row as $field => $value) {
                            $fields[] = "`$field`";
                            $values[] = ($value === null) ? 'NULL' : $db->quote($value);
                        }
                        $sql .= "INSERT INTO `$table` (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $values) . ");\n";
                    }
                    $sql .= "\n";
                }
                $sql .= "SET FOREIGN_KEY_CHECKS = 1;\n";

                $backupDir = $rootDir . '/backups';
                if (!is_dir($backupDir)) @mkdir($backupDir, 0755, true);
                $backupFile = $backupDir . '/backup-pre-upgrade-' . date('Y-m-d_H-i-s') . '.sql';
                file_put_contents($backupFile, $sql);
                $results['backup'] = ['ok' => true, 'file' => basename($backupFile)];
            } catch (Throwable $e) {
                $results['backup'] = ['ok' => false, 'error' => $e->getMessage()];
                respond($results);
                break;
            }

            // 4. Download zip from GitHub
            $tmpDir = sys_get_temp_dir() . '/spm-upgrade-' . bin2hex(random_bytes(8));
            $zipFile = $tmpDir . '.zip';
            try {
                if (!@mkdir($tmpDir)) {
                    throw new RuntimeException('Could not create temp directory');
                }
                $ch = curl_init($zipUrl);
                curl_setopt_array($ch, [
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT        => 60,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_USERAGENT      => 'Simple-Project-Manager/' . APP_VERSION,
                ]);
                $zipData = curl_exec($ch);
                $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);

                if ($zipData === false || $httpCode !== 200) {
                    throw new RuntimeException("Download failed (HTTP $httpCode)");
                }
                file_put_contents($zipFile, $zipData);
                $results['download'] = ['ok' => true, 'bytes' => strlen($zipData)];
            } catch (Throwable $e) {
                // Cleanup
                @unlink($zipFile);
                @rmdir($tmpDir);
                $results['download'] = ['ok' => false, 'error' => $e->getMessage()];
                respond($results);
                break;
            }

            // 5. Extract zip
            $extractDir = $tmpDir . '/extracted';
            try {
                @mkdir($extractDir);
                $zip = new ZipArchive();
                if ($zip->open($zipFile) !== true) {
                    throw new RuntimeException('Could not open zip file');
                }
                $zip->extractTo($extractDir);
                $zip->close();

                // GitHub zips have one top-level directory (e.g. "owner-repo-hash/")
                $dirs = array_filter(
                    glob($extractDir . '/*'),
                    'is_dir'
                );
                if (count($dirs) !== 1) {
                    throw new RuntimeException('Unexpected zip structure');
                }
                $releaseDir = $dirs[0];
                $results['download']['ok'] = true;
            } catch (Throwable $e) {
                // Cleanup
                @unlink($zipFile);
                @rrmdir($extractDir);
                @rrmdir($tmpDir);
                $results['download'] = ['ok' => false, 'error' => 'Extract failed: ' . $e->getMessage()];
                respond($results);
                break;
            }

            // 6. Copy files (skip user config, .git, backups, etc.)
            $skipFiles = [
                'api/user_config.php',
                '.gitignore',
                '.git',
                'backups',
                '.DS_Store',
                'Thumbs.db',
            ];
            try {
                $copied = 0;
                $skipped = 0;
                copyDirRecursive($releaseDir, $rootDir, $skipFiles, $copied, $skipped);
                $results['copy'] = ['ok' => true, 'copied' => $copied, 'skipped' => $skipped];
            } catch (Throwable $e) {
                $results['copy'] = ['ok' => false, 'error' => $e->getMessage()];
                respond($results);
                break;
            }

            // 7. Run pending migrations
            $mig      = new Migrations($db, $rootDir . '/migrations');
            $migBefore = $mig->getPending();
            $migResults = $mig->runPending();

            $migFailed = array_values(array_filter($migResults, fn($r) => empty($r['ok'])));
            $results['migrate'] = [
                'ok'      => empty($migFailed),
                'pending' => $migBefore,
                'results' => $migResults,
            ];

            // 8. Record upgrade in upgrade_log
            try {
                $stmt = $db->prepare("INSERT INTO upgrade_log (version_from, version_to, backup_path, migrations_run, notes)
                                     VALUES (?, ?, ?, ?, ?)");
                $stmt->execute([
                    $startVersion,
                    $latestTag,
                    $results['backup']['file'] ?? null,
                    count($migResults),
                    json_encode(['copied' => $copied ?? 0, 'skipped' => $skipped ?? 0]),
                ]);
            } catch (Throwable $e) {
                // upgrade_log table may not exist yet (migration 001)
            }

            // 9. Clear stale update notification messages
            try {
                $systemId = getSystemUserId($db);
                $db->prepare("DELETE FROM messages WHERE from_user_id = ? AND subject LIKE ?")
                    ->execute([$systemId, 'Update available:%']);
            } catch (Throwable $e) {}

            // 10. Cleanup temp files
            @unlink($zipFile);
            @rrmdir($releaseDir);
            @rrmdir($extractDir);
            @rrmdir($tmpDir);

            if (!empty($migFailed)) {
                $errors = implode('; ', array_map(
                    fn($r) => $r['file'] . ': ' . ($r['error'] ?? 'unknown error'),
                    $migFailed
                ));
                error('Upgrade completed but database migrations failed: ' . $errors);
            }

            respond([
                'message'         => 'Upgrade complete! Updated from v' . $startVersion . ' to v' . $latestTag,
                'start_version'   => $startVersion,
                'end_version'     => $latestTag,
                'details'         => $results,
            ]);
            break;
        }

        error('Unknown action: ' . htmlspecialchars($action));
        break;

    default:
        error('Method not allowed', 405);
}

// ── Helper: recursively copy directory ────────────────────────────
function copyDirRecursive(string $src, string $dest, array $skip, int &$copied, int &$skipped): void {
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($items as $item) {
        $relPath = substr($item->getPathname(), strlen($src) + 1);
        $relPath = str_replace('\\', '/', $relPath);

        $shouldSkip = false;
        foreach ($skip as $s) {
            if ($relPath === $s || str_starts_with($relPath, $s . '/') || str_starts_with($relPath, $s . '\\')) {
                $shouldSkip = true;
                break;
            }
        }

        $destPath = $dest . '/' . $relPath;
        if ($shouldSkip) {
            $skipped++;
            continue;
        }
        if ($item->isDir()) {
            if (!is_dir($destPath)) {
                @mkdir($destPath, 0755, true);
            }
        } else {
            $destDir = dirname($destPath);
            if (!is_dir($destDir)) {
                @mkdir($destDir, 0755, true);
            }
            @copy($item->getPathname(), $destPath);
            $copied++;
        }
    }
}

// ── Helper: recursively remove directory ──────────────────────────
function rrmdir(string $dir): void {
    if (!is_dir($dir)) return;
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
}
