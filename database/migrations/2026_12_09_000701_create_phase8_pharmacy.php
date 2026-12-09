<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Extension of the existing product catalog (generic name,
        // strength, dosage form, manufacturer and the prescription
        // flag already live on products). No product duplication.
        Schema::create('medicine_details', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('pharma_category')->nullable();
            $table->string('registration_number')->nullable();
            $table->text('storage_instructions')->nullable();
            $table->boolean('temperature_sensitive')->default(false);
            $table->decimal('pack_size', 15, 4)->nullable();
            $table->foreignId('pack_unit_id')->nullable()->constrained('units')->nullOnDelete();
            $table->timestamps();
            $table->unique(['tenant_id', 'product_id']);
        });

        Schema::create('prescriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->string('reference');
            $table->string('patient_name');
            $table->string('patient_contact')->nullable();
            $table->string('prescriber_name');
            $table->date('prescription_date');
            $table->date('valid_until')->nullable();
            $table->string('status')->default('draft');
            $table->text('notes')->nullable();
            $table->string('attachment_path')->nullable();
            $table->string('attachment_name')->nullable();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'reference']);
            $table->index(['tenant_id', 'branch_id', 'status']);
        });

        Schema::create('prescription_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('prescription_id')->constrained('prescriptions')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('strength')->nullable();
            $table->text('dosage_instructions')->nullable();
            $table->string('frequency')->nullable();
            $table->string('duration')->nullable();
            $table->decimal('quantity_prescribed', 15, 4);
            $table->decimal('quantity_dispensed', 15, 4)->default(0);
            $table->integer('refills_allowed')->default(0);
            $table->integer('refills_used')->default(0);
            $table->string('verification_status')->default('pending');
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'prescription_id']);
        });

        Schema::create('prescription_dispensings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignId('prescription_id')->constrained('prescriptions')->cascadeOnDelete();
            $table->foreignId('prescription_item_id')->constrained('prescription_items')->cascadeOnDelete();
            $table->foreignId('sale_id')->constrained('sales')->cascadeOnDelete();
            $table->foreignId('sale_item_id')->constrained('sale_items')->cascadeOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained('batches')->nullOnDelete();
            $table->decimal('quantity', 15, 4);
            $table->foreignId('branch_id')->constrained('branches')->cascadeOnDelete();
            $table->foreignId('dispensed_by')->constrained('users')->cascadeOnDelete();
            $table->timestamp('dispensed_at');
            $table->timestamps();
            $table->unique(['tenant_id', 'sale_item_id', 'batch_id']);
            $table->index(['tenant_id', 'prescription_id']);
        });

        Schema::create('batch_recalls', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('reference');
            $table->string('manufacturer')->nullable();
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->string('batch_number')->nullable();
            $table->foreignId('batch_id')->nullable()->constrained('batches')->nullOnDelete();
            $table->text('reason');
            $table->string('severity')->default('medium');
            $table->date('recall_date');
            $table->string('source')->nullable();
            $table->string('document_path')->nullable();
            $table->string('document_name')->nullable();
            $table->foreignId('initiated_by')->constrained('users')->cascadeOnDelete();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->string('status')->default('draft');
            $table->timestamp('completed_at')->nullable();
            $table->json('affected_stock_snapshot')->nullable();
            $table->timestamps();
            $table->unique(['tenant_id', 'reference']);
            $table->index(['tenant_id', 'status']);
        });

        // Batch lifecycle: quarantine / recall status on the existing
        // batch record. Stock quantities stay in the stock ledger.
        Schema::table('batches', function (Blueprint $table): void {
            $table->string('status')->default('active')->after('cost_price');
            $table->string('manufacturer')->nullable()->after('status');
            $table->foreignId('recall_id')->nullable()->after('manufacturer')->constrained('batch_recalls')->nullOnDelete();
            $table->foreignId('quarantined_by')->nullable()->after('recall_id')->constrained('users')->nullOnDelete();
            $table->timestamp('quarantined_at')->nullable()->after('quarantined_by');
            $table->text('quarantine_reason')->nullable()->after('quarantined_at');
            $table->foreignId('released_by')->nullable()->after('quarantine_reason')->constrained('users')->nullOnDelete();
            $table->timestamp('released_at')->nullable()->after('released_by');
        });

        // Prescription linkage on the existing sale records.
        Schema::table('sales', function (Blueprint $table): void {
            $table->foreignId('prescription_id')->nullable()->after('customer_id')->constrained('prescriptions')->nullOnDelete();
        });
        Schema::table('sale_items', function (Blueprint $table): void {
            $table->foreignId('prescription_item_id')->nullable()->after('product_id')->constrained('prescription_items')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', function (Blueprint $table): void {
            $table->dropForeign(['prescription_item_id']);
            $table->dropColumn('prescription_item_id');
        });
        Schema::table('sales', function (Blueprint $table): void {
            $table->dropForeign(['prescription_id']);
            $table->dropColumn('prescription_id');
        });
        Schema::table('batches', function (Blueprint $table): void {
            $table->dropForeign(['recall_id']);
            $table->dropForeign(['quarantined_by']);
            $table->dropForeign(['released_by']);
            $table->dropColumn(['status', 'manufacturer', 'recall_id', 'quarantined_by', 'quarantined_at', 'quarantine_reason', 'released_by', 'released_at']);
        });
        Schema::dropIfExists('batch_recalls');
        Schema::dropIfExists('prescription_dispensings');
        Schema::dropIfExists('prescription_items');
        Schema::dropIfExists('prescriptions');
        Schema::dropIfExists('medicine_details');
    }
};
