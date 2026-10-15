#!/usr/bin/env bash
# Dry run: prove the tenancy migrations succeed on a throwaway COPY of live data
# without touching elite_pos. Copies elite_pos -> cutover_dryrun, points .env at the
# copy just for the run, migrates, verifies, then ALWAYS restores .env and drops the copy.
set -uo pipefail

MYSQL="/c/xampp/mysql/bin/mysql.exe"
DUMP="/c/xampp/mysql/bin/mysqldump.exe"
PHP="/c/xampp/php/php.exe"
SRC="elite_pos"
TMP="cutover_dryrun"
HERE="$(dirname "$0")"
ROOT="$(cd "$HERE/.." && pwd)"
ENV="$ROOT/.env"

# capture the current DB name so we can restore it no matter what
ORIG_DB="$(grep -E '^DB_DATABASE=' "$ENV" | head -1 | cut -d= -f2- | tr -d '"')"

restore() {
  # always put .env back exactly as it was
  perl -i -pe "s/^DB_DATABASE=.*/DB_DATABASE=\"$ORIG_DB\"/" "$ENV"
  "$PHP" artisan config:clear >/dev/null 2>&1 || true
  "$MYSQL" -u root -e "DROP DATABASE IF EXISTS \`$TMP\`;" 2>/dev/null || true
}
trap restore EXIT

echo "=== [1/4] Copy $SRC -> $TMP ==="
"$MYSQL" -u root -e "DROP DATABASE IF EXISTS \`$TMP\`; CREATE DATABASE \`$TMP\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"
"$DUMP" -u root --routines --triggers "$SRC" | "$MYSQL" -u root "$TMP"
echo "copied."

echo "=== [2/4] Point .env at $TMP and migrate ==="
perl -i -pe "s/^DB_DATABASE=.*/DB_DATABASE=\"$TMP\"/" "$ENV"
"$PHP" artisan config:clear >/dev/null 2>&1
"$PHP" artisan migrate --force 2>&1 | sed 's/\x1b\[[0-9;]*m//g' | grep -iE "100001|100002|100003|100004|100005|100006|error|fail" || true

echo "=== [3/4] Verify $TMP ==="
bash "$HERE/verify.sh" "$TMP"; rc=$?

echo "=== [4/4] Restoring .env (DB_DATABASE=$ORIG_DB) and dropping $TMP ==="
# handled by the EXIT trap

if [ "$rc" -eq 0 ]; then echo ">>> DRY RUN PASSED — safe to proceed to live <<<"; else echo ">>> DRY RUN FAILED — DO NOT proceed <<<"; fi
exit $rc
