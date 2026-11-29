<?php
namespace Board\Tests\Integration;

use PDO;

/**
 * Rebuilds the test database from database/schema.sql, seeds one user and
 * API key per role, and runs the app under PHP's built-in web server.
 * Done once per PHPUnit run, on first use.
 */
final class TestServer
{
    public const PASSWORD = 'Integration-Test-Pass-2026';
    public const ORIGIN_HOST = '127.0.0.1';

    private static bool $started = false;
    /** @var resource|null */
    private static $process = null;
    private static array $ids = [];

    public static function baseUrl(): string
    {
        return 'http://' . self::ORIGIN_HOST . ':' . self::port();
    }

    public static function port(): int
    {
        return (int)(getenv('BOARD_TEST_PORT') ?: ($_ENV['BOARD_TEST_PORT'] ?? 8099));
    }

    /** Raw API key for a role: Viewer, Member, Clerk, Admin, Assistant */
    public static function apiKey(string $role): string
    {
        return 'bapi_test_' . strtolower($role) . str_repeat('0', 40);
    }

    public static function username(string $role): string
    {
        return 'test_' . strtolower($role);
    }

    public static function id(string $key): int
    {
        return self::$ids[$key];
    }

    public static function db(): PDO
    {
        $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', getenv('BOARD_DB_HOST'), getenv('BOARD_DB_NAME'));
        return new PDO($dsn, getenv('BOARD_DB_USER'), getenv('BOARD_DB_PASS'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
    }

    public static function start(): void
    {
        if (self::$started) {
            return;
        }
        self::$started = true;
        self::resetDatabase();
        self::seed();
        self::launch();
    }

    private static function resetDatabase(): void
    {
        $db = self::db();
        $db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($db->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$table, $type]) {
            $db->exec(($type === 'VIEW' ? 'DROP VIEW ' : 'DROP TABLE ') . "`$table`");
        }
        $db->exec('SET FOREIGN_KEY_CHECKS = 1');

        // schema.sql creates/USEs `governance_board`; load it into the test DB instead.
        $sql = file_get_contents(__DIR__ . '/../../database/schema.sql');
        $sql = preg_replace('/^\s*(CREATE DATABASE|USE)\b[^;]*;/mi', '', $sql);
        $db->exec($sql);
    }

    private static function seed(): void
    {
        $db = self::db();
        $hash = password_hash(self::PASSWORD, PASSWORD_DEFAULT);
        $user = $db->prepare('INSERT INTO users (username, password_hash, email, role, is_active, must_change_password) VALUES (?, ?, ?, ?, TRUE, FALSE)');
        $key = $db->prepare('INSERT INTO api_keys (user_id, label, key_hash) VALUES (?, ?, ?)');
        foreach (['Viewer', 'Member', 'Clerk', 'Admin', 'Assistant'] as $role) {
            $user->execute([self::username($role), $hash, strtolower($role) . '@test.invalid', $role]);
            $id = (int)$db->lastInsertId();
            self::$ids["user:$role"] = $id;
            $key->execute([$id, 'integration tests', hash('sha256', self::apiKey($role))]);
        }
        $db->exec("INSERT INTO meeting_types (name, description, shortcode) VALUES ('Test Committee', 'Seeded by tests', 'TC')");
        self::$ids['meeting_type'] = (int)$db->lastInsertId();
    }

    private static function launch(): void
    {
        $root = realpath(__DIR__ . '/../..');
        $log = __DIR__ . '/../server.log';
        $env = getenv(); // BOARD_DB_* etc. reach the app's config files
        $cmd = [PHP_BINARY, '-S', self::ORIGIN_HOST . ':' . self::port(), '-t', $root,
            // Off, so a page that sends headers after printing HTML fails here
            // instead of only working thanks to the server's php.ini.
            '-d', 'output_buffering=0',
            '-d', 'display_errors=1', '-d', 'error_reporting=' . E_ALL, '-d', 'log_errors=1', '-d', "error_log=$log"];
        self::$process = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $root, $env);
        if (!is_resource(self::$process)) {
            throw new \RuntimeException('Could not start php -S');
        }
        register_shutdown_function(static function () {
            if (is_resource(self::$process)) {
                proc_terminate(self::$process);
            }
        });
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $fp = @fsockopen(self::ORIGIN_HOST, self::port(), $errno, $errstr, 0.2);
            if ($fp) {
                fclose($fp);
                return;
            }
            usleep(100000);
        }
        throw new \RuntimeException('php -S did not start on port ' . self::port() . ' - see tests/server.log');
    }
}
