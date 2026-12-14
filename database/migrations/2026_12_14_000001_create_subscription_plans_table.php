<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

/**
 * Database-backed subscription plans (super-admin "Plans" manager). Seeded from config/plans.php
 * so existing behaviour is preserved; the app then reads plans from this table (App\Support\Plans)
 * with config as a fallback.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('subscription_plans')) return;

        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();                 // basic / max / pro / custom slug
            $table->string('name');
            $table->string('tagline')->nullable();
            $table->string('price_label')->nullable();        // display label e.g. "Free", "Popular"
            $table->integer('price_monthly')->default(0);     // PKR / month
            $table->integer('price_monthly_usd')->default(0); // USD / month
            $table->string('currency', 8)->default('PKR');
            $table->integer('seat_limit')->default(1);
            $table->integer('storage_gb')->default(5);
            $table->string('backup_mode')->default('local_manual');
            $table->boolean('daily_local_backup')->default(false);
            $table->boolean('cloud_backup')->default(false);
            $table->integer('cloud_retention_days')->nullable();
            $table->boolean('all_features')->default(false);  // true = unlock the entire catalogue
            $table->json('features')->nullable();             // array of feature keys (when not all)
            $table->json('included')->nullable();             // display bullets
            $table->json('excluded')->nullable();
            $table->boolean('is_popular')->default(false);
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        // Seed from config/plans.php so the three built-in plans exist with identical values.
        $order = 0;
        foreach ((array) config('plans.plans', []) as $key => $def) {
            $features = $def['features'] ?? [];
            $all = ($features === '*');
            DB::table('subscription_plans')->insert([
                'key'                  => $key,
                'name'                 => $def['name'] ?? ucfirst($key),
                'tagline'              => $def['tagline'] ?? null,
                'price_label'          => $def['price'] ?? null,
                'price_monthly'        => (int) ($def['price_monthly'] ?? 0),
                'price_monthly_usd'    => (int) ($def['price_monthly_usd'] ?? 0),
                'currency'             => $def['currency'] ?? 'PKR',
                'seat_limit'           => (int) ($def['seat_limit'] ?? 1),
                'storage_gb'           => (int) ($def['storage_gb'] ?? 5),
                'backup_mode'          => $def['backup_mode'] ?? 'local_manual',
                'daily_local_backup'   => !empty($def['daily_local_backup']),
                'cloud_backup'         => !empty($def['cloud_backup']),
                'cloud_retention_days' => $def['cloud_retention_days'] ?? null,
                'all_features'         => $all,
                'features'             => json_encode($all ? [] : array_values((array) $features)),
                'included'             => json_encode(array_values((array) ($def['included'] ?? []))),
                'excluded'             => json_encode(array_values((array) ($def['excluded'] ?? []))),
                'is_popular'           => ($key === 'max'),
                'sort_order'           => $order++,
                'is_active'            => true,
                'created_at'           => now(),
                'updated_at'           => now(),
            ]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_plans');
    }
};
