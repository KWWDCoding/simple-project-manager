<?php
require_once __DIR__ . '/config.php';
requireSuperAdmin();

$db = getDB();
$method = $_SERVER['REQUEST_METHOD'];

switch ($method) {
    case 'GET':
        $tables = $db->query("SHOW TABLES")->fetchAll(PDO::FETCH_NUM);

        $sql = "-- Database Backup generated via PHP (PDO)\n";
        $sql .= "-- Generated: " . date('Y-m-d H:i:s') . "\n\n";
        $sql .= "SET FOREIGN_KEY_CHECKS = 0;\n\n";

        foreach ($tables as [$table]) {
            $sql .= "DROP TABLE IF EXISTS `$table`;\n";

            $stmtCreate = $db->query("SHOW CREATE TABLE `$table`");
            $rowCreate = $stmtCreate->fetch(PDO::FETCH_NUM);
            $sql .= $rowCreate[1] . ";\n\n";

            $stmtRows = $db->query("SELECT * FROM `$table`");
            while ($row = $stmtRows->fetch()) {
                $fields = [];
                $values = [];
                foreach ($row as $field => $value) {
                    $fields[] = "`$field`";
                    $values[] = ($value === null) ? "NULL" : $db->quote($value);
                }
                $sql .= "INSERT INTO `$table` (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $values) . ");\n";
            }
            $sql .= "\n";
        }

        $sql .= "SET FOREIGN_KEY_CHECKS = 1;\n";

        header('Content-Type: application/sql; charset=utf-8');
        header('Content-Disposition: attachment; filename="publication-calendar-backup-' . date('Y-m-d_H-i-s') . '.sql"');
        echo $sql;
        exit;

    case 'POST':
        $payload = file_get_contents('php://input');
        if (empty($payload)) {
            error('No SQL data received');
        }

        $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4";
        $importDb = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::MYSQL_ATTR_MULTI_STATEMENTS => true,
        ]);

        $importDb->exec($payload);

        respond(['message' => 'Import complete']);
        break;

    default:
        error('Method not allowed', 405);
}
