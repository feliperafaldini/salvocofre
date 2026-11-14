#!/usr/bin/env bash
#
# Salvocofre Backup test suite.
#
# Usage: ./tests/run-tests.sh
#
# Requires the Docker stack from docker-compose.yml to be running.
# Credentials are read from docker-compose.yml so no secret lives in this file.

set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
SRC="$ROOT/src"
WP="${WP_CONTAINER:-salvocofre-wordpress-1}"
DB="${DB_CONTAINER:-salvocofre-db-1}"
TESTS_REMOTE="/tmp/salvocofre-tests"
SQL_LOCAL="/tmp/salvocofre-ci.sql"
FAILED=0

compose_value() {
	grep -m1 "$1" "$ROOT/docker-compose.yml" | awk '{print $2}' | tr -d '"'
}

DB_ROOT_PASSWORD="${DB_ROOT_PASSWORD:-$(compose_value MARIADB_ROOT_PASSWORD)}"
DB_NAME="${DB_NAME:-$(compose_value MARIADB_DATABASE)}"

step() { printf '\n=== %s ===\n' "$1"; }
fail() { printf '  FAIL %s\n' "$1"; FAILED=1; }

step "PHP lint"
for file in "$SRC"/salvocofre.php "$SRC"/uninstall.php "$SRC"/admin/*.php "$SRC"/includes/*.php; do
	if php -l "$file" >/dev/null; then
		printf '  ok   %s\n' "${file#"$ROOT"/}"
	else
		fail "$file"
	fi
done

step "Unit tests"
docker exec "$WP" rm -rf "$TESTS_REMOTE"
docker cp "$ROOT/tests" "$WP:$TESTS_REMOTE" >/dev/null

docker exec -u www-data "$WP" php "$TESTS_REMOTE/test-dump.php" || FAILED=1
docker exec -u www-data "$WP" php "$TESTS_REMOTE/test-stream.php" || FAILED=1
docker exec -u www-data "$WP" php "$TESTS_REMOTE/test-hooks.php" || FAILED=1
docker exec -u www-data "$WP" php "$TESTS_REMOTE/test-zip.php" || FAILED=1
docker exec -u www-data "$WP" php "$TESTS_REMOTE/test-storage.php" || FAILED=1
docker exec -u www-data "$WP" php "$TESTS_REMOTE/test-limits.php" || FAILED=1
docker exec -u www-data "$WP" php "$TESTS_REMOTE/test-restore.php" || FAILED=1
docker exec -u www-data "$WP" php "$TESTS_REMOTE/test-cron.php" || FAILED=1
docker exec -u www-data "$WP" php "$TESTS_REMOTE/test-settings.php" || FAILED=1
docker exec -u www-data "$WP" php "$TESTS_REMOTE/test-security.php" || FAILED=1

step "Round-trip import"
# The backup directory name is random since 0.2.2: ask WordPress for it.
SQL_DIR_REMOTE=$(docker exec -u www-data "$WP" php -r 'require "/var/www/html/wp-load.php"; echo salvocofre_backup_dir();')
# Newest sets first; retry if a test removed the file between listing and copying.
SQL_REMOTE=""
COPIED=0

for candidate in $(docker exec "$WP" sh -c "ls -t $SQL_DIR_REMOTE/*.sql 2>/dev/null | head -3"); do
	if docker cp "$WP:$candidate" "$SQL_LOCAL" 2>/dev/null && [ -s "$SQL_LOCAL" ]; then
		SQL_REMOTE="$candidate"
		COPIED=1
		break
	fi
done

if [ "$COPIED" -eq 1 ]; then
	docker exec "$DB" mariadb -uroot -p"$DB_ROOT_PASSWORD" \
		-e 'DROP DATABASE IF EXISTS teste_ci; CREATE DATABASE teste_ci' >/dev/null 2>&1

	if docker exec -i "$DB" mariadb -uroot -p"$DB_ROOT_PASSWORD" teste_ci <"$SQL_LOCAL" 2>/tmp/salvocofre-import.err; then
		printf '  ok   dump imported without errors\n'
	else
		printf '  FAIL import error: %s\n' "$(head -c 300 /tmp/salvocofre-import.err | tr "\n" " ")"
		FAILED=1
	fi

	if docker exec -i "$DB" mariadb -uroot -p"$DB_ROOT_PASSWORD" teste_ci <"$SQL_LOCAL" 2>/tmp/salvocofre-import2.err; then
		printf '  ok   restore over an existing database works\n'
	else
		printf '  FAIL second import error: %s\n' "$(head -1 /tmp/salvocofre-import2.err)"
		FAILED=1
	fi

	for table in wp_posts wp_options wp_users; do
		original=$(docker exec "$DB" mariadb -uroot -p"$DB_ROOT_PASSWORD" -N -e "SELECT COUNT(*) FROM $table" "$DB_NAME" 2>/dev/null)
		restored=$(docker exec "$DB" mariadb -uroot -p"$DB_ROOT_PASSWORD" -N -e "SELECT COUNT(*) FROM $table" teste_ci 2>/dev/null)

		if [ "$original" = "$restored" ]; then
			printf '  ok   %s rows match (%s)\n' "$table" "$original"
		else
			fail "$table rows differ (original=$original restored=$restored)"
		fi
	done

	docker exec "$DB" mariadb -uroot -p"$DB_ROOT_PASSWORD" -e 'DROP DATABASE IF EXISTS teste_ci' >/dev/null 2>&1
	rm -f "$SQL_LOCAL" /tmp/salvocofre-import.err /tmp/salvocofre-import2.err
else
	fail "could not copy the SQL dump out of $WP"
fi

step "Cleanup"
docker exec "$WP" rm -rf "$TESTS_REMOTE"
printf '  ok   temporary files removed\n'

printf '\n'
if [ "$FAILED" -eq 0 ]; then
	echo "RESULT: PASS"
else
	echo "RESULT: FAIL"
fi

exit "$FAILED"
