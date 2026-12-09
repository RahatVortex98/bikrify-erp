<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\ProductionCompletion;
use App\Models\ProductionOrder;
use App\Models\QualityInspection;
use App\Models\QualityTemplate;
use App\Models\ScrapRecord;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\BranchAccess;
use App\Services\ManufacturingService;
use App\Services\PurchaseService;
use App\Services\QualityService;
use App\Services\SupplierService;
use App\Services\TenantService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ManufacturingAccountingReviewTest extends TestCase
{
    use RefreshDatabase;

    private $mfg;
    private $quality;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $this->mfg = app(ManufacturingService::class);
        $this->quality = app(QualityService::class);
    }

    private function setupTenant()
    {
        $service = app(TenantService::class);
        $tenant = $service->registerTenant(['name' => 'Reviewer', 'email' => 'reviewer@example.com', 'password' => 'password', 'business_name' => 'Review Mfg', 'industry_slug' => 'manufacturing', 'plan_slug' => 'enterprise']);
        $owner = $tenant->users()->first();
        $owner->forceFill(['email_verified_at' => now()])->save();
        $branch = $tenant->branches()->first();
        $warehouse = $tenant->warehouses()->first();
        return [$tenant, $owner, $branch, $warehouse];
    }

    private function product($tenant, $name, $price, $batch = false)
    {
        return \App\Models\Product::create(['tenant_id' => $tenant->id, 'name' => $name, 'sku' => strtoupper($name), 'product_type' => 'standard', 'purchase_price' => $price, 'selling_price' => $price * 2, 'track_batch' => $batch, 'track_expiry' => false, 'track_serial' => false, 'unit_id' => null, 'status' => 'active', 'created_by' => 1]);
    }

    private function bom($tenant, $owner, $fg, $rm, $qty, $prodQty = 10)
    {
        $bom = $this->mfg->createBom($tenant, $owner, ['product_id' => $fg->id, 'production_quantity' => $prodQty, 'lines' => [['product_id' => $rm->id, 'quantity' => $qty]]]);
        $this->mfg->transitionBom($tenant, $owner, $bom, 'submit');
        $this->mfg->transitionBom($tenant, $owner, $bom, 'approve');
        $this->mfg->transitionBom($tenant, $owner, $bom, 'activate');
        return $bom->fresh();
    }

    private function order($tenant, $owner, $branch, $warehouse, $fg, $bom, $qty = 10)
    {
        $order = $this->mfg->createOrder($tenant, $owner, ['product_id' => $fg->id, 'bom_id' => $bom->id, 'planned_quantity' => $qty, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'planned_start' => now()->toDateString()]);
        $order = $this->mfg->transitionOrder($tenant, $owner, $order, 'approve');
        $order = $this->mfg->transitionOrder($tenant, $owner, $order, 'release');
        $order = $this->mfg->transitionOrder($tenant, $owner, $order, 'start');
        return $order->fresh();
    }

    private function issue($tenant, $owner, $order, $product, $qty, $key)
    {
        return $this->mfg->issueMaterial($tenant, $owner, $order, [['product_id' => $product->id, 'quantity' => $qty]], ['idempotency_key' => $key]);
    }

    private function accountBalance($tenant, $code)
    {
        return app(\App\Services\JournalService::class)->accountBalance(Account::where('tenant_id', $tenant->id)->where('code', $code)->firstOrFail());
    }

    private function journalLines($tenant, $sourceType, $sourceId)
    {
        $entry = JournalEntry::where('tenant_id', $tenant->id)->where('source_type', $sourceType)->where('source_id', $sourceId)->where('status', 'posted')->firstOrFail();
        return [$entry, JournalLine::where('journal_entry_id', $entry->id)->with('account')->get()->mapWithKeys(fn ($l) => [$l->account->code => ['debit' => (string) $l->debit, 'credit' => (string) $l->credit]])->all()];
    }

    public function test_partial_completion_costing_breakdown_and_exact_journals()
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $wood = $this->product($tenant, 'Teak', 100);
        $table = $this->product($tenant, 'Table', 5000, true);
        $supplier = app(SupplierService::class)->createSupplier($tenant, $owner, ['name' => 'Timber Co']);
        $purchase = app(PurchaseService::class)->createPurchase($tenant, $owner, ['supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'lines' => [['product_id' => $wood->id, 'quantity' => 30, 'unit_cost' => 100]]]);
        app(PurchaseService::class)->orderPurchase($purchase, $owner);
        $purchase = $purchase->fresh();
        app(PurchaseService::class)->receivePurchase($purchase, $owner, ['lines' => [['purchase_item_id' => $purchase->items()->first()->id, 'quantity' => 30]]]);

        $bom = $this->bom($tenant, $owner, $table, $wood, 20);
        $order = $this->order($tenant, $owner, $branch, $warehouse, $table, $bom);
        $this->issue($tenant, $owner, $order, $wood, 12, 'rev-issue-1');
        $this->mfg->recordCost($tenant, $owner, $order, ['cost_type' => 'labour', 'description' => 'Crew', 'amount' => 300, 'is_estimate' => false, 'source' => 'payroll']);

        $c1 = $this->mfg->completeProduction($tenant, $owner, $order, ['quantity_good' => 6, 'quantity_rejected' => 1, 'batch_number' => 'FG-001'], 'rev-comp-1');
        // The allocation split uses 214.2857 (1500.00/7, bc truncation)
        // internally; stored unit costs are recomputed from the truncated
        // FG value: 1285.71/6 = 214.2850.
        $this->assertSame('214.2850', number_format((float) $c1->unit_cost, 4, '.', ''));
        $fgMovement = StockMovement::where('tenant_id', $tenant->id)->where('movement_type', 'production_in')->where('reference_id', $c1->id)->firstOrFail();
        $this->assertSame('214.2850', number_format((float) $fgMovement->unit_cost, 4, '.', ''));
        $this->assertSame('1285.71', number_format((float) $c1->total_cost, 2, '.', ''));
        $this->assertSame('214.28', number_format((float) ScrapRecord::where('production_order_id', $order->id)->first()->cost_amount, 2, '.', ''));
        // Exact journals: FG receipt Dr Inventory / Cr WIP 1285.71; scrap Dr Scrap Loss / Cr WIP 214.28.
        [$fgEntry, $fgLines] = $this->journalLines($tenant, ProductionCompletion::class, $c1->id);
        $this->assertSame('1285.71', $fgLines['1040']['debit']);
        $this->assertSame('1285.71', $fgLines['1080']['credit']);
        $scrap = ScrapRecord::where('production_order_id', $order->id)->firstOrFail();
        [$scrapEntry, $scrapLines] = $this->journalLines($tenant, ScrapRecord::class, $scrap->id);
        $this->assertSame('214.28', $scrapLines['5095']['debit']);
        $this->assertSame('214.28', $scrapLines['1080']['credit']);
        // WIP holds the 0.01 bc-truncation remainder until the final completion absorbs it.
        $this->assertSame('0.01', $this->accountBalance($tenant, '1080'));
        $this->assertSame('0.01', $this->mfg->remainingWipCost($order->fresh()));
    }

    public function test_wip_after_partial_completion_holds_truncation_remainder()
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $wood = $this->product($tenant, 'Teak', 100);
        $table = $this->product($tenant, 'Table', 5000, true);
        $bom = $this->bom($tenant, $owner, $table, $wood, 20);
        $order = $this->order($tenant, $owner, $branch, $warehouse, $table, $bom);
        // Seed stock directly through a purchase-free opening movement path: receive via purchase flow.
        $supplier = app(SupplierService::class)->createSupplier($tenant, $owner, ['name' => 'Timber Co']);
        $purchase = app(PurchaseService::class)->createPurchase($tenant, $owner, ['supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'lines' => [['product_id' => $wood->id, 'quantity' => 30, 'unit_cost' => 100]]]);
        app(PurchaseService::class)->orderPurchase($purchase, $owner);
        $purchase = $purchase->fresh();
        app(PurchaseService::class)->receivePurchase($purchase, $owner, ['lines' => [['purchase_item_id' => $purchase->items()->first()->id, 'quantity' => 30]]]);
        $this->issue($tenant, $owner, $order, $wood, 12, 'rev-issue-1');
        $this->mfg->recordCost($tenant, $owner, $order, ['cost_type' => 'labour', 'description' => 'Crew', 'amount' => 300, 'is_estimate' => false, 'source' => 'payroll']);
        $this->mfg->completeProduction($tenant, $owner, $order, ['quantity_good' => 6, 'quantity_rejected' => 1, 'batch_number' => 'FG-001'], 'rev-comp-1');
        // WIP balance is the 0.01 truncation remainder until the final completion absorbs it.
        $this->assertSame('0.01', $this->accountBalance($tenant, '1080'));
        $this->assertSame('0.01', $this->mfg->remainingWipCost($order->fresh()));
        $this->issue($tenant, $owner, $order, $wood, 8, 'rev-issue-2');
        $c2 = $this->mfg->completeProduction($tenant, $owner, $order, ['quantity_good' => 4, 'batch_number' => 'FG-002'], 'rev-comp-2');
        $this->assertSame('800.01', number_format((float) $c2->total_cost, 2, '.', ''));
        $this->assertSame('0.00', $this->accountBalance($tenant, '1080'));
        $this->assertSame('0.00', $this->mfg->remainingWipCost($order->fresh()));
    }

    public function test_costs_added_after_partial_completion_are_allocated_to_final_completion()
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $wood = $this->product($tenant, 'Teak', 100);
        $table = $this->product($tenant, 'Table', 5000, true);
        $supplier = app(SupplierService::class)->createSupplier($tenant, $owner, ['name' => 'Timber Co']);
        $purchase = app(PurchaseService::class)->createPurchase($tenant, $owner, ['supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'lines' => [['product_id' => $wood->id, 'quantity' => 30, 'unit_cost' => 100]]]);
        app(PurchaseService::class)->orderPurchase($purchase, $owner);
        $purchase = $purchase->fresh();
        app(PurchaseService::class)->receivePurchase($purchase, $owner, ['lines' => [['purchase_item_id' => $purchase->items()->first()->id, 'quantity' => 30]]]);
        $bom = $this->bom($tenant, $owner, $table, $wood, 20);
        $order = $this->order($tenant, $owner, $branch, $warehouse, $table, $bom);
        $this->issue($tenant, $owner, $order, $wood, 12, 'rev-issue-1');
        $this->mfg->completeProduction($tenant, $owner, $order, ['quantity_good' => 6, 'quantity_rejected' => 1, 'batch_number' => 'FG-001'], 'rev-comp-1');
        // Labour and the remaining material arrive AFTER the partial completion.
        $this->mfg->recordCost($tenant, $owner, $order, ['cost_type' => 'labour', 'description' => 'Late crew', 'amount' => 300, 'is_estimate' => false, 'source' => 'payroll']);
        $this->issue($tenant, $owner, $order, $wood, 8, 'rev-issue-2');
        $c2 = $this->mfg->completeProduction($tenant, $owner, $order, ['quantity_good' => 4, 'batch_number' => 'FG-002'], 'rev-comp-2');
        $this->assertSame('0.00', $this->accountBalance($tenant, '1080'));
        $this->assertSame('0.00', $this->mfg->remainingWipCost($order->fresh()));
        $this->assertGreaterThan(0, (float) $c2->total_cost);
    }

    public function test_corrected_completion_does_not_double_count_allocation()
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $wood = $this->product($tenant, 'Teak', 100);
        $table = $this->product($tenant, 'Table', 5000, true);
        $supplier = app(SupplierService::class)->createSupplier($tenant, $owner, ['name' => 'Timber Co']);
        $purchase = app(PurchaseService::class)->createPurchase($tenant, $owner, ['supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'lines' => [['product_id' => $wood->id, 'quantity' => 30, 'unit_cost' => 100]]]);
        app(PurchaseService::class)->orderPurchase($purchase, $owner);
        $purchase = $purchase->fresh();
        app(PurchaseService::class)->receivePurchase($purchase, $owner, ['lines' => [['purchase_item_id' => $purchase->items()->first()->id, 'quantity' => 30]]]);
        $bom = $this->bom($tenant, $owner, $table, $wood, 20);
        $order = $this->order($tenant, $owner, $branch, $warehouse, $table, $bom);
        $this->issue($tenant, $owner, $order, $wood, 20, 'rev-issue-1');
        $c1 = $this->mfg->completeProduction($tenant, $owner, $order, ['quantity_good' => 10, 'batch_number' => 'FG-001'], 'rev-comp-1');
        $this->assertSame('2000.00', number_format((float) $c1->total_cost, 2, '.', ''));
        $this->assertSame('0.00', $this->accountBalance($tenant, '1080'));
        $this->mfg->correctCompletion($tenant, $owner, $c1);
        $this->assertSame('2000.00', $this->accountBalance($tenant, '1080'));
        $c2 = $this->mfg->completeProduction($tenant, $owner, $order, ['quantity_good' => 10, 'batch_number' => 'FG-001B'], 'rev-comp-2');
        $this->assertSame('2000.00', number_format((float) $c2->total_cost, 2, '.', ''));
        $this->assertSame('0.00', $this->accountBalance($tenant, '1080'));
    }

    public function test_cancel_blocked_while_materials_are_consumed()
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $wood = $this->product($tenant, 'Teak', 100);
        $table = $this->product($tenant, 'Table', 5000, true);
        $supplier = app(SupplierService::class)->createSupplier($tenant, $owner, ['name' => 'Timber Co']);
        $purchase = app(PurchaseService::class)->createPurchase($tenant, $owner, ['supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'lines' => [['product_id' => $wood->id, 'quantity' => 30, 'unit_cost' => 100]]]);
        app(PurchaseService::class)->orderPurchase($purchase, $owner);
        $purchase = $purchase->fresh();
        app(PurchaseService::class)->receivePurchase($purchase, $owner, ['lines' => [['purchase_item_id' => $purchase->items()->first()->id, 'quantity' => 30]]]);
        $bom = $this->bom($tenant, $owner, $table, $wood, 20);
        $order = $this->order($tenant, $owner, $branch, $warehouse, $table, $bom);
        $this->issue($tenant, $owner, $order, $wood, 12, 'rev-issue-1');
        $this->expectException(ValidationException::class);
        $this->mfg->transitionOrder($tenant, $owner, $order, 'cancel');
    }

    public function test_cancel_after_material_return_clears_wip()
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $wood = $this->product($tenant, 'Teak', 100);
        $table = $this->product($tenant, 'Table', 5000, true);
        $supplier = app(SupplierService::class)->createSupplier($tenant, $owner, ['name' => 'Timber Co']);
        $purchase = app(PurchaseService::class)->createPurchase($tenant, $owner, ['supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'lines' => [['product_id' => $wood->id, 'quantity' => 30, 'unit_cost' => 100]]]);
        app(PurchaseService::class)->orderPurchase($purchase, $owner);
        $purchase = $purchase->fresh();
        app(PurchaseService::class)->receivePurchase($purchase, $owner, ['lines' => [['purchase_item_id' => $purchase->items()->first()->id, 'quantity' => 30]]]);
        $bom = $this->bom($tenant, $owner, $table, $wood, 20);
        $order = $this->order($tenant, $owner, $branch, $warehouse, $table, $bom);
        $this->issue($tenant, $owner, $order, $wood, 12, 'rev-issue-1');
        $this->mfg->returnMaterial($tenant, $owner, $order, [['product_id' => $wood->id, 'quantity' => 12]], ['idempotency_key' => 'rev-return-1']);
        $cancelled = $this->mfg->transitionOrder($tenant, $owner, $order, 'cancel');
        $this->assertSame(ProductionOrder::CANCELLED, $cancelled->status);
        $this->assertSame('0.00', $this->accountBalance($tenant, '1080'));
    }

    public function test_standalone_scrap_credits_inventory_not_wip()
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $wood = $this->product($tenant, 'Teak', 100);
        $table = $this->product($tenant, 'Table', 5000, true);
        $supplier = app(SupplierService::class)->createSupplier($tenant, $owner, ['name' => 'Timber Co']);
        $purchase = app(PurchaseService::class)->createPurchase($tenant, $owner, ['supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'lines' => [['product_id' => $wood->id, 'quantity' => 30, 'unit_cost' => 100]]]);
        app(PurchaseService::class)->orderPurchase($purchase, $owner);
        $purchase = $purchase->fresh();
        app(PurchaseService::class)->receivePurchase($purchase, $owner, ['lines' => [['purchase_item_id' => $purchase->items()->first()->id, 'quantity' => 30]]]);
        $bom = $this->bom($tenant, $owner, $table, $wood, 20);
        $order = $this->order($tenant, $owner, $branch, $warehouse, $table, $bom);
        $wipBefore = $this->accountBalance($tenant, '1080');
        $scrap = $this->quality->recordScrap($tenant, $owner, $order, ['product_id' => $wood->id, 'quantity' => 2, 'reason' => 'Water damage']);
        $this->assertSame('200.00', number_format((float) $scrap->cost_amount, 2, '.', ''));
        [$entry, $lines] = $this->journalLines($tenant, ScrapRecord::class, $scrap->id);
        $this->assertSame('200.00', $lines['5095']['debit']);
        $this->assertSame('200.00', $lines['1040']['credit']);
        $this->assertSame($wipBefore, $this->accountBalance($tenant, '1080'));
        $this->assertSame('0.00', $this->mfg->remainingWipCost($order->fresh()));
    }

    public function test_rework_recovery_journals_and_no_duplicate_value()
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $wood = $this->product($tenant, 'Teak', 100);
        $table = $this->product($tenant, 'Table', 5000, true);
        $supplier = app(SupplierService::class)->createSupplier($tenant, $owner, ['name' => 'Timber Co']);
        $purchase = app(PurchaseService::class)->createPurchase($tenant, $owner, ['supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'lines' => [['product_id' => $wood->id, 'quantity' => 30, 'unit_cost' => 100]]]);
        app(PurchaseService::class)->orderPurchase($purchase, $owner);
        $purchase = $purchase->fresh();
        app(PurchaseService::class)->receivePurchase($purchase, $owner, ['lines' => [['purchase_item_id' => $purchase->items()->first()->id, 'quantity' => 30]]]);
        $bom = $this->bom($tenant, $owner, $table, $wood, 20);
        $order = $this->order($tenant, $owner, $branch, $warehouse, $table, $bom);
        $this->issue($tenant, $owner, $order, $wood, 20, 'rev-issue-1');
        $c1 = $this->mfg->completeProduction($tenant, $owner, $order, ['quantity_good' => 8, 'quantity_rejected' => 2, 'batch_number' => 'FG-001'], 'rev-comp-1');
        $scrapBefore = ScrapRecord::where('production_completion_id', $c1->id)->firstOrFail()->toArray();
        $rework = $this->quality->createReworkOrder($tenant, $owner, $order, ['production_completion_id' => $c1->id, 'quantity' => 2, 'reason' => 'Re-polish']);
        $this->quality->transitionRework($tenant, $owner, $rework, 'start');
        $recovered = $this->quality->completeRework($tenant, $owner, $rework, 'rev-rework-1');
        $this->assertTrue($recovered->is_recovery);
        // Recovery value = scrap value (2 rejected x 200.00 = 400.00): Dr Inventory / Cr Scrap Loss.
        [$entry, $lines] = $this->journalLines($tenant, ProductionCompletion::class, $recovered->id);
        $this->assertSame('400.00', $lines['1040']['debit']);
        $this->assertSame('400.00', $lines['5095']['credit']);
        // Original scrap record untouched; stock received once at scrap value.
        $scrapAfter = ScrapRecord::where('production_completion_id', $c1->id)->firstOrFail()->toArray();
        $this->assertSame($scrapBefore['id'], $scrapAfter['id']);
        $this->assertSame($scrapBefore['cost_amount'], $scrapAfter['cost_amount']);
        $this->assertSame($scrapBefore['quantity'], $scrapAfter['quantity']);
        $movement = StockMovement::where('tenant_id', $tenant->id)->where('movement_type', 'production_in')->where('reference_id', $recovered->id)->firstOrFail();
        $this->assertSame('400.00', number_format((float) $movement->total_cost, 2, '.', ''));
        $this->assertSame('0.00', $this->accountBalance($tenant, '1080'));
        // Inventory: 3000 received - 2000 issued + 1600 FG + 400 recovered.
        $this->assertSame('3000.00', $this->accountBalance($tenant, '1040'));
        $this->assertSame('0.00', $this->accountBalance($tenant, '5095'));
    }

    public function test_rework_cannot_recover_more_than_rejected()
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $wood = $this->product($tenant, 'Teak', 100);
        $table = $this->product($tenant, 'Table', 5000, true);
        $supplier = app(SupplierService::class)->createSupplier($tenant, $owner, ['name' => 'Timber Co']);
        $purchase = app(PurchaseService::class)->createPurchase($tenant, $owner, ['supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'lines' => [['product_id' => $wood->id, 'quantity' => 30, 'unit_cost' => 100]]]);
        app(PurchaseService::class)->orderPurchase($purchase, $owner);
        $purchase = $purchase->fresh();
        app(PurchaseService::class)->receivePurchase($purchase, $owner, ['lines' => [['purchase_item_id' => $purchase->items()->first()->id, 'quantity' => 30]]]);
        $bom = $this->bom($tenant, $owner, $table, $wood, 20);
        $order = $this->order($tenant, $owner, $branch, $warehouse, $table, $bom);
        $this->issue($tenant, $owner, $order, $wood, 20, 'rev-issue-1');
        $c1 = $this->mfg->completeProduction($tenant, $owner, $order, ['quantity_good' => 8, 'quantity_rejected' => 2, 'batch_number' => 'FG-001'], 'rev-comp-1');
        // Two rework orders of 2 each against 2 rejected: the second creation is rejected.
        $r1 = $this->quality->createReworkOrder($tenant, $owner, $order, ['production_completion_id' => $c1->id, 'quantity' => 2, 'reason' => 'Fix']);
        try {
            $this->quality->createReworkOrder($tenant, $owner, $order, ['production_completion_id' => $c1->id, 'quantity' => 2, 'reason' => 'Fix again']);
            $this->fail('Second rework order exceeding rejected quantity was allowed.');
        } catch (ValidationException $e) {
            $this->assertTrue(true);
        }
        $this->quality->transitionRework($tenant, $owner, $r1, 'start');
        $this->quality->completeRework($tenant, $owner, $r1, 'rev-rework-1');
        // Duplicate replay returns the same recovery; a fresh execution is refused.
        $again = $this->quality->completeRework($tenant, $owner, $r1, 'rev-rework-1');
        $this->assertSame(ProductionCompletion::where('idempotency_key', 'rev-rework-1')->first()->id, $again->id);
        try {
            $this->quality->completeRework($tenant, $owner, $r1, 'rev-rework-2');
            $this->fail('Rework executed twice.');
        } catch (ValidationException $e) {
            $this->assertTrue(true);
        }
        $this->assertSame(1, ProductionCompletion::where('is_recovery', true)->count());
    }

    public function test_recovery_does_not_distort_later_completion_allocation()
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $wood = $this->product($tenant, 'Teak', 100);
        $table = $this->product($tenant, 'Table', 5000, true);
        $supplier = app(SupplierService::class)->createSupplier($tenant, $owner, ['name' => 'Timber Co']);
        $purchase = app(PurchaseService::class)->createPurchase($tenant, $owner, ['supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'lines' => [['product_id' => $wood->id, 'quantity' => 30, 'unit_cost' => 100]]]);
        app(PurchaseService::class)->orderPurchase($purchase, $owner);
        $purchase = $purchase->fresh();
        app(PurchaseService::class)->receivePurchase($purchase, $owner, ['lines' => [['purchase_item_id' => $purchase->items()->first()->id, 'quantity' => 30]]]);
        $bom = $this->bom($tenant, $owner, $table, $wood, 20);
        $order = $this->order($tenant, $owner, $branch, $warehouse, $table, $bom);
        $this->issue($tenant, $owner, $order, $wood, 12, 'rev-issue-1');
        $c1 = $this->mfg->completeProduction($tenant, $owner, $order, ['quantity_good' => 4, 'quantity_rejected' => 2, 'batch_number' => 'FG-001'], 'rev-comp-1');
        $rework = $this->quality->createReworkOrder($tenant, $owner, $order, ['production_completion_id' => $c1->id, 'quantity' => 2, 'reason' => 'Fix']);
        $this->quality->transitionRework($tenant, $owner, $rework, 'start');
        $this->quality->completeRework($tenant, $owner, $rework, 'rev-rework-1');
        // Order now produced 6 of 10 (4 good + 2 recovered); remaining 8 wood issued, 4 more completed.
        $this->issue($tenant, $owner, $order, $wood, 8, 'rev-issue-2');
        $this->mfg->completeProduction($tenant, $owner, $order, ['quantity_good' => 4, 'batch_number' => 'FG-002'], 'rev-comp-2');
        $this->assertSame('0.00', $this->accountBalance($tenant, '1080'));
        $this->assertSame('0.00', $this->mfg->remainingWipCost($order->fresh()));
        $this->assertSame(ProductionOrder::COMPLETED, $order->fresh()->status);
    }

    public function test_cost_recorded_after_final_completion_stays_visible_in_wip()
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $wood = $this->product($tenant, 'Teak', 100);
        $table = $this->product($tenant, 'Table', 5000, true);
        $supplier = app(SupplierService::class)->createSupplier($tenant, $owner, ['name' => 'Timber Co']);
        $purchase = app(PurchaseService::class)->createPurchase($tenant, $owner, ['supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'lines' => [['product_id' => $wood->id, 'quantity' => 30, 'unit_cost' => 100]]]);
        app(PurchaseService::class)->orderPurchase($purchase, $owner);
        $purchase = $purchase->fresh();
        app(PurchaseService::class)->receivePurchase($purchase, $owner, ['lines' => [['purchase_item_id' => $purchase->items()->first()->id, 'quantity' => 30]]]);
        $bom = $this->bom($tenant, $owner, $table, $wood, 20);
        $order = $this->order($tenant, $owner, $branch, $warehouse, $table, $bom);
        $this->issue($tenant, $owner, $order, $wood, 20, 'rev-issue-1');
        $this->mfg->completeProduction($tenant, $owner, $order, ['quantity_good' => 10, 'batch_number' => 'FG-001'], 'rev-comp-1');
        $this->assertSame('0.00', $this->accountBalance($tenant, '1080'));
        $this->mfg->recordCost($tenant, $owner, $order, ['cost_type' => 'labour', 'description' => 'Late overtime', 'amount' => 150, 'is_estimate' => false, 'source' => 'payroll']);
        // The late cost is posted to WIP and reported, never silently absorbed.
        $this->assertSame('150.00', $this->accountBalance($tenant, '1080'));
        $this->assertSame('150.00', $this->mfg->remainingWipCost($order->fresh()));
    }
}
