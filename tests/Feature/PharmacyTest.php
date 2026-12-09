<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\BatchRecall;
use App\Models\Branch;
use App\Models\JournalEntry;
use App\Models\Prescription;
use App\Models\PrescriptionItem;
use App\Models\Product;
use App\Models\Sale;
use App\Models\StockBalance;
use App\Models\Tenant;
use App\Models\TenantEntitlement;
use App\Models\Unit;
use App\Models\User;
use App\Models\UserBranchAssignment;
use App\Models\Warehouse;
use App\Services\InventoryService;
use App\Services\PharmacyDispensingService;
use App\Services\PharmacyService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\SaleService;
use App\Services\SupplierService;
use App\Services\TenantService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class PharmacyTest extends TestCase
{
    use RefreshDatabase;

    private function setupTenant(string $plan = 'enterprise', string $industry = 'pharmacy'): array
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $suffix = substr(uniqid(), -6);
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => 'owner-'.$suffix.'@acme.test',
            'password' => 'password123', 'business_name' => 'Pharma '.$suffix,
            'industry_slug' => $industry, 'plan_slug' => $plan,
        ]);
        $owner = $tenant->users()->firstOrFail();
        $owner->forceFill(['email_verified_at' => now()])->save();
        $branch = $tenant->branches()->firstOrFail();
        $warehouse = $tenant->warehouses()->firstOrFail();

        return [$tenant, $owner, $branch, $warehouse];
    }

    private function makeMedicine(Tenant $tenant, User $owner, array $overrides = []): Product
    {
        return app(ProductService::class)->createProduct($tenant, $owner, array_merge([
            'name' => 'Napa', 'sku' => 'NAPA-500', 'purchase_price' => 8, 'selling_price' => 12,
            'track_batch' => true, 'generic_name' => 'Paracetamol', 'strength' => '500mg',
            'dosage_form' => 'Tablet', 'manufacturer' => 'Beximco', 'requires_prescription' => false,
        ], $overrides));
    }

    private function stock(Tenant $tenant, User $owner, Branch $branch, Warehouse $warehouse, array $lines, string $key): void
    {
        app(InventoryService::class)->openingStock($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => $lines, 'idempotency_key' => $key,
        ]);
    }

    private function makePrescription(Tenant $tenant, User $owner, Branch $branch, Product $product, float $qty = 10, array $overrides = []): Prescription
    {
        $rx = app(PharmacyService::class)->createPrescription($tenant, $owner, array_merge([
            'branch_id' => $branch->id, 'patient_name' => 'Karim', 'patient_contact' => '01700000000',
            'prescriber_name' => 'Dr. Ayesha', 'prescription_date' => now()->toDateString(),
            'items' => [['product_id' => $product->id, 'quantity_prescribed' => $qty, 'strength' => '500mg']],
        ], $overrides));
        app(PharmacyService::class)->verifyPrescription($rx->fresh(), $owner);

        return $rx->fresh();
    }

    private function dispense(Tenant $tenant, User $owner, Branch $branch, Warehouse $warehouse, Prescription $rx, array $lines, ?string $key = null): Sale
    {
        return app(PharmacyDispensingService::class)->dispense($tenant, $owner, $rx, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => $lines,
            'payments' => [['payment_method' => 'cash', 'amount' => 100000]],
            'idempotency_key' => $key,
        ]);
    }

    public function test_medicine_details_and_validation(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeMedicine($tenant, $owner);
        $svc = app(PharmacyService::class);
        $detail = $svc->setMedicineDetails($product, $owner, [
            'pharma_category' => 'Analgesic', 'registration_number' => 'REG-1',
            'storage_instructions' => 'Keep below 30C', 'temperature_sensitive' => true,
            'pack_size' => 10,
        ]);
        $this->assertSame('Analgesic', $detail->pharma_category);
        $this->assertTrue($detail->temperature_sensitive);
        try {
            $svc->setMedicineDetails($product, $owner, ['dosage_form' => 'Potion']);
            $this->fail('Invalid dosage form accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        // Pack unit must convert from the product unit.
        $tablet = Unit::create(['tenant_id' => $tenant->id, 'name' => 'Tablet', 'symbol' => 'tab', 'conversion_factor' => 1]);
        $kg = Unit::create(['tenant_id' => $tenant->id, 'name' => 'Kg', 'symbol' => 'kg', 'conversion_factor' => 1]);
        $box = Unit::create(['tenant_id' => $tenant->id, 'name' => 'Box', 'symbol' => 'box', 'base_unit_id' => $kg->id, 'conversion_factor' => 100]);
        $product->update(['unit_id' => $tablet->id]);
        try {
            $svc->setMedicineDetails($product, $owner, ['pack_unit_id' => $box->id]);
            $this->fail('Incompatible pack unit accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    public function test_fefo_allocation_earliest_expiry_first(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeMedicine($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 8, 'batch_number' => 'B-LATE', 'expiry_date' => now()->addYear()->toDateString()],
            ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 8, 'batch_number' => 'B-EARLY', 'expiry_date' => now()->addMonth()->toDateString()],
        ], 'fefo:'.uniqid());
        $allocations = app(InventoryService::class)->fefoAllocations($tenant, $branch->id, $warehouse->id, $product, 0, 6);
        $early = Batch::where('tenant_id', $tenant->id)->where('batch_number', 'B-EARLY')->firstOrFail();
        $this->assertSame($early->id, $allocations[0]['batch_id']);
        $this->assertSame(5.0, $allocations[0]['quantity']);
        $this->assertSame(1.0, $allocations[1]['quantity']);
    }

    public function test_expired_stock_sale_blocked(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeMedicine($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 8, 'batch_number' => 'B-EXP', 'expiry_date' => now()->addYear()->toDateString()],
        ], 'exp:'.uniqid());
        // Expired stock is created by backdating: inbound stock for an
        // already-expired batch is rejected at receiving.
        Batch::where('tenant_id', $tenant->id)->where('batch_number', 'B-EXP')->update(['expiry_date' => now()->subDay()->toDateString()]);
        try {
            app(SaleService::class)->checkout($tenant, $owner, [
                'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
                'lines' => [['product_id' => $product->id, 'quantity' => 1]],
                'payments' => [['payment_method' => 'cash', 'amount' => 100]],
            ]);
            $this->fail('Expired stock was sold.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $this->assertSame(0, Sale::where('tenant_id', $tenant->id)->where('status', Sale::COMPLETED)->count());
    }

    public function test_quarantine_blocks_sale_and_release_restores(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeMedicine($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 8, 'batch_number' => 'B-Q', 'expiry_date' => now()->addYear()->toDateString()],
        ], 'q:'.uniqid());
        $batch = Batch::where('tenant_id', $tenant->id)->where('batch_number', 'B-Q')->firstOrFail();
        $svc = app(PharmacyService::class);
        $svc->quarantineBatch($batch, $owner, 'Suspected damage');
        $this->assertSame(Batch::QUARANTINED, $batch->fresh()->status);
        try {
            app(InventoryService::class)->fefoAllocations($tenant, $branch->id, $warehouse->id, $product, 0, 1);
            $this->fail('Quarantined stock was allocated.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        try {
            $svc->quarantineBatch($batch->fresh(), $owner, '');
            $this->fail('Quarantine without reason accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $svc->releaseBatch($batch->fresh(), $owner);
        $this->assertSame(Batch::ACTIVE, $batch->fresh()->status);
        $this->assertCount(1, app(InventoryService::class)->fefoAllocations($tenant, $branch->id, $warehouse->id, $product, 0, 1));
    }

    public function test_prescription_lifecycle_and_dispensing(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeMedicine($tenant, $owner, ['requires_prescription' => true]);
        $this->stock($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 20, 'unit_cost' => 8, 'batch_number' => 'B-1', 'expiry_date' => now()->addYear()->toDateString()],
        ], 'rx:'.uniqid());
        $rx = $this->makePrescription($tenant, $owner, $branch, $product, 10);
        $this->assertSame(Prescription::VERIFIED, $rx->status);
        $item = $rx->items()->firstOrFail();
        $sale = $this->dispense($tenant, $owner, $branch, $warehouse, $rx, [['prescription_item_id' => $item->id, 'quantity' => 4]]);
        $this->assertSame(Sale::COMPLETED, $sale->status);
        $this->assertSame($rx->id, $sale->prescription_id);
        $rx->refresh();
        $this->assertSame(Prescription::PARTIALLY_DISPENSED, $rx->status);
        $this->assertSame('4.0000', (string) $item->fresh()->quantity_dispensed);
        $this->assertSame(1, $rx->dispensings()->count());
        $this->assertSame('B-1', $rx->dispensings()->first()->batch->batch_number);
        // Full dispensing.
        $this->dispense($tenant, $owner, $branch, $warehouse, $rx, [['prescription_item_id' => $item->id, 'quantity' => 6]]);
        $rx->refresh();
        $this->assertSame(Prescription::FULLY_DISPENSED, $rx->status);
        $this->assertSame('10.0000', (string) $item->fresh()->quantity_dispensed);
    }

    public function test_over_dispensing_and_duplicate_dispensing_prevented(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeMedicine($tenant, $owner, ['requires_prescription' => true]);
        $this->stock($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 20, 'unit_cost' => 8, 'batch_number' => 'B-1', 'expiry_date' => now()->addYear()->toDateString()],
        ], 'over:'.uniqid());
        $rx = $this->makePrescription($tenant, $owner, $branch, $product, 5);
        $item = $rx->items()->firstOrFail();
        try {
            $this->dispense($tenant, $owner, $branch, $warehouse, $rx, [['prescription_item_id' => $item->id, 'quantity' => 6]]);
            $this->fail('Over-dispensing allowed.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        // Duplicate submission with the same idempotency key: one sale, one dispensing.
        $key = 'disp:'.uniqid();
        $this->dispense($tenant, $owner, $branch, $warehouse, $rx, [['prescription_item_id' => $item->id, 'quantity' => 5]], $key);
        $this->dispense($tenant, $owner, $branch, $warehouse, $rx, [['prescription_item_id' => $item->id, 'quantity' => 5]], $key);
        $this->assertSame(1, Sale::where('tenant_id', $tenant->id)->where('status', Sale::COMPLETED)->count());
        $this->assertSame('5.0000', (string) $item->fresh()->quantity_dispensed);
    }

    public function test_cancelled_and_expired_prescriptions_cannot_dispense(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeMedicine($tenant, $owner, ['requires_prescription' => true]);
        $this->stock($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 20, 'unit_cost' => 8, 'batch_number' => 'B-1', 'expiry_date' => now()->addYear()->toDateString()],
        ], 'cancel:'.uniqid());
        $rx = $this->makePrescription($tenant, $owner, $branch, $product, 5);
        $item = $rx->items()->firstOrFail();
        app(PharmacyService::class)->cancelPrescription($rx->fresh(), $owner);
        try {
            $this->dispense($tenant, $owner, $branch, $warehouse, $rx->fresh(), [['prescription_item_id' => $item->id, 'quantity' => 1]]);
            $this->fail('Cancelled prescription dispensed.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        // Validity date passed (verified first, then the date lapses).
        $rx2 = $this->makePrescription($tenant, $owner, $branch, $product, 5);
        $rx2->update(['valid_until' => now()->subDay()->toDateString()]);
        $item2 = $rx2->items()->firstOrFail();
        try {
            $this->dispense($tenant, $owner, $branch, $warehouse, $rx2, [['prescription_item_id' => $item2->id, 'quantity' => 1]]);
            $this->fail('Expired prescription dispensed.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    public function test_recall_blocks_stock_across_branches_and_tracks_history(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $branch2 = Branch::create(['tenant_id' => $tenant->id, 'name' => 'Branch 2', 'code' => 'B2', 'address' => 'x', 'is_active' => true]);
        $warehouse2 = Warehouse::create(['tenant_id' => $tenant->id, 'branch_id' => $branch2->id, 'name' => 'WH2', 'code' => 'WH2', 'is_active' => true]);
        $product = $this->makeMedicine($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 8, 'batch_number' => 'B-REC', 'expiry_date' => now()->addYear()->toDateString()],
        ], 'rec1:'.uniqid());
        $this->stock($tenant, $owner, $branch2, $warehouse2, [
            ['product_id' => $product->id, 'quantity' => 3, 'unit_cost' => 8, 'batch_number' => 'B-REC', 'expiry_date' => now()->addYear()->toDateString()],
        ], 'rec2:'.uniqid());
        $svc = app(PharmacyService::class);
        $recall = $svc->createRecall($tenant, $owner, ['product_id' => $product->id, 'batch_number' => 'B-REC', 'reason' => 'Contamination']);
        $svc->submitRecall($recall, $owner);
        $svc->approveRecall($recall->fresh(), $owner);
        // Not yet active: stock still allocatable.
        $this->assertCount(1, app(InventoryService::class)->fefoAllocations($tenant, $branch->id, $warehouse->id, $product, 0, 1));
        $activated = $svc->activateRecall($recall->fresh(), $owner);
        $this->assertSame(BatchRecall::ACTIVE, $activated->status);
        $batch = Batch::where('tenant_id', $tenant->id)->where('batch_number', 'B-REC')->firstOrFail();
        $this->assertSame(Batch::RECALLED, $batch->status);
        $this->assertSame($recall->id, $batch->recall_id);
        foreach ([[$branch, $warehouse], [$branch2, $warehouse2]] as [$b, $w]) {
            try {
                app(InventoryService::class)->fefoAllocations($tenant, $b->id, $w->id, $product, 0, 1);
                $this->fail('Recalled stock was allocated.');
            } catch (ValidationException) {
                $this->assertTrue(true);
            }
        }
        $snapshot = $activated->affected_stock_snapshot;
        $this->assertCount(1, $snapshot);
        $this->assertSame(8.0, (float) $snapshot[0]['stock']['quantity']);
        $trace = $svc->batchTraceability($batch);
        $this->assertSame(8.0, (float) $trace['stock']['quantity']);
        $svc->completeRecall($activated->fresh(), $owner);
        $this->assertSame(BatchRecall::COMPLETED, $recall->fresh()->status);
        // Batch record is never deleted.
        $this->assertNotNull(Batch::find($batch->id));
    }

    public function test_prescription_attachment_access_control(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        TenantContext::forget();
        $product = $this->makeMedicine($tenant, $owner);
        $svc = app(PharmacyService::class);
        $rx = $svc->createPrescription($tenant, $owner, [
            'branch_id' => $branch->id, 'patient_name' => 'Karim', 'prescriber_name' => 'Dr. Ayesha',
            'items' => [['product_id' => $product->id, 'quantity_prescribed' => 2]],
        ]);
        $svc->uploadPrescriptionAttachment($rx, $owner, 'fake-image-bytes', 'rx.jpg');
        TenantContext::forget();
        $this->actingAs($owner)->get(route('app.pharmacy.prescription.attachment', $rx))->assertOk();
        // Other tenant: 404.
        TenantContext::forget();
        [$tenant2, $owner2] = array_slice($this->setupTenant(), 0, 2);
        TenantContext::forget();
        $this->actingAs($owner2)->get(route('app.pharmacy.prescription.attachment', $rx))->assertNotFound();
    }

    public function test_tenant_and_branch_isolation(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeMedicine($tenant, $owner, ['requires_prescription' => true]);
        $this->stock($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 8, 'batch_number' => 'B-1', 'expiry_date' => now()->addYear()->toDateString()],
        ], 'iso:'.uniqid());
        $rx = $this->makePrescription($tenant, $owner, $branch, $product, 5);
        // Staff assigned to another branch cannot dispense.
        $branch2 = Branch::create(['tenant_id' => $tenant->id, 'name' => 'Branch 2', 'code' => 'B2', 'address' => 'x', 'is_active' => true]);
        $staff = User::create([
            'tenant_id' => $tenant->id, 'name' => 'Staff', 'email' => 'staff-'.uniqid().'@acme.test',
            'password' => bcrypt('password123'), 'role' => 'staff',
        ]);
        $staff->forceFill(['email_verified_at' => now()])->save();
        UserBranchAssignment::create(['tenant_id' => $tenant->id, 'user_id' => $staff->id, 'branch_id' => $branch2->id]);
        $role = \App\Models\Role::create(['tenant_id' => $tenant->id, 'name' => 'Pharmacist', 'slug' => 'pharmacist']);
        $staff->roles()->attach($role);
        foreach (['pharmacy.prescriptions.view', 'pharmacy.dispense'] as $key) {
            $role->permissions()->attach(\App\Models\Permission::where('key', $key)->firstOrFail()->id);
        }
        try {
            app(PharmacyDispensingService::class)->dispense($tenant, $staff, $rx, [
                'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
                'lines' => [['prescription_item_id' => $rx->items()->first()->id, 'quantity' => 1]],
                'payments' => [['payment_method' => 'cash', 'amount' => 100]],
            ]);
            $this->fail('Unassigned branch staff dispensed.');
        } catch (\Illuminate\Auth\Access\AuthorizationException) {
            $this->assertTrue(true);
        }
        // Prescriptions query for the staff sees nothing from branch 1.
        $this->assertSame(0, app(PharmacyService::class)->prescriptionsQuery($tenant, $staff)->count());
    }

    public function test_dispensing_posts_accounting_journals(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeMedicine($tenant, $owner, ['requires_prescription' => true]);
        $this->stock($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 8, 'batch_number' => 'B-1', 'expiry_date' => now()->addYear()->toDateString()],
        ], 'acct:'.uniqid());
        $rx = $this->makePrescription($tenant, $owner, $branch, $product, 2);
        $this->dispense($tenant, $owner, $branch, $warehouse, $rx, [['prescription_item_id' => $rx->items()->first()->id, 'quantity' => 2]]);
        $this->assertTrue(JournalEntry::where('tenant_id', $tenant->id)->where('type', JournalEntry::SALE)->exists());
        $this->assertTrue(JournalEntry::where('tenant_id', $tenant->id)->where('type', JournalEntry::SALE)->where('status', JournalEntry::POSTED)->exists());
    }

    public function test_reports_and_pages(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeMedicine($tenant, $owner);
        $this->stock($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 8, 'batch_number' => 'B-NEAR', 'expiry_date' => now()->addDays(10)->toDateString()],
        ], 'rep:'.uniqid());
        $svc = app(PharmacyService::class);
        $expiry = $svc->expiryReport($tenant, $owner);
        $this->assertCount(1, $expiry['near_expiry']);
        $this->assertCount(0, $expiry['expired']);
        $stock = $svc->batchStockReport($tenant, $owner);
        $this->assertSame(5.0, $stock[0]['quantity']);
        TenantContext::forget();
        $this->actingAs($owner)->get(route('app.pharmacy'))->assertOk();
        $this->actingAs($owner)->get(route('app.pharmacy.medicines'))->assertOk();
        $this->actingAs($owner)->get(route('app.pharmacy.batches'))->assertOk();
        $this->actingAs($owner)->get(route('app.pharmacy.prescriptions'))->assertOk();
        $this->actingAs($owner)->get(route('app.pharmacy.dispense'))->assertOk();
        $this->actingAs($owner)->get(route('app.pharmacy.recalls'))->assertOk();
        $this->actingAs($owner)->get(route('app.pharmacy.reports'))->assertOk();
        $this->actingAs($owner)->get(route('app.pharmacy.settings'))->assertOk();
        // Basic tenant: pharmacy module disabled -> 403.
        TenantContext::forget();
        [$basic] = array_slice($this->setupTenant('basic', 'general_retail'), 0, 1);
        $basicOwner = $basic->users()->firstOrFail();
        TenantContext::forget();
        $this->actingAs($basicOwner)->get(route('app.pharmacy'))->assertForbidden();
    }

    public function test_purchase_receipt_batch_and_supplier_return(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeMedicine($tenant, $owner);
        $supplier = app(SupplierService::class)->createSupplier($tenant, $owner, ['name' => 'MedSupply', 'phone' => '01700000000']);
        $purchase = app(PurchaseService::class)->createPurchase($tenant, $owner, [
            'supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 8]],
        ]);
        app(PurchaseService::class)->orderPurchase($purchase, $owner);
        $item = $purchase->items()->firstOrFail();
        $receipt = app(PurchaseService::class)->receivePurchase($purchase->fresh(), $owner, ['lines' => [[
            'purchase_item_id' => $item->id, 'quantity' => 10, 'unit_cost' => 8,
            'batch_number' => 'B-PO', 'expiry_date' => now()->addYear()->toDateString(),
            'manufacture_date' => now()->subMonth()->toDateString(), 'manufacturer' => 'Beximco',
        ]]]);
        $batch = Batch::where('tenant_id', $tenant->id)->where('batch_number', 'B-PO')->firstOrFail();
        $this->assertSame('Beximco', $batch->manufacturer);
        $this->assertSame($supplier->id, $batch->supplier_id);
        // Supplier return by batch.
        $returned = app(PurchaseService::class)->returnPurchase($purchase->fresh(), $owner, ['lines' => [[
            'purchase_item_id' => $item->id, 'quantity' => 2, 'batch_id' => $batch->id, 'reason' => 'Damaged',
        ]]]);
        $this->assertNotNull($returned);
        $balance = StockBalance::where('tenant_id', $tenant->id)->where('batch_id', $batch->id)->first();
        $this->assertSame('8.0000', (string) $balance->quantity);
    }

    public function test_prescription_return_releases_quantity(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeMedicine($tenant, $owner, ['requires_prescription' => true]);
        $this->stock($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 20, 'unit_cost' => 8, 'batch_number' => 'B-1', 'expiry_date' => now()->addYear()->toDateString()],
        ], 'ret:'.uniqid());
        $rx = $this->makePrescription($tenant, $owner, $branch, $product, 10);
        $item = $rx->items()->firstOrFail();
        $sale = $this->dispense($tenant, $owner, $branch, $warehouse, $rx, [['prescription_item_id' => $item->id, 'quantity' => 10]]);
        $saleItem = $sale->items()->firstOrFail();
        app(SaleService::class)->returnSale($sale->fresh(), $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['sale_item_id' => $saleItem->id, 'quantity' => 4, 'restock' => true]],
            'refund_method' => 'cash', 'idempotency_key' => 'ret:'.uniqid(),
        ]);
        $this->assertSame('6.0000', (string) $item->fresh()->quantity_dispensed);
        $this->assertSame(Prescription::PARTIALLY_DISPENSED, $rx->fresh()->status);
    }

    public function test_non_prescription_pos_unchanged(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $product = $this->makeMedicine($tenant, $owner, ['requires_prescription' => false]);
        $this->stock($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 8, 'batch_number' => 'B-1', 'expiry_date' => now()->addYear()->toDateString()],
        ], 'plain:'.uniqid());
        $sale = app(SaleService::class)->checkout($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 2]],
            'payments' => [['payment_method' => 'cash', 'amount' => 100]],
        ]);
        $this->assertSame(Sale::COMPLETED, $sale->status);
        $this->assertNull($sale->prescription_id);
    }
}
