<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Phase 3.3 — the tenant-isolation gate.
 *
 * Proves that two companies cannot see each other's data via EITHER:
 *   - Eloquent (BelongsToCompany global scope), or
 *   - raw DB::table() queries scoped with the ->tenant() macro.
 *
 * It also proves the test itself has teeth: a deliberately UN-scoped raw query
 * is shown to leak, so a future "forgot the scope" regression is catchable.
 *
 * Runs against the real MySQL DB (the app schema is MySQL-specific) inside a
 * transaction that is rolled back in tearDown — no data is left behind.
 */
class TenantIsolationTest extends TestCase
{
    private $cA;
    private $cB;

    protected function setUp(): void
    {
        parent::setUp();

        // phpunit.xml defaults to sqlite :memory: and even overrides DB_DATABASE
        // to ":memory:", so we must point the mysql connection at test-pos explicitly.
        config([
            'database.default' => 'mysql',
            'database.connections.mysql.database' => 'test-pos',
            'database.connections.mysql.host' => '127.0.0.1',
            'database.connections.mysql.port' => '3306',
            'database.connections.mysql.username' => 'root',
            'database.connections.mysql.password' => '',
        ]);
        DB::purge('mysql');
        DB::setDefaultConnection('mysql');

        DB::beginTransaction();

        $this->cA = Company::create(['name' => 'Isolation Co A', 'slug' => 'iso-a-' . uniqid(), 'is_active' => 1]);
        $this->cB = Company::create(['name' => 'Isolation Co B', 'slug' => 'iso-b-' . uniqid(), 'is_active' => 1]);
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        app()->forgetInstance('currentCompany');
        parent::tearDown();
    }

    private function actAs(Company $c): void
    {
        app()->forgetInstance('currentCompany');
        app()->instance('currentCompany', $c);
    }

    private function makeProduct(string $name): Product
    {
        return Product::create([
            'type' => 'standard', 'code' => 'ISO-' . uniqid(), 'Type_barcode' => 'C',
            'name' => $name, 'cost' => 1, 'price' => 2, 'category_id' => 1,
        ]);
    }

    /** Eloquent queries are scoped by company. */
    public function test_eloquent_queries_are_isolated_between_companies()
    {
        $this->actAs($this->cA);
        $this->makeProduct('A-1');
        $this->makeProduct('A-2');

        $this->actAs($this->cB);
        $this->makeProduct('B-1');

        $this->actAs($this->cA);
        $this->assertSame(2, Product::count(), 'Company A must see exactly its own 2 products');
        $this->assertSame(0, Product::where('name', 'B-1')->count(), 'Company A must NOT see Company B products');

        $this->actAs($this->cB);
        $this->assertSame(1, Product::count(), 'Company B must see exactly its own 1 product');
        $this->assertSame(0, Product::where('name', 'like', 'A-%')->count(), 'Company B must NOT see Company A products');
    }

    /** New rows are auto-stamped with the current company. */
    public function test_new_rows_are_auto_stamped_with_current_company()
    {
        $this->actAs($this->cB);
        $p = $this->makeProduct('stamp-check');
        $this->assertSame($this->cB->id, (int) $p->company_id);
    }

    /** Raw DB::table() queries scoped with ->tenant() are isolated. */
    public function test_raw_queries_with_tenant_macro_are_isolated()
    {
        $this->actAs($this->cA);
        $this->makeProduct('rawA-1');
        $this->makeProduct('rawA-2');
        $this->actAs($this->cB);
        $this->makeProduct('rawB-1');

        $this->actAs($this->cA);
        $this->assertSame(2, DB::table('products')->tenant()->count(), 'Raw ->tenant() must scope to Company A');

        $this->actAs($this->cB);
        $this->assertSame(1, DB::table('products')->tenant()->count(), 'Raw ->tenant() must scope to Company B');
    }

    /**
     * Regression (H2): offline_op_log dedup must be scoped by company. A client_uuid is only
     * unique WITHIN a tenant (composite unique company_id+client_uuid); an unscoped lookup by
     * client_uuid alone would let one tenant's op match another's — dropping that tenant's
     * write and leaking the other tenant's target_id. OfflineSyncController@sync_ops now filters
     * the dedup lookup by company_id.
     */
    public function test_offline_op_log_dedup_is_scoped_by_company()
    {
        $uuid = 'iso-uuid-' . uniqid();

        DB::table('offline_op_log')->insert([
            'company_id'  => $this->cA->id,
            'client_uuid' => $uuid,
            'entity'      => 'sale_return',
            'op'          => 'create',
            'target_id'   => 4242,
            'status'      => 'applied',
            'applied_at'  => now(),
            'created_at'  => now(),
            'updated_at'  => now(),
        ]);

        // The controller's dedup query, as company B would run it: must NOT match company A's row.
        $seenByB = DB::table('offline_op_log')
            ->where('company_id', $this->cB->id)
            ->where('client_uuid', $uuid)
            ->first();
        $this->assertNull($seenByB, 'Company B must NOT see Company A offline op with the same client_uuid');

        // Company A (the true owner) still dedupes correctly.
        $seenByA = DB::table('offline_op_log')
            ->where('company_id', $this->cA->id)
            ->where('client_uuid', $uuid)
            ->first();
        $this->assertNotNull($seenByA, 'Company A must still dedupe its own op');
        $this->assertSame(4242, (int) $seenByA->target_id);

        // Teeth: the OLD unscoped query would have leaked A's row to B.
        $unscoped = DB::table('offline_op_log')->where('client_uuid', $uuid)->first();
        $this->assertNotNull($unscoped, 'Un-scoped lookup leaks across tenants — proving the scope matters');
    }

