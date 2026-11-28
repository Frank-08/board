#!/bin/bash
# Runs once, when the db volume is first created (docker compose down -v resets it).
# Dev database: schema.sql as-is (it creates and USEs governance_board).
# Test database: empty - the test suite builds it itself.
set -e
mysql -uroot -p"$MYSQL_ROOT_PASSWORD" < /schema/schema.sql
mysql -uroot -p"$MYSQL_ROOT_PASSWORD" <<SQL
GRANT ALL ON governance_board.* TO 'board'@'%';
CREATE DATABASE IF NOT EXISTS governance_board_test CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS 'board_test'@'%' IDENTIFIED BY 'board_test';
GRANT ALL ON governance_board_test.* TO 'board_test'@'%';
SQL
