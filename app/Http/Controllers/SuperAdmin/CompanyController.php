<?php

namespace App\Http\Controllers\SuperAdmin;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\CompanyDomain;
use App\Models\LicenseKey;
use App\Models\User;
use App\Services\CompanyOnboardingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Phase 2 — the platform super-admin panel for managing tenants.
 * All routes are guarded by the `super_admin` middleware.
 */
class CompanyController extends Controller
{
    /**
     * The domain company subdomains are built under.
     *
     * Prefer the configured PLATFORM_DOMAIN (e.g. "techsolsint.com") so every generated
     * subdomain is a clean "<name>.techsolsint.com" — regardless of which host the
     * super-admin happens to be operating from. (Operating from
     * techsolspos.techsolsint.com must NOT produce "<name>.techsolspos.techsolsint.com".)
     * Falls back to the current request host, then a safe default, when the env is unset.
     */
    private function platformDomain(): string
    {
        // config() (not env()) so it still works after `php artisan config:cache`.
        $configured = trim((string) config('app.platform_domain', ''));
        if ($configured !== '') {
            return ltrim($configured, '.');
        }
        return request()->getHost() ?: 'pos.com';
    }

    /**
     * List every company with a few cross-tenant stats.
     * (Intentionally unscoped — the super-admin sees all companies.)
     */
    public function index()
    {
        // Keep the storage meter fresh WITHOUT a cron: recompute every shop's usage snapshot at
        // most once per calendar day when this panel is opened (the Hostinger crontab is empty, so
        // the scheduled `storage:recompute` never fires on its own). Cache-debounced so a repeat
        // load the same day is a no-op, and fully guarded so it can never slow or break the panel.
        try {
            if (\Illuminate\Support\Facades\Cache::add('sa_storage_recompute:' . now()->toDateString(), 1, now()->endOfDay())) {
                foreach (Company::withoutGlobalScopes()->whereNull('deleted_at')->pluck('id') as $cid) {
                    \App\Support\StorageMeter::recompute((int) $cid);
                }
            }
        } catch (\Throwable $e) { /* never let the meter break the panel */ }

        $companies = Company::query()
            ->select('companies.*')
            ->selectSub(fn ($q) => $q->from('users')->whereColumn('users.company_id', 'companies.id')->selectRaw('count(*)'), 'users_count')
            ->selectSub(fn ($q) => $q->from('products')->whereColumn('products.company_id', 'companies.id')->selectRaw('count(*)'), 'products_count')
            ->selectSub(fn ($q) => $q->from('sales')->whereColumn('sales.company_id', 'companies.id')->selectRaw('count(*)'), 'sales_count')
            // Each tenant's selling currency (settings.currency_id -> currencies).
            // Raw builder subquery, so no tenant scope interferes.
            ->selectSub(fn ($q) => $q->from('settings')
                ->join('currencies', 'currencies.id', '=', 'settings.currency_id')
                ->whereColumn('settings.company_id', 'companies.id')
                ->selectRaw('currencies.symbol')->limit(1), 'currency_symbol')
            // The site's primary link to hand the customer (prefer is_primary, then a
            // verified one). Null when the domains table/record doesn't exist yet.
            ->selectSub(fn ($q) => $q->from('company_domains')
                ->whereColumn('company_domains.company_id', 'companies.id')
                ->orderByDesc('is_primary')
                ->orderByRaw('verified_at IS NULL')
                ->orderBy('id')
                ->selectRaw('domain')->limit(1), 'primary_domain')
            ->orderBy('id')
            ->get();

        // Latest backup per company (one query, no N+1) for the "Backup health" column.
        $lastBackups = [];
        try {
            if (\Illuminate\Support\Facades\Schema::hasTable('company_backups')) {
                $latestIds = DB::table('company_backups')->selectRaw('MAX(id) as id')
                    ->groupBy('company_id')->pluck('id');
                $lastBackups = DB::table('company_backups')->whereIn('id', $latestIds)
                    ->get(['company_id', 'status', 'finished_at', 'size_mb'])
                    ->keyBy('company_id');
            }
        } catch (\Throwable $e) { /* table missing pre-migration */ }

        // Append the SaaS command-center fields each row needs: storage usage snapshot
        // (used/limit/remaining/%), effective seat limit, the plan's monthly price, subscription
        // state, and backup health.
        $rows = $companies->map(function (Company $c) use ($lastBackups) {
            $arr          = $c->toArray();
            $meta         = $c->planMeta();
            $arr['storage']            = \App\Support\StorageMeter::summary($c);
            $arr['seat_limit']         = $c->seatLimit();
            $arr['plan_price_monthly'] = (int) ($meta['price_monthly'] ?? 0);
            $arr['plan_currency']      = $meta['currency'] ?? 'PKR';
            $arr['subscription']       = \App\Support\Subscription::info($c);
            $lb = $lastBackups[$c->id] ?? null;
            $arr['backup_health']      = $lb->status ?? 'none';
            $arr['backup_last_at']     = $lb->finished_at ?? null;
            return $arr;
        });

        return response()->json([
            'companies'       => $rows,
            'platform_domain' => $this->platformDomain(),
        ]);
    }

    /**
     * Super-admin "Increase storage": set a per-shop storage limit override (in MB).
     * Null/0 resets to the plan default. Logged for audit.
     */
    public function setStorageLimit(Request $request, $id)
    {
        $data = $request->validate([
            'storage_limit_mb' => 'nullable|integer|min:0|max:' . (1024 * 1024 * 1024), // up to 1 PB
        ]);
        $company = Company::withoutGlobalScopes()->findOrFail($id);
        $company->storage_limit_mb = $data['storage_limit_mb'] ?: null;
        $company->save();

        \App\Models\ActivityLog::record(
            'company.storage_limit',
            'Set storage limit for ' . $company->name . ' to ' .
                (is_null($company->storage_limit_mb) ? 'plan default' : \App\Support\StorageMeter::human((int) $company->storage_limit_mb)),
            'company', $company->id, true
        );

        return response()->json([
            'success' => true,
            'storage' => \App\Support\StorageMeter::summary($company->refresh()),
        ]);
    }

    /**
     * Super-admin "Refresh usage": recompute one shop's storage snapshot on demand.
     */
    public function recomputeStorage($id)
    {
        $company = Company::withoutGlobalScopes()->findOrFail($id);
        \App\Support\StorageMeter::recompute((int) $company->id);
        return response()->json([
            'success' => true,
            'storage' => \App\Support\StorageMeter::summary($company->refresh()),
        ]);
    }

