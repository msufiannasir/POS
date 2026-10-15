<?php

namespace App\Http;

use Illuminate\Foundation\Http\Kernel as HttpKernel;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;

class Kernel extends HttpKernel
{
    /**
     * The application's global HTTP middleware stack.
     *
     * These middleware are run during every request to your application.
     *
     * @var array
     */


    protected $middlewarePriority = [
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\View\Middleware\ShareErrorsFromSession::class,
        \App\Http\Middleware\Authenticate::class,
        // \Modules\Store\Http\Middleware\Authenticate::class,
        \Illuminate\Routing\Middleware\ThrottleRequests::class,
        \Illuminate\Session\Middleware\AuthenticateSession::class,
        \Illuminate\Routing\Middleware\SubstituteBindings::class,
        \Illuminate\Auth\Middleware\Authorize::class,
        // \App\Http\Middleware\AddAuthHeader::class,
    ];

    protected $middleware = [
        // \App\Http\Middleware\TrustProxies::class,
        \App\Http\Middleware\CheckForMaintenanceMode::class,
        \Illuminate\Foundation\Http\Middleware\ValidatePostSize::class,
        \App\Http\Middleware\TrimStrings::class,
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::class,
        \App\Http\Middleware\SetSessionConfig::class,

    ];

    /**
     * The application's route middleware groups.
     *
     * @var array
     */
    protected $middlewareGroups = [
        'web' => [
            // DESKTOP-ONLY LOCK (desktop installs): refuse page loads that don't come from the
            // app's own window, so the POS can't be used in a plain browser at 127.0.0.1:8899.
            // Inert on cloud + when the lock is off; fail-open so it can never lock users out.
            \App\Http\Middleware\BlockBrowserAccess::class,
            // FIRST: if the DB is down, serve the static offline shell for page loads so the
            // POS boots offline even on a cold load (no service-worker dependency, no 500).
            \App\Http\Middleware\ServeOfflineWhenDbDown::class,
            \App\Http\Middleware\ResolveTenantFromDomain::class,
            \App\Http\Middleware\EncryptCookies::class,
            \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
            \Illuminate\Session\Middleware\StartSession::class,
            \Illuminate\View\Middleware\ShareErrorsFromSession::class,
            \App\Http\Middleware\VerifyCsrfToken::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            \Laravel\Passport\Http\Middleware\CreateFreshApiToken::class,
            \App\Http\Middleware\ResolveTenant::class,
            \App\Http\Middleware\EnsureCompanyActive::class,

        ],

        'store' => [
            // ... other middlewares
            'store.auth',
        ],

        'api' => [
            // 'throttle:api',
            // DESKTOP-ONLY LOCK (desktop installs): refuse API calls that don't come from the app
            // window. Inert on cloud + when off; fail-open. (The desktop→cloud sync is OUTBOUND,
            // so nothing legitimate hits this server except the window itself.)
            \App\Http\Middleware\BlockBrowserAccess::class,
            // DB WATCHDOG (desktop only): keep the bundled MariaDB up on every request so sales /
            // edits / deletes / sync always have a live database. No-op on the cloud + debounced.
            \App\Http\Middleware\EnsureDesktopDb::class,
            \Illuminate\Routing\Middleware\SubstituteBindings::class,
            // A desktop install's "desktop-*" sync token may only call the sync endpoints.
            \App\Http\Middleware\RestrictDesktopToken::class,
            // A paired phone's "Mobile Scanner*" token may only call the mobile companion endpoints.
            \App\Http\Middleware\ConfineMobileToken::class,
            \App\Http\Middleware\ResolveTenant::class,
            \App\Http\Middleware\EnsureCompanyActive::class,
            // Domain-authoritative check: on a verified custom domain, the logged-in
            // user's company must own that domain, else 403 (see EnforceDomainCompany).
            \App\Http\Middleware\EnforceDomainCompany::class,
            \App\Http\Middleware\EnsureFeatureEnabled::class,
        ],
    ];

    /**
     * The application's route middleware.
     *
     * These middleware may be assigned to groups or used individually.
     *
     * @var array
     */
    protected $routeMiddleware = [
        'auth' => \App\Http\Middleware\Authenticate::class,
        'store.auth' => \App\Http\Middleware\StoreAuthenticate::class,
        'auth.basic' => \Illuminate\Auth\Middleware\AuthenticateWithBasicAuth::class,
        'bindings' => \Illuminate\Routing\Middleware\SubstituteBindings::class,
        'cache.headers' => \Illuminate\Http\Middleware\SetCacheHeaders::class,
        'can' => \Illuminate\Auth\Middleware\Authorize::class,
        'guest' => \App\Http\Middleware\RedirectIfAuthenticated::class,
        'password.confirm' => \Illuminate\Auth\Middleware\RequirePassword::class,
        'signed' => \Illuminate\Routing\Middleware\ValidateSignature::class,
        'throttle' => \Illuminate\Routing\Middleware\ThrottleRequests::class,
        'verified' => \Illuminate\Auth\Middleware\EnsureEmailIsVerified::class,
        'Is_Active' => \App\Http\Middleware\Is_Active::class,
        'store.data' => \App\Http\Middleware\StoreDataMiddleware::class,
        'super_admin' => \App\Http\Middleware\EnsureSuperAdmin::class,
        'company_active' => \App\Http\Middleware\EnsureCompanyActive::class,
        'feature' => \App\Http\Middleware\EnsureFeatureEnabled::class,
        // LAN-only guard for the mobile scanner on a desktop install (inert on cloud).
        'mobile_lan' => \App\Http\Middleware\MobileLanGuard::class,

    ];
}
