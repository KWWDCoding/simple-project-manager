<?php
session_start();

$phpOk = version_compare(PHP_VERSION, '7.4.0', '>=');
$pdoExt = extension_loaded('pdo_mysql');

// --- Handle self-delete ---
if (isset($_GET['action']) && $_GET['action'] === 'delete') {
    $deleted = @unlink(__FILE__);
    if ($deleted) {
        echo '<!DOCTYPE html><html><head><title>Deleted</title></head><body style="font-family:sans-serif;text-align:center;padding:60px;"><h2>install.php has been deleted.</h2><p><a href="./">Go to Application</a></p></body></html>';
        exit;
    } else {
        $deleteError = true;
    }
}

$step = 1;
$error = '';
$success = '';
$existingInstall = false;
$smtpWasConfigured = false;

// --- GET-request detection: check for existing install ---
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $configFile = __DIR__ . '/api/user_config.php';
    if (file_exists($configFile)) {
        @include $configFile;
        $host = $DB_HOST ?? '';
        $name = $DB_NAME ?? '';
        $user = $DB_USER ?? '';
        $pass = $DB_PASS ?? '';
        if ($host && $name && $user) {
            try {
                $dsn = "mysql:host=$host;port=3306;charset=utf8mb4";
                $pdo = new PDO($dsn, $user, $pass, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                ]);
                $pdo->exec("USE `" . str_replace('`', '', $name) . "`");
                $hasData = false;
                try {
                    $hasData = (int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'super_admin'")->fetchColumn() > 0;
                } catch (PDOException $e) {}
                if ($hasData) {
                    $existingInstall = true;
                    $_SESSION['install'] = [
                        'host' => $host,
                        'port' => '3306',
                        'name' => $name,
                        'user' => $user,
                        'pass' => $pass,
                    ];
                }
            } catch (PDOException $e) {}
        }
    }
}

// --- Handle form submissions (step from hidden field) ---
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Clean install action
    if (isset($_POST['action']) && $_POST['action'] === 'clean_install') {
        $s = $_SESSION['install'] ?? null;
        if ($s) {
            try {
                $dsn = "mysql:host={$s['host']};port={$s['port']};charset=utf8mb4";
                $pdo = new PDO($dsn, $s['user'], $s['pass'], [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                ]);
                $pdo->exec("USE `" . str_replace('`', '', $s['name']) . "`");
                $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
                $tables = ['users', 'companies', 'user_companies', 'statuses', 'project_types', 'projects', 'project_parts', 'type_statuses', 'activity_log', 'messages', 'terminology', 'user_preferences', 'sponsors', 'sponsor_contacts', 'sponsor_contact_emails', 'sponsor_notes', 'entity_types', 'entity_type_fees', 'sponsor_fees', 'track_kinds', 'track_kind_fields', 'entity_type_track_kinds', 'sponsor_kind_records', 'catalogs', 'catalog_options', 'catalog_option_sponsor_types'];
                foreach ($tables as $table) {
                    $pdo->exec("DROP TABLE IF EXISTS `$table`");
                }
                $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");
                @unlink(__DIR__ . '/api/user_config.php');
            } catch (PDOException $e) {}
        }
        header('Location: install.php');
        exit;
    }

    $currentStep = (int)($_POST['current_step'] ?? 1);
    $action = $_POST['action'] ?? '';

    // Step 1: Database configuration
    if ($currentStep === 1 && $action === 'db_config') {
        $host = trim($_POST['db_host'] ?? '');
        $port = trim($_POST['db_port'] ?? '3306');
        $name = trim($_POST['db_name'] ?? '');
        $user = trim($_POST['db_user'] ?? '');
        $pass = $_POST['db_pass'] ?? '';

        if ($host === '' || $name === '' || $user === '') {
            $error = 'Host, database name, and username are required.';
        } else {
            try {
                $dsn = "mysql:host=$host;port=$port;charset=utf8mb4";
                $testPdo = new PDO($dsn, $user, $pass, [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                ]);
                $testPdo->exec("USE `" . str_replace('`', '', $name) . "`");
                $_SESSION['install'] = [
                    'host' => $host,
                    'port' => $port,
                    'name' => $name,
                    'user' => $user,
                    'pass' => $pass,
                ];

                // Smart detection: check DB state and auto-skip
                $hasTables = false;
                $hasData = false;
                $hasAdmin = false;
                try {
                    $testPdo->query("SELECT 1 FROM statuses LIMIT 1");
                    $hasTables = true;
                    $hasData = (int)$testPdo->query("SELECT COUNT(*) FROM statuses")->fetchColumn() > 0;
                } catch (PDOException $e) {}
                try {
                    $hasAdmin = (int)$testPdo->query("SELECT COUNT(*) FROM users WHERE role = 'super_admin'")->fetchColumn() > 0;
                } catch (PDOException $e) {}

                if ($hasAdmin) {
                    $existingInstall = true;
                } elseif ($hasData) {
                    $step = 4;
                } elseif ($hasTables) {
                    $step = 3;
                } else {
                    $step = 2;
                }
            } catch (PDOException $e) {
                $error = 'Could not connect to database. Please verify your credentials and ensure the database "' . htmlspecialchars($name) . '" exists. Contact your hosting provider for help creating a database.';
            }
        }
    }

    // Step 2: Create tables
    if ($currentStep === 2 && $action === 'create_tables' && isset($_SESSION['install'])) {
        $step = 2;
        $db = getInstallDB();
        if ($db) {
            $tablesCreated = createAllTables($db);
            if ($tablesCreated === true) {
                $step = 3;
            } else {
                $error = $tablesCreated;
            }
        }
    }

    // Step 3: Seed data
    if ($currentStep === 3 && $action === 'seed_data' && isset($_SESSION['install'])) {
        $step = 3;
        $db = getInstallDB();
        if ($db) {
            seedDefaultData($db);
            $step = 4;
        }
    }

    // Step 4: SMTP configuration (optional — skip allowed)
    if ($currentStep === 4 && $action === 'smtp_config' && isset($_SESSION['install'])) {
        $step = 4;
        $skip = isset($_POST['skip_smtp']);
        if ($skip) {
            $_SESSION['install']['smtp'] = null;
        } else {
            $smtpHost = trim($_POST['smtp_host'] ?? '');
            $smtpPort = trim($_POST['smtp_port'] ?? '587');
            $smtpEncrypt = $_POST['smtp_encrypt'] ?? 'tls';
            $smtpUser = trim($_POST['smtp_user'] ?? '');
            $smtpPass = $_POST['smtp_pass'] ?? '';
            $mailFrom = trim($_POST['mail_from'] ?? '');
            $mailFromName = trim($_POST['mail_from_name'] ?? '');

            if ($smtpHost === '' || $smtpUser === '' || $smtpPass === '') {
                $error = 'SMTP host, username, and password are required. Use "Skip" to configure later.';
            } else {
                $_SESSION['install']['smtp'] = [
                    'host'    => $smtpHost,
                    'port'    => $smtpPort,
                    'encrypt' => $smtpEncrypt,
                    'user'    => $smtpUser,
                    'pass'    => $smtpPass,
                    'from'    => $mailFrom,
                    'from_name' => $mailFromName,
                ];
            }
        }

        if (!$error) {
            $step = 5;
        }
    }

    // Step 5: Create super admin
    if ($currentStep === 5 && $action === 'create_admin' && isset($_SESSION['install'])) {
        $step = 5;
        $email = trim($_POST['admin_email'] ?? '');
        $name = trim($_POST['admin_name'] ?? '');
        $pw = $_POST['admin_password'] ?? '';
        $pw2 = $_POST['admin_password2'] ?? '';

        if ($email === '' || $name === '') {
            $error = 'Email and display name are required.';
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
        } elseif (strlen($pw) < 4) {
            $error = 'Password must be at least 4 characters.';
        } elseif ($pw !== $pw2) {
            $error = 'Passwords do not match.';
        } else {
            $db = getInstallDB();
            if ($db) {
                $stmt = $db->prepare("SELECT COUNT(*) FROM users WHERE email = ?");
                $stmt->execute([$email]);
                if ($stmt->fetchColumn() > 0) {
                    $error = 'A user with that email already exists.';
                } else {
                    $hash = password_hash($pw, PASSWORD_DEFAULT);
                    $stmt = $db->prepare("INSERT INTO users (username, email, display_name, role, password_hash, created_at) VALUES (?, ?, ?, 'super_admin', ?, NOW())");
                    $stmt->execute([$email, $email, $name, $hash]);
                    $db->exec("INSERT IGNORE INTO users (username, email, display_name, role, password_hash) VALUES ('system', 'system@simpleprojectmanager.local', 'System', 'system', '')");
                    $step = 6;
                }
            }
        }
    }

    // Step 6: Write config & finalize
    if ($currentStep === 6 && $action === 'finalize' && isset($_SESSION['install'])) {
        $s = $_SESSION['install'];
        $configFile = __DIR__ . '/api/user_config.php';
        if (file_exists($configFile) && empty($s['smtp'])) {
            $SMTP_HOST = $SMTP_PORT = $SMTP_USER = $SMTP_PASS = $SMTP_ENCRYPT = $MAIL_FROM = $MAIL_FROM_NAME = '';
            include $configFile;
            $s['smtp'] = [
                'host'      => $SMTP_HOST      ?? '',
                'port'      => $SMTP_PORT      ?? '',
                'user'      => $SMTP_USER      ?? '',
                'pass'      => $SMTP_PASS      ?? '',
                'encrypt'   => $SMTP_ENCRYPT   ?? '',
                'from'      => $MAIL_FROM      ?? '',
                'from_name' => $MAIL_FROM_NAME ?? '',
            ];
        }
        writeUserConfig($s);
        writeHtaccess();
        $success = 'Installation complete!';
        $step = 6;
        // Destroy session — wizard is done
        $_SESSION = [];
        if (ini_get("session.use_cookies")) {
            $params = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000,
                $params["path"], $params["domain"],
                $params["secure"], $params["httponly"]
            );
        }
        session_destroy();
    }
}