    /**
     * Create a new tenant via the onboarding service.
     */
    public function store(Request $request, CompanyOnboardingService $onboarding)
    {
        $data = $request->validate([
            'company_name'   => 'required|string|max:191',
            'owner_email'    => 'required|email|unique:users,email',
            'owner_password' => 'required|string|min:8',
            'owner_firstname'=> 'nullable|string|max:191',
            'owner_lastname' => 'nullable|string|max:191',
            'owner_username' => 'nullable|string|max:191|unique:users,username',
            // Full domain, typed by the super-admin (may include dots, e.g. mycompany.com
            // or shop.localhost). Dots allowed; stored as-is. Blank = auto-generate.
            // This backend rule is authoritative — the frontend only sanitizes for UX.
            'slug'           => 'nullable|string|max:191|regex:/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/|unique:companies,slug',
            // Subscription wizard (step 2/3). All optional — a plain create (no wizard) still works.
            'plan'            => 'nullable|string|in:' . implode(',', array_keys(config('plans.plans', []))),
            'is_trial'        => 'nullable|boolean',
            'onedrive_folder' => 'nullable|string|max:512',
            // Owner / shop phone — required; stored on settings.CompanyPhone by the onboarding service.
            'company_phone'   => 'required|string|max:40',
        ], [
            'slug.regex'  => 'Domain may contain only lowercase letters, numbers, dots and hyphens.',
            'slug.unique' => 'That domain is already taken.',
        ]);

        // Pull the wizard-only fields out before onboarding (which expects just the shop/owner data).
        $plan           = $request->input('plan', 'basic');
        $isTrial        = (bool) $request->input('is_trial', false);
        $onedriveFolder = $request->input('onedrive_folder');
        unset($data['plan'], $data['is_trial'], $data['onedrive_folder']);

        // Blank domain -> let the onboarding service auto-generate one.
        if (empty($data['slug'])) {
            unset($data['slug']);
        } elseif (\Illuminate\Support\Facades\Schema::hasTable('company_domains')) {
            // Authoritative uniqueness: a typed full domain must not already belong to
            // any company's domain record (mirrors update()'s guard).
            $taken = DB::table('company_domains')->where('domain', $data['slug'])->exists();
            if ($taken) {
                return response()->json(['message' => 'That domain is already taken.'], 422);
            }
        }

        // Give the onboarding service the current platform host so an auto-generated
        // subdomain uses the domain the site is actually served on (not a stale env).
        $data['platform_domain'] = $this->platformDomain();

        $company = $onboarding->create($data);

        // Apply the chosen subscription plan: store plan + trial/renewal dates + backup mode,
        // and seed the plan's feature preset (disable every feature the plan doesn't include).
        try {
            $this->applyPlanToCompany($company, $plan, $isTrial, $onedriveFolder);
        } catch (\Throwable $e) {
            \Log::warning('Plan setup failed for company ' . $company->id . ': ' . $e->getMessage());
        }

        // Assign this new site a UNIQUE local DB port (reusing a freed one if available) so its
        // single-file installer never collides with another single-site app on the same PC.
        try {
            \App\Support\PortAllocator::allocate($company->id);
        } catch (\Throwable $e) {
            \Log::warning('Port allocation failed for company ' . $company->id . ': ' . $e->getMessage());
        }

        // Auto-prepare this new site's SINGLE-FILE desktop installer in the background, so it
        // lands in the downloads folder ready to hand out (add a site online -> its one-click
        // installer builds itself, with a live timer in the UI). Detached + non-fatal — the
        // ~12 min compile never blocks creation.
        try {
            \App\Support\DesktopBuilder::queueFull($company->id);
        } catch (\Throwable $e) {
            \Log::warning('Desktop auto-build could not start for company ' . $company->id . ': ' . $e->getMessage());
        }

        return response()->json([
            'message' => 'Company created.',
            'company' => $company,
        ], 201);
    }

    /**
     * Apply a subscription plan to a freshly-created company:
     *  - store plan, trial flag, trial/subscription end dates and backup mode;
     *  - seed the plan's feature preset by writing a DISABLED company_features row
     *    (scope=superadmin) for every catalogue feature the plan does NOT include —
     *    the exact mechanism Feature Control uses, so plans and manual toggles compose.
     */
    private function applyPlanToCompany(Company $company, string $plan, bool $isTrial, ?string $onedriveFolder): void
    {
        $plans = config('plans.plans', []);
        $def   = $plans[$plan] ?? ($plans['basic'] ?? null);
        if (!$def) return;

        // Dates: a trial sets trial_ends_at; a paid plan sets subscription_ends_at (1 month).
        $trialDays = (int) config('plans.trial_days', 14);
        $trialEnds = $isTrial ? now()->addDays($trialDays)->toDateString() : null;
        $subEnds   = $isTrial ? null : now()->addMonth()->toDateString();

        // Persist plan columns (guarded: skip silently if the migration hasn't run yet).
        $S = \Illuminate\Support\Facades\Schema::class;
        $cols = [];
        if ($S::hasColumn('companies', 'plan'))                 $cols['plan'] = $plan;
        if ($S::hasColumn('companies', 'is_trial'))             $cols['is_trial'] = $isTrial ? 1 : 0;
        if ($S::hasColumn('companies', 'trial_ends_at'))        $cols['trial_ends_at'] = $trialEnds;
        if ($S::hasColumn('companies', 'subscription_ends_at')) $cols['subscription_ends_at'] = $subEnds;
        if ($S::hasColumn('companies', 'backup_mode'))          $cols['backup_mode'] = $def['backup_mode'] ?? null;
        if ($S::hasColumn('companies', 'onedrive_folder'))      $cols['onedrive_folder'] = $onedriveFolder ?: null;
        if ($cols) {
            DB::table('companies')->where('id', $company->id)->update($cols);
        }

        $this->seedPlanFeatures($company->id, $plan);
    }

    /**
     * Seed a plan's feature preset: write a DISABLED company_features row (scope=superadmin) for
     * every catalogue feature the plan does NOT include. Rewrites only the super-admin's own rows,
     * so manual Feature-Control toggles (other scopes) compose on top. Reused by create + change-plan.
     */
    private function seedPlanFeatures(int $companyId, string $plan): void
    {
        $plans = config('plans.plans', []);
        $def   = $plans[$plan] ?? ($plans['basic'] ?? null);
        if (!$def) return;

        $catalog = array_keys(config('features', []));
        $granted = ($def['features'] ?? []) === '*'
            ? $catalog
            : array_values(array_intersect($catalog, (array) ($def['features'] ?? [])));
        $disabled = array_values(array_diff($catalog, $granted));

        DB::transaction(function () use ($companyId, $disabled) {
            DB::table('company_features')->where('company_id', $companyId)->where('scope', 'superadmin')->delete();
            if (!empty($disabled)) {
                $now  = now();
                $rows = array_map(fn ($k) => [
                    'company_id' => $companyId,
                    'feature'    => $k,
                    'scope'      => 'superadmin',
                    'created_at' => $now,
                    'updated_at' => $now,
                ], $disabled);
                DB::table('company_features')->insert($rows);
            }
        });
    }

