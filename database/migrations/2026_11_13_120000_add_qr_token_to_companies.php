<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer self-scan price-check (plan: "see your bill").
 *
 * One opaque QR token per shop. A customer scans the printed shop QR → a public price-check page
 * opens on their phone (/cp#t=<token>) where they can scan products to see prices + a running bill.
 * The token identifies only the SHOP (not a person); it is minted once and rotated only by the
 * super-admin (which invalidates the old printed QR).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (!Schema::hasColumn('companies', 'qr_token')) {
                $table->string('qr_token', 64)->nullable()->unique()->after('slug');
            }
        });

        // Default-OFF: the customer-facing price-check page must be opt-in. Seed a super-admin-scope
        // "disabled" row for every existing shop so the feature starts off until the super-admin
        // grants it in Feature Control. Safe no-op if the row already exists / the table is absent.
        try {
            if (Schema::hasTable('company_features')) {
                $now = now();
                $ids = \Illuminate\Support\Facades\DB::table('companies')->pluck('id');
                foreach ($ids as $cid) {
                    $exists = \Illuminate\Support\Facades\DB::table('company_features')
                        ->where('company_id', $cid)->where('feature', 'customer_pricecheck')->exists();
                    if (!$exists) {
                        \Illuminate\Support\Facades\DB::table('company_features')->insert([
                            'company_id' => $cid,
                            'feature'    => 'customer_pricecheck',
                            'scope'      => 'superadmin',
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                }
            }
        } catch (\Throwable $e) {
            // Seeding is best-effort — never fail the migration over the default-off convenience.
        }
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table) {
            if (Schema::hasColumn('companies', 'qr_token')) {
                $table->dropUnique(['qr_token']);
                $table->dropColumn('qr_token');
            }
        });
    }
};
