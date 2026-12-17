<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use App\Http\Controllers\BaseController;
use Modules\Store\Http\Controllers\StoreController;
use Laravel\passport\Passport;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
 */

//------------------------------------------------------------------\\
// Passport::routes();

Route::post('/login', [
    'uses' => 'Auth\LoginController@login',
    'middleware' => 'Is_Active',
]);

// PUBLIC signed invoice download — the link sent to the customer on WhatsApp. Generates the
// branded invoice PDF ON THE FLY and streams it as a download; NOTHING is stored on the server
// (keeps disk flat). No login needed; the signed URL (HMAC with the app key) authorises exactly
// this one sale, so other invoices can't be guessed/enumerated. Throttled against abuse.
// Registered BEFORE the SPA catch-all so it isn't swallowed by it.
Route::get('invoice/{sale}', [\App\Http\Controllers\SalesController::class, 'public_invoice'])
    ->name('public.sale_invoice')
    ->middleware(['signed', 'throttle:60,1'])
    ->where('sale', '[0-9]+');

// Impersonation runs on the WEB pipeline (same as /login) so the session cookie is
// encrypted consistently and CreateFreshApiToken mints the fresh laravel_token —
// making the identity switch seamless (no login page). Guarded by auth:api +
// super_admin; stop-impersonate is auth:api only (caller is the impersonated user).
Route::middleware(['auth:web', 'super_admin'])
    ->post('/super-admin/impersonate/{id}', 'SuperAdmin\CompanyController@impersonate');
Route::middleware(['auth:web'])
    ->post('/super-admin/stop-impersonate', 'SuperAdmin\CompanyController@stopImpersonate');
// Reliable impersonation status for the SPA banner (reads the web session's impersonator_id).
Route::middleware(['auth:web'])
    ->get('/super-admin/impersonation-status', 'SuperAdmin\CompanyController@impersonationStatus');

// OneDrive backup connect round-trip (browser redirect to Microsoft + callback). Runs on the WEB
// pipeline so the OAuth `state` lives in the session cookie. Super-admin only.
Route::middleware(['web', 'auth:web', 'super_admin'])->group(function () {
    Route::get('/super-admin/onedrive/connect',  'SuperAdmin\OneDriveAuthController@connect');
    Route::get('/super-admin/onedrive/callback', 'SuperAdmin\OneDriveAuthController@callback');
});

Route::get('password/find/{token}', 'PasswordResetController@find');


//------------------------------------------------------------------\\

$installed = Storage::disk('public')->exists('installed');

if ($installed === false) {
    Route::get('/setup', [
        'uses' => 'SetupController@viewCheck',
    ])->name('setup');

    Route::get('/setup/step-1', [
        'uses' => 'SetupController@viewStep1',
    ]);

    Route::post('/setup/step-2', [
        'as' => 'setupStep1', 'uses' => 'SetupController@setupStep1',
    ]);

    Route::post('/setup/testDB', [
        'as' => 'testDB', 'uses' => 'TestDbController@testDB',
    ]);

    Route::get('/setup/step-2', [
        'uses' => 'SetupController@viewStep2',
    ]);

    Route::get('/setup/step-3', [
        'uses' => 'SetupController@viewStep3',
    ]);

    Route::get('/setup/finish', function () {

        return view('setup.finishedSetup');
    });

    Route::get('/setup/getNewAppKey', [
        'as' => 'getNewAppKey', 'uses' => 'SetupController@getNewAppKey',
    ]);

    Route::get('/setup/getPassport', [
        'as' => 'getPassport', 'uses' => 'SetupController@getPassport',
    ]);

    Route::get('/setup/getMegrate', [
        'as' => 'getMegrate', 'uses' => 'SetupController@getMegrate',
    ]);

    Route::post('/setup/step-3', [
        'as' => 'setupStep2', 'uses' => 'SetupController@setupStep2',
    ]);

    Route::post('/setup/step-4', [
        'as' => 'setupStep3', 'uses' => 'SetupController@setupStep3',
    ]);

    Route::post('/setup/step-5', [
        'as' => 'setupStep4', 'uses' => 'SetupController@setupStep4',
    ]);

    Route::post('/setup/lastStep', [
        'as' => 'lastStep', 'uses' => 'SetupController@lastStep',
    ]);

    Route::get('setup/lastStep', function () {
        return redirect('/setup', 301);
    });

} else {
    Route::any('/setup/{vue}', function () {
        abort(403);
    });
}