    /**
     * Super-admin "Renew / Extend / Change plan" (Phase 3). Writes subscription_ends_at so an
     * expired shop unlocks (the new date syncs down to its desktop on reconnect).
     *  - plan   (optional) : switch plan → re-seed its feature preset + backup_mode.
     *  - months (optional) : extend subscription_ends_at by N months from max(now, current end).
     *  - ends_at(optional) : set an explicit end date instead.
     * Clears is_trial (a renewal makes it a paid subscription).
     */
    public function renewSubscription(Request $request, $id)
    {
        $data = $request->validate([
            'plan'    => 'nullable|string|in:' . implode(',', array_keys(config('plans.plans', []))),
            'months'  => 'nullable|integer|min:1|max:120',
            'ends_at' => 'nullable|date',
            'extend'  => 'nullable|boolean',   // only extend the expiry when explicitly asked
        ]);
        $company = Company::withoutGlobalScopes()->findOrFail($id);

        // Change plan first (re-seed features + backup_mode) if requested.
        if (!empty($data['plan']) && $data['plan'] !== $company->plan) {
            $def = config('plans.plans.' . $data['plan'], []);
            $company->plan        = $data['plan'];
            $company->backup_mode = $def['backup_mode'] ?? $company->backup_mode;
            $this->seedPlanFeatures((int) $company->id, $data['plan']);
        }

        // Extend the subscription ONLY when asked (the modal's "Also extend" toggle) or when an
        // explicit end date is given. A plan switch on its own leaves the current expiry untouched —
        // so changing the plan several times no longer stacks days onto the renewal date.
        $extend = !empty($data['extend']) || !empty($data['ends_at']);
        $newEnd = null;
        if ($extend) {
            if (!empty($data['ends_at'])) {
                $newEnd = \Carbon\Carbon::parse($data['ends_at']);
            } else {
                $months  = (int) ($data['months'] ?? 1);
                $current = $company->subscription_ends_at ? \Carbon\Carbon::parse($company->subscription_ends_at) : null;
                $base    = ($current && $current->isFuture()) ? $current : now();
                $newEnd  = $base->copy()->addMonths($months);
            }
            $company->subscription_ends_at = $newEnd->toDateString();
            $company->is_trial = false;
        }

        $company->save();

        \App\Models\ActivityLog::record(
            $extend ? 'company.subscription_renew' : 'company.plan_change',
            $extend
                ? 'Renewed ' . $company->name . ' (' . ($company->plan ?: 'basic') . ') until ' . $newEnd->toDateString()
                : 'Changed ' . $company->name . ' plan to ' . ($company->plan ?: 'basic') . ' (expiry unchanged)',
            'company', $company->id, true
        );

        return response()->json([
            'success'      => true,
            'subscription' => \App\Support\Subscription::info($company->refresh()),
        ]);
    }

    /**
     * Cancel a paid subscription: downgrade the site to the Basic (free) plan, clear the
     * renewal/trial dates, and re-seed the Basic feature preset. Reversible — a super-admin can
     * set a paid plan again at any time via renewSubscription(). Logged for audit.
     */
    public function cancelSubscription($id)
    {
        $company = Company::withoutGlobalScopes()->findOrFail($id);
        $S = \Illuminate\Support\Facades\Schema::class;

        $company->plan = 'basic';
        $company->backup_mode = config('plans.plans.basic.backup_mode', $company->backup_mode);
        if ($S::hasColumn('companies', 'subscription_ends_at')) $company->subscription_ends_at = null;
        if ($S::hasColumn('companies', 'trial_ends_at'))        $company->trial_ends_at = null;
        if ($S::hasColumn('companies', 'is_trial'))             $company->is_trial = false;
        $company->save();

        // Re-seed Basic's feature preset (disables every feature not in Basic).
        $this->seedPlanFeatures((int) $company->id, 'basic');

        \App\Models\ActivityLog::record(
            'company.subscription_cancel',
            'Cancelled subscription for ' . $company->name . ' — downgraded to Basic (free)',
            'company', $company->id, true
        );

        return response()->json([
            'success'      => true,
            'subscription' => \App\Support\Subscription::info($company->refresh()),
        ]);
    }

    /**
     * Show a single company's detail (for the "click the name" panel).
     */
    public function show($id)
    {
        $company = Company::query()
            ->select('companies.*')
            ->selectSub(fn ($q) => $q->from('users')->whereColumn('users.company_id', 'companies.id')->selectRaw('count(*)'), 'users_count')
            ->selectSub(fn ($q) => $q->from('products')->whereColumn('products.company_id', 'companies.id')->selectRaw('count(*)'), 'products_count')
            ->selectSub(fn ($q) => $q->from('sales')->whereColumn('sales.company_id', 'companies.id')->selectRaw('count(*)'), 'sales_count')
            ->findOrFail($id);

        // The company's current primary subdomain (so the edit modal can show/edit it).
        $primaryDomain = \Illuminate\Support\Facades\Schema::hasTable('company_domains')
            ? DB::table('company_domains')->where('company_id', $id)->where('type', 'subdomain')->value('domain')
            : null;

        // Append the same SaaS command-center fields the list shows, so the full site page can
        // render subscription / storage / backup without a second request.
        $arr  = $company->toArray();
        $meta = $company->planMeta();
        $arr['storage']            = \App\Support\StorageMeter::summary($company);
        $arr['seat_limit']         = $company->seatLimit();
        $arr['plan_price_monthly'] = (int) ($meta['price_monthly'] ?? 0);
        $arr['plan_currency']      = $meta['currency'] ?? 'PKR';
        $arr['subscription']       = \App\Support\Subscription::info($company);
        $lastBackup = \Illuminate\Support\Facades\Schema::hasTable('company_backups')
            ? DB::table('company_backups')->where('company_id', $id)->orderByDesc('id')->first()
            : null;
        $arr['backup_health']  = $lastBackup->status ?? 'none';
        $arr['backup_last_at'] = $lastBackup->finished_at ?? null;
        $arr['primary_domain'] = $primaryDomain;

        return response()->json([
            'company'         => $arr,
            'primary_domain'  => $primaryDomain,
            'platform_domain' => $this->platformDomain(),
        ]);
    }

