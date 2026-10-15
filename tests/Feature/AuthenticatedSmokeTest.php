<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Smoke test: hit real, auth-protected, tenant-scoped endpoints through the FULL
 * middleware stack (ResolveTenantFromDomain -> ResolveTenant -> ->tenant() queries)
 * as a logged-in company user, and assert nothing 500s. Proves the Phase 1-5
 * changes don't break the live site under a real authenticated session.
 */
class AuthenticatedSmokeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'mysql',
            'database.connections.mysql.database' => 'test-pos',
            'database.connections.mysql.host' => '127.0.0.1',
            'database.connections.mysql.username' => 'root',
            'database.connections.mysql.password' => '',
        ]);
        DB::purge('mysql');
        DB::setDefaultConnection('mysql');
    }

    public function test_authenticated_tenant_scoped_endpoints_do_not_error()
    {
        // company #1 admin (has the Owner role with all permissions)
        $admin = User::where('company_id', 1)->orderBy('id')->first();
        $this->assertNotNull($admin, 'need a company-1 user to act as');

        // NOTE: SortField/SortType are required by these controllers (pre-existing
        // behaviour — the SPA always sends them). We send them like the real app does.
        $q = 'page=1&SortField=id&SortType=desc&limit=5';
        $endpoints = [
            "/api/report/client?$q",
            "/api/report/provider?$q",
            "/api/products?$q",
            "/api/sales?$q",
        ];

        foreach ($endpoints as $url) {
            $res = $this->actingAs($admin, 'api')->getJson($url);
            $this->assertLessThan(
                500,
                $res->getStatusCode(),
                "Endpoint {$url} returned {$res->getStatusCode()} (a 5xx = server error)"
            );
        }
    }
}
