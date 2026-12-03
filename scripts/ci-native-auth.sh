#!/usr/bin/env bash
# Disposable Actions PostgreSQL service only. Run from backend/.
set -euo pipefail
container_id="${1:?PostgreSQL service container ID required}"
[[ "$container_id" =~ ^[a-f0-9]{12,64}$ ]]
test "${GITHUB_ACTIONS:-}" = true
test "$(docker inspect --format '{{.Id}}' "$container_id")" = "$container_id"
[[ "$(docker inspect --format '{{.Config.Image}}' "$container_id")" =~ ^postgres:(17|18)-alpine$ ]]
test "${APP_ENV:-}" = testing
test "${DB_HOST:-}" = 127.0.0.1
test "${DB_DATABASE:-}" = phangan_auth_native_race_test
test "${DB_USERNAME:-}" = phangan_auth_native_race_test
test "${CUSTOMER_AUTH_PG_RACE:-}" = isolated-native-auth
docker exec "$container_id" psql -U gcal_test -d postgres -v ON_ERROR_STOP=1 -c "CREATE ROLE phangan_auth_native_race_test LOGIN PASSWORD 'isolated_auth_ci_only' NOSUPERUSER NOCREATEDB NOCREATEROLE"
docker exec "$container_id" psql -U gcal_test -d postgres -v ON_ERROR_STOP=1 -c 'CREATE DATABASE phangan_auth_native_race_test OWNER phangan_auth_native_race_test'
php artisan config:clear
# RefreshDatabase owns the first empty-schema migration for this phase.
php vendor/bin/phpunit tests/Feature/CustomerNativeAuthTest.php --fail-on-skipped
# Drop helper functions as well as tables before the independent process suite.
docker exec "$container_id" psql -U phangan_auth_native_race_test -d phangan_auth_native_race_test -v ON_ERROR_STOP=1 -c 'DROP SCHEMA public CASCADE; CREATE SCHEMA public'
php artisan migrate --force --no-interaction
php vendor/bin/phpunit tests/Feature/PostgresCustomerNativeAuthConcurrencyTest.php --fail-on-skipped
