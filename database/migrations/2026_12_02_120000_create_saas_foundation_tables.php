<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('slug')->unique();
            $table->string('name');
            $table->string('status', 32)->default('pending_approval')->index();
            $table->boolean('is_legacy')->default(false);
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('suspended_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('code')->unique();
            $table->string('name');
            $table->unsignedBigInteger('price_minor')->default(0);
            $table->char('currency', 3)->default('USD');
            $table->string('billing_interval', 16)->default('month');
            $table->unsignedSmallInteger('interval_count')->default(1);
            $table->unsignedSmallInteger('trial_days')->default(7);
            $table->json('limits')->nullable();
            $table->json('features')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('tenant_domains', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->string('domain');
            $table->string('path_prefix')->nullable();
            $table->string('type', 16)->default('subdomain');
            $table->string('verification_status', 24)->default('pending');
            $table->char('verification_token_hash', 64)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->unsignedBigInteger('primary_tenant_id')
                ->nullable()
                ->storedAs('CASE WHEN is_primary = 1 THEN tenant_id ELSE NULL END');
            $table->string('exclusive_domain')
                ->nullable()
                ->storedAs('CASE WHEN path_prefix IS NULL THEN domain ELSE NULL END');
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->unique('primary_tenant_id', 'tenant_domains_primary_tenant_unique');
            $table->unique('exclusive_domain', 'tenant_domains_exclusive_domain_unique');
            $table->unique(['domain', 'path_prefix'], 'tenant_domains_domain_path_unique');
            $table->index(['tenant_id', 'verification_status']);
        });

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('plan_id')->constrained()->restrictOnDelete();
            $table->string('status', 24)->default('trialing');
            $table->string('billing_provider', 32)->nullable();
            $table->string('provider_subscription_id')->nullable();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->timestamp('started_at');
            $table->timestamp('current_period_start')->nullable();
            $table->timestamp('current_period_end')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->boolean('is_legacy')->default(false);
            $table->timestamps();
            $table->unique(['tenant_id', 'id'], 'subscriptions_tenant_id_id_unique');
            $table->unique(
                ['billing_provider', 'provider_subscription_id'],
                'subscriptions_provider_subscription_unique'
            );
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('tenant_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('home_branch_id')->nullable();
            $table->string('status', 24)->default('active');
            $table->timestamp('legacy_imported_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'user_id'], 'tenant_memberships_tenant_user_unique');
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('billing_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('subscription_id');
            $table->unsignedBigInteger('refund_of_id')->nullable();
            $table->string('provider', 32)->default('manual');
            $table->string('provider_payment_id')->nullable();
            $table->string('idempotency_key')->nullable();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('status', 24)->default('pending');
            $table->json('metadata')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'id'], 'billing_payments_tenant_id_id_unique');
            $table->foreign(['tenant_id', 'subscription_id'], 'billing_payments_tenant_subscription_foreign')
                ->references(['tenant_id', 'id'])
                ->on('subscriptions')
                ->restrictOnDelete();
            $table->foreign(['tenant_id', 'refund_of_id'], 'billing_payments_tenant_refund_foreign')
                ->references(['tenant_id', 'id'])
                ->on('billing_payments')
                ->restrictOnDelete();
            $table->unique(['provider', 'provider_payment_id'], 'billing_payments_provider_payment_unique');
            $table->unique(['tenant_id', 'idempotency_key'], 'billing_payments_tenant_idempotency_unique');
            $table->index(['tenant_id', 'status', 'created_at']);
        });

        Schema::create('platform_admins', function (Blueprint $table) {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->foreignId('granted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('granted_at');
            $table->timestamps();
        });

        Schema::create('platform_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 100);
            $table->string('subject_type', 100)->nullable();
            $table->string('subject_id', 100)->nullable();
            $table->json('metadata')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'created_at']);
            $table->index(['actor_id', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach ([
            'platform_audit_logs',
            'platform_admins',
            'billing_payments',
            'tenant_memberships',
            'subscriptions',
            'tenant_domains',
            'plans',
            'tenants',
        ] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("Cannot drop {$table} while it contains data.");
            }
        }

        Schema::dropIfExists('platform_audit_logs');
        Schema::dropIfExists('platform_admins');
        Schema::dropIfExists('billing_payments');
        Schema::dropIfExists('tenant_memberships');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('tenant_domains');
        Schema::dropIfExists('plans');
        Schema::dropIfExists('tenants');
    }
};
