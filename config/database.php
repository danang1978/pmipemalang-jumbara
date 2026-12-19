<?php
// ==========================================================================
// JUMBARA PMR 2026 - SMART DUAL ENVIRONMENT DATABASE CONFIGURATION
// Otomatis mengenali Server Hosting (Produksi) vs Komputer Lokal (MAMP/XAMPP)
// Bebas konflik saat update git push & git pull!
// ==========================================================================

// Set Default Timezone PHP ke Waktu Indonesia Barat (WIB, Asia/Jakarta, UTC+7)
date_default_timezone_set('Asia/Jakarta');

// 1. Prioritas Utama: Muat konfigurasi manual khusus jika ada (database.local.php)
if (file_exists(__DIR__ . '/database.local.php')) {
    require_once __DIR__ . '/database.local.php';
}

// 2. Deteksi Otomatis Lingkungan (Server Hosting vs Local MAMP)
if (!defined('DB_NAME')) {
    $httpHost = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? '';
    $dirPath  = __DIR__;

    // Cek apakah sedang berjalan di server hosting jumbara.pmipemalang.or.id atau direktori /www/wwwroot
    $isHosting = (
        strpos($httpHost, 'pmipemalang.or.id') !== false ||
        strpos($dirPath, '/www/wwwroot') !== false ||
        strpos($dirPath, '/var/www') !== false
    );

    if ($isHosting) {
        // --- KONFIGURASI SERVER HOSTING (PRODUKSI) ---
        define('DB_HOST', getenv('DB_HOST') ?: '127.0.0.1');
        define('DB_PORT', getenv('DB_PORT') ?: '3306');
        define('DB_NAME', getenv('DB_NAME') ?: 'sql_jumbara_pmipemalang_or_id');
        define('DB_USER', getenv('DB_USER') ?: 'sql_jumbara_pmipemalang_or_id');
        define('DB_PASS', getenv('DB_PASS') ?: 'e827ebce734fa');
    } else {
        // --- KONFIGURASI LOCAL DEVELOPMENT (MAMP / XAMPP) ---
        $isMamp = file_exists('/Applications/MAMP');
        define('DB_HOST', getenv('DB_HOST') ?: '127.0.0.1');
        define('DB_PORT', getenv('DB_PORT') ?: ($isMamp ? '8889' : '3306'));
        define('DB_NAME', getenv('DB_NAME') ?: 'jumbara_db');
        define('DB_USER', getenv('DB_USER') ?: 'root');
        define('DB_PASS', getenv('DB_PASS') !== false ? getenv('DB_PASS') : ($isMamp ? 'root' : ''));
    }
}

