<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BootstrapPlatformAdmin extends Command
{
    protected $signature = 'platform-admin:bootstrap {email} {--confirm : Confirm the one-time platform admin bootstrap}';

    protected $description = 'Grant the first platform admin to an existing active user';

    public function handle(): int
    {
        if (! app()->runningInConsole()) {
            $this->error('Platform admin bootstrap can only run from the command line.');

            return self::FAILURE;
        }

        if (! $this->option('confirm')) {
            $this->error('Pass --confirm to run this one-time console-only bootstrap.');

            return self::FAILURE;
        }

        $email = $this->argument('email');

        $error = DB::transaction(function () use ($email): ?string {
            $user = User::query()->where('email', $email)->lockForUpdate()->first();
            if (! $user || ! $user->is_active) {
                return 'An existing active user with that email is required.';
            }

            $legacyTenant = DB::table('tenants')
                ->where('slug', 'supershop')
                ->lockForUpdate()
                ->first();

            if (! $legacyTenant) {
                return 'The legacy SuperShop tenant must exist before platform admin bootstrap.';
            }

            if (DB::table('platform_admins')->exists()) {
                return 'A platform admin already exists; bootstrap is one-time only.';
            }

            $now = now();
            DB::table('platform_admins')->insert([
                'user_id' => $user->id,
                'granted_by' => null,
                'granted_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('platform_audit_logs')->insert([
                'actor_id' => null,
                'tenant_id' => null,
                'action' => 'platform_admin.bootstrap',
                'subject_type' => User::class,
                'subject_id' => (string) $user->id,
                'metadata' => json_encode(['email' => $user->email], JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            return null;
        });

        if ($error !== null) {
            $this->error($error);

            return self::FAILURE;
        }

        $this->info("Platform admin bootstrapped for {$email}.");

        return self::SUCCESS;
    }
}
