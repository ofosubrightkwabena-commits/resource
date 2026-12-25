<?php
require_once __DIR__ . '/../config/load.php';
require_once __DIR__ . '/../helpers/json.php';

/**
 * Shared mysqli connection. Uses the same database login as the rep app:
 * backend/db_credentials.php (written by backend/setup/setup.sh, git-ignored).
 * WIUC_DB_CREDENTIALS can point to another file, e.g. for tests.
 * Errors are thrown as exceptions and logged by public/index.php, so
 * connection details never reach the browser.
 */
function db(): mysqli
{
    static $conn = null;
    if ($conn === null) {
        $file = getenv('WIUC_DB_CREDENTIALS') ?: __DIR__ . '/../../db_credentials.php';
        if (!is_file($file)) {
            error_log("admin_backend: database credentials file missing: $file");
            send_error("The server is not configured yet.", 500);
        }
        $c = require $file;

        mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
        $conn = new mysqli(
            $c['host'] ?? 'localhost',
            $c['user'],
            $c['password'],
            $c['database'],
            (int)($c['port'] ?? 3306),
            $c['socket'] ?? null
        );
        $conn->set_charset('utf8mb4');
        $conn->query("SET time_zone = '+00:00'");
    }
    return $conn;
}
