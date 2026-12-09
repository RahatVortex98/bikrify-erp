<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('subscription_plans');
            $table->string('status')->default('trial');
            $table->string('billing_cycle')->default('monthly'); // monthly|yearly
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamp('grace_ends_at')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->decimal('price_paid', 15, 2)->default(0);
            $table->timestamp('cancelled_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'status']);
            $table->index(['status', 'ends_at']);
        });

        Schema::create('subscription_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('plan_id')->constrained('subscription_plans');
            $table->string('method'); // bkash|nagad|bank|cash|other
            $table->decimal('amount', 15, 2);
            $table->string('transaction_reference')->nullable();
            $table->string('sender_number')->nullable();
            $table->string('status')->default('pending'); // pending|approved|rejected
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('review_note')->nullable();
            $table->string('receipt_path')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'status']);
        });

        Schema::create('subscription_histories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();
            $table->string('from_status')->nullable();
            $table->string('to_status');
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('note')->nullable();
            $table->timestamps();
            $table->index(['tenant_id']);
        });

        Schema::create('tenant_entitlements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('module_key')->nullable()->index();
            $table->string('feature_key')->nullable()->index();
            $table->boolean('enabled')->default(true);
            $table->string('source')->default('plan'); // plan|custom_agreement|manual
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'module_key']);
            $table->index(['tenant_id', 'feature_key']);
        });

        Schema::create('tenant_usage', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('metric')->index(); // users|branches|products|storage_mb
            $table->unsignedBigInteger('value')->default(0);
            $table->timestamp('measured_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'metric']);
        });

        Schema::create('custom_agreements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->json('modules')->nullable();
            $table->json('features')->nullable();
            $table->unsignedInteger('user_limit')->nullable();
            $table->unsignedInteger('branch_limit')->nullable();
            $table->unsignedInteger('storage_limit_mb')->nullable();
            $table->decimal('price', 15, 2)->default(0);
            $table->string('billing_cycle')->default('monthly');
            $table->date('starts_at')->nullable();
            $table->date('ends_at')->nullable();
            $table->string('support_level')->nullable();
            $table->string('contract_reference')->nullable();
            $table->text('notes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['tenant_id']);
        });

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('actor_type')->default('user'); // user|platform_admin|system
            $table->string('action');
            $table->string('auditable_type')->nullable();
            $table->unsignedBigInteger('auditable_id')->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'created_at']);
            $table->index(['auditable_type', 'auditable_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('custom_agreements');
        Schema::dropIfExists('tenant_usage');
        Schema::dropIfExists('tenant_entitlements');
        Schema::dropIfExists('subscription_histories');
        Schema::dropIfExists('subscription_payments');
        Schema::dropIfExists('subscriptions');
    }
};
