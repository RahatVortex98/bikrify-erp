<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 5: sales invoices, POS payments, returns/exchanges, customer
 * pricing, cash registers. Stock itself is never stored here — checkout,
 * cancellation and returns post to the Phase 3 stock ledger.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table): void {
            $table->string('code')->nullable()->after('name');
            $table->decimal('opening_balance', 15, 2)->default(0)->after('credit_limit');
            $table->text('notes')->nullable()->after('opening_balance');
            $table->unique(['tenant_id', 'code']);
        });

        Schema::table('sales', function (Blueprint $table): void {
            $table->foreignId('warehouse_id')->nullable()->after('branch_id')->constrained()->nullOnDelete();
            $table->foreignId('cashier_id')->nullable()->after('customer_id')->constrained('users')->nullOnDelete();
            $table->decimal('subtotal', 15, 2)->default(0)->after('total');
            $table->decimal('discount_total', 15, 2)->default(0)->after('subtotal');
            $table->decimal('tax_total', 15, 2)->default(0)->after('discount_total');
            $table->decimal('grand_total', 15, 2)->default(0)->after('tax_total');
            $table->decimal('returned_total', 15, 2)->default(0)->after('due');
            $table->decimal('refunded_total', 15, 2)->default(0)->after('returned_total');
            $table->decimal('change_due', 15, 2)->default(0)->after('refunded_total');
            $table->string('source')->default('pos')->after('status');
            $table->unsignedBigInteger('register_session_id')->nullable()->after('source');
            $table->unsignedBigInteger('exchanged_from_id')->nullable()->after('register_session_id');
            $table->text('notes')->nullable()->after('exchanged_from_id');
            $table->timestamp('cancelled_at')->nullable()->after('notes');
            $table->foreignId('cancelled_by')->nullable()->after('cancelled_at')->constrained('users')->nullOnDelete();
            $table->string('cancel_reason')->nullable()->after('cancelled_by');
            $table->index(['tenant_id', 'branch_id']);
            $table->index(['tenant_id', 'customer_id']);
            $table->index(['tenant_id', 'cashier_id']);
        });

        Schema::create('sale_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->default(0);
            $table->string('unit_name')->default('pcs');
            $table->decimal('unit_factor', 15, 4)->default(1);
            $table->decimal('quantity', 15, 4);
            $table->decimal('base_quantity', 15, 4);
            $table->decimal('unit_price', 15, 4);
            $table->decimal('unit_cost', 15, 4)->default(0);
            $table->decimal('discount_amount', 15, 2)->default(0);
            $table->decimal('tax_percent', 5, 2)->default(0);
            $table->decimal('line_total', 15, 2)->default(0);
            $table->decimal('returned_quantity', 15, 4)->default(0);
            $table->timestamps();
            $table->index(['tenant_id', 'sale_id']);
            $table->index(['tenant_id', 'product_id']);
        });

        Schema::create('sale_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->string('kind')->default('payment');
            $table->decimal('amount', 15, 2);
            $table->string('payment_method')->default('cash');
            $table->string('reference')->nullable();
            $table->date('paid_at');
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('idempotency_key')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'idempotency_key']);
            $table->index(['tenant_id', 'sale_id']);
            $table->index(['tenant_id', 'payment_method']);
        });

        Schema::create('sale_returns', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('warehouse_id')->constrained()->cascadeOnDelete();
            $table->string('return_no');
            $table->string('reason')->nullable();
            $table->decimal('total_value', 15, 2)->default(0);
            $table->string('refund_method')->default('none');
            $table->decimal('refund_amount', 15, 2)->default(0);
            $table->decimal('store_credit_amount', 15, 2)->default(0);
            $table->unsignedBigInteger('exchange_sale_id')->nullable();
            $table->foreignId('returned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('idempotency_key')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'return_no']);
            $table->unique(['tenant_id', 'idempotency_key']);
            $table->index(['tenant_id', 'sale_id']);
        });

        Schema::create('sale_return_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_return_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_item_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->default(0);
            $table->unsignedBigInteger('batch_id')->default(0);
            $table->decimal('quantity', 15, 4);
            $table->decimal('base_quantity', 15, 4);
            $table->decimal('unit_price', 15, 4);
            $table->boolean('restock')->default(true);
            $table->text('inspection_notes')->nullable();
            $table->json('serial_numbers')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'sale_return_id']);
        });

        Schema::create('customer_product_prices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->default(0);
            $table->decimal('price', 15, 4);
            $table->timestamps();
            $table->unique(['tenant_id', 'customer_id', 'product_id', 'variant_id'], 'cpp_tenant_customer_product_variant');
        });

        Schema::create('register_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('cashier_id')->constrained('users')->cascadeOnDelete();
            $table->string('status')->default('open');
            $table->decimal('opening_cash', 15, 2)->default(0);
            $table->decimal('expected_cash', 15, 2)->nullable();
            $table->decimal('counted_cash', 15, 2)->nullable();
            $table->decimal('difference', 15, 2)->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'branch_id', 'status']);
            $table->index(['tenant_id', 'cashier_id', 'status']);
        });

        Schema::create('register_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('register_session_id')->constrained()->cascadeOnDelete();
            $table->string('type');
            $table->decimal('amount', 15, 2);
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->text('notes')->nullable();
            $table->foreignId('recorded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['tenant_id', 'register_session_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('register_movements');
        Schema::dropIfExists('register_sessions');
        Schema::dropIfExists('customer_product_prices');
        Schema::dropIfExists('sale_return_items');
        Schema::dropIfExists('sale_returns');
        Schema::dropIfExists('sale_payments');
        Schema::dropIfExists('sale_items');

        Schema::table('sales', function (Blueprint $table): void {
            // MySQL refuses to drop a column still used by a foreign key:
            // drop the constraints first (SQLite tolerated the omission).
            $table->dropForeign(['warehouse_id']);
            $table->dropForeign(['cashier_id']);
            $table->dropForeign(['cancelled_by']);
            $table->dropIndex(['tenant_id', 'branch_id']);
            $table->dropIndex(['tenant_id', 'customer_id']);
            $table->dropIndex(['tenant_id', 'cashier_id']);
            $table->dropColumn([
                'warehouse_id', 'cashier_id', 'subtotal', 'discount_total', 'tax_total',
                'grand_total', 'returned_total', 'refunded_total', 'change_due', 'source',
                'register_session_id', 'exchanged_from_id', 'notes', 'cancelled_at',
                'cancelled_by', 'cancel_reason',
            ]);
        });

        Schema::table('customers', function (Blueprint $table): void {
            // Drop the unique index before the column (SQLite rebuild rule).
            $table->dropUnique(['tenant_id', 'code']);
            $table->dropColumn(['code', 'opening_balance', 'notes']);
        });
    }
};
