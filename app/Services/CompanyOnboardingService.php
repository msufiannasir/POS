<?php

namespace App\Services;

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Phase 2 — creates a brand-new tenant (company) with its first admin (owner)
 * user and a minimal set of default rows, all attributed to the new company_id.
 *
 * This is the feature that replaces "spin up a new server for each client".
 * Runs in a single DB transaction — if anything fails, nothing is left behind.
 *
 * NOTE on scoping: onboarding runs in a super-admin / no-tenant context, so the
 * BelongsToCompany global scope is inactive. We therefore set company_id
 * EXPLICITLY on every row we create (never rely on auto-stamp here).
 */
class CompanyOnboardingService
{
    /** The global "Owner" role id (roles are shared across companies for now — see plan D8). */
    const OWNER_ROLE_ID = 1;

    /**
     * @param array $data  keys: company_name, (optional slug), owner_firstname,
     *                     owner_lastname, owner_email, owner_username, owner_password,
     *                     (optional) currency_code/name/symbol
     * @return Company
     */
    public function create(array $data): Company
    {
        return DB::transaction(function () use ($data) {

            // 1) the tenant
            $company = Company::create([
                'name'      => $data['company_name'],
                'slug'      => $data['slug'] ?? Str::slug($data['company_name']) . '-' . Str::lower(Str::random(4)),
                'email'     => $data['owner_email'] ?? null,
                'is_active' => 1,
            ]);
            $cid = $company->id;

            // 2) default currency (settings.currency_id needs this).
            // New tenants default to PKR (Rupees); the super-admin can switch a
            // company between PKR and USD from the panel (setCurrency).
            $currencyId = DB::table('currencies')->insertGetId([
                'code'       => $data['currency_code'] ?? 'RS.',
                'name'       => $data['currency_name'] ?? 'Rupees',
                'symbol'     => $data['currency_symbol'] ?? 'PKR',
                'company_id' => $cid,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            // 3) default walk-in client (settings.client_id needs this)
            $clientId = DB::table('clients')->insertGetId([
                'name'       => 'Walk-in Customer',
                'code'       => 'CL-' . strtoupper(Str::random(6)),
                'company_id' => $cid,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            // 4) default warehouse (settings.warehouse_id needs this)
            $warehouseId = DB::table('warehouses')->insertGetId([
                'name'       => 'Main Warehouse',
                'company_id' => $cid,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            // 4b) this company's OWN "Owner" role — a per-company clone of the
            //     global Owner template (roles are now per-company, not shared).
            $ownerRoleId = $this->createCompanyOwnerRole($cid);

            // 5) the owner user (uses THIS company's Owner role).
            //    company_id & is_super_admin are NO LONGER mass-assignable (security:
            //    prevents tenant-reassignment / privilege escalation), so set them
            //    explicitly here on the trusted server side.
            $owner = new User([
                'firstname'         => $data['owner_firstname'] ?? 'Admin',
                'lastname'          => $data['owner_lastname'] ?? '',
                'username'          => $data['owner_username'] ?? Str::slug($data['company_name']) . '_admin',
                'email'             => $data['owner_email'],
                'password'          => Hash::make($data['owner_password']),
                'role_id'           => $ownerRoleId,
                'statut'            => 1,
                'is_all_warehouses' => 1,
                'avatar'            => 'no_avatar.png',
            ]);
            $owner->company_id     = $cid;
            $owner->is_super_admin = 0;
            $owner->save();

            // 6) role_user pivot
            DB::table('role_user')->insert([
                'user_id'    => $owner->id,
                'role_id'    => $ownerRoleId,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            // 7) settings row for the company — includes a per-company invoice
            //    prefix so each tenant has its own invoice numbering (Phase 4).
            $invoicePrefix = $data['invoice_prefix']
                ?? strtoupper(Str::of($data['company_name'])->slug('')->substr(0, 3)) . '-';

            DB::table('settings')->insert([
                'currency_id'    => $currencyId,
                'client_id'      => $clientId,
                'warehouse_id'   => $warehouseId,
                'sms_gateway'    => 1,
                'email'          => $data['owner_email'],
                'CompanyName'    => $data['company_name'],
                'CompanyPhone'   => $data['company_phone'] ?? '-',
                'CompanyAdress'  => $data['company_address'] ?? '-',
                'footer'         => $data['company_name'],
                'developed_by'   => 'Techsols POS',
                'logo'           => $data['logo'] ?? 'logo-default.png',
                'invoice_prefix' => $invoicePrefix,
                'company_id'     => $cid,
            ]);

            // 8) pos_settings row for the company
            DB::table('pos_settings')->insert([
                'products_per_page' => 10,
                'is_printable'      => 1,
                'show_barcode'      => 1,
                'show_discount'     => 1,
                'show_customer'     => 1,
                'company_id'        => $cid,
                'created_at' => now(), 'updated_at' => now(),
            ]);

            // 9) link owner back onto the company
            $company->update(['owner_user_id' => $owner->id]);

            // 10) auto-create the company's default domain (Phase 5). We control this
            //     domain, so it is verified immediately and usable on day one.
            //     - If the super-admin typed a FULL domain (contains a dot), store it
            //       as-is (e.g. "mycompany.com", "shop.localhost").
            //     - If it's a bare label (auto-generated / no dot), append the platform
            //       host so it becomes "<label>.<platform>". The controller passes the
            //       current request host as platform_domain; fall back to the env only
            //       when unavailable (e.g. CLI onboarding).
            if (Schema::hasTable('company_domains')) {
                // config() (not env()) so it survives `php artisan config:cache`.
                $platform = ($data['platform_domain'] ?? '') ?: (config('app.platform_domain') ?: 'eliteposapp.com');
                $domain   = str_contains($company->slug, '.')
                    ? $company->slug
                    : $company->slug . '.' . $platform;
                DB::table('company_domains')->insert([
                    'company_id'  => $cid,
                    'domain'      => $domain,
                    'type'        => 'subdomain',
                    'is_primary'  => 1,
                    'verified_at' => now(),
                    'ssl_status'  => 'issued',
                    'created_at'  => now(), 'updated_at' => now(),
                ]);
            }

            return $company->fresh();
        });
    }

    /**
     * Create this company's OWN "Owner" role by cloning the global Owner template
     * (roles.company_id IS NULL) together with all of its permissions. Falls back
     * to a bare role if no template exists. Returns the new role id.
     */
    private function createCompanyOwnerRole(int $companyId): int
    {
        $template = DB::table('roles')
            ->whereNull('company_id')
            ->where(function ($q) {
                $q->where('name', 'Owner')->orWhere('id', self::OWNER_ROLE_ID);
            })
            ->whereNull('deleted_at')
            ->orderBy('id')
            ->first();

        $roleId = DB::table('roles')->insertGetId([
            'company_id'  => $companyId,
            'name'        => $template->name ?? 'Owner',
            'label'       => $template->label ?? 'Owner',
            'description' => $template->description ?? 'Company owner',
            'status'      => $template->status ?? 0,
            'created_at'  => now(), 'updated_at' => now(),
        ]);

        if ($template) {
            $permIds = DB::table('permission_role')->where('role_id', $template->id)->pluck('permission_id');
            $rows = [];
            foreach ($permIds as $pid) {
                $rows[] = ['permission_id' => $pid, 'role_id' => $roleId];
            }
            if (!empty($rows)) {
                DB::table('permission_role')->insert($rows);
            }
        }

        return $roleId;
    }
}
