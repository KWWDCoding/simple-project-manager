<?php
/**
 * Database migration manager.
 * Tracks applied migrations in a _migrations table.
 * Migration files are .sql files in the migrations/ directory.
 */
class Migrations {

    private PDO $db;
    private string $dir;

    public function __construct(PDO $db, string $dir) {
        $this->db = $db;
        $this->dir = rtrim($dir, '/');
        $this->ensureTable();
    }

    private function ensureTable(): void {
        $this->db->exec("CREATE TABLE IF NOT EXISTS `_migrations` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `filename` VARCHAR(255) NOT NULL,
            `applied_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `idx_filename` (`filename`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    }

    public function getApplied(): array {
        $stmt = $this->db->query("SELECT `filename` FROM `_migrations` ORDER BY `id`");
        return $stmt->fetchAll(PDO::FETCH_COLUMN);
    }

    public function getPending(): array {
        $applied = $this->getApplied();
        $files = glob($this->dir . '/*.sql');
        $pending = [];
        foreach ($files as $file) {
            $name = basename($file);
            if (!in_array($name, $applied)) {
                $pending[] = $name;
            }
        }
        sort($pending);
        return $pending;
    }

    public function run(string $filename): void {
        $path = $this->dir . '/' . $filename;
        if (!file_exists($path)) {
            throw new RuntimeException("Migration file not found: $filename");
        }
        $sql = file_get_contents($path);
        if (trim($sql) === '') {
            throw new RuntimeException("Migration file is empty: $filename");
        }

        $this->db->exec($sql);
        $this->db->prepare("INSERT INTO `_migrations` (`filename`) VALUES (?)")->execute([$filename]);
    }

    public function runPending(): array {
        $pending = $this->getPending();
        $results = [];
        foreach ($pending as $filename) {
            try {
                $this->run($filename);
                $results[] = ['file' => $filename, 'ok' => true];
            } catch (Throwable $e) {
                $results[] = ['file' => $filename, 'ok' => false, 'error' => $e->getMessage()];
            }
        }
        return $results;
    }

    public function getStatus(): array {
        $applied = $this->getApplied();
        $pending = $this->getPending();
        return [
            'applied' => $applied,
            'pending'  => $pending,
            'total'    => count($applied) + count($pending),
        ];
    }
}
