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
        DB::transaction(function (): void {
            $now = now();
            $tenant = DB::table('tenants')->where('slug', 'supershop')->lockForUpdate()->first();

            if (! $tenant) {
                if (DB::table('tenants')->exists()) {
                    throw new RuntimeException('Cannot initialize the legacy tenant after another tenant exists.');
                }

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
            } else {
                if (! $tenant->is_legacy || $tenant->status !== 'active'
                    || $tenant->approved_by !== null || $tenant->suspended_at !== null
                    || $tenant->deleted_at !== null) {
                    throw new RuntimeException('The existing supershop tenant does not match the legacy tenant state.');
                }

                $tenantId = (int) $tenant->id;
            }

            if (DB::table('tenants')->where('id', '!=', $tenantId)->exists()) {
                foreach (self::TENANT_TABLES as $tableName) {
                    if (DB::table($tableName)->whereNull('tenant_id')->exists()) {
                        throw new RuntimeException(
                            "Cannot safely repeat the legacy backfill while {$tableName} has unowned rows."
                        );
                    }
                }

                $plan = DB::table('plans')->where('code', 'legacy-grandfathered')->first();
                $legacySubscriptions = DB::table('subscriptions')
                    ->where('tenant_id', $tenantId)
                    ->where('is_legacy', true)
                    ->get();

                if (! $plan || ! $this->isLegacyPlan($plan)
                    || $legacySubscriptions->count() !== 1
                    || ! $this->isLegacySubscription($legacySubscriptions->first(), $plan)) {
                    throw new RuntimeException('The legacy tenant backfill is incomplete or inconsistent.');
                }

                $missingLegacyMembership = DB::table('users')
                    ->where('created_at', '<=', $tenant->created_at)
                    ->whereNotExists(function ($query) use ($tenantId) {
                        $query->selectRaw('1')
                            ->from('tenant_memberships')
                            ->whereColumn('tenant_memberships.user_id', 'users.id')
                            ->where('tenant_memberships.tenant_id', $tenantId)
                            ->whereNotNull('tenant_memberships.legacy_imported_at');
                    })
                    ->exists();

                if ($missingLegacyMembership) {
                    throw new RuntimeException('The legacy tenant backfill is missing imported user memberships.');
                }

                return;
            }

            $plan = DB::table('plans')->where('code', 'legacy-grandfathered')->first();
            if (! $plan) {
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
                $plan = DB::table('plans')->where('id', $planId)->first();
            }

            if (! $this->isLegacyPlan($plan)) {
                throw new RuntimeException('The legacy-grandfathered plan already exists with unexpected values.');
            }

            $legacySubscriptions = DB::table('subscriptions')
                ->where('tenant_id', $tenantId)
                ->where('is_legacy', true)
                ->get();

            if ($legacySubscriptions->count() > 1) {
                throw new RuntimeException('Multiple legacy subscriptions exist for the SuperShop tenant.');
            }

            if ($legacySubscriptions->isEmpty()) {
                if (DB::table('subscriptions')->where('tenant_id', $tenantId)->exists()) {
                    throw new RuntimeException('A non-legacy subscription already exists for the SuperShop tenant.');
                }

                DB::table('subscriptions')->insert([
                    'tenant_id' => $tenantId,
                    'plan_id' => $plan->id,
                    'status' => 'active',
                    'amount_minor' => 0,
                    'currency' => 'USD',
                    'started_at' => $now,
                    'is_legacy' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } elseif (! $this->isLegacySubscription($legacySubscriptions->first(), $plan)) {
                throw new RuntimeException('The legacy subscription already exists with unexpected values.');
            }

            foreach (self::TENANT_TABLES as $tableName) {
                if (DB::table($tableName)->whereNotNull('tenant_id')->where('tenant_id', '!=', $tenantId)->exists()) {
                    throw new RuntimeException("Unexpected tenant ownership exists in {$tableName}.");
                }

                DB::table($tableName)->whereNull('tenant_id')->update(['tenant_id' => $tenantId]);
            }

            DB::table('users')->orderBy('id')->chunk(500, function ($users) use ($tenantId, $now): void {
                $userIds = $users->pluck('id')->all();
                $existingMemberships = DB::table('tenant_memberships')
                    ->where('tenant_id', $tenantId)
                    ->whereIn('user_id', $userIds)
                    ->get()
                    ->keyBy('user_id');
                $newMemberships = [];

                foreach ($users as $user) {
                    $membership = $existingMemberships->get($user->id);

                    if ($membership) {
                        if ($membership->status !== 'active'
                            || $membership->home_branch_id != $user->branch_id) {
                            throw new RuntimeException(
                                "Existing membership for user {$user->id} conflicts with the legacy branch assignment."
                            );
                        }

                        if ($membership->legacy_imported_at === null) {
                            DB::table('tenant_memberships')
                                ->where('id', $membership->id)
                                ->update([
                                    'legacy_imported_at' => $now,
                                    'updated_at' => $now,
                                ]);
                        }

                        continue;
                    }

                    $newMemberships[] = [
                        'tenant_id' => $tenantId,
                        'user_id' => $user->id,
                        'home_branch_id' => $user->branch_id,
                        'status' => 'active',
                        'legacy_imported_at' => $now,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ];
                }

                if ($newMemberships !== []) {
                    DB::table('tenant_memberships')->insert($newMemberships);
                }
            });
        });
    }

    private function isLegacyPlan(object $plan): bool
    {
        return $plan->name === 'Legacy SuperShop'
            && (int) $plan->price_minor === 0
            && $plan->currency === 'USD'
            && $plan->billing_interval === 'year'
            && (int) $plan->interval_count === 1
            && (int) $plan->trial_days === 0
            && ! $plan->is_active
            && $plan->limits === null
            && $plan->features === null;
    }

    private function isLegacySubscription(object $subscription, object $plan): bool
    {
        return (int) $subscription->plan_id === (int) $plan->id
            && $subscription->status === 'active'
            && $subscription->billing_provider === null
            && $subscription->provider_subscription_id === null
            && (int) $subscription->amount_minor === 0
            && $subscription->currency === 'USD'
            && $subscription->current_period_start === null
            && $subscription->current_period_end === null
            && $subscription->trial_ends_at === null
            && $subscription->started_at === $subscription->created_at
            && $subscription->updated_at === $subscription->created_at;
    }

    public function down(): void
    {
        DB::transaction(function (): void {
            $tenant = DB::table('tenants')->where('slug', 'supershop')->lockForUpdate()->first();

            if (! $tenant) {
                return;
            }

            if (DB::table('tenants')->where('id', '!=', $tenant->id)->exists()) {
                throw new RuntimeException('Cannot reverse the legacy backfill while other tenants exist.');
            }

            if (! $tenant->is_legacy || $tenant->status !== 'active' || $tenant->approved_by !== null
                || $tenant->suspended_at !== null || $tenant->deleted_at !== null
                || $tenant->created_at !== $tenant->updated_at) {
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
                || (int) $subscription->amount_minor !== 0
                || $subscription->currency !== 'USD'
                || $subscription->billing_provider !== null
                || $subscription->provider_subscription_id !== null
                || $subscription->current_period_start !== null
                || $subscription->current_period_end !== null
                || $subscription->trial_ends_at !== null
                || $subscription->started_at !== $subscription->created_at
                || $subscription->created_at !== $subscription->updated_at) {
                throw new RuntimeException('Cannot reverse the legacy backfill after subscription data changed.');
            }

            if (DB::table('plans')->count() !== 1
                || (int) $legacyPlan->price_minor !== 0
                || $legacyPlan->name !== 'Legacy SuperShop'
                || $legacyPlan->currency !== 'USD'
                || $legacyPlan->billing_interval !== 'year'
                || (int) $legacyPlan->interval_count !== 1
                || (int) $legacyPlan->trial_days !== 0
                || $legacyPlan->is_active
                || $legacyPlan->limits !== null
                || $legacyPlan->features !== null
                || $legacyPlan->created_at !== $legacyPlan->updated_at) {
                throw new RuntimeException('Cannot reverse the legacy backfill after plan data changed.');
            }

            foreach (self::TENANT_TABLES as $tableName) {
                DB::table($tableName)->where('tenant_id', $tenant->id)->update(['tenant_id' => null]);
            }
            DB::table('tenant_memberships')->where('tenant_id', $tenant->id)->delete();
            DB::table('subscriptions')->where('tenant_id', $tenant->id)->delete();
            DB::table('plans')->where('code', 'legacy-grandfathered')->delete();
            DB::table('tenants')->where('id', $tenant->id)->delete();
        });
    }
};
