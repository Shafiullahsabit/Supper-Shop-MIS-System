# SaaS foundation: Phase 1

Phase 1 adds the shared-database tenant foundation and maps existing SuperShop
records to one legacy tenant. It does not add request tenant resolution, tenant
scopes, tenant-aware authorization, registration, or billing behavior.
Tenant domain records support host-based tenants and multiple path prefixes on
the same host; Phase 2 must normalize hosts and resolve the longest matching
path prefix.

## Migration contents

1. `2026_12_02_120000_create_saas_foundation_tables` creates tenants, plans,
   domains, memberships, subscriptions, billing payments, platform admins, and
   platform audit logs.
2. `2026_12_02_120100_add_tenant_ownership_columns` adds nullable `tenant_id`
   columns and tenant foreign keys to tenant-owned business tables and the
   Spatie role assignment tables. It also adds a composite membership-to-branch
   foreign key.
3. `2026_12_02_120200_backfill_legacy_tenant` creates the active legacy
   SuperShop tenant, a zero-cost grandfathered subscription, and memberships
   for current users. Existing row IDs and branch assignments are unchanged.

The `tenant_id` columns remain nullable during this phase so the current
application can continue writing records before Phase 2 adds tenant context.
Phase 2 must backfill any rows created in the interim and enforce required
tenant ownership before enabling tenant-scoped authorization.

Spatie Permission teams remain disabled in this phase. The new `tenant_id`
columns are populated, but existing role checks continue to use the current
single-business behavior until Phase 2 installs tenant context and changes
Spatie's pivot keys.

## Rollback

Do not roll back after Phase 2 has created additional tenants, memberships,
domains, subscriptions, payments, platform-admin grants, or audit records.
The data-backfill rollback checks for these cases and aborts rather than
silently deleting those records.

For a staging rollback before Phase 2:

1. Back up the database and put the application in maintenance mode.
2. Confirm these three migrations are the latest migration batch.
3. Review the migration output and run `php artisan migrate:rollback --step=3`.
4. Verify users, roles, branches, and business rows still exist and that their
   original IDs and relationships are intact.

Never use `migrate:fresh` or truncate tables. Do not run these migrations or
rollback commands against production without a separately approved deployment
and tested backup/restore procedure.
