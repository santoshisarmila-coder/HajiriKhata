<?php
/**
 * Database Configuration & Connection (PDO)
 * College Attendance Management System
 */

// Define system constants
if (!defined('APP_NAME')) {
    define('APP_NAME', 'HajiriKhata - College Attendance System');
}
if (!defined('BASE_URL')) {
    // Build the URL from the actual project folder under the web root.
    // This avoids 404s when the project directory name includes spaces, different casing,
    // or when the app is served from a subfolder instead of the server root.
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)) ? "https://" : "http://";
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $project_root = realpath(__DIR__ . '/..');
    $document_root = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
    $project_path = null;

    if ($project_root && $document_root) {
        $project_root_url = str_replace('\\', '/', $project_root);
        $document_root_url = str_replace('\\', '/', $document_root);

        if (stripos($project_root_url, $document_root_url) === 0) {
            $project_path = substr($project_root_url, strlen($document_root_url));
        }
    }

    if ($project_path === null) {
        $project_path = '/' . basename($project_root ?: dirname(__DIR__));
    }

    $project_segments = array_filter(explode('/', trim($project_path, '/')));
    $project_path = $project_segments ? '/' . implode('/', array_map('rawurlencode', $project_segments)) : '';

    define('BASE_URL', $protocol . $host . $project_path . '/');
}
if (!defined('APP_TIMEZONE')) {
    define('APP_TIMEZONE', 'Asia/Kathmandu');
}
date_default_timezone_set(APP_TIMEZONE);
if (!defined('ATTENDANCE_THRESHOLD')) {
    define('ATTENDANCE_THRESHOLD', 75.0); // 75% minimum required attendance
}
// Database Credentials
$db_host = getenv('DB_HOST');
$db_port = getenv('DB_PORT');
$db_name = getenv('DB_NAME');
$db_user = getenv('DB_USER');
$db_pass = getenv('DB_PASS');

define('DB_HOST', $db_host !== false && $db_host !== '' ? $db_host : '127.0.0.1');
define('DB_PORT', $db_port !== false && $db_port !== '' ? $db_port : '3306');
define('DB_NAME', $db_name !== false && $db_name !== '' ? $db_name : 'attendance_db');
define('DB_USER', $db_user !== false && $db_user !== '' ? $db_user : 'root');
define('DB_PASS', $db_pass !== false ? $db_pass : '');
define('DB_CHARSET', 'utf8mb4');

/**
 * Returns a singleton or new PDO instance
 * @return PDO
 */
function getDBConnection(): PDO {
    static $pdo = null;

    if ($pdo === null) {
        $dsn = "mysql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ];

        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
            $timezone_offset = (new DateTimeImmutable('now', new DateTimeZone(APP_TIMEZONE)))->format('P');
            $pdo->exec('SET time_zone = ' . $pdo->quote($timezone_offset));
        } catch (PDOException $e) {
            error_log('Database connection failed: ' . $e->getMessage());
            http_response_code(500);
            exit('Database connection failed. Please check the server configuration.');
        }
    }

    return $pdo;
}

// Instantiate global $pdo for procedural script usage
$pdo = getDBConnection();