// --- Helper: get DB connection from session ---
function getInstallDB(): ?PDO {
    $s = $_SESSION['install'] ?? null;
    if (!$s) return null;
    try {
        $dsn = "mysql:host={$s['host']};port={$s['port']};dbname={$s['name']};charset=utf8mb4";
        return new PDO($dsn, $s['user'], $s['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
    } catch (PDOException $e) {
        $error = 'Database connection lost: ' . $e->getMessage();
        return null;
    }
}

// --- Create all tables ---
function createAllTables(PDO $db): string|bool {
    $tables = [
        "CREATE TABLE IF NOT EXISTS `users` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `username` VARCHAR(255) NOT NULL DEFAULT '',
            `email` VARCHAR(255) NOT NULL,
            `display_name` VARCHAR(255) NOT NULL DEFAULT '',
            `role` ENUM('super_admin','admin','editor','viewer','system') NOT NULL DEFAULT 'editor',
            `password_hash` VARCHAR(255) DEFAULT NULL,
            `setup_token` VARCHAR(64) DEFAULT NULL,
            `setup_expires` DATETIME DEFAULT NULL,
            `reset_token` VARCHAR(64) DEFAULT NULL,
            `reset_expires` DATETIME DEFAULT NULL,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY `idx_users_email` (`email`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `companies` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(255) NOT NULL,
            `slug` VARCHAR(255) NOT NULL,
            `color` VARCHAR(7) DEFAULT '#6b7280',
            `sort_order` INT DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `user_companies` (
            `user_id` INT NOT NULL,
            `company_id` INT NOT NULL,
            PRIMARY KEY (`user_id`, `company_id`),
            KEY `idx_uc_company` (`company_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `statuses` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(100) NOT NULL,
            `slug` VARCHAR(100) NOT NULL,
            `color` VARCHAR(7) DEFAULT NULL,
            `sort_order` INT DEFAULT 0,
            `is_active` TINYINT(1) DEFAULT 1,
            UNIQUE KEY `idx_statuses_slug` (`slug`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `sponsor_statuses` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(100) NOT NULL,
            `slug` VARCHAR(100) NOT NULL,
            `color` VARCHAR(7) DEFAULT NULL,
            `sort_order` INT NOT NULL DEFAULT 0,
            UNIQUE KEY `idx_sponsor_statuses_slug` (`slug`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `project_types` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(100) NOT NULL,
            `slug` VARCHAR(100) NOT NULL,
            `color` VARCHAR(7) DEFAULT NULL,
            `sort_order` INT DEFAULT 0,
            `is_default` TINYINT(1) DEFAULT 0,
            `is_active` TINYINT(1) DEFAULT 1,
            UNIQUE KEY `idx_types_slug` (`slug`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `projects` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `title` VARCHAR(255) NOT NULL,
            `company_id` INT DEFAULT NULL,
            `project_type_id` INT NOT NULL,
            `status_id` INT NOT NULL DEFAULT 1,
            `sponsor_id` INT DEFAULT NULL,
            `planned_publish_date` DATE DEFAULT NULL,
            `notes` TEXT DEFAULT NULL,
            `created_by` INT DEFAULT NULL,
            `assigned_to` INT DEFAULT NULL,
            `sort_position` INT DEFAULT 0,
            `archived_at` DATETIME DEFAULT NULL,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY `idx_projects_company` (`company_id`),
            KEY `idx_projects_type` (`project_type_id`),
            KEY `idx_projects_status` (`status_id`),
            KEY `idx_projects_sponsor` (`sponsor_id`),
            KEY `idx_projects_archived` (`archived_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `project_parts` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `project_id` INT NOT NULL,
            `title` VARCHAR(255) NOT NULL,
            `planned_publish_date` DATE DEFAULT NULL,
            `sort_order` INT DEFAULT 0,
            KEY `idx_parts_project` (`project_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `type_statuses` (
            `type_id` INT NOT NULL,
            `status_id` INT NOT NULL,
            `sort_order` INT DEFAULT 0,
            PRIMARY KEY (`type_id`, `status_id`),
            KEY `idx_ts_status` (`status_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `activity_log` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `user_id` INT DEFAULT NULL,
            `company_id` INT DEFAULT NULL,
            `entity_type` VARCHAR(50) NOT NULL,
            `entity_id` INT NOT NULL,
            `entity_name` VARCHAR(255) DEFAULT '',
            `action` VARCHAR(50) NOT NULL,
            `changes` TEXT DEFAULT NULL,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            KEY `idx_al_user` (`user_id`),
            KEY `idx_al_entity` (`entity_type`, `entity_id`),
            KEY `idx_al_created` (`created_at`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `messages` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `from_user_id` INT NOT NULL,
            `to_user_id` INT NOT NULL,
            `subject` VARCHAR(255) NOT NULL,
            `body` TEXT NOT NULL,
            `is_read` TINYINT(1) DEFAULT 0,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            KEY `idx_msg_to` (`to_user_id`),
            KEY `idx_msg_from` (`from_user_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `terminology` (
            `term_key` VARCHAR(100) NOT NULL,
            `term_value` VARCHAR(255) NOT NULL DEFAULT '',
            PRIMARY KEY (`term_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `user_preferences` (
            `user_id` INT NOT NULL,
            `pref_key` VARCHAR(100) NOT NULL,
            `pref_value` VARCHAR(255) DEFAULT '',
            PRIMARY KEY (`user_id`, `pref_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `entity_types` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(100) NOT NULL,
            `name_plural` VARCHAR(100) NOT NULL,
            `slug` VARCHAR(100) NOT NULL,
            `category` ENUM('fee','general') NOT NULL DEFAULT 'general',
            `tracks` ENUM('orders','articles','both') NOT NULL DEFAULT 'articles',
            `sort_order` INT NOT NULL DEFAULT 0,
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            UNIQUE KEY `idx_et_slug` (`slug`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `entity_type_fees` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `entity_type_id` INT NOT NULL,
            `name` VARCHAR(100) NOT NULL,
            `default_value` VARCHAR(50) DEFAULT NULL,
            `sort_order` INT NOT NULL DEFAULT 0,
            KEY `idx_etf_type` (`entity_type_id`),
            CONSTRAINT `fk_etf_type` FOREIGN KEY (`entity_type_id`) REFERENCES `entity_types` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `sponsor_fees` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `sponsor_id` INT NOT NULL,
            `fee_type_id` INT NOT NULL,
            `value` VARCHAR(50) DEFAULT NULL,
            UNIQUE KEY `uq_sf_pair` (`sponsor_id`, `fee_type_id`),
            CONSTRAINT `fk_sf_sponsor` FOREIGN KEY (`sponsor_id`) REFERENCES `sponsors` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_sf_fee_type` FOREIGN KEY (`fee_type_id`) REFERENCES `entity_type_fees` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `sponsors` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `name` VARCHAR(255) DEFAULT NULL,
            `type` TINYINT NOT NULL DEFAULT 0,
            `entity_type_id` INT DEFAULT NULL,
            `blacklisted` TINYINT(1) NOT NULL DEFAULT 0,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY `idx_sponsors_type` (`type`),
            KEY `idx_sponsors_entity_type` (`entity_type_id`),
            CONSTRAINT `fk_sponsors_entity_type` FOREIGN KEY (`entity_type_id`) REFERENCES `entity_types` (`id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `sponsor_contacts` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `sponsor_id` INT NOT NULL,
            `contact_name` VARCHAR(255) NOT NULL,
            `status` ENUM('Pending','Active','Inactive','No Reply','Blacklist') NOT NULL DEFAULT 'Pending',
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY `idx_sc_sponsor` (`sponsor_id`),
            CONSTRAINT `fk_sc_sponsor` FOREIGN KEY (`sponsor_id`) REFERENCES `sponsors` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `sponsor_contact_emails` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `contact_id` INT NOT NULL,
            `email_address` VARCHAR(255) NOT NULL,
            KEY `idx_sce_contact` (`contact_id`),
            CONSTRAINT `fk_sce_contact` FOREIGN KEY (`contact_id`) REFERENCES `sponsor_contacts` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `sponsor_notes` (
            `id` INT AUTO_INCREMENT PRIMARY KEY,
            `sponsor_id` INT NOT NULL,
            `note_date` DATE DEFAULT NULL,
            `note_content` TEXT DEFAULT NULL,
            KEY `idx_sn_sponsor` (`sponsor_id`),
            CONSTRAINT `fk_sn_sponsor` FOREIGN KEY (`sponsor_id`) REFERENCES `sponsors` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `track_kinds` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `slug` VARCHAR(100) NOT NULL,
            `name_singular` VARCHAR(100) NOT NULL,
            `name_plural` VARCHAR(100) NOT NULL,
            `link_to_project` TINYINT(1) NOT NULL DEFAULT 0,
            `sort_order` INT NOT NULL DEFAULT 0,
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            UNIQUE KEY `idx_tk_slug` (`slug`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `track_kind_fields` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `track_kind_id` INT NOT NULL,
            `field_key` VARCHAR(100) NOT NULL,
            `label` VARCHAR(100) NOT NULL,
            `field_type` ENUM('date','text','textarea','url','number','select','catalog') NOT NULL DEFAULT 'text',
            `options` TEXT DEFAULT NULL,
            `catalog_id` INT DEFAULT NULL,
            `sync_from` VARCHAR(40) DEFAULT NULL,
            `sort_order` INT NOT NULL DEFAULT 0,
            UNIQUE KEY `idx_tkf_kind_key` (`track_kind_id`,`field_key`),
            KEY `idx_tkf_catalog` (`catalog_id`),
            CONSTRAINT `fk_tkf_kind` FOREIGN KEY (`track_kind_id`) REFERENCES `track_kinds` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `entity_type_track_kinds` (
            `entity_type_id` INT NOT NULL,
            `track_kind_id` INT NOT NULL,
            `sort_order` INT NOT NULL DEFAULT 0,
            PRIMARY KEY (`entity_type_id`, `track_kind_id`),
            KEY `idx_ettk_kind` (`track_kind_id`),
            CONSTRAINT `fk_ettk_entity_type` FOREIGN KEY (`entity_type_id`) REFERENCES `entity_types` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_ettk_kind` FOREIGN KEY (`track_kind_id`) REFERENCES `track_kinds` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `sponsor_kind_records` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `sponsor_id` INT NOT NULL,
            `track_kind_id` INT NOT NULL,
            `project_id` INT DEFAULT NULL,
            `data` LONGTEXT NOT NULL,
            `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
            `updated_at` DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_skr_sponsor_kind` (`sponsor_id`,`track_kind_id`),
            KEY `idx_skr_project` (`project_id`),
            CONSTRAINT `fk_skr_sponsor` FOREIGN KEY (`sponsor_id`) REFERENCES `sponsors` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_skr_kind` FOREIGN KEY (`track_kind_id`) REFERENCES `track_kinds` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_skr_project` FOREIGN KEY (`project_id`) REFERENCES `projects` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `catalogs` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `name` VARCHAR(100) NOT NULL,
            `slug` VARCHAR(100) NOT NULL,
            `sort_order` INT NOT NULL DEFAULT 0,
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            UNIQUE KEY `idx_cat_slug` (`slug`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `catalog_options` (
            `id` INT NOT NULL AUTO_INCREMENT,
            `catalog_id` INT NOT NULL,
            `name` VARCHAR(100) NOT NULL,
            `slug` VARCHAR(100) NOT NULL,
            `sort_order` INT NOT NULL DEFAULT 0,
            `is_active` TINYINT(1) NOT NULL DEFAULT 1,
            KEY `idx_co_catalog` (`catalog_id`),
            CONSTRAINT `fk_co_catalog` FOREIGN KEY (`catalog_id`) REFERENCES `catalogs` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",

        "CREATE TABLE IF NOT EXISTS `catalog_option_sponsor_types` (
            `catalog_option_id` INT NOT NULL,
            `sponsor_type` INT NOT NULL,
            PRIMARY KEY (`catalog_option_id`, `sponsor_type`),
            KEY `idx_cost_sponsor_type` (`sponsor_type`),
            CONSTRAINT `fk_cost_option` FOREIGN KEY (`catalog_option_id`) REFERENCES `catalog_options` (`id`) ON DELETE CASCADE,
            CONSTRAINT `fk_cost_sponsor_type` FOREIGN KEY (`sponsor_type`) REFERENCES `entity_types` (`id`) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];

    foreach ($tables as $sql) {
        preg_match('/`(\w+)`/', $sql, $m);
        $tableName = $m[1];
        try {
            $stmt = $db->query("SELECT COUNT(*) FROM `$tableName`");
            $count = $stmt->fetchColumn();
            if ($count > 0) {
                return "Table \"$tableName\" already exists with $count rows. If this is a fresh install, please drop existing tables first. If you already have data, you don't need to reinstall.";
            }
        } catch (PDOException $e) {
            // Table doesn't exist — that's fine, we'll create it
        }
    }

    foreach ($tables as $sql) {
        $db->exec($sql);
    }
    return true;
}

// --- Seed default data ---
function seedDefaultData(PDO $db): void {
    $statuses = [
        ['Idea',       'idea',       1, '#fef3c7'],
        ['Draft',      'draft',      2, '#dbeafe'],
        ['In Review',  'in_review',  3, '#e0e7ff'],
        ['Approved',   'approved',   4, '#dcfce7'],
        ['Published',  'published',  5, '#cffafe'],
        ['Archived',   'archived',   6, '#e2e8f0'],
    ];
    $stmt = $db->prepare("INSERT INTO statuses (name, slug, sort_order, color, is_active) VALUES (?, ?, ?, ?, 1)");
    foreach ($statuses as [$name, $slug, $order, $color]) {
        $stmt->execute([$name, $slug, $order, $color]);
    }

    $sponsorStatuses = [
        ['Pending',   'pending',   '#fef3c7', 1],
        ['Active',    'active',    '#dcfce7', 2],
        ['Inactive',  'inactive',  '#e2e8f0', 3],
        ['No Reply',  'no-reply',  '#dbeafe', 4],
        ['Blacklist', 'blacklist', '#fee2e2', 5],
    ];
    $stmt = $db->prepare("INSERT INTO sponsor_statuses (name, slug, color, sort_order) VALUES (?, ?, ?, ?)");
    foreach ($sponsorStatuses as [$name, $slug, $color, $order]) {
        $stmt->execute([$name, $slug, $color, $order]);
    }

    $stmt = $db->prepare("INSERT INTO project_types (name, slug, sort_order, is_default, is_active) VALUES (?, ?, 1, 1, 1)");
    $stmt->execute(['Article', 'article']);
    $typeId = $db->lastInsertId();

    $stmt = $db->prepare("INSERT INTO type_statuses (type_id, status_id, sort_order) VALUES (?, ?, ?)");
    foreach ($statuses as $i => [$name, $slug, $order]) {
        $stmt->execute([$typeId, $order, $i]);
    }

    $stmt = $db->prepare("INSERT INTO companies (name, slug, color, sort_order) VALUES (?, ?, ?, 1)");
    $stmt->execute(['ACME Inc.', 'acme-inc', '#32cd32']);

    $stmt = $db->prepare("INSERT INTO catalogs (name, slug, sort_order, is_active) VALUES (?, ?, 1, 1)");
    $stmt->execute(['Order Types', 'order-types']);
    $orderTypeCatalogId = (int)$db->lastInsertId();

    $stmt = $db->prepare("INSERT INTO catalog_options (catalog_id, name, slug, sort_order, is_active) VALUES (?, ?, ?, ?, 1)");
    foreach ([['Article', 'article', 1], ['Link', 'link', 2], ['Other', 'other', 3]] as [$name, $slug, $order]) {
        $stmt->execute([$orderTypeCatalogId, $name, $slug, $order]);
    }

    $trackKinds = [
        ['order',   'Order',   'Orders',   1],
        ['article', 'Article', 'Articles', 1],
    ];
    $stmt = $db->prepare("INSERT INTO track_kinds (slug, name_singular, name_plural, link_to_project, sort_order, is_active) VALUES (?, ?, ?, ?, ?, 1)");
    foreach ($trackKinds as $i => [$slug, $nameSingular, $namePlural, $linkToProject]) {
        $stmt->execute([$slug, $nameSingular, $namePlural, $linkToProject, $i + 1]);
    }

    $kindFields = [
        ['order',   'date',        'Order Date',      'date',     null, null,                       1],
        ['order',   'reference',   'Reference',       'text',     null, 'project_title',            2],
        ['order',   'order_type',  'Type',            'catalog',  null, null,                       3],
        ['order',   'destination', 'Destination URL', 'url',      null, null,                       4],
        ['order',   'article_url', 'Article URL',     'url',      null, null,                       5],
        ['order',   'content',     'Details',         'textarea', null, 'project_notes',            6],
        ['article', 'received',    'Received',        'date',     null, null,                       1],
        ['article', 'live_date',   'Live Date',       'date',     null, 'project_publish_date',     2],
        ['article', 'title',       'Title',           'text',     null, 'project_title',            3],
        ['article', 'url',         'URL',             'url',      null, null,                       4],
    ];
    $stmt = $db->prepare("SELECT id FROM track_kinds WHERE slug = ?");
    $kindIds = [];
    foreach ($trackKinds as [, $slug]) {
        $stmt->execute([$slug]);
        $kindIds[$slug] = (int)$stmt->fetchColumn();
    }
    $stmt = $db->prepare("SELECT id FROM catalogs WHERE slug = 'order-types'");
    $stmt->execute();
    $orderTypesCatalogId = $stmt->fetchColumn();
    $stmt = $db->prepare("INSERT INTO track_kind_fields (track_kind_id, field_key, label, field_type, catalog_id, sync_from, sort_order) VALUES (?, ?, ?, ?, ?, ?, ?)");
    foreach ($kindFields as [$kindSlug, $fieldKey, $label, $fieldType, $catalogId, $syncFrom, $sortOrder]) {
        $stmt->execute([
            $kindIds[$kindSlug],
            $fieldKey,
            $label,
            $fieldType,
            $fieldType === 'catalog' ? $orderTypesCatalogId : $catalogId,
            $syncFrom,
            $sortOrder,
        ]);
    }

    $entityTypes = [
        ['Sponsor',     'Sponsors',     'sponsor',     'fee',     'orders',    1],
        ['Contributor', 'Contributors', 'contributor', 'general', 'articles',  2],
    ];
    $stmt = $db->prepare("INSERT INTO entity_types (name, name_plural, slug, category, tracks, sort_order, is_active) VALUES (?, ?, ?, ?, ?, ?, 1)");
    foreach ($entityTypes as [$name, $namePlural, $slug, $category, $tracks, $order]) {
        $stmt->execute([$name, $namePlural, $slug, $category, $tracks, $order]);
    }

    $stmt = $db->prepare("SELECT id FROM entity_types WHERE slug = 'sponsor'");
    $stmt->execute();
    $sponsorEntityTypeId = $stmt->fetchColumn();

    $stmt = $db->prepare("INSERT INTO entity_type_fees (entity_type_id, name, sort_order) VALUES (?, ?, ?)");
    foreach ([['Article Price', 1], ['Link Price', 2]] as [$name, $order]) {
        $stmt->execute([$sponsorEntityTypeId, $name, $order]);
    }

    $stmt = $db->prepare("SELECT id FROM track_kinds WHERE slug = 'order'");
    $stmt->execute();
    $orderKindId = $stmt->fetchColumn();
    $stmt = $db->prepare("SELECT id FROM track_kinds WHERE slug = 'article'");
    $stmt->execute();
    $articleKindId = $stmt->fetchColumn();

    $stmt = $db->prepare("SELECT id FROM entity_types WHERE slug = 'sponsor'");
    $stmt->execute();
    $sponsorEntityTypeId = (int)$stmt->fetchColumn();
    $stmt = $db->prepare("SELECT id FROM entity_types WHERE slug = 'contributor'");
    $stmt->execute();
    $contributorEntityTypeId = (int)$stmt->fetchColumn();

    $stmt = $db->prepare("INSERT INTO entity_type_track_kinds (entity_type_id, track_kind_id, sort_order) VALUES (?, ?, ?)");
    $stmt->execute([$sponsorEntityTypeId, $orderKindId, 1]);
    $stmt->execute([$contributorEntityTypeId, $articleKindId, 1]);

    $stmt = $db->prepare("INSERT INTO catalog_option_sponsor_types (catalog_option_id, sponsor_type)
                          SELECT id, ? FROM catalog_options WHERE catalog_id = ?");
    $stmt->execute([$sponsorEntityTypeId, $orderTypesCatalogId]);
}

// --- Write all user settings to user_config.php ---
function writeUserConfig(array $s): void {
    $file = __DIR__ . '/api/user_config.php';
    $smtp = $s['smtp'] ?? [];
    $content = "<?php\n";
    $vars = [
        'DB_HOST'        => $s['host']           ?? '',
        'DB_NAME'        => $s['name']           ?? '',
        'DB_USER'        => $s['user']           ?? '',
        'DB_PASS'        => $s['pass']           ?? '',
        'SMTP_HOST'      => $smtp['host']        ?? '',
        'SMTP_PORT'      => $smtp['port']        ?? '587',
        'SMTP_USER'      => $smtp['user']        ?? '',
        'SMTP_PASS'      => $smtp['pass']        ?? '',
        'SMTP_ENCRYPT'   => $smtp['encrypt']     ?? 'tls',
        'MAIL_FROM'      => $smtp['from']        ?? '',
        'MAIL_FROM_NAME' => $smtp['from_name']   ?? '',
    ];
    foreach ($vars as $var => $val) {
        $content .= "\$$var = " . var_export((string)$val, true) . ";\n";
    }
    $tmp = $file . '.tmp';
    if (file_put_contents($tmp, $content) !== false) {
        rename($tmp, $file);
    }
}

// --- Write .htaccess for URL routing ---
function writeHtaccess(): void {
    $file = __DIR__ . '/.htaccess';
    $marker = '# Simple Project Manager routing';

    if (file_exists($file)) {
        $existing = file_get_contents($file);
        if (strpos($existing, $marker) !== false) {
            return;
        }
        $content = $existing . "\n" . $marker . "\n";
    } else {
        $content = $marker . "\n";
    }

    $rules = <<<'HTACCESS'
<IfModule mod_rewrite.c>
    RewriteEngine On
    RewriteRule ^api/(.+)$ api/$1 [L,QSA]
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteCond %{REQUEST_FILENAME} !-d
    RewriteRule ^(.*)$ index.php [L,QSA]
</IfModule>

HTACCESS;

    $content .= $rules;
    file_put_contents($file, $content);
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Install — Simple Project Manager</title>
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
.form-group { margin-bottom: 14px; }
.form-group label { display: block; font-size: 12px; font-weight: 600; color: #64748b; margin-bottom: 4px; text-transform: uppercase; letter-spacing: .5px; }
.form-group input, .form-group select { width: 100%; padding: 8px 12px; border: 1px solid #e2e8f0; border-radius: 4px; font-size: 14px; }
.form-group input:focus, .form-group select:focus { outline: none; border-color: #32cd32; box-shadow: 0 0 0 3px rgba(50,205,50,.15); }
.form-row { display: flex; gap: 12px; }
.form-row .form-group { flex: 1; }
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
.checklist li::before { content: '✅ '; }
.footer { display: flex; gap: 10px; margin-top: 20px; justify-content: flex-end; }
.delete-warning { background: #fef3c7; color: #92400e; padding: 12px 14px; border-radius: 4px; font-size: 13px; margin-top: 12px; border: 1px solid #fde68a; }
.spinner { display: inline-block; width: 14px; height: 14px; border: 2px solid #fff; border-top-color: transparent; border-radius: 50%; animation: spin .6s linear infinite; margin-right: 6px; vertical-align: middle; }
@keyframes spin { to { transform: rotate(360deg); } }
#confirm-overlay { position:fixed;inset:0;background:rgba(0,0,0,.5);z-index:2000;display:flex;align-items:center;justify-content:center; }
#confirm-overlay .confirm-modal { background:#fff;border-radius:8px;box-shadow:0 8px 30px rgba(0,0,0,.25);width:420px;max-width:90%; }
#confirm-overlay .confirm-header { display:flex;align-items:center;justify-content:space-between;padding:16px 20px;border-bottom:1px solid #e2e8f0; }
#confirm-overlay .confirm-header h3 { font-size:16px;font-weight:600;color:#1e293b; }
#confirm-overlay .confirm-close { background:none;border:none;font-size:24px;cursor:pointer;color:#94a3b8;line-height:1;padding:0 4px; }
#confirm-overlay .confirm-close:hover { color:#1e293b; }
#confirm-overlay .confirm-body { padding:20px; }
#confirm-overlay .confirm-body p { font-size:14px;color:#475569;line-height:1.5; }
#confirm-overlay .confirm-footer { display:flex;justify-content:flex-end;gap:8px;padding:12px 20px;border-top:1px solid #e2e8f0; }
</style>
</head>
<body>
<div class="header">
    <h1>Simple Project Manager</h1>
    <p>Installation Wizard</p>
</div>
<div class="container">

<?php if (isset($deleteError)): ?>
    <div class="card">
        <h2>Could Not Delete</h2>
        <p style="color:#64748b;margin:8px 0 16px;">The installer could not delete itself due to file permissions. Please delete <code>install.php</code> manually for security.</p>
        <a href="./" class="btn btn-primary">Open Application</a>
    </div>

<?php elseif ($existingInstall): ?>
    <div class="card">
        <h2>Existing Installation Detected</h2>
        <p class="subtitle">Your database contains data from a previous installation.</p>
        <div style="background:#fef3c7;border:1px solid #fbbf24;border-radius:6px;padding:12px 16px;margin-bottom:20px;font-size:13px;color:#92400e;">
            <strong>Warning:</strong> A clean install will permanently delete all existing data including users, projects, and settings. This cannot be undone.
        </div>
        <div class="footer" style="justify-content:center;flex-wrap:wrap;gap:12px;">
            <form method="post" style="display:inline;">
                <input type="hidden" name="action" value="clean_install">
                <button type="submit" id="clean-install-btn" class="btn btn-danger">Clean Install</button>
            </form>
            <a href="./" class="btn btn-primary">Go to Login</a>
        </div>
    </div>

<?php elseif ($step === 6 && $success): ?>
    <div class="steps">
        <div class="step-dot done"></div><div class="step-line done"></div>
        <div class="step-dot done"></div><div class="step-line done"></div>
        <div class="step-dot done"></div><div class="step-line done"></div>
        <div class="step-dot done"></div><div class="step-line done"></div>
        <div class="step-dot done"></div><div class="step-line done"></div>
        <div class="step-dot done"></div>
    </div>
    <div class="card">
        <h2>Installation Complete</h2>
        <p class="subtitle">Simple Project Manager is ready to use.</p>
        <ul class="checklist">
            <li>Database configured</li>
            <li>Tables created</li>
            <li>Default data seeded</li>
            <?php if ($smtpWasConfigured): ?>
            <li>SMTP configured</li>
            <?php endif; ?>
            <li>Admin user created</li>
        </ul>
        <div class="footer" style="justify-content:center;flex-wrap:wrap;gap:12px;">
            <a href="./" class="btn btn-primary">Log In</a>
            <a href="?action=delete" class="btn btn-danger" onclick="return confirm('Delete install.php? You can reinstall later by re-uploading the file.');">Delete Install Script</a>
        </div>
        <?php if (isset($_GET['action']) && $_GET['action'] === 'delete' && file_exists(__DIR__ . '/install.php')): ?>
            <div class="delete-warning">Could not auto-delete install.php due to file permissions. Please delete it manually for security.</div>
        <?php endif; ?>
    </div>

<?php else: ?>
    <div class="steps">
        <?php for ($i = 1; $i <= 6; $i++): ?>
            <div class="step-dot <?php echo $i < $step ? 'done' : ($i === $step ? 'active' : ''); ?>"></div>
            <?php if ($i < 6): ?>
                <div class="step-line <?php echo $i < $step ? 'done' : ''; ?>"></div>
            <?php endif; ?>
        <?php endfor; ?>
    </div>

    <div class="card">

    <?php if ($error): ?>
        <div class="error"><?php echo htmlspecialchars($error); ?></div>
    <?php endif; ?>

    <!-- STEP 1: Database Configuration -->
    <?php if ($step === 1): ?>
        <h2>Database Configuration</h2>
        <p class="subtitle">Enter your database connection details. Create the database first via your hosting control panel.</p>
        <?php if (!$phpOk || !$pdoExt): ?>
            <div class="error">
                <?php if (!$phpOk): ?>PHP <?php echo PHP_VERSION; ?> detected — version 7.4+ required.<?php endif; ?>
                <?php if (!$pdoExt): ?> PDO MySQL extension is not enabled.<?php endif; ?>
            </div>
        <?php endif; ?>
        <form method="post">
            <input type="hidden" name="action" value="db_config">
            <input type="hidden" name="current_step" value="1">
            <div class="form-row">
                <div class="form-group">
                    <label for="db_host">Database Host</label>
                    <input type="text" id="db_host" name="db_host" value="<?php echo htmlspecialchars($_POST['db_host'] ?? 'localhost'); ?>" required>
                </div>
                <div class="form-group" style="max-width:120px;">
                    <label for="db_port">Port</label>
                    <input type="text" id="db_port" name="db_port" value="<?php echo htmlspecialchars($_POST['db_port'] ?? '3306'); ?>" required>
                </div>
            </div>
            <div class="form-group">
                <label for="db_name">Database Name</label>
                <input type="text" id="db_name" name="db_name" value="<?php echo htmlspecialchars($_POST['db_name'] ?? ''); ?>" required placeholder="e.g. publication_calendar">
            </div>
            <div class="form-group">
                <label for="db_user">Database Username</label>
                <input type="text" id="db_user" name="db_user" value="<?php echo htmlspecialchars($_POST['db_user'] ?? ''); ?>" required>
            </div>
            <div class="form-group">
                <label for="db_pass">Database Password</label>
                <input type="password" id="db_pass" name="db_pass" value="">
            </div>
            <div class="footer">
                <button type="submit" class="btn btn-primary">Test Connection &amp; Continue</button>
            </div>
        </form>

    <!-- STEP 2: Create Tables -->
    <?php elseif ($step === 2): ?>
        <h2>Create Database Tables</h2>
        <p class="subtitle">This will create 17 tables in the database.</p>
        <form method="post">
            <input type="hidden" name="action" value="create_tables">
            <input type="hidden" name="current_step" value="2">
            <p style="font-size:13px;color:#64748b;margin-bottom:16px;">Database: <strong><?php echo htmlspecialchars($_SESSION['install']['name'] ?? ''); ?></strong> on <?php echo htmlspecialchars($_SESSION['install']['host'] ?? ''); ?>:<?php echo htmlspecialchars($_SESSION['install']['port'] ?? '3306'); ?></p>
            <div class="footer">
                <button type="submit" class="btn btn-primary">Create Tables</button>
            </div>
        </form>

    <!-- STEP 3: Seed Data -->
    <?php elseif ($step === 3): ?>
        <h2>Seed Default Data</h2>
        <p class="subtitle">Create default statuses, a project type, and a sample company.</p>
        <form method="post">
            <input type="hidden" name="action" value="seed_data">
            <input type="hidden" name="current_step" value="3">
            <div style="font-size:13px;color:#1e293b;margin-bottom:16px;line-height:1.6;">
                <p style="margin-bottom:6px;">This will create:</p>
                <ul style="margin-left:18px;color:#64748b;">
                    <li>6 statuses: Idea, Draft, In Review, Approved, Published, Archived</li>
                    <li>1 project type: Article (default)</li>
                    <li>1 sample company: ACME Inc.</li>
                </ul>
            </div>
            <div class="footer">
                <button type="submit" class="btn btn-primary">Seed Data</button>
            </div>
        </form>

    <!-- STEP 4: SMTP Configuration -->
    <?php elseif ($step === 4): ?>
        <h2>Email Configuration (SMTP)</h2>
        <p class="subtitle">Required for password reset emails. You can configure this later from the admin panel.</p>
        <form method="post" id="smtp-form">
            <input type="hidden" name="action" value="smtp_config">
            <input type="hidden" name="current_step" value="4">
            <div id="smtp-error" class="error" style="display:none"></div>
            <div class="form-group">
                <label for="smtp_host">SMTP Host</label>
                <input type="text" id="smtp_host" name="smtp_host" value="<?php echo htmlspecialchars($_POST['smtp_host'] ?? ''); ?>" placeholder="e.g. smtp.gmail.com, smtp.office365.com">
            </div>
            <div class="form-row">
                <div class="form-group">
                    <label for="smtp_port">Port</label>
                    <input type="text" id="smtp_port" name="smtp_port" value="<?php echo htmlspecialchars($_POST['smtp_port'] ?? '587'); ?>">
                </div>
                <div class="form-group">
                    <label for="smtp_encrypt">Encryption</label>
                    <select id="smtp_encrypt" name="smtp_encrypt">
                        <option value="tls" <?php echo ($_POST['smtp_encrypt'] ?? 'tls') === 'tls' ? 'selected' : ''; ?>>TLS</option>
                        <option value="ssl" <?php echo ($_POST['smtp_encrypt'] ?? '') === 'ssl' ? 'selected' : ''; ?>>SSL</option>
                        <option value="" <?php echo ($_POST['smtp_encrypt'] ?? '') === '' ? 'selected' : ''; ?>>None</option>
                    </select>
                </div>
            </div>
            <div class="form-group">
                <label for="smtp_user">SMTP Username</label>
                <input type="text" id="smtp_user" name="smtp_user" value="<?php echo htmlspecialchars($_POST['smtp_user'] ?? ''); ?>" placeholder="Usually your email address">
            </div>
            <div class="form-group">
                <label for="smtp_pass">SMTP Password</label>
                <input type="password" id="smtp_pass" name="smtp_pass" value="">
            </div>
            <div class="form-group">
                <label for="mail_from">From Email Address</label>
                <input type="email" id="mail_from" name="mail_from" value="<?php echo htmlspecialchars($_POST['mail_from'] ?? ''); ?>" placeholder="e.g. noreply@yourdomain.com">
            </div>
            <div class="form-group">
                <label for="mail_from_name">From Name (optional)</label>
                <input type="text" id="mail_from_name" name="mail_from_name" value="<?php echo htmlspecialchars($_POST['mail_from_name'] ?? ''); ?>" placeholder="e.g. Simple Project Manager">
            </div>
            <div class="footer">
                <button type="submit" name="skip_smtp" value="1" class="btn btn-skip">Skip for Now</button>
                <button type="submit" id="smtp-save-btn" class="btn btn-primary">Save &amp; Continue</button>
            </div>
        </form>

    <!-- STEP 5: Create Super Admin -->
    <?php elseif ($step === 5): ?>
        <h2>Create Super Admin</h2>
        <p class="subtitle">This user will have full access to the application.</p>
        <form method="post">
            <input type="hidden" name="action" value="create_admin">
            <input type="hidden" name="current_step" value="5">
            <div class="form-group">
                <label for="admin_email">Email Address</label>
                <input type="email" id="admin_email" name="admin_email" value="<?php echo htmlspecialchars($_POST['admin_email'] ?? ''); ?>" required>
            </div>
            <div class="form-group">
                <label for="admin_name">Display Name</label>
                <input type="text" id="admin_name" name="admin_name" value="<?php echo htmlspecialchars($_POST['admin_name'] ?? ''); ?>" required>
            </div>
            <div class="form-group">
                <label for="admin_password">Password</label>
                <input type="password" id="admin_password" name="admin_password" required minlength="4">
            </div>
            <div class="form-group">
                <label for="admin_password2">Confirm Password</label>
                <input type="password" id="admin_password2" name="admin_password2" required minlength="4">
            </div>
            <div class="footer">
                <button type="submit" class="btn btn-primary">Create Account</button>
            </div>
        </form>

    <!-- STEP 6: Finalize -->
    <?php elseif ($step === 6): ?>
        <h2>Finalize Installation</h2>
        <p class="subtitle">Write configuration and complete setup.</p>
        <form method="post">
            <input type="hidden" name="action" value="finalize">
            <input type="hidden" name="current_step" value="6">
            <p style="font-size:13px;color:#64748b;margin-bottom:16px;">This will write your settings to <code>api/user_config.php</code> and mark the installation as complete.</p>
            <div class="footer">
                <button type="submit" class="btn btn-primary">Complete Installation</button>
            </div>
        </form>
    <?php endif; ?>

    </div>
<?php endif; ?>

</div>
<div id="confirm-overlay" style="display:none">
    <div class="confirm-modal">
        <div class="confirm-header">
            <h3 id="confirm-title">Confirm</h3>
            <button class="confirm-close" id="confirm-close-btn">&times;</button>
        </div>
        <div class="confirm-body">
            <p id="confirm-msg"></p>
        </div>
        <div class="confirm-footer">
            <button id="confirm-cancel" class="btn btn-ghost">Cancel</button>
            <button id="confirm-ok" class="btn btn-danger">Confirm</button>
        </div>
    </div>
</div>
<script>
function confirmMessage(title, message) {
    return new Promise(function(resolve) {
        var overlay = document.getElementById('confirm-overlay');
        document.getElementById('confirm-title').textContent = title;
        document.getElementById('confirm-msg').textContent = message;
        overlay.style.display = '';
        function cleanup(val) {
            overlay.style.display = 'none';
            document.getElementById('confirm-ok').removeEventListener('click', onOk);
            document.getElementById('confirm-cancel').removeEventListener('click', onCancel);
            document.getElementById('confirm-close-btn').removeEventListener('click', onCancel);
            overlay.removeEventListener('click', onBg);
            resolve(val);
        }
        function onOk() { cleanup(true); }
        function onCancel() { cleanup(null); }
        function onBg(e) { if (e.target === overlay) onCancel(); }
        document.getElementById('confirm-ok').addEventListener('click', onOk);
        document.getElementById('confirm-cancel').addEventListener('click', onCancel);
        document.getElementById('confirm-close-btn').addEventListener('click', onCancel);
        overlay.addEventListener('click', onBg);
        document.getElementById('confirm-ok').focus();
    });
}
var cleanBtn = document.getElementById('clean-install-btn');
if (cleanBtn) {
    cleanBtn.addEventListener('click', function(e) {
        e.preventDefault();
        var form = cleanBtn.closest('form');
        confirmMessage('Clean Install', 'This will permanently delete ALL existing data. Are you sure?').then(function(yes) {
            if (yes) form.submit();
        });
    });
}
var smtpForm = document.getElementById('smtp-form');
if (smtpForm) {
    document.getElementById('smtp-save-btn').addEventListener('click', function(e) {
        var host = document.getElementById('smtp_host').value.trim();
        var user = document.getElementById('smtp_user').value.trim();
        var pass = document.getElementById('smtp_pass').value;
        var err = [];
        if (!host) err.push('SMTP Host');
        if (!user) err.push('SMTP Username');
        if (!pass) err.push('SMTP Password');
        if (err.length) {
            e.preventDefault();
            var el = document.getElementById('smtp-error');
            el.textContent = 'Required fields: ' + err.join(', ');
            el.style.display = 'block';
            return false;
        }
    });
}
document.querySelectorAll('form').forEach(function(form) {
    form.addEventListener('submit', function(e) {
        var clicked = e.submitter;
        if (clicked && !clicked.classList.contains('btn-skip')) {
            clicked.innerHTML = '<span class="spinner"></span> Please wait...';
        }
    });
});
</script>
</body>
</html>
