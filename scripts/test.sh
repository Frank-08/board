#!/bin/bash
#
# Runs every check CI runs, locally. Same script GitHub Actions calls.
#
#   scripts/test.sh            # lint + unit + integration
#   scripts/test.sh lint       # PHP syntax check only (no DB needed)
#   scripts/test.sh unit       # lint + unit tests (no DB needed)
#
# Integration tests need a MySQL/MariaDB database they can WIPE. Defaults
# (override with BOARD_TEST_DB_HOST / _NAME / _USER / _PASS):
#   host 127.0.0.1 (port 3306), database governance_board_test,
#   user board_test, password board_test
# `docker compose up -d db` provides exactly that database. The name must
# contain "test" or the suite refuses to run.

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

MODE="${1:-all}"

# Deliberately not BOARD_DB_*: inside the dev container those point at the
# dev database, which the tests must never wipe.
export BOARD_DB_HOST="${BOARD_TEST_DB_HOST:-127.0.0.1}"
export BOARD_DB_NAME="${BOARD_TEST_DB_NAME:-governance_board_test}"
export BOARD_DB_USER="${BOARD_TEST_DB_USER:-board_test}"
export BOARD_DB_PASS="${BOARD_TEST_DB_PASS-board_test}"
export BOARD_PASSWORD_BREACH_CHECK=0
# The suite expects the production look by default (the dev container sets development)
unset BOARD_APP_ENV

echo "== PHP syntax check"
failed=0
while IFS= read -r -d '' f; do
    if ! out="$(php -l "$f" 2>&1)"; then
        echo "$out"
        failed=1
    fi
done < <(find . -name '*.php' -not -path './tests/vendor/*' -not -path './vendor/*' -not -path './android/*' -print0)
[ "$failed" -eq 0 ] || { echo "Syntax errors found."; exit 1; }
echo "   OK"
[ "$MODE" = "lint" ] && exit 0

if [ ! -x tests/vendor/bin/phpunit ]; then
    echo "== Installing test tools (tests/vendor)"
    composer --working-dir=tests install --no-interaction --no-progress --quiet
fi

PHPUNIT=(php tests/vendor/bin/phpunit -c tests/phpunit.xml)
if [ "$MODE" = "unit" ]; then
    "${PHPUNIT[@]}" --testsuite unit
else
    "${PHPUNIT[@]}"
fi
