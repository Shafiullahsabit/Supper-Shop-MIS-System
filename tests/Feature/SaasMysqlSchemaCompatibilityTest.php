<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SaasMysqlSchemaCompatibilityTest extends TestCase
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

    public function test_phase_one_schema_fits_mysql_features_and_index_limits(): void
    {
        $connection = DB::connection();
        if ($connection->getDriverName() !== 'mysql') {
            $this->markTestSkipped('Run this read-only check against a migrated MySQL staging database.');
        }

        $schema = $connection->getDatabaseName();
        $server = DB::selectOne(
            'SELECT VERSION() AS version, @@character_set_database AS charset, @@innodb_page_size AS page_size'
        );

        $this->assertTrue(version_compare($server->version, '8.0.0', '>='));
        $this->assertSame('utf8mb4', strtolower($server->charset));

        $tables = array_merge(self::TENANT_TABLES, [
            'tenants',
            'plans',
            'tenant_domains',
            'subscriptions',
            'tenant_memberships',
            'billing_payments',
            'platform_admins',
            'platform_audit_logs',
        ]);
        $tableEngines = DB::table('information_schema.tables')
            ->where('table_schema', $schema)
            ->whereIn('table_name', $tables)
            ->selectRaw('TABLE_NAME AS table_name, ENGINE AS engine, ROW_FORMAT AS row_format')
            ->get()
            ->keyBy('table_name');

        foreach ($tables as $table) {
            $this->assertSame('InnoDB', $tableEngines->get($table)?->engine, "{$table} must use InnoDB.");
        }
        $this->assertContains(
            strtoupper($tableEngines->get('tenant_domains')?->row_format ?? ''),
            ['DYNAMIC', 'COMPRESSED'],
            'tenant_domains must use a row format that supports large indexes.'
        );

        $domainColumns = DB::table('information_schema.columns')
            ->where('table_schema', $schema)
            ->where('table_name', 'tenant_domains')
            ->whereIn('column_name', ['domain', 'path_prefix', 'primary_tenant_id', 'exclusive_domain'])
            ->selectRaw(
                'COLUMN_NAME AS column_name, COLUMN_TYPE AS column_type, '
                .'CHARACTER_SET_NAME AS character_set_name, '
                .'CHARACTER_MAXIMUM_LENGTH AS character_maximum_length, EXTRA AS extra'
            )
            ->get()
            ->keyBy('column_name');

        $this->assertStringContainsString('stored generated', strtolower($domainColumns['primary_tenant_id']->extra));
        $this->assertStringContainsString('stored generated', strtolower($domainColumns['exclusive_domain']->extra));
        $this->assertSame('utf8mb4', strtolower($domainColumns['domain']->character_set_name));
        $this->assertSame('utf8mb4', strtolower($domainColumns['path_prefix']->character_set_name));

        $maxIndexBytes = min(3072, (int) $server->page_size * 3 / 16);
        $domainPathIndexBytes = (
            (int) $domainColumns['domain']->character_maximum_length
            + (int) $domainColumns['path_prefix']->character_maximum_length
        ) * 4;
        $this->assertLessThanOrEqual($maxIndexBytes, $domainPathIndexBytes);
        $exclusiveDomainIndexBytes = (int) $domainColumns['exclusive_domain']->character_maximum_length * 4;
        $this->assertLessThanOrEqual($maxIndexBytes, $exclusiveDomainIndexBytes);

        $domainPathIndex = DB::table('information_schema.statistics')
            ->where('table_schema', $schema)
            ->where('table_name', 'tenant_domains')
            ->where('index_name', 'tenant_domains_domain_path_unique')
            ->orderBy('seq_in_index')
            ->selectRaw('COLUMN_NAME AS column_name')
            ->get()
            ->pluck('column_name')
            ->all();
        $this->assertSame(['domain', 'path_prefix'], $domainPathIndex);

        $this->assertCompositeForeignKey(
            $schema,
            'tenant_memberships',
            'tenant_memberships_tenant_branch_foreign',
            ['tenant_id', 'home_branch_id'],
            'branches',
            ['tenant_id', 'id']
        );
        $this->assertCompositeForeignKey(
            $schema,
            'billing_payments',
            'billing_payments_tenant_subscription_foreign',
            ['tenant_id', 'subscription_id'],
            'subscriptions',
            ['tenant_id', 'id']
        );
        $this->assertCompositeForeignKey(
            $schema,
            'billing_payments',
            'billing_payments_tenant_refund_foreign',
            ['tenant_id', 'refund_of_id'],
            'billing_payments',
            ['tenant_id', 'id']
        );
        $this->assertUnsignedBigintColumnsMatch(
            $schema,
            [
                ['tenant_memberships', 'tenant_id'],
                ['branches', 'tenant_id'],
                ['billing_payments', 'tenant_id'],
                ['billing_payments', 'refund_of_id'],
                ['billing_payments', 'id'],
                ['subscriptions', 'tenant_id'],
            ]
        );
    }

    /**
     * @param  list<string>  $localColumns
     * @param  list<string>  $referencedColumns
     */
    private function assertCompositeForeignKey(
        string $schema,
        string $table,
        string $constraint,
        array $localColumns,
        string $referencedTable,
        array $referencedColumns
    ): void {
        $columns = DB::table('information_schema.key_column_usage')
            ->where('table_schema', $schema)
            ->where('table_name', $table)
            ->where('constraint_name', $constraint)
            ->orderBy('ordinal_position')
            ->selectRaw(
                'COLUMN_NAME AS column_name, REFERENCED_TABLE_NAME AS referenced_table_name, '
                .'REFERENCED_COLUMN_NAME AS referenced_column_name'
            )
            ->get();

        $this->assertSame($localColumns, $columns->pluck('column_name')->all());
        $this->assertSame([$referencedTable, $referencedTable], $columns->pluck('referenced_table_name')->all());
        $this->assertSame($referencedColumns, $columns->pluck('referenced_column_name')->all());
    }

    /**
     * @param  list<array{0: string, 1: string}>  $columns
     */
    private function assertUnsignedBigintColumnsMatch(string $schema, array $columns): void
    {
        $types = DB::table('information_schema.columns')
            ->where('table_schema', $schema)
            ->where(function ($query) use ($columns) {
                foreach ($columns as [$table, $column]) {
                    $query->orWhere(function ($query) use ($table, $column) {
                        $query->where('table_name', $table)->where('column_name', $column);
                    });
                }
            })
            ->selectRaw('TABLE_NAME AS table_name, COLUMN_NAME AS column_name, COLUMN_TYPE AS column_type')
            ->get()
            ->mapWithKeys(fn ($row) => [$row->table_name.'.'.$row->column_name => strtolower($row->column_type)]);

        $this->assertCount(count($columns), $types);
        foreach ($types as $type) {
            $this->assertSame('bigint unsigned', $type);
        }
    }
}
