<?php
/**
 * PHPUnit bootstrap. Loads the app's config/auth + shared helpers so unit
 * tests can call them directly. Integration tests (tests/Integration) also
 * use the database named by BOARD_DB_NAME, which is wiped and rebuilt from
 * database/schema.sql at the start of the run - never point it at a real
 * database.
 */

require __DIR__ . '/vendor/autoload.php';

// phpunit.xml <env> entries land in $_ENV; the app reads getenv().
foreach (['BOARD_DB_HOST', 'BOARD_DB_NAME', 'BOARD_DB_USER', 'BOARD_DB_PASS', 'BOARD_PASSWORD_BREACH_CHECK'] as $name) {
    if (getenv($name) === false && isset($_ENV[$name])) {
        putenv("$name={$_ENV[$name]}");
    }
}

if (!preg_match('/test/i', getenv('BOARD_DB_NAME') ?: '')) {
    fwrite(STDERR, "Refusing to run: BOARD_DB_NAME must contain 'test' (it gets wiped).\n");
    exit(1);
}

// auth.php starts a session; do it before PHPUnit prints anything.
$_SERVER['REQUEST_METHOD'] = 'GET';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../includes/agenda_helpers.php';
require_once __DIR__ . '/../includes/document_helpers.php';
require_once __DIR__ . '/../includes/resolution_helpers.php';
require_once __DIR__ . '/../includes/action_item_helpers.php';
