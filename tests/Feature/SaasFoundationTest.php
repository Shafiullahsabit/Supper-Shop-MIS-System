<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\BillingPayment;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\TenantDomain;
use App\Models\TenantMembership;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class SaasFoundationTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT_OWNED_TABLES = [
        'categories',
        'units',
        'suppliers',
        'customers',
        'products',
        'sales',
        'sale_items',
        'purchases',
        'purchase_items',
        'stock_adjustments',
        'held_sales',
        'settings',
        'branches',
        'branch_inventories',
        'cash_sessions',
        'activity_logs',
        'stock_transfers',
        'stock_transfer_items',
        'stock_transfer_receipts',
        'stock_transfer_receipt_items',
        'expense_categories',
        'expenses',
        'purchase_payments',
        'notifications',
        'message_threads',
        'message_thread_participants',
        'messages',
        'roles',
        'model_has_roles',
        'model_has_permissions',
    ];

    public function test_legacy_tenant_backfill_preserves_branch_and_role_behavior(): void
    {
        $tenant = Tenant::where('slug', 'supershop')->firstOrFail();
        $branch = Branch::default();

        foreach (self::TENANT_OWNED_TABLES as $table) {
            $this->assertTrue(Schema::hasColumn($table, 'tenant_id'), "Missing tenant_id on {$table}.");
            $this->assertSame(
                0,
                DB::table($table)->whereNull('tenant_id')->count(),
                "Legacy rows in {$table} were not backfilled."
            );
        }

        $this->assertTrue($tenant->is_legacy);
        $this->assertSame('active', $tenant->status);
        $this->assertNotNull($branch->tenant_id);
        $this->assertSame($tenant->id, $branch->tenant_id);
        $this->assertSame($branch->id, User::factory()->create()->branch_id);

        $this->seed(RolesAndPermissionsSeeder::class);
        $user = User::factory()->create();
        $user->syncRoles('Cashier');

        $this->assertTrue($user->fresh()->hasRole('Cashier'));
        $this->assertFalse(config('permission.teams'));
        $this->assertTrue(Schema::hasColumn('roles', 'tenant_id'));
        $this->assertTrue(Schema::hasColumn('model_has_roles', 'tenant_id'));
        $this->assertTrue(Schema::hasColumn('model_has_permissions', 'tenant_id'));
        $this->assertFalse(Schema::hasColumn('role_has_permissions', 'tenant_id'));
    }

    public function test_legacy_backfill_assigns_existing_users_branches_and_role_pivots(): void
    {
        $migration = require database_path('migrations/2026_12_02_120200_backfill_legacy_tenant.php');
        $migration->down();

        $branch = Branch::default();
        $user = User::factory()->create(['branch_id' => $branch->id]);
        $this->seed(RolesAndPermissionsSeeder::class);
        $user->syncRoles('Cashier');
        $roleId = DB::table('roles')->where('name', 'Cashier')->value('id');

        $migration->up();

        $tenant = Tenant::where('slug', 'supershop')->firstOrFail();
        $this->assertDatabaseHas('branches', [
            'id' => $branch->id,
            'tenant_id' => $tenant->id,
        ]);
        $this->assertDatabaseHas('tenant_memberships', [
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'home_branch_id' => $branch->id,
        ]);
        $this->assertDatabaseHas('roles', [
            'id' => $roleId,
            'tenant_id' => $tenant->id,
        ]);
        $this->assertDatabaseHas('model_has_roles', [
            'role_id' => $roleId,
            'model_id' => $user->id,
            'model_type' => User::class,
            'tenant_id' => $tenant->id,
        ]);
        $this->assertTrue($user->fresh()->hasRole('Cashier'));
    }

    public function test_legacy_backfill_rollback_refuses_to_remove_a_later_tenant(): void
    {
        $migration = require database_path('migrations/2026_12_02_120200_backfill_legacy_tenant.php');
        $legacyTenant = Tenant::where('slug', 'supershop')->firstOrFail();
        $this->createTenant('later-tenant');

        try {
            $migration->down();
            $this->fail('Rollback must stop when later tenant data exists.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(
                'Cannot reverse the legacy backfill while other tenants exist.',
                $exception->getMessage()
            );
        }

        $this->assertDatabaseCount('tenants', 2);
        $this->assertDatabaseHas('tenants', [
            'id' => $legacyTenant->id,
            'slug' => 'supershop',
            'is_legacy' => true,
        ]);
    }

    public function test_global_user_can_join_multiple_tenants_but_not_use_another_tenants_branch(): void
    {
        $firstTenant = Tenant::where('slug', 'supershop')->firstOrFail();
        $secondTenant = $this->createTenant('second-shop');
        $firstBranch = Branch::default();
        $secondBranchId = DB::table('branches')->insertGetId([
            'tenant_id' => $secondTenant->id,
            'name' => 'Second Shop Branch',
            'branch_number' => 'SECOND-001',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $user = User::factory()->create();

        $firstMembership = TenantMembership::create([
            'tenant_id' => $firstTenant->id,
            'user_id' => $user->id,
            'home_branch_id' => $firstBranch->id,
            'status' => 'active',
        ]);
        $secondMembership = TenantMembership::create([
            'tenant_id' => $secondTenant->id,
            'user_id' => $user->id,
            'home_branch_id' => $secondBranchId,
            'status' => 'active',
        ]);

        $this->assertCount(2, $user->fresh()->tenants);
        $this->assertSame($firstTenant->id, $firstMembership->tenant_id);
        $this->assertSame($secondTenant->id, $secondMembership->tenant_id);

        try {
            TenantMembership::create([
                'tenant_id' => $secondTenant->id,
                'user_id' => User::factory()->create()->id,
                'home_branch_id' => $firstBranch->id,
                'status' => 'active',
            ]);
            $this->fail('A membership must not reference another tenant’s branch.');
        } catch (QueryException) {
            $this->assertDatabaseCount('tenant_memberships', 2);
        }
    }

    public function test_billing_and_primary_domain_constraints_are_tenant_aware(): void
    {
        $firstTenant = Tenant::where('slug', 'supershop')->firstOrFail();
        $secondTenant = $this->createTenant('another-shop');
        $thirdTenant = $this->createTenant('third-shop');
        $legacyPlan = Plan::where('code', 'legacy-grandfathered')->firstOrFail();
        $firstSubscription = Subscription::where('tenant_id', $firstTenant->id)->firstOrFail();

        try {
            BillingPayment::create([
                'tenant_id' => $secondTenant->id,
                'subscription_id' => $firstSubscription->id,
                'provider' => 'manual',
                'amount_minor' => 100,
                'currency' => 'USD',
                'status' => 'paid',
            ]);
            $this->fail('A billing payment must reference its own tenant’s subscription.');
        } catch (QueryException) {
            $this->assertDatabaseCount('billing_payments', 0);
        }

        $firstDomain = TenantDomain::create([
            'tenant_id' => $firstTenant->id,
            'domain' => 'shop.example.test',
            'type' => 'custom',
            'is_primary' => true,
        ]);
        $this->assertSame($firstTenant->id, $firstDomain->tenant_id);

        try {
            TenantDomain::create([
                'tenant_id' => $firstTenant->id,
                'domain' => 'alternate.example.test',
                'type' => 'custom',
                'is_primary' => true,
            ]);
            $this->fail('A tenant must not have more than one primary domain.');
        } catch (QueryException) {
            $this->assertDatabaseCount('tenant_domains', 1);
        }

        TenantDomain::create([
            'tenant_id' => $secondTenant->id,
            'domain' => 'shared.example.test',
            'path_prefix' => '/second',
            'type' => 'path',
        ]);
        TenantDomain::create([
            'tenant_id' => $thirdTenant->id,
            'domain' => 'shared.example.test',
            'path_prefix' => '/third',
            'type' => 'path',
        ]);

        $this->assertDatabaseCount('tenant_domains', 3);
        $this->assertTrue($legacyPlan->subscriptions()->where('is_legacy', true)->exists());
    }

    private function createTenant(string $slug): Tenant
    {
        return Tenant::create([
            'uuid' => (string) Str::uuid(),
            'slug' => $slug,
            'name' => ucfirst(str_replace('-', ' ', $slug)),
            'status' => 'pending_approval',
        ]);
    }
}
