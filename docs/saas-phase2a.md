# SaaS foundation: Phase 2A

Phase 2A hardens the legacy backfill and establishes the Platform Admin
authorization boundary. It does not enable tenant access, Spatie Teams,
tenant middleware, or tenant-scoped application queries.

## Legacy backfill recovery

The legacy data migration runs its writes in one database transaction. It
reuses the reserved `supershop` tenant and `legacy-grandfathered` plan only
when their ownership and expected values match. It fills nullable ownership
columns, resumes matching legacy memberships, and rejects conflicting state
instead of overwriting another tenant's rows.

Use InnoDB for all affected MySQL tables. Run the migration during a planned
maintenance window so existing application writes cannot race the backfill.
If a failed migration left partial data from an earlier version, review that
state before retrying; the new backfill resumes only recognizable legacy rows.

## Platform Admin

Business role names, including `Super Admin`, do not grant platform authority.
The `platform-admin` Gate ability checks only for a `platform_admins` record.
The one-time command requires an existing active user, the legacy tenant, and
an explicit confirmation:

```powershell
php artisan platform-admin:bootstrap user@example.com --confirm
```

The command is console-only, refuses to run if any platform admin already
exists, and writes a platform audit record in the same transaction. It does
not create users or alter business roles. Access to the production command
line must remain restricted to trusted operators. No grant/revoke web routes
are introduced in this phase.

## MySQL staging compatibility

After applying Phase 1 migrations to a disposable MySQL staging clone, run:

```powershell
php artisan test --filter=SaasMysqlSchemaCompatibilityTest
```

This test is read-only. Under SQLite it skips. Against MySQL it checks server
version, database/column charset, InnoDB engines, stored generated columns,
the `domain,path_prefix` composite index against the InnoDB page-size limit,
generated-domain index, suitable `tenant_domains` row format, composite
foreign keys, and matching unsigned BIGINT key types. It does not modify data;
use only a disposable staging clone for the MySQL check.

Do not use `migrate:fresh`, truncate business tables, or treat a passing
SQLite test as proof that the MySQL migration will succeed.