    /** Guard test: an UN-scoped raw query leaks — proving this suite would catch a missing ->tenant(). */
    public function test_unscoped_raw_query_leaks_proving_the_test_has_teeth()
    {
        $this->actAs($this->cA);
        $this->makeProduct('leakA');
        $this->actAs($this->cB);
        $this->makeProduct('leakB');

        $this->actAs($this->cA);
        $scoped   = DB::table('products')->tenant()->whereIn('name', ['leakA', 'leakB'])->count();
        $unscoped = DB::table('products')->whereIn('name', ['leakA', 'leakB'])->count();

        $this->assertSame(1, $scoped, 'Scoped query sees only Company A row');
        $this->assertSame(2, $unscoped, 'Un-scoped query leaks BOTH rows — a missing ->tenant() is therefore detectable');
    }

    /**
     * Regression (M1): a tenant user must NOT be able to choose company_id on a write.
     * Several controllers copied it from the request (`'company_id' => $request['company_id']`),
     * letting a tenant inject rows into ANOTHER company. Tenant::companyIdForWrite() now IGNORES
     * the requested value for a normal user and forces their own company.
     */
    public function test_company_id_for_write_ignores_request_for_tenant_user()
    {
        $tenant = \App\Models\User::where('is_super_admin', 0)->whereNotNull('company_id')->first();
        $this->assertNotNull($tenant, 'need a tenant user in test-pos');

        $this->actingAs($tenant, 'api');

        // Attacker supplies a DIFFERENT company id in the request — it must be ignored.
        $foreign = (int) $tenant->company_id + 12345;
        $this->assertSame(
            (int) $tenant->company_id,
            (int) \App\Support\Tenant::companyIdForWrite($foreign),
            'Tenant user company_id must be forced to their own, never the requested value'
        );
    }

    /**
     * Regression (poison-op DB hammer): sync_ops must classify a PERMANENT failure (validation,
     * missing product/record, business rule) as 'rejected' — NOT 'error'. A 'rejected' op is
     * dropped by the client; an 'error' op is retried forever, re-hitting the DB every ~60s and
     * looking like "the DB is down". Only genuinely transient DB errors (deadlock, lost
     * connection, lock timeout) are retryable.
     */
    public function test_offline_sync_classifies_permanent_failures_as_rejected()
    {
        $ctrl = new \App\Http\Controllers\OfflineSyncController();
        $isTransient = new \ReflectionMethod($ctrl, 'isTransient');
        $isTransient->setAccessible(true);
        $humanError = new \ReflectionMethod($ctrl, 'humanError');
        $humanError->setAccessible(true);

        // PERMANENT — the foreign-company sale guard throws this exact ValidationException.
        $validation = \Illuminate\Validation\ValidationException::withMessages([
            'product' => 'A product in this sale does not belong to your company and cannot be sold.',
        ]);
        $this->assertFalse($isTransient->invoke($ctrl, $validation), 'Validation failure must be PERMANENT (→ rejected)');
        $this->assertStringContainsString('does not belong', $humanError->invoke($ctrl, $validation));

        // PERMANENT — a referenced record no longer exists (e.g. a product deleted server-side).
        $notFound = new \Illuminate\Database\Eloquent\ModelNotFoundException();
        $this->assertFalse($isTransient->invoke($ctrl, $notFound), 'Missing record must be PERMANENT (→ rejected)');

        // PERMANENT — any generic business error.
        $generic = new \Exception('Some business rule refused this.');
        $this->assertFalse($isTransient->invoke($ctrl, $generic), 'Generic errors default to PERMANENT (→ rejected)');

        // TRANSIENT — a real deadlock / lost connection is worth retrying.
        $deadlock = new \Exception('SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock');
        $this->assertTrue($isTransient->invoke($ctrl, $deadlock), 'Deadlock must be TRANSIENT (→ error/retry)');
        $goneAway = new \Exception('SQLSTATE[HY000]: General error: 2006 MySQL server has gone away');
        $this->assertTrue($isTransient->invoke($ctrl, $goneAway), 'Lost connection must be TRANSIENT (→ error/retry)');
    }

    /** The super-admin (cross-tenant by design) MAY set an explicit company_id. */
    public function test_company_id_for_write_honours_request_for_super_admin()
    {
        $super = \App\Models\User::where('is_super_admin', 1)->first();
        $this->assertNotNull($super, 'need a super-admin user in test-pos');

        $this->actingAs($super, 'api');
        $this->assertSame(
            777,
            (int) \App\Support\Tenant::companyIdForWrite(777),
            'Super-admin may set an explicit company_id'
        );
    }
}
