#!/usr/bin/env bash
# Post-migration verification for the multi-tenancy cutover.
# Usage: bash deploy/verify.sh <database>
set -uo pipefail

DB="${1:-elite_pos}"
MYSQL="/c/xampp/mysql/bin/mysql.exe"
q(){ "$MYSQL" -u root -N -e "$1"; }

fail=0
chk(){ # name  actual  expected(op)
  if [ "$2" = "$3" ]; then echo "  PASS  $1 ($2)"; else echo "  FAIL  $1 (got $2, want $3)"; fail=$((fail+1)); fi
}
chk_ge(){ if [ "$2" -ge "$3" ] 2>/dev/null; then echo "  PASS  $1 ($2)"; else echo "  FAIL  $1 (got $2, want >= $3)"; fail=$((fail+1)); fi; }

echo "=== Verifying multi-tenancy migration on '$DB' ==="

# schema present
chk "companies.slug column"        "$(q "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='$DB' AND table_name='companies' AND column_name='slug'")" 1
chk "users.company_id column"      "$(q "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='$DB' AND table_name='users' AND column_name='company_id'")" 1
chk "users.is_super_admin column"  "$(q "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='$DB' AND table_name='users' AND column_name='is_super_admin'")" 1
chk "settings.invoice_prefix col"  "$(q "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='$DB' AND table_name='settings' AND column_name='invoice_prefix'")" 1
chk "company_domains table"        "$(q "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$DB' AND table_name='company_domains'")" 1
chk_ge "tables tagged with company_id" "$(q "SELECT COUNT(*) FROM information_schema.columns WHERE table_schema='$DB' AND column_name='company_id'")" 60

# Company #1 exists
chk_ge "companies rows (Company #1 seeded)" "$(q "SELECT COUNT(*) FROM \`$DB\`.companies")" 1

# backfill: no tenant rows left NULL on key tables
for t in products sales purchases clients brands categories warehouses users; do
  chk "$t has no NULL company_id" "$(q "SELECT COUNT(*) FROM \`$DB\`.$t WHERE company_id IS NULL")" 0
done

# data preserved (row counts non-zero where expected)
chk_ge "products preserved" "$(q "SELECT COUNT(*) FROM \`$DB\`.products")" 1
chk_ge "sales preserved"    "$(q "SELECT COUNT(*) FROM \`$DB\`.sales")" 1

echo ""
if [ "$fail" -eq 0 ]; then echo ">>> ALL CHECKS PASSED <<<"; exit 0
else echo ">>> $fail CHECK(S) FAILED — investigate before continuing <<<"; exit 1; fi
