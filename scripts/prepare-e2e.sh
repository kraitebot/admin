#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
INGESTION_DIR="${KRAITE_INGESTION_DIR:-$ROOT_DIR/../ingestion.kraite.test}"

# The run drops every table, so the database each project's testing
# environment points at must be one that is named as a test database.
require_test_database() {
    local database
    database="$(cd "$1" && php artisan tinker --env=testing --execute='echo config("database.connections.".config("database.default").".database");' | tail -n 1 | tr -d '\r')"

    case "$database" in
        *test*) ;;
        *)
            echo "Stopped: the testing environment in $1 uses the database '$database', which is not named as a test database." >&2
            exit 1
            ;;
    esac
}

seed_fixture() {
    php artisan tinker --env=testing --execute="require base_path('tests/e2e/fixtures/$1.php'); echo 'fixture ready';" | grep -q 'fixture ready' || {
        echo "Stopped: the browser test fixture '$1' did not load." >&2
        exit 1
    }
}

if [[ ! -d "$INGESTION_DIR" ]]; then
    echo "Stopped: no ingestion project at $INGESTION_DIR. Set KRAITE_INGESTION_DIR." >&2
    exit 1
fi

require_test_database "$INGESTION_DIR"
require_test_database "$ROOT_DIR"

cd "$INGESTION_DIR"
php artisan migrate:fresh --seed --env=testing --force

cd "$ROOT_DIR"
npm run build
php artisan optimize:clear --env=testing --no-interaction
seed_fixture registration-user
seed_fixture rail-user