function getPDOConnection() {
    static $pdo = null;

    if ($pdo === null) {
        $host = DB_HOST;
        $port = DB_PORT;
        $dbname = DB_NAME;
        $user = DB_USER;
        $pass = DB_PASS;

        $options = [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+07:00'"
        ];

        try {
            // Koneksi langsung sesuai konfigurasi aktif
            $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset=utf8mb4";
            $pdo = new PDO($dsn, $user, $pass, $options);
        } catch (PDOException $e) {
            // Fallback 1: Jika di hosting atau lokal host 127.0.0.1 gagal, coba localhost
            if ($host === '127.0.0.1') {
                try {
                    $dsnFallback = "mysql:host=localhost;port={$port};dbname={$dbname};charset=utf8mb4";
                    $pdo = new PDO($dsnFallback, $user, $pass, $options);
                } catch (PDOException $eHost) {}
            }

            // Fallback 2: Jika di lokal MAMP port 8889 gagal, coba port standar 3306
            if (!$pdo && $port === '8889') {
                try {
                    $dsnFallback = "mysql:host={$host};port=3306;dbname={$dbname};charset=utf8mb4";
                    $pdo = new PDO($dsnFallback, $user, ($pass === 'root' ? '' : $pass), $options);
                } catch (PDOException $e2) {}
            }

            // Fallback 3: Coba koneksi via socket UNIX lokal jika TCP dibatasi oleh server
            if (!$pdo) {
                $socketPaths = ['/tmp/mysql.sock', '/var/run/mysqld/mysqld.sock', '/Applications/MAMP/tmp/mysql/mysql.sock'];
                foreach ($socketPaths as $sock) {
                    if (file_exists($sock)) {
                        try {
                            $dsnSocket = "mysql:unix_socket={$sock};dbname={$dbname};charset=utf8mb4";
                            $pdo = new PDO($dsnSocket, $user, $pass, $options);
                            break;
                        } catch (PDOException $eSocket) {}
                    }
                }
            }

            if (!$pdo) {
                error_log('[JUMBARA DB ERROR] ' . $e->getMessage());
                http_response_code(500);
                header('Content-Type: application/json; charset=utf-8');
                // Cegah kebocoran path dan kredensial internal database di respon API
                $isDev = (strpos($_SERVER['HTTP_HOST'] ?? '', 'localhost') !== false || strpos($_SERVER['HTTP_HOST'] ?? '', '127.0.0.1') !== false);
                $errMsg = $isDev ? ('Koneksi MySQL Gagal: ' . $e->getMessage()) : 'Koneksi ke database server gagal. Silakan hubungi Administrator Sistem.';
                echo json_encode(['error' => $errMsg]);
                exit;
            }
        }

        // Pastikan Timezone MySQL Session adalah WIB (Asia/Jakarta, UTC+7) dan optimasi isolasi anti-deadlock
        if ($pdo) {
            try {
                $pdo->exec("SET time_zone = '+07:00'");
            } catch (\Throwable $eTz) {}

            try {
                // Gunakan READ COMMITTED untuk menonaktifkan gap locking pada InnoDB (menghilangkan akar penyebab deadlock 1213)
                $pdo->exec("SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED");
                $pdo->exec("SET SESSION innodb_lock_wait_timeout = 25");
            } catch (\Throwable $eIso) {}
        }

        // --- ONE-TIME SCHEMA & INDEX OPTIMIZATION (PERSISTENT LOCK) ---
        // Menjalankan ALTER TABLE / DDL hanya 1 kali saja seumur deployment menggunakan lock file,
        // sehingga request HTTP normal TIDAK PERNAH terblokir oleh MySQL metadata lock!
        $migrationLockFile = __DIR__ . '/.db_schema_v5.lock';
        if (!file_exists($migrationLockFile) && $pdo) {
            @file_put_contents($migrationLockFile, date('Y-m-d H:i:s'));
            try {
                // Pastikan kolom users.role adalah VARCHAR(50) untuk mendukung seluruh role (pendamping, peninjau, dll)
                $pdo->exec("ALTER TABLE `users` MODIFY COLUMN `role` VARCHAR(50) NOT NULL DEFAULT 'peserta'");
            } catch (\Throwable $eUsersRole) {}

            try {
                // Pastikan kolom activity_logs.role mendukung VARCHAR(50)
                $pdo->exec("ALTER TABLE `activity_logs` MODIFY COLUMN `role` VARCHAR(50) NULL DEFAULT NULL");
            } catch (\Throwable $eActRole) {}

            try {
                // Pastikan kolom participants.registration_type dan level tidak terpotong oleh enum sempit
                $pdo->exec("ALTER TABLE `participants` MODIFY COLUMN `registration_type` VARCHAR(50) NOT NULL DEFAULT 'Peserta'");
                $pdo->exec("ALTER TABLE `participants` MODIFY COLUMN `level` VARCHAR(100) NOT NULL DEFAULT 'Wira'");
            } catch (\Throwable $ePart) {}

            try {
                // Pastikan kolom attendance.scanned_at bertipe DATETIME agar tersimpan sesuai WIB (Asia/Jakarta) tanpa tergeser zona waktu server
                $pdo->exec("ALTER TABLE `attendance` MODIFY COLUMN `scanned_at` DATETIME NULL DEFAULT CURRENT_TIMESTAMP");
                // Cegah error 1054 Unknown column jika ada query yang memanggil timestamp
                $pdo->exec("ALTER TABLE `attendance` ADD COLUMN `timestamp` DATETIME NULL DEFAULT CURRENT_TIMESTAMP");
            } catch (\Throwable $eAttTz) {}

            ensureScoresSchema($pdo);

            // Compound Indexes untuk query super cepat pada ribuan data
            $indexesToEnsure = [
                "ALTER TABLE `participants` ADD INDEX `idx_part_unit_level_status` (`unit_id`, `level`, `status`)",
                "ALTER TABLE `participants` ADD INDEX `idx_part_code` (`code`)",
                "ALTER TABLE `participants` ADD INDEX `idx_part_user_id` (`user_id`)",
                "ALTER TABLE `attendance` ADD INDEX `idx_att_event_part` (`event_id`, `participant_id`)",
                "ALTER TABLE `attendance` ADD INDEX `idx_att_scanned_at` (`scanned_at`)",
                "ALTER TABLE `scores` ADD INDEX `idx_scores_event_unit_part` (`event_id`, `unit_id`, `participant_id`)",
                "ALTER TABLE `scores` ADD INDEX `idx_scores_unit_id` (`unit_id`)",
                "ALTER TABLE `scores` ADD INDEX `idx_scores_evaluator` (`evaluator_user_id`)",
                "ALTER TABLE `scores` ADD INDEX `idx_scores_status` (`status`)",
                "ALTER TABLE `event_registrations` ADD INDEX `idx_er_event_part` (`event_id`, `participant_id`)",
                "ALTER TABLE `score_aspect_details` ADD INDEX `idx_sad_score_id` (`score_id`)"
            ];
            foreach ($indexesToEnsure as $idxSql) {
                try {
                    $pdo->exec($idxSql);
                } catch (\Throwable $eIdx) {}
            }
        }
    }

    return $pdo;
}

