<?php
/**
 * Post-migration setup for the live cutover. Run with:
 *   php artisan tinker --execute="require 'deploy/post_migrate.php';"
 *
 * EDIT the super-admin credentials below BEFORE running.
 */

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// ---- EDIT THESE ----
$SUPER_ADMIN_EMAIL    = 'superadmin@yourcompany.com';
$SUPER_ADMIN_PASSWORD = 'CHANGE_ME_NOW';       // set a strong password, then run
$SUPER_ADMIN_NAME     = 'Platform Admin';
// --------------------

echo "1) Clearing Company #1 invoice_prefix (keeps existing SL_/PR_/QT_ formats)\n";
DB::table('settings')->where('company_id', 1)->update(['invoice_prefix' => null]);

echo "2) Ensuring platform super-admin exists\n";
if ($SUPER_ADMIN_PASSWORD === 'CHANGE_ME_NOW') {
    echo "   !! ABORTED: edit deploy/post_migrate.php and set a real password first.\n";
    return;
}
$sa = User::where('email', $SUPER_ADMIN_EMAIL)->first();
if (!$sa) {
    $sa = User::create([
        'firstname'         => $SUPER_ADMIN_NAME,
        'lastname'          => '',
        'username'          => 'superadmin',
        'email'             => $SUPER_ADMIN_EMAIL,
        'password'          => Hash::make($SUPER_ADMIN_PASSWORD),
        'statut'            => 1,
        'role_id'           => 1,
        'is_all_warehouses' => 1,
        'company_id'        => null,   // NULL = platform super-admin
        'is_super_admin'    => 1,
    ]);
    echo "   created super-admin #{$sa->id} ({$SUPER_ADMIN_EMAIL})\n";
} else {
    $sa->update(['is_super_admin' => 1, 'company_id' => null]);
    echo "   promoted existing user #{$sa->id} to super-admin\n";
}

echo "3) Sanity counts\n";
echo "   companies: " . Company::count() . "\n";
echo "   users:     " . User::count() . "\n";
echo "   products:  " . DB::table('products')->count() . "\n";
echo "   sales:     " . DB::table('sales')->count() . "\n";
echo "Done.\n";
