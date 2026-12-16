<?php
    require_once __DIR__ . '/../includes/json.php';

    // Returns the shared mysqli connection, opening it on first use.
    // Credentials come from backend/db_credentials.php (git-ignored, outside the
    // web root). WIUC_DB_CREDENTIALS can point elsewhere, e.g. for tests.
    function db(): mysqli {
        static $conn = null;
        if ($conn instanceof mysqli) {
            return $conn;
        }

        $file = getenv('WIUC_DB_CREDENTIALS') ?: __DIR__ . '/../../db_credentials.php';
        if (!is_file($file)) {
            error_log("Database credentials file missing: $file");
            send_json(["success" => false, "error" => "Server is not configured yet."], 500);
        }
        $c = require $file;

        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        try {
            $conn = new mysqli(
                $c['host'] ?? 'localhost',
                $c['user'],
                $c['password'],
                $c['database'],
                (int)($c['port'] ?? 3306),
                $c['socket'] ?? null
            );
            $conn->set_charset('utf8mb4');
            $conn->query("SET time_zone = '+00:00'"); // Africa/Accra is UTC+0, no DST
        } catch (mysqli_sql_exception $e) {
            error_log('Database connection failed: ' . $e->getMessage());
            send_json(["success" => false, "error" => "Database unavailable, please try again later."], 503);
        }
        return $conn;
    }
?>
