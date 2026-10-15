<?php

namespace App\Console\Commands;

use App\Services\CompanyOnboardingService;
use App\Support\PortAllocator;
use Illuminate\Console\Command;

/**
 * Create a THROWAWAY test site via the real onboarding path (admin user + role + default
 * settings + DB port) — exactly what the super-admin "Add Site" button does, minus the
 * Windows-only auto-build. Used to prove the new-site -> installer flow end to end; purge it
 * afterwards with:  php artisan company:purge <id> --confirm="<name>"
 *
 * Prints the created site as JSON on stdout (survives -q):
 *   {"id":N,"name":"...","slug":"...","email":"..."}
 */
class SiteCreateTest extends Command
{
    protected $signature = 'site:create-test
        {--name= : Company name (default a clearly-marked test name)}
        {--email= : Owner email (default a unique .invalid address)}
        {--slug= : Domain/slug (default a unique e2etest… value)}';

    protected $description = 'Create a throwaway test site (real onboarding) to verify the installer flow.';

    public function handle(CompanyOnboardingService $onboarding): int
    {
        $suffix = substr((string) time(), -6);
        $name  = (string) ($this->option('name')  ?: 'ZZ Desktop E2E Test');
        $email = (string) ($this->option('email') ?: "e2e-desktop-{$suffix}@example.invalid");
        $slug  = (string) ($this->option('slug')  ?: "e2etest{$suffix}");

        try {
            $company = $onboarding->create([
                'company_name'    => $name,
                'owner_email'     => $email,
                'owner_password'  => 'TestPass12345',
                'owner_firstname' => 'E2E',
                'owner_lastname'  => 'Test',
                'slug'            => $slug,
                'platform_domain' => 'techsolsint.com',
            ]);

            try {
                PortAllocator::allocate($company->id);
            } catch (\Throwable $e) {
                // non-fatal: build-site.ps1 derives a port if none is set
            }

            fwrite(STDOUT, json_encode([
                'id'    => $company->id,
                'name'  => $name,
                'slug'  => $company->slug,
                'email' => $email,
            ]) . PHP_EOL);
            return self::SUCCESS;
        } catch (\Throwable $e) {
            fwrite(STDERR, 'create-test failed: ' . $e->getMessage() . "\n");
            return self::FAILURE;
        }
    }
}
