<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Live -> Local sale sync.
 *
 * `sync_origin` marks WHERE a sale was created so the cloud can serve ONLY cloud-made sales down
 * to the shops (and never send a shop's own sale back down to it):
 *   - 'cloud'   = created directly on the live site (flows DOWN to the company's devices)
 *   - 'desktop' = a shop sale replayed up via offline_sync (stays up; never re-sent down)
 *   - NULL      = legacy rows (treated as not-cloud -> never auto-pushed down)
 *
 * Indexed with (company_id, sync_origin, created_at) so the pull's "recent cloud sales for this
 * company" query is cheap. Lives on both DBs; the desktop uses it to tag its own replayed sales.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sales') && !Schema::hasColumn('sales', 'sync_origin')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->string('sync_origin', 10)->nullable()->index();
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('sales') && Schema::hasColumn('sales', 'sync_origin')) {
            Schema::table('sales', function (Blueprint $table) {
                $table->dropColumn('sync_origin');
            });
        }
    }
};
