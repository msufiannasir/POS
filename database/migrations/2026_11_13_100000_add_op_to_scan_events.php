<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Scan channel: an `op` on each queued scan so the phone can REMOVE a line from the till's open
 * bill (not just add). 'add' (default) = inject the product; 'remove' = take one off that line.
 * Lets the phone's "remove" button clear an item from BOTH the phone's sent-log and the till.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('scan_events', function (Blueprint $table) {
            $table->string('op', 10)->default('add')->after('qty');
        });
    }

    public function down(): void
    {
        Schema::table('scan_events', function (Blueprint $table) {
            $table->dropColumn('op');
        });
    }
};