    /**
     * Update a company's editable details.
     */
    public function update(Request $request, $id)
    {
        $company = Company::findOrFail($id);

        $data = $request->validate([
            'name'    => 'required|string|max:191',
            // Full domain, typed by the super-admin (may include dots, e.g. mycompany.com).
            'slug'    => 'required|string|max:191|regex:/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/|unique:companies,slug,' . $id,
            'email'   => 'nullable|email|max:191',
            'phone'   => 'nullable|string|max:191',
            'country' => 'nullable|string|max:191',
        ], [
            'slug.regex' => 'Domain may contain only lowercase letters, numbers, dots and hyphens.',
        ]);

        // The typed value IS the full domain — stored as-is (no suffix appended).
        $newDomain = $data['slug'];
        $hasDomains = \Illuminate\Support\Facades\Schema::hasTable('company_domains');

        if ($hasDomains) {
            // The subdomain must not already belong to a DIFFERENT company.
            $taken = DB::table('company_domains')->where('domain', $newDomain)
                ->where('company_id', '<>', $company->id)->exists();
            if ($taken) {
                return response()->json(['message' => 'That subdomain is already taken.'], 422);
            }
        }

        $company->update($data);

        if ($hasDomains) {
            $sub = DB::table('company_domains')->where('company_id', $company->id)->where('type', 'subdomain')->first();
            if ($sub) {
                DB::table('company_domains')->where('id', $sub->id)->update(['domain' => $newDomain, 'updated_at' => now()]);
            } else {
                DB::table('company_domains')->insert([
                    'company_id' => $company->id, 'domain' => $newDomain, 'type' => 'subdomain',
                    'is_primary' => 1, 'verified_at' => now(), 'ssl_status' => 'issued',
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }

        return response()->json([
            'message'        => 'Company updated.',
            'company'        => $company->fresh(),
            'primary_domain' => $newDomain,
        ]);
    }

    // ===================== Custom-domain management (super-admin) =====================
    // Lets the platform super-admin attach / verify / remove custom domains for ANY
    // company, straight from the panel. Mirrors CompanyDomainController but takes an
    // explicit company id instead of the caller's own company.

    /** List a company's domains. */
    public function domains($id)
    {
        Company::findOrFail($id);
        $domains = CompanyDomain::where('company_id', $id)->orderByDesc('is_primary')->orderBy('id')->get();
        return response()->json(['domains' => $domains]);
    }

    /** Add a custom domain to a company → returns the DNS records to create. */
    public function addDomain(Request $request, $id)
    {
        $company = Company::findOrFail($id);

        $data = $request->validate([
            'domain' => 'required|string|max:191|regex:/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/|unique:company_domains,domain',
        ], [
            'domain.regex'  => 'Enter a valid domain (lowercase letters, numbers, dots and hyphens).',
            'domain.unique' => 'That domain is already registered to a company.',
        ]);

        $token = 'eliteposapp-verify=' . Str::random(32);

        $domain = CompanyDomain::create([
            'company_id'         => $company->id,
            'domain'             => strtolower($data['domain']),
            'type'               => 'custom',
            'is_primary'         => 0,
            'verification_token' => $token,
            'verified_at'        => null,
            'ssl_status'         => 'pending',
        ]);

        return response()->json([
            'message'          => 'Domain added. Point DNS + verify to activate.',
            'domain'           => $domain,
            'dns_instructions' => [
                'TXT' => ['host' => '@', 'value' => $token],
                'A'   => ['host' => '@', 'value' => '<your server public IP>'],
            ],
        ], 201);
    }

    /** Verify a company's domain via a real DNS TXT lookup. */
    public function verifyDomain(Request $request, $id, $domainId)
    {
        $domain = CompanyDomain::where('company_id', $id)->findOrFail($domainId);

        $expected = $domain->verification_token;
        $found = false;
        $records = @dns_get_record($domain->domain, DNS_TXT);
        if (is_array($records)) {
            foreach ($records as $r) {
                if (isset($r['txt']) && trim($r['txt']) === $expected) { $found = true; break; }
            }
        }

        if (!$found) {
            return response()->json([
                'verified' => false,
                'message'  => 'TXT record not found yet. DNS can take minutes to a few hours to propagate.',
            ], 422);
        }

        $this->markDomainVerified($domain);
        return response()->json(['verified' => true, 'message' => "Domain {$domain->domain} verified.", 'domain' => $domain->fresh()]);
    }

    /** Mark a domain live WITHOUT a real DNS check (operator override / local testing). Non-production only. */
    public function forceVerifyDomain(Request $request, $id, $domainId)
    {
        abort_if(app()->environment('production'), 403, 'Force-verify is disabled in production — use DNS verification.');
        $domain = CompanyDomain::where('company_id', $id)->findOrFail($domainId);
        $this->markDomainVerified($domain);
        return response()->json(['verified' => true, 'message' => "Domain {$domain->domain} marked verified (dev).", 'domain' => $domain->fresh()]);
    }

    /** Remove a company's domain. */
    public function deleteDomain($id, $domainId)
    {
        $domain = CompanyDomain::where('company_id', $id)->findOrFail($domainId);
        $domain->delete();
        return response()->json(['message' => 'Domain removed.']);
    }

    private function markDomainVerified(CompanyDomain $domain): void
    {
        // Promote to the company's primary verified domain.
        CompanyDomain::where('company_id', $domain->company_id)->update(['is_primary' => 0]);
        $domain->update(['verified_at' => now(), 'is_primary' => 1, 'ssl_status' => 'issued']);
    }

    /** Suspend a tenant — all its users are locked out on next request. */
    public function suspend($id)
    {
        $company = Company::findOrFail($id);
        $company->update(['is_active' => 0]);

        return response()->json(['message' => "Company #{$id} suspended."]);
    }

    /** Re-activate a suspended tenant. */
    public function activate($id)
    {
        $company = Company::findOrFail($id);
        $company->update(['is_active' => 1]);

        return response()->json(['message' => "Company #{$id} activated."]);
    }

    /** Enable/disable offline mode for a tenant (per-company, applies to all its users). */
    public function setOfflineEnabled(Request $request, $id)
    {
        if (!\Illuminate\Support\Facades\Schema::hasColumn('companies', 'offline_enabled')) {
            return response()->json(['message' => 'Offline toggle is not available yet (migration not run on this database).'], 422);
        }
        $company = Company::findOrFail($id);
        $enabled = $request->boolean('offline_enabled') ? 1 : 0;
        $company->update(['offline_enabled' => $enabled]);

        return response()->json([
            'message'         => 'Offline mode ' . ($enabled ? 'enabled' : 'disabled') . " for company #{$id}.",
            'offline_enabled' => $enabled,
        ]);
    }

    // ---------------- Per-site + per-device license keys ----------------

    /** Guard: the license_keys table / require_activation column must exist (post-migration). */
    private function licensingReady(): bool
    {
        return Schema::hasTable('license_keys') && Schema::hasColumn('companies', 'require_activation');
    }

    /** Shape a key row for the super-admin table. */
    private function keyRow(LicenseKey $k): array
    {
        return [
            'id'            => $k->id,
            'key'           => $k->key,
            'status'        => $k->status,                       // unused | active | blocked
            'device_label'  => $k->device_label,
            'fingerprint'   => $k->device_fingerprint ? substr($k->device_fingerprint, 0, 12) . '…' : null,
            'activated_at'  => optional($k->activated_at)->toDateTimeString(),
            'last_seen_at'  => optional($k->last_seen_at)->toDateTimeString(),
            'blocked_at'    => optional($k->blocked_at)->toDateTimeString(),
            'notes'         => $k->notes,
            'created_at'    => optional($k->created_at)->toDateTimeString(),
        ];
    }

    /** Turn licensing ON/OFF for a site. OFF (default) = installs run with no key (back-compat). */
    public function setRequireActivation(Request $request, $id)
    {
        if (!$this->licensingReady()) {
            return response()->json(['message' => 'Licensing is not available yet (migration not run on this database).'], 422);
        }
        $company = Company::findOrFail($id);
        $on = $request->boolean('require_activation') ? 1 : 0;
        $company->update(['require_activation' => $on]);

        return response()->json([
            'message'            => 'Licensing ' . ($on ? 'enabled' : 'disabled') . " for company #{$id}.",
            'require_activation' => $on,
        ]);
    }

    /** List every license key for a site (+ the require_activation flag + a status tally). */
    public function licenseKeys($id)
    {
        if (!$this->licensingReady()) {
            return response()->json(['message' => 'Licensing is not available yet (migration not run on this database).'], 422);
        }
        $company = Company::findOrFail($id);

        $keys = LicenseKey::where('company_id', $company->id)->orderByDesc('id')->get();

        return response()->json([
            'require_activation' => (bool) $company->require_activation,
            'counts'             => [
                'total'   => $keys->count(),
                'unused'  => $keys->where('status', 'unused')->count(),
                'active'  => $keys->where('status', 'active')->count(),
                'blocked' => $keys->where('status', 'blocked')->count(),
            ],
            'keys' => $keys->map(fn ($k) => $this->keyRow($k))->values(),
        ]);
    }

    /** Generate one or more fresh unused keys for a site. */
    public function generateLicenseKey(Request $request, $id)
    {
        if (!$this->licensingReady()) {
            return response()->json(['message' => 'Licensing is not available yet (migration not run on this database).'], 422);
        }
        $company = Company::findOrFail($id);

        $count = (int) $request->input('count', 1);
        $count = max(1, min($count, 50)); // sane bounds
        $notes = mb_substr(trim((string) $request->input('notes', '')), 0, 255) ?: null;
        $by    = optional($request->user())->id;

        $created = [];
        for ($i = 0; $i < $count; $i++) {
            $created[] = LicenseKey::create([
                'company_id' => $company->id,
                'key'        => LicenseKey::generateUniqueKey(),
                'status'     => 'unused',
                'created_by' => $by,
                'notes'      => $notes,
            ]);
        }

        return response()->json([
            'message' => $count . ' key' . ($count === 1 ? '' : 's') . ' generated.',
            'keys'    => array_map(fn ($k) => $this->keyRow($k), $created),
        ]);
    }

    /** Block a key — the device locks on its next online check. */
    public function blockLicenseKey($id, $keyId)
    {
        if (!$this->licensingReady()) {
            return response()->json(['message' => 'Licensing is not available yet.'], 422);
        }
        $key = LicenseKey::where('company_id', (int) $id)->where('id', (int) $keyId)->firstOrFail();
        $key->update(['status' => 'blocked', 'blocked_at' => now()]);

        return response()->json(['message' => 'Key blocked.', 'key' => $this->keyRow($key->fresh())]);
    }

    /** Unblock a key — restores it to active (if a device is bound) or unused. */
    public function unblockLicenseKey($id, $keyId)
    {
        if (!$this->licensingReady()) {
            return response()->json(['message' => 'Licensing is not available yet.'], 422);
        }
        $key = LicenseKey::where('company_id', (int) $id)->where('id', (int) $keyId)->firstOrFail();
        $key->update([
            'status'     => $key->device_fingerprint ? 'active' : 'unused',
            'blocked_at' => null,
        ]);

        return response()->json(['message' => 'Key unblocked.', 'key' => $this->keyRow($key->fresh())]);
    }

    /** Permanently delete a key (e.g. generated by mistake). The bound device will need a new key. */
    public function destroyLicenseKey($id, $keyId)
    {
        if (!$this->licensingReady()) {
            return response()->json(['message' => 'Licensing is not available yet.'], 422);
        }
        $key = LicenseKey::where('company_id', (int) $id)->where('id', (int) $keyId)->firstOrFail();
        $key->delete();

        return response()->json(['message' => 'Key deleted.']);
    }

    // ---------------- Desktop (offline .exe) database password ----------------

    private function dbPasswordReady(): bool
    {
        return Schema::hasColumn('companies', 'desktop_db_password');
    }

    /** Status + current password of a site's desktop DB (super-admin only). */
    private function dbPasswordState(Company $company): array
    {
        $pw = (string) ($company->desktop_db_password ?? '');
        $version = (int) $company->desktop_db_password_version;

        return [
            'set'             => $pw !== '',
            'password'        => $pw !== '' ? $pw : null,
            'version'         => $version,
            'applied_version' => $company->desktop_db_password_applied_version,
            'applied_at'      => optional($company->desktop_db_password_applied_at)->toDateTimeString(),
            // The shop applies it on its next sync (needs internet + one app restart the first time).
            'applied'         => $version === 0 || (int) $company->desktop_db_password_applied_version >= $version,
        ];
    }

    public function desktopDbPassword($id)
    {
        if (!$this->dbPasswordReady()) {
            return response()->json(['message' => 'Desktop DB password is not available yet (migration not run on this database).'], 422);
        }

        return response()->json($this->dbPasswordState(Company::findOrFail($id)));
    }

    /**
     * Set / generate / clear a site's desktop DB password. Letters and digits only (12-64): the
     * desktop launcher passes it on a batch command line, where symbols would need escaping.
     */
    public function setDesktopDbPassword(Request $request, $id)
    {
        if (!$this->dbPasswordReady()) {
            return response()->json(['message' => 'Desktop DB password is not available yet (migration not run on this database).'], 422);
        }
        $company = Company::findOrFail($id);
        $action = (string) $request->input('action');

        if ($action === 'generate') {
            $pw = Str::random(24); // letters + digits only
        } elseif ($action === 'set') {
            $pw = (string) $request->input('password', '');
            if (!preg_match('/^[A-Za-z0-9]{12,64}$/', $pw)) {
                return response()->json(['message' => 'Use 12-64 letters and digits only (no spaces or symbols).'], 422);
            }
        } elseif ($action === 'clear') {
            $pw = null;
        } else {
            return response()->json(['message' => 'Unknown action.'], 422);
        }

        $company->desktop_db_password = $pw;
        $company->desktop_db_password_version = (int) $company->desktop_db_password_version + 1;
        $company->save();

        return response()->json([
            'message' => $pw === null
                ? 'Desktop DB password removed. The shop applies it on its next sync.'
                : 'Desktop DB password saved. The shop applies it on its next sync.',
        ] + $this->dbPasswordState($company->fresh()));
    }

    // ---------------- Per-company selling currency ($ / PKR) ----------------

    /**
     * The currencies the super-admin may assign to a tenant. Keyed by a stable
     * canonical id; the value is what actually gets stored in `currencies`.
     * Allowlisted so a request can never inject an arbitrary currency.
     */
    private function supportedCurrencies(): array
    {
        return [
            'PKR' => ['code' => 'RS.', 'symbol' => 'PKR', 'name' => 'Rupees'],
            'USD' => ['code' => 'USD', 'symbol' => '$',   'name' => 'US Dollar'],
        ];
    }

    /** Return a company's current currency + the assignable options. */
    public function getCurrency($id)
    {
        Company::findOrFail($id);

        $current = null;
        $setting = DB::table('settings')->where('company_id', $id)->first();
        if ($setting && $setting->currency_id) {
            $cur = DB::table('currencies')->where('id', $setting->currency_id)->first();
            if ($cur) {
                $current = ['code' => $cur->code, 'symbol' => $cur->symbol, 'name' => $cur->name];
            }
        }

        return response()->json([
            'current' => $current,
            'options' => $this->supportedCurrencies(),
        ]);
    }

    /**
     * Set a tenant's selling currency to PKR or USD. Find-or-creates the currency
     * row for THAT company, then points its settings at it. Takes effect for the
     * tenant on their next login/token refresh (the POS reads the symbol from the
     * logged-in user's session).
     */
    public function setCurrency(Request $request, $id)
    {
        Company::findOrFail($id);

        $key = strtoupper((string) $request->input('currency'));
        $supported = $this->supportedCurrencies();
        if (!isset($supported[$key])) {
            return response()->json(['message' => 'Unsupported currency. Choose PKR or USD.'], 422);
        }
        $spec = $supported[$key];

        DB::transaction(function () use ($id, $spec) {
            // Find-or-create this company's currency row (raw builder = no tenant scope).
            $existing = DB::table('currencies')
                ->where('company_id', $id)
                ->where('code', $spec['code'])
                ->whereNull('deleted_at')
                ->first();

            if ($existing) {
                $currencyId = $existing->id;
                DB::table('currencies')->where('id', $currencyId)->update([
                    'symbol' => $spec['symbol'], 'name' => $spec['name'], 'updated_at' => now(),
                ]);
            } else {
                $currencyId = DB::table('currencies')->insertGetId([
                    'code' => $spec['code'], 'name' => $spec['name'], 'symbol' => $spec['symbol'],
                    'company_id' => $id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            }

            // Point the company's settings at the chosen currency.
            if (DB::table('settings')->where('company_id', $id)->exists()) {
                DB::table('settings')->where('company_id', $id)
                    ->update(['currency_id' => $currencyId, 'updated_at' => now()]);
            } else {
                DB::table('settings')->insert([
                    'company_id' => $id, 'currency_id' => $currencyId,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        });

        return response()->json([
            'message'  => "Currency set to {$spec['symbol']} for company #{$id}. The tenant sees it after their next login.",
            'currency' => $spec,
        ]);
    }

    /** Soft-delete a tenant (data retained; not shown). ?mode=hard = permanent purge. */
    public function destroy(Request $request, $id)
    {
        $id = (int) $id;
        $company = Company::findOrFail($id);

        // HARD delete (?mode=hard): permanent, irreversible purge of ALL this company's data.
        // Gated by a typed-name confirmation + structural guards; backs up first (fail-closed).
        if ($request->query('mode') === 'hard') {
            return $this->purge($request, $company);
        }

        // Default = SOFT delete (recoverable). Free the subdomain / custom-domain mapping(s)
        // so the link stops routing to this site and the name can be reused immediately. The
        // company's real data is retained by the soft-delete; only the domain → company
        // mappings are removed. (Plan B: the DB is the single source of truth for routing.)
        if (Schema::hasTable('company_domains')) {
            DB::table('company_domains')->where('company_id', $id)->delete();
        }

        // Free this site's desktop DB port back to the pool so a future site can reuse it.
        // (If this site is later restored it simply gets a fresh port on its next build.)
        \App\Support\PortAllocator::free($id);

        $company->delete();

        return response()->json(['message' => "Company #{$id} deleted."]);
    }

    /**
     * Permanently purge a company (DELETE companies/{id}?mode=hard). Super-admin only (this
     * whole controller is behind the super_admin middleware). Requires the caller to type the
     * company's EXACT name in `confirm` — a mismatch is rejected before anything is touched.
     */
    private function purge(Request $request, Company $company)
    {
        // Typed-name gate (constant-time compare) — must match the exact company name.
        if (!hash_equals((string) $company->name, (string) $request->input('confirm', ''))) {
            return response()->json([
                'message' => 'Confirmation text does not match the site name. Permanent delete aborted.',
            ], 422);
        }

        $actor = $request->user();
        try {
            $result = app(\App\Services\SitePurger::class)->purge(
                (int) $company->id,
                $actor->id ?? null,
                $actor->company_id ?? null,
                trim(($actor->firstname ?? '') . ' ' . ($actor->lastname ?? '')) ?: ($actor->username ?? null)
            );
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message'     => "Site \"{$result['company_name']}\" permanently deleted — {$result['total_rows']} rows removed.",
            'total_rows'  => $result['total_rows'],
            'row_counts'  => $result['row_counts'],
            'backup_path' => $result['backup_path'],
        ]);
    }

    /**
     * List a company's users — used by the panel's "choose a user to impersonate"
     * picker when a company has more than one user.
     */
    public function users($id)
    {
        Company::findOrFail($id);
        // allCompanies(): this is a deliberate cross-tenant super-admin query, so
        // bypass the User tenant scope (which would otherwise filter to the
        // super-admin's currently "viewed" company).
        $users = User::allCompanies()->where('users.company_id', $id)
            ->leftJoin('roles', 'roles.id', '=', 'users.role_id')
            ->select('users.id', 'users.firstname', 'users.lastname', 'users.username', 'users.email', 'roles.name as role')
            ->orderBy('users.id')
            ->get();

        return response()->json(['users' => $users]);
    }

    /**
     * Super-admin: reset ANY company user's password (admins/owners included). Fills the gap
     * where a shop admin who forgets their password had no one to reset it. Sets the new
     * password directly (no email round-trip) so the user can sign in with it immediately.
     * Cloud-side only — a desktop install keeps its own local user table, so the shop's OFFLINE
     * login keeps working with its old password until the account is re-provisioned there.
     */
    public function resetUserPassword(Request $request, $id, $userId)
    {
        Company::findOrFail($id);
        $request->validate([
            'new_password' => 'required|string|min:6|max:50',
        ]);

        // allCompanies(): deliberate cross-tenant super-admin lookup (bypass the User tenant scope).
        $user = User::allCompanies()->where('company_id', $id)->findOrFail($userId);
        $user->password = \Hash::make($request->new_password);
        $user->save();

        return response()->json([
            'success' => true,
            'message' => 'Password reset for ' . trim($user->firstname . ' ' . $user->lastname) . ' (' . $user->email . ').',
        ]);
    }

    /**
     * Super-admin: change their OWN password. Requires the current password (standard
     * self-service safety — the super-admin is already authenticated when they reach here).
     */
    public function resetOwnPassword(Request $request)
    {
        $me = $request->user('api');
        abort_unless($me && $me->is_super_admin, 403, 'Super-admin only.');

        $request->validate([
            'current_password' => 'required|string',
            'new_password'     => 'required|string|min:6|max:50|different:current_password',
        ]);

        if (!\Hash::check($request->current_password, $me->password)) {
            return response()->json(['message' => 'Your current password is incorrect.'], 422);
        }

        $me->password = \Hash::make($request->new_password);
        $me->save();

        return response()->json(['success' => true, 'message' => 'Your password has been changed.']);
    }

    /**
     * Impersonate a company for support. If `user_id` is supplied it impersonates
     * that specific user (must belong to the company); otherwise it defaults to
     * the company's owner. Logs the target into the WEB session guard.
     */
    public function impersonate(Request $request, $id)
    {
        $company = Company::findOrFail($id);

        // allCompanies(): deliberate cross-tenant super-admin lookups — bypass the
        // User tenant scope so the target/owner is found regardless of any
        // "viewed company" the super-admin currently has selected.
        $userId = $request->input('user_id');
        if ($userId) {
            $target = User::allCompanies()->where('company_id', $id)->find($userId); // must belong to this company
        } else {
            $target = User::allCompanies()->find($company->owner_user_id) ?? User::allCompanies()->where('company_id', $id)->first();
        }

        abort_unless($target, 404, 'No matching user to impersonate for this company.');

        // The ORIGINAL super-admin identity comes from the server-authenticated
        // request (Passport api guard) — NEVER from a browser-supplied value.
        $impersonatorId = $request->user()->id;
        abort_if($target->is_super_admin, 403, 'Cannot impersonate another super-admin.');
        abort_if($target->id === $impersonatorId, 400, 'Cannot impersonate yourself.');

        // Remember the acting super-admin in the SERVER session so we can offer
        // "return to super-admin" later (the browser can never set this).
        session(['impersonator_id' => $impersonatorId]);

        // Log the target user into the WEB session guard (NOT the stateless token
        // guard). The route runs StartSession so this persists; the subsequent
        // full-page redirect to /app/dashboard regenerates the laravel_token cookie
        // for that user, so the SPA loads as them.
        auth()->guard('web')->login($target);
        // NOTE: intentionally NOT regenerating the session id here. This is the
        // admin's own already-authenticated session (no fixation risk), and a
        // regenerate in this partial API pipeline breaks the CSRF/laravel_token
        // pairing the SPA needs on reload — which caused the "login page" bug.
        $request->session()->save();

        // Audit trail: record the START event (impersonator is server-side).
        $this->logImpersonation('start', $impersonatorId, $target->id, $id, $request);

        // SEAMLESS SWITCH: issue the TARGET a fresh Passport API-token cookie — the
        // exact cookie CreateFreshApiToken mints on login — so the SPA is already
        // authenticated as them and never bounces to the login page.
        $cookie = app(\Laravel\Passport\ApiTokenCookieFactory::class)
            ->make($target->getAuthIdentifier(), $request->session()->token());

        return response()
            ->json(['message' => "Now impersonating {$target->email} (company #{$id}).", 'redirect' => '/app/dashboard'])
            ->withCookie($cookie);
    }

    /**
     * Return from impersonation back to the original super-admin.
     * Uses the impersonator_id stashed in the session by impersonate().
     * (Routed WITHOUT the super_admin middleware — the caller is currently the
     * impersonated company owner, not the super-admin.)
     */
    /**
     * Impersonation status for the SPA's "Return to Super Admin" banner. Reads the WEB session's
     * impersonator_id (authoritative) so the banner never depends on a localStorage hint.
     */
    public function impersonationStatus(Request $request)
    {
        $impersonatorId = null;
        try { $impersonatorId = $request->session()->get('impersonator_id'); } catch (\Throwable $e) {}
        $company = null;
        $u = auth('web')->user() ?: $request->user();
        if ($impersonatorId && $u) {
            $company = $u->company_id ? optional(\App\Models\Company::find($u->company_id))->name : null;
            if (!$company) $company = $u->username ?: 'this shop';
        }
        return response()->json([
            'impersonating' => $impersonatorId ? true : false,
            'company'       => $company,
        ]);
    }

    public function stopImpersonate(Request $request)
    {
        // The original super-admin identity is read from the SERVER session only —
        // it is never accepted from the browser/request body.
        $originalId = $request->session()->get('impersonator_id');
        abort_unless($originalId, 403, 'Not currently impersonating.');

        // Who is currently being impersonated (captured BEFORE we switch back).
        // The WEB session is authoritative here — it holds the impersonated identity
        // (the api/Bearer guard may still resolve to the admin, so prefer web).
        $impersonatedUser = auth('web')->user() ?: $request->user();
        $impersonatedId   = optional($impersonatedUser)->id;
        $impersonatedCid  = optional($impersonatedUser)->company_id;

        // allCompanies(): the caller is currently the impersonated tenant user, so
        // the User tenant scope is active — bypass it to find the super-admin
        // (who has company_id = NULL and would otherwise be filtered out).
        $superAdmin = User::allCompanies()->find($originalId);
        abort_unless($superAdmin && $superAdmin->is_super_admin, 403, 'Original super-admin not found.');

        // Audit trail: record the STOP event before restoring the admin session.
        $this->logImpersonation('stop', $originalId, $impersonatedId, $impersonatedCid, $request);

        auth()->guard('web')->login($superAdmin);
        $request->session()->forget('impersonator_id');
        // (no regenerate — keep the session/CSRF stable so the SPA stays logged in)
        $request->session()->save();

        // SEAMLESS RETURN: re-issue the original super-admin's API-token cookie so
        // the SPA is authenticated as them again immediately — no login page.
        $cookie = app(\Laravel\Passport\ApiTokenCookieFactory::class)
            ->make($superAdmin->getAuthIdentifier(), $request->session()->token());

        return response()
            ->json(['message' => 'Returned to super-admin.', 'redirect' => '/app/super-admin/companies'])
            ->withCookie($cookie);
    }

    /**
     * "View as company" — set (or clear) the company the super-admin is viewing.
     * This is NOT a login/impersonation: it only sets the `elite_view_company`
     * cookie, which ResolveTenant reads to scope the super-admin's DATA views.
     * The super-admin stays the super-admin at all times.
     *
     *   {id} = 0  -> clear the filter (view all companies)
     *   {id} > 0  -> view only that company's data
     */
    public function selectCompany(Request $request, $id)
    {
        if ((int) $id === 0) {
            return response()
                ->json(['message' => 'Viewing all companies.', 'viewing_company_id' => null])
                ->withCookie(cookie()->forget('elite_view_company'));
        }

        $company = Company::findOrFail($id);   // Company is unscoped -> any company is selectable

        return response()
            ->json(['message' => "Now viewing {$company->name}.", 'viewing_company_id' => $company->id, 'company' => $company->name])
            ->withCookie(cookie('elite_view_company', (string) $company->id, 60 * 24 * 30)); // 30 days
    }

    // ---------------- Per-company feature access ----------------

    /**
     * Return the feature catalog + which features are enabled for this company.
     * Shape: { features: [{key,label,enabled}], }
     */
    public function features($id)
    {
        $company = Company::findOrFail($id);
        // Provider view reflects only the super-admin's own OFF set (scope=superadmin),
        // not features the shop owner chose to hide for themselves.
        $disabled = DB::table('company_features')
            ->where('company_id', $company->id)->where('scope', 'superadmin')
            ->pluck('feature')->all();

        $features = [];
        foreach (config('features', []) as $key => $def) {
            $features[] = [
                'key'     => $key,
                'label'   => $def['label'] ?? $key,
                'group'   => $def['group'] ?? 'site',   // 'site' | 'mobile' — groups the Feature Control page
                'enabled' => !in_array($key, $disabled, true),
            ];
        }

        return response()->json(['features' => $features]);
    }

    /**
     * Persist the enabled/disabled feature set for a company.
     * Accepts { disabled: ["reports","projects", ...] } — the list of OFF features.
     * Rows are rewritten transactionally; unknown keys are ignored.
     */
    public function saveFeatures(Request $request, $id)
    {
        $company = Company::findOrFail($id);

        $catalog  = array_keys(config('features', []));
        $disabled = collect($request->input('disabled', []))
            ->filter(fn ($k) => in_array($k, $catalog, true))   // only known features
            ->unique()->values();

        DB::transaction(function () use ($company, $disabled) {
            // Only rewrite the super-admin's own rows — leave the owner's choices intact.
            DB::table('company_features')->where('company_id', $company->id)->where('scope', 'superadmin')->delete();
            if ($disabled->isNotEmpty()) {
                $now  = now();
                $rows = $disabled->map(fn ($k) => [
                    'company_id' => $company->id,
                    'feature'    => $k,
                    'scope'      => 'superadmin',
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all();
                DB::table('company_features')->insert($rows);
            }
        });

        return response()->json([
            'message'  => 'Feature access updated.',
            'disabled' => $disabled,
        ]);
    }

    // ---------------- Impersonation audit log ----------------

    /**
     * Write one impersonation audit row. Safe no-op if the table hasn't been
     * migrated yet (so deploying the code before the migration never breaks
     * impersonation). $impersonatorId is always the server-side super-admin id.
     */
    private function logImpersonation(string $action, $impersonatorId, $impersonatedUserId, $companyId, Request $request): void
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('impersonation_logs')) {
            return;
        }

        DB::table('impersonation_logs')->insert([
            'impersonator_id'      => $impersonatorId,
            'impersonated_user_id' => $impersonatedUserId,
            'company_id'           => $companyId,
            'action'               => $action,                       // 'start' | 'stop'
            'ip_address'           => $request->ip(),
            'user_agent'           => substr((string) $request->userAgent(), 0, 512),
            'created_at'           => now(),
        ]);
    }

    /**
     * Read-only impersonation audit trail (super-admin only, via route guard).
     */
    public function impersonationLogs(Request $request)
    {
        if (!\Illuminate\Support\Facades\Schema::hasTable('impersonation_logs')) {
            return response()->json(['logs' => []]);
        }

        $logs = DB::table('impersonation_logs as l')
            ->leftJoin('users as a',      'a.id', '=', 'l.impersonator_id')
            ->leftJoin('users as u',      'u.id', '=', 'l.impersonated_user_id')
            ->leftJoin('companies as c',  'c.id', '=', 'l.company_id')
            ->orderByDesc('l.id')
            ->limit(200)
            ->get([
                'l.id', 'l.action', 'l.ip_address', 'l.user_agent', 'l.created_at',
                'l.impersonator_id', 'a.username as impersonator_name',
                'l.impersonated_user_id', 'u.username as impersonated_name', 'u.email as impersonated_email',
                'l.company_id', 'c.name as company_name',
            ]);

        return response()->json(['logs' => $logs]);
    }
}
