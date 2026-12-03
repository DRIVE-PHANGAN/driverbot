#!/usr/bin/env bash
# Every suite receives a new database/role in this job's disposable Actions service.
set -euo pipefail
container_id="${1:?PostgreSQL service container ID required}"
[[ "$container_id" =~ ^[a-f0-9]{12,64}$ ]]
test "${GITHUB_ACTIONS:-}" = true
test "$(docker inspect --format '{{.Id}}' "$container_id")" = "$container_id"
[[ "$(docker inspect --format '{{.Config.Image}}' "$container_id")" =~ ^postgres:(17|18)-alpine$ ]]
test "$(docker port "$container_id" 5432/tcp | head -n 1)" = '0.0.0.0:5432'
test -f tests/Support/ci-postgres/Guard.php
export APP_ENV=testing DB_CONNECTION=pgsql DB_HOST=127.0.0.1 DB_PORT=5432 DB_URL='' DATABASE_URL='' DB_SSLMODE=disable
export CACHE_STORE=array QUEUE_CONNECTION=sync SESSION_DRIVER=array MAIL_MAILER=array WEBSITE_BLOCK_OUTBOUND=true
export GOOGLE_CALENDAR_ENABLED=false PHANGAN_DISPOSABLE_PG=actions-service-v1
backend_root="$(pwd -P)"
export C06_PG_WORKER_BOOTSTRAP="$backend_root/tests/Support/ci-postgres/bootstrap.php" C06_PG_ROLE_KIND=parent
mkdir -p storage/framework/testing

allocate_database() {
  local suffix token
  suffix="$(php -r 'echo bin2hex(random_bytes(6));')"
  token="$(php -r 'echo bin2hex(random_bytes(32));')"
  export DB_DATABASE="phangan_validation_${suffix}_test" DB_USERNAME="phangan_validation_${suffix}_test" DB_PASSWORD="$token"
  export C06_PG_DATABASE="$DB_DATABASE" C06_PG_ROLE="$DB_USERNAME" C06_PG_PASSWORD="$token" C06_PG_PORT=5432
  export C06_PG_RUN="$backend_root/storage/framework/testing/pg-ci-$suffix"
  mkdir -m 700 "$C06_PG_RUN" "$C06_PG_RUN/parent" "$C06_PG_RUN/processes"
  php -r 'file_put_contents(getenv("C06_PG_RUN")."/identity.json", json_encode(["run"=>getenv("C06_PG_RUN"),"database"=>getenv("DB_DATABASE"),"role"=>getenv("DB_USERNAME"),"token"=>getenv("DB_PASSWORD")],JSON_THROW_ON_ERROR));'
  docker exec "$container_id" psql -U gcal_test -d postgres -v ON_ERROR_STOP=1 -c "CREATE ROLE $DB_USERNAME LOGIN PASSWORD '$token' NOSUPERUSER NOCREATEDB NOCREATEROLE"
  docker exec "$container_id" psql -U gcal_test -d postgres -v ON_ERROR_STOP=1 -c "CREATE DATABASE $DB_DATABASE OWNER $DB_USERNAME"
  docker exec "$container_id" psql -U gcal_test -d "$DB_DATABASE" -v ON_ERROR_STOP=1 -c "CREATE SCHEMA ci_guard; CREATE TABLE ci_guard.identity(token text NOT NULL); INSERT INTO ci_guard.identity VALUES ('$token'); GRANT USAGE ON SCHEMA ci_guard TO $DB_USERNAME; GRANT SELECT ON ci_guard.identity TO $DB_USERNAME"
  php -r 'require "tests/Support/ci-postgres/Guard.php"; C06PgGuard::assertDatabase();'
}

for suite in tests/Feature/Postgres*Test.php tests/Feature/PricingPresetReadSnapshotTest.php tests/Feature/VehicleQuoteReadSnapshotTest.php tests/Feature/CustomerRentalPolicyAndReviewerTest.php tests/Feature/BotCustomerRentalPolicyTest.php; do
  [[ "$suite" != *PostgresCustomerNativeAuthConcurrencyTest.php ]] || continue
  allocate_database
  php artisan config:clear
  # Include inherited traits: RefreshDatabase owns its first empty-schema migration.
  refresh="$(php -r 'require "vendor/autoload.php"; $class="Tests\\Feature\\".basename($argv[1],".php"); echo in_array(Illuminate\Foundation\Testing\RefreshDatabase::class,class_uses_recursive($class),true) ? "yes" : "no";' "$suite")"
  if [[ "$refresh" = no ]]; then php artisan migrate --force --no-interaction; fi
  echo "Running isolated PostgreSQL suite: $suite"
  case "$suite" in
    *PostgresBookingIntervalConcurrencyTest.php|*PostgresPricingGlobalCalendarConcurrencyTest.php)
      php vendor/bin/phpunit --bootstrap tests/Support/ci-postgres/bootstrap.php "$suite" --fail-on-skipped ;;
    *) php vendor/bin/phpunit "$suite" --fail-on-skipped ;;
  esac
done

# Preserve the independently reviewed original Google Calendar boundary/worker.
export DB_DATABASE=drive_phangan_gcal_test DB_USERNAME=gcal_test DB_PASSWORD=phangan_test
unset APP_BASE_PATH APP_CONFIG_CACHE APP_ROUTES_CACHE APP_PACKAGES_CACHE APP_SERVICES_CACHE APP_EVENTS_CACHE LARAVEL_STORAGE_PATH
export GOOGLE_CALENDAR_PG_RACE_TESTING=1 GOOGLE_CALENDAR_PG_RACE_DATABASE=drive_phangan_gcal_test
php tests/Support/google_calendar_postgres_bootstrap.php
# Drop helper functions as well as tables before RefreshDatabase owns migration.
docker exec "$container_id" psql -U gcal_test -d drive_phangan_gcal_test -v ON_ERROR_STOP=1 -c 'DROP SCHEMA public CASCADE; CREATE SCHEMA public'
php vendor/bin/phpunit --configuration=phpunit-google-calendar-postgres.xml --fail-on-skipped

# Each timezone receives a clean schema, including the migration helper functions.
for app_timezone in UTC Europe/Moscow Asia/Bangkok; do
  docker exec "$container_id" psql -U gcal_test -d drive_phangan_gcal_test -v ON_ERROR_STOP=1 -c 'DROP SCHEMA public CASCADE; CREATE SCHEMA public'
  APP_TIMEZONE="$app_timezone" php vendor/bin/phpunit tests/Feature/PendingRequestPolicyTest.php --fail-on-skipped
done