/**
 * Memastikan seluruh kolom dan tabel terkait penilaian (scores, event_aspects, score_aspect_details)
 * tersedia dan kompatibel tanpa enum sempit pada database lama maupun baru.
 */
function ensureScoresSchema(PDO $pdo): void {
    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `event_aspects` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `event_id` INT NOT NULL,
                `aspect_name` VARCHAR(150) NOT NULL,
                `max_score` DECIMAL(5,2) NOT NULL DEFAULT 100.00,
                `weight` DECIMAL(5,2) NOT NULL DEFAULT 1.00,
                `created_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_ea_event_id` (`event_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (\Throwable $e) {}

    try {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `score_aspect_details` (
                `id` INT NOT NULL AUTO_INCREMENT,
                `score_id` INT NOT NULL,
                `aspect_id` INT NOT NULL,
                `score_val` DECIMAL(5,2) NOT NULL DEFAULT 0.00,
                PRIMARY KEY (`id`),
                KEY `idx_sad_score_id` (`score_id`),
                KEY `idx_sad_aspect_id` (`aspect_id`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ");
    } catch (\Throwable $e) {}

    $existingCols = [];
    try {
        $stmtCols = $pdo->query("SHOW COLUMNS FROM `scores`");
        if ($stmtCols) {
            foreach ($stmtCols->fetchAll(PDO::FETCH_ASSOC) as $col) {
                $existingCols[strtolower($col['Field'])] = $col;
            }
        }
    } catch (\Throwable $e) {
        return;
    }

    $requiredColumns = [
        'event_id' => "ALTER TABLE `scores` ADD COLUMN `event_id` INT NULL",
        'participant_id' => "ALTER TABLE `scores` ADD COLUMN `participant_id` INT NULL",
        'target_type' => "ALTER TABLE `scores` ADD COLUMN `target_type` VARCHAR(20) DEFAULT 'peserta'",
        'judge_name' => "ALTER TABLE `scores` ADD COLUMN `judge_name` VARCHAR(150) DEFAULT NULL",
        'evaluator_user_id' => "ALTER TABLE `scores` ADD COLUMN `evaluator_user_id` INT NULL",
        'notes' => "ALTER TABLE `scores` ADD COLUMN `notes` TEXT NULL",
        'status' => "ALTER TABLE `scores` ADD COLUMN `status` VARCHAR(20) DEFAULT 'draft'",
        'validated_at' => "ALTER TABLE `scores` ADD COLUMN `validated_at` DATETIME DEFAULT NULL",
        'validated_by' => "ALTER TABLE `scores` ADD COLUMN `validated_by` INT DEFAULT NULL"
    ];
    foreach ($requiredColumns as $colName => $alterSql) {
        if (!isset($existingCols[$colName])) {
            try {
                $pdo->exec($alterSql);
            } catch (\Throwable $eCol) {}
        }
    }

    // Pastikan kolom teks tidak terbatasi ENUM sempit
    $widenColumns = [
        'target_type' => "ALTER TABLE `scores` MODIFY COLUMN `target_type` VARCHAR(20) DEFAULT 'peserta'",
        'category_type' => "ALTER TABLE `scores` MODIFY COLUMN `category_type` VARCHAR(50) NOT NULL",
        'branch_name' => "ALTER TABLE `scores` MODIFY COLUMN `branch_name` VARCHAR(150) NOT NULL",
        'pmr_level' => "ALTER TABLE `scores` MODIFY COLUMN `pmr_level` VARCHAR(50) NOT NULL",
        'grade' => "ALTER TABLE `scores` MODIFY COLUMN `grade` VARCHAR(50) DEFAULT NULL",
        'judge_name' => "ALTER TABLE `scores` MODIFY COLUMN `judge_name` VARCHAR(150) DEFAULT NULL"
    ];
    foreach ($widenColumns as $colName => $modifySql) {
        if (isset($existingCols[$colName]) && stripos($existingCols[$colName]['Type'] ?? '', 'enum(') !== false) {
            try {
                $pdo->exec($modifySql);
            } catch (\Throwable $eMod) {}
        }
    }
}
