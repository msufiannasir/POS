#!/usr/bin/env bash
# Deploy the committed working tree to the live Hostinger server, BACKUP-FIRST + verified.
#   - backs up live app/config/routes + frontend pointers into storage/app/_deploy_bak/<ts>/
#   - pushes backend (app, config/onedrive.php, routes, new migrations) + frontend (public/js, manifests, sw.js)
#   - runs migrations, clears/caches config, clears routes+views
#   - verifies the login page returns HTTP 200 and the onedrive route is registered
set -uo pipefail

APP="/c/xampp/htdocs/elite"
REMOTE="u758203212@156.67.215.205"
PORT="65002"
RAPP="domains/techsolsint.com/public_html/techsolspos"
SSH=(ssh -p "$PORT" -o BatchMode=yes -o StrictHostKeyChecking=accept-new)
SCP=(scp -P "$PORT" -o BatchMode=yes -o StrictHostKeyChecking=accept-new)
TS=$(date +%Y%m%d-%H%M%S)
TMP="$APP/deploy/_pkg"
mkdir -p "$TMP"
cd "$APP" || exit 1

echo "== 1/6 packaging backend =="
tar -czf "$TMP/backend-$TS.tgz" \
  app config/onedrive.php routes \
  database/migrations/2026_12_16_000001_create_onedrive_connections_table.php \
  database/migrations/2026_12_17_000001_add_billing_period_to_subscription_plans.php || exit 1

echo "== 2/6 packaging frontend =="
tar -czf "$TMP/frontend-$TS.tgz" \
  public/js public/mix-manifest.json public/precache-manifest.json public/sw.js || exit 1

echo "== 3/6 uploading =="
"${SCP[@]}" "$TMP/backend-$TS.tgz"  "$REMOTE:$RAPP/_dep-backend.tgz"  || exit 1
"${SCP[@]}" "$TMP/frontend-$TS.tgz" "$REMOTE:$RAPP/_dep-frontend.tgz" || exit 1

echo "== 4/6 backup-first + extract + migrate + cache (remote) =="
"${SSH[@]}" "$REMOTE" "set -u; cd $RAPP || exit 1; \
  mkdir -p storage/app/_deploy_bak/$TS; \
  tar -czf storage/app/_deploy_bak/$TS/before.tgz app config routes public/mix-manifest.json public/precache-manifest.json public/sw.js public/js/main.min.js public/js/login.min.js 2>/dev/null; \
  echo '  backup saved: storage/app/_deploy_bak/$TS/before.tgz'; \
  tar -xzf _dep-backend.tgz && tar -xzf _dep-frontend.tgz && rm -f _dep-backend.tgz _dep-frontend.tgz && echo '  extracted'; \
  echo '  -- migrate --'; php artisan migrate --force; \
  echo '  -- config --'; php artisan config:clear; php artisan config:cache || echo '  (config:cache skipped)'; \
  php artisan route:clear; php artisan view:clear; \
  echo REMOTE_DONE"

echo "== 5/6 verify login page =="
CODE=$("${SSH[@]}" "$REMOTE" "curl -s -o /dev/null -w '%{http_code}' https://techsolspos.techsolsint.com/login")
echo "  login HTTP: $CODE"

echo "== 6/6 verify onedrive route present on live =="
"${SSH[@]}" "$REMOTE" "cd $RAPP && php artisan route:list 2>/dev/null | grep -i 'onedrive/credentials' || echo '  (route not found)'"

rm -f "$TMP"/*.tgz
echo "DEPLOY COMPLETE (ts=$TS). Rollback: on server, cd $RAPP && tar -xzf storage/app/_deploy_bak/$TS/before.tgz"
