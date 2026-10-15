#!/usr/bin/env bash
# Full logical backup of the live elite_pos database.
set -euo pipefail

DB="${1:-elite_pos}"
MYSQLDUMP="/c/xampp/mysql/bin/mysqldump.exe"
OUTDIR="$(dirname "$0")/backups"
mkdir -p "$OUTDIR"

STAMP="$(date +%Y%m%d_%H%M%S)"
OUT="$OUTDIR/${DB}_${STAMP}.sql"

echo "Backing up '$DB' -> $OUT"
"$MYSQLDUMP" -u root --single-transaction --routines --triggers --add-drop-table "$DB" > "$OUT"

if grep -q "Dump completed" "$OUT"; then
  echo "OK  backup complete ($(wc -c < "$OUT") bytes)"
else
  echo "WARNING: backup may be incomplete — '-- Dump completed' not found. DO NOT PROCEED."
  exit 1
fi
