<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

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
        foreach (self::TENANT_TABLES as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                $table->unsignedBigInteger('tenant_id')->nullable();
                $table->index('tenant_id', "{$tableName}_tenant_id_index");
                $table->foreign('tenant_id', "{$tableName}_tenant_id_foreign")
                    ->references('id')
                    ->on('tenants')
                    ->restrictOnDelete();
            });
        }

        Schema::table('branches', function (Blueprint $table) {
            $table->unique(['tenant_id', 'id'], 'branches_tenant_id_id_unique');
        });

        Schema::table('tenant_memberships', function (Blueprint $table) {
            $table->index(
                ['tenant_id', 'home_branch_id'],
                'tenant_memberships_tenant_branch_index'
            );
            $table->foreign(
                ['tenant_id', 'home_branch_id'],
                'tenant_memberships_tenant_branch_foreign'
            )->references(['tenant_id', 'id'])
                ->on('branches')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tenant_memberships', function (Blueprint $table) {
            $table->dropForeign('tenant_memberships_tenant_branch_foreign');
            $table->dropIndex('tenant_memberships_tenant_branch_index');
        });

        Schema::table('branches', function (Blueprint $table) {
            $table->dropUnique('branches_tenant_id_id_unique');
        });

        foreach (array_reverse(self::TENANT_TABLES) as $tableName) {
            Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                $table->dropForeign("{$tableName}_tenant_id_foreign");
                $table->dropIndex("{$tableName}_tenant_id_index");
                $table->dropColumn('tenant_id');
            });
        }
    }
};
