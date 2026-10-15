<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Verifies the multi-tenancy API routes the SPA calls are wired correctly:
 *  - super-admin endpoints are 403 for company staff, 200 for the super-admin
 *  - a company can list its own domains
 *  - GetUserAuth exposes is_super_admin / company_id for the frontend guard
 * Runs against test-pos (read-only GETs; no writes persisted).
 */
class SuperAdminApiTest extends TestCase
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

    public function test_super_admin_route_is_forbidden_for_company_staff()
    {
        $companyUser = User::where('company_id', 1)->where('is_super_admin', 0)->first();
        $res = $this->actingAs($companyUser, 'api')->getJson('/api/super-admin/companies');
        $res->assertStatus(403);
    }

    public function test_super_admin_can_list_companies()
    {
        $superAdmin = User::where('is_super_admin', 1)->first();
        $this->assertNotNull($superAdmin, 'need a super-admin user in test-pos');

        $res = $this->actingAs($superAdmin, 'api')->getJson('/api/super-admin/companies');
        $res->assertStatus(200);
        $res->assertJsonStructure(['companies' => [['id', 'name', 'is_active', 'users_count']]]);
    }

    public function test_company_can_list_its_domains()
    {
        $companyUser = User::where('company_id', 1)->where('is_super_admin', 0)->first();
        $res = $this->actingAs($companyUser, 'api')->getJson('/api/company-domains');
        $res->assertStatus(200);
        $res->assertJsonStructure(['domains']);
    }

    public function test_get_user_auth_exposes_tenant_context()
    {
        $companyUser = User::where('company_id', 1)->where('is_super_admin', 0)->first();
        $res = $this->actingAs($companyUser, 'api')->getJson('/api/get_user_auth');
        $res->assertStatus(200);
        $res->assertJsonPath('user.is_super_admin', 0);
        $res->assertJsonPath('user.company_id', 1);
    }
}
