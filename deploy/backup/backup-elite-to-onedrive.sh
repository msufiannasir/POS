#!/usr/bin/env bash
# Pull the LIVE elite shop's backup down into the local OneDrive folder, which then syncs to
# OneDrive automatically. Run on THIS Windows PC (it has OneDrive + SSH access to prod).
#
#   bash deploy/backup/backup-elite-to-onedrive.sh
#
# What it does:
#   1. ssh prod -> php artisan site:export 19 (elite only) into a temp file on the server
#   2. scp that .sql down into  C:\Users\user\OneDrive\TechsolsPOS-Backups\elite-<ts>.sql
#   3. remove the temp file on the server
#   4. keep only the most recent 14 backups locally (retention)
set -euo pipefail

SSH_HOST="156.67.215.205"
SSH_PORT="65002"
SSH_USER="u758203212"
REMOTE_APP="domains/techsolsint.com/public_html/techsolspos"
COMPANY="19"                                  # live elite shop = company 19
DEST="/c/Users/user/OneDrive/TechsolsPOS-Backups"
KEEP=14

TS=$(date +%Y%m%d-%H%M%S)
REMOTE_SQL="storage/app/backups/elite-${TS}.sql"
LOCAL_SQL="${DEST}/elite-${TS}.sql"

SSH=(ssh -p "$SSH_PORT" -o BatchMode=yes -o StrictHostKeyChecking=accept-new)
SCP=(scp -P "$SSH_PORT" -o BatchMode=yes -o StrictHostKeyChecking=accept-new)

mkdir -p "$DEST"

echo "[1/4] Exporting live elite (company ${COMPANY}) on the server..."
"${SSH[@]}" "${SSH_USER}@${SSH_HOST}" "cd ${REMOTE_APP} && mkdir -p storage/app/backups && php artisan site:export ${COMPANY} --out ${REMOTE_SQL}"

echo "[2/4] Downloading into OneDrive folder..."
"${SCP[@]}" "${SSH_USER}@${SSH_HOST}:${REMOTE_APP}/${REMOTE_SQL}" "$LOCAL_SQL"

echo "[3/4] Removing the temp file on the server..."
"${SSH[@]}" "${SSH_USER}@${SSH_HOST}" "rm -f ${REMOTE_APP}/${REMOTE_SQL} ${REMOTE_APP}/${REMOTE_SQL}.counts" || true

echo "[4/4] Pruning old backups (keeping last ${KEEP})..."
ls -1t "${DEST}"/elite-*.sql 2>/dev/null | tail -n +$((KEEP+1)) | xargs -r rm -f

SIZE=$(du -h "$LOCAL_SQL" | cut -f1)
echo "DONE: ${LOCAL_SQL} (${SIZE}) — OneDrive will sync it automatically."
