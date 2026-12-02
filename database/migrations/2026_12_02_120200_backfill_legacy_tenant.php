<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    private const TENANT_TABLES = [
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

    public function up(): void
    {
        $now = now();
        $shopName = Schema::hasTable('settings')
            ? DB::table('settings')->where('key', 'shop_name')->value('value')
            : null;

        $tenantId = DB::table('tenants')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'slug' => 'supershop',
            'name' => $shopName ?: 'SuperShop',
            'status' => 'active',
            'is_legacy' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $planId = DB::table('plans')->insertGetId([
            'code' => 'legacy-grandfathered',
            'name' => 'Legacy SuperShop',
            'price_minor' => 0,
            'currency' => 'USD',
            'billing_interval' => 'year',
            'interval_count' => 1,
            'trial_days' => 0,
            'is_active' => false,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        DB::table('subscriptions')->insert([
            'tenant_id' => $tenantId,
            'plan_id' => $planId,
            'status' => 'active',
            'amount_minor' => 0,
            'currency' => 'USD',
            'started_at' => $now,
            'is_legacy' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        foreach (self::TENANT_TABLES as $tableName) {
            DB::table($tableName)->whereNull('tenant_id')->update(['tenant_id' => $tenantId]);
        }

        DB::table('users')->orderBy('id')->chunk(500, function ($users) use ($tenantId, $now): void {
            $memberships = [];

            foreach ($users as $user) {
                $memberships[] = [
                    'tenant_id' => $tenantId,
                    'user_id' => $user->id,
                    'home_branch_id' => $user->branch_id,
                    'status' => 'active',
                    'legacy_imported_at' => $now,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }

            if ($memberships !== []) {
                DB::table('tenant_memberships')->insert($memberships);
            }
        });
    }

    public function down(): void
    {
        $tenant = DB::table('tenants')->where('slug', 'supershop')->first();

        if (! $tenant) {
            return;
        }

        if (DB::table('tenants')->where('id', '!=', $tenant->id)->exists()) {
            throw new RuntimeException('Cannot reverse the legacy backfill while other tenants exist.');
        }

        if (! $tenant->is_legacy || $tenant->status !== 'active' || $tenant->approved_by !== null
            || $tenant->suspended_at !== null || $tenant->deleted_at !== null) {
            throw new RuntimeException('Cannot reverse the legacy backfill after the legacy tenant changed.');
        }

        if (DB::table('tenant_memberships')
            ->where('tenant_id', $tenant->id)
            ->whereNull('legacy_imported_at')
            ->exists()) {
            throw new RuntimeException('Cannot reverse the legacy backfill after new memberships were added.');
        }

        if (DB::table('tenant_memberships')->where('tenant_id', $tenant->id)->count() !== DB::table('users')->count()) {
            throw new RuntimeException('Cannot reverse the legacy backfill after membership data changed.');
        }

        $changedMembership = DB::table('tenant_memberships as memberships')
            ->join('users', 'users.id', '=', 'memberships.user_id')
            ->where('memberships.tenant_id', $tenant->id)
            ->where(function ($query) {
                $query->where('memberships.status', '!=', 'active')
                    ->orWhereColumn('memberships.home_branch_id', '!=', 'users.branch_id')
                    ->orWhere(function ($query) {
                        $query->whereNull('memberships.home_branch_id')
                            ->whereNotNull('users.branch_id');
                    })
                    ->orWhere(function ($query) {
                        $query->whereNotNull('memberships.home_branch_id')
                            ->whereNull('users.branch_id');
                    });
            })
            ->exists();

        if ($changedMembership) {
            throw new RuntimeException('Cannot reverse the legacy backfill after membership assignments changed.');
        }

        foreach (['tenant_domains', 'billing_payments', 'platform_admins', 'platform_audit_logs'] as $tableName) {
            if (DB::table($tableName)->exists()) {
                throw new RuntimeException("Cannot reverse the legacy backfill while {$tableName} contains data.");
            }
        }

        $subscription = DB::table('subscriptions')->where('tenant_id', $tenant->id)->first();
        $legacyPlan = DB::table('plans')->where('code', 'legacy-grandfathered')->first();

        if (! $subscription || ! $legacyPlan
            || DB::table('subscriptions')->where('tenant_id', $tenant->id)->count() !== 1
            || ! $subscription->is_legacy
            || $subscription->status !== 'active'
            || (int) $subscription->plan_id !== (int) $legacyPlan->id
            || (int) $subscription->amount_minor !== 0) {
            throw new RuntimeException('Cannot reverse the legacy backfill after subscription data changed.');
        }

        if (DB::table('plans')->count() !== 1
            || (int) $legacyPlan->price_minor !== 0
            || $legacyPlan->is_active) {
            throw new RuntimeException('Cannot reverse the legacy backfill after plan data changed.');
        }

        foreach (self::TENANT_TABLES as $tableName) {
            DB::table($tableName)->where('tenant_id', $tenant->id)->update(['tenant_id' => null]);
        }

        DB::table('tenant_memberships')->where('tenant_id', $tenant->id)->delete();
        DB::table('subscriptions')->where('tenant_id', $tenant->id)->delete();
        DB::table('plans')->where('code', 'legacy-grandfathered')->delete();
        DB::table('tenants')->where('id', $tenant->id)->delete();
    }
};