//------------------------------------------------------------------\\

// Mobile companion scanner (plan Phase 2): PUBLIC shell so an UNPAIRED phone can load /m and pair
// via QR — it has no web session yet. The SPA authenticates itself on this route with the mobile
// Bearer token it gets from pairing (see MobilePairController + scan_mobile.vue); it never needs
// the web-session cookie the rest of the app uses.
Route::get('/m', function () {
    $installed = Storage::disk('public')->exists('installed');
    if ($installed === false) {
        return redirect('/setup');
    }
    $ModulesData = BaseController::get_Module_Info();
    return view('layouts.master', [
        'ModulesInstalled' => $ModulesData['ModulesInstalled'],
        'ModulesEnabled'   => $ModulesData['ModulesEnabled'],
    ]);
});

// Diagnostic: a bare file-upload page that posts to the SAME endpoint as the scanner
// (POST /api/mobile/proof) and prints the full server response / error on screen. Reuses the
// paired scanner's Bearer token from localStorage (same origin as /m). Public shell (no web session).
Route::get('/proof-test', function () {
    return view('proof_test');
});

// Customer self-scan price-check (plan: "see your bill"): PUBLIC shell so a customer's phone can
// load /cp with no account. The SPA page talks only to the public, read-only /api/shop/* endpoints
// using the shop QR token in the URL (#t=…); it never needs a web session.
Route::get('/cp', function () {
    $installed = Storage::disk('public')->exists('installed');
    if ($installed === false) {
        return redirect('/setup');
    }
    $ModulesData = BaseController::get_Module_Info();
    return view('layouts.master', [
        'ModulesInstalled' => $ModulesData['ModulesInstalled'],
        'ModulesEnabled'   => $ModulesData['ModulesEnabled'],
    ]);
});

Route::group(['middleware' => ['web', 'auth:web', 'Is_Active']], function () {

    Route::get('/login', function () {
        $installed = Storage::disk('public')->exists('installed');
        if ($installed === false) {
            return redirect('/setup');
        } else {
            return redirect('/login');
        }
    });


    Route::get('/{vue?}',
      function () {
        $installed = Storage::disk('public')->exists('installed');
        $ModulesData = BaseController::get_Module_Info();

        if ($installed === false) {
            return redirect('/setup');
        } else {
            return view('layouts.master' , [
                'ModulesInstalled' => $ModulesData['ModulesInstalled'],
                'ModulesEnabled' => $ModulesData['ModulesEnabled'],
            ]);
        }
    })->where('vue', '^(?!api|setup|update|update_database_module|password|module|store|online_store).*$');
 
});
   
    Auth::routes([
        'register' => false,
    ]);


//------------------------- -UPDATE ----------------------------------------\\

Route::group(['middleware' => ['web', 'auth:web', 'Is_Active']], function () {

    // SECURITY: runs migrations from module files host-wide — super-admin only.
    Route::get('update_database_module/{module_name}', 'ModuleSettingsController@update_database_module')->middleware('super_admin')->name('update_database_module');


    Route::get('/update', 'UpdateController@viewStep1');

    Route::get('/update/finish', function () {

        return view('update.finishedUpdate');
    });

    Route::post('/update/lastStep', [
        'as' => 'update_lastStep', 'uses' => 'UpdateController@lastStep',
    ]);

});


// Phase 2/5 multi-tenancy routes live in routes/api.php (the SPA calls them under /api).




