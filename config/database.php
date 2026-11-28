<?php
/**
 * Database Configuration
 *
 * The BOARD_DB_* environment variables override these defaults. They are
 * set by the Docker dev environment (docker-compose.yml) and the test
 * runner (scripts/test.sh / CI). The live copy of this file is never
 * synced by scripts/deploy.sh, so production keeps its own values.
 */
define('DB_HOST', getenv('BOARD_DB_HOST') ?: 'localhost');
define('DB_NAME', getenv('BOARD_DB_NAME') ?: 'governance_board');
define('DB_USER', getenv('BOARD_DB_USER') ?: 'root');
define('DB_PASS', getenv('BOARD_DB_PASS') !== false ? getenv('BOARD_DB_PASS') : '');
define('DB_CHARSET', 'utf8mb4');

/**
 * Get database connection
 */
function getDBConnection() {
    static $conn = null;
    
    if ($conn === null) {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHARSET;
            $options = [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ];
            
            $conn = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            error_log("Database connection failed: " . $e->getMessage());
            http_response_code(500);
            // Details (host, socket, user, driver message) go to the server log
            // only - never to the client, which may be unauthenticated.
            if (!headers_sent()) {
                header('Content-Type: application/json');
            }
            echo json_encode(['error' => 'Database connection failed']);
            exit;
        }
    }
    
    return $conn;
}
