<?php

namespace Tests\Feature;

use App\Models\Batch;
use App\Models\Bom;
use App\Models\Branch;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Product;
use App\Models\ProductionCompletion;
use App\Models\ProductionCost;
use App\Models\ProductionOrder;
use App\Models\ProductionPlan;
use App\Models\QualityInspection;
use App\Models\QualityTemplate;
use App\Models\ReworkOrder;
use App\Models\ScrapRecord;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\InventoryService;
use App\Services\JournalService;
use App\Services\ManufacturingService;
use App\Services\ProductService;
use App\Services\PurchaseService;
use App\Services\QualityService;
use App\Services\SaleService;
use App\Services\SupplierService;
use App\Services\TenantService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class ManufacturingTest extends TestCase
{
    use RefreshDatabase;

    private function setupTenant(string $plan = 'enterprise', string $industry = 'manufacturing'): array
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $suffix = substr(uniqid(), -6);
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => 'owner-'.$suffix.'@acme.test',
            'password' => 'password123', 'business_name' => 'Factory '.$suffix,
            'industry_slug' => $industry, 'plan_slug' => $plan,
        ]);
        $owner = $tenant->users()->firstOrFail();
        $owner->forceFill(['email_verified_at' => now()])->save();
        $branch = $tenant->branches()->firstOrFail();
        $warehouse = $tenant->warehouses()->firstOrFail();

        return [$tenant, $owner, $branch, $warehouse];
    }

    private function makeProduct(Tenant $tenant, User $owner, array $overrides = []): Product
    {
        $suffix = substr(uniqid(), -6);

        return app(ProductService::class)->createProduct($tenant, $owner, array_merge([
            'name' => 'Product '.$suffix, 'sku' => 'SKU-'.$suffix, 'purchase_price' => 100, 'selling_price' => 150,
        ], $overrides));
    }

    private function stock(Tenant $tenant, User $owner, Branch $branch, Warehouse $warehouse, array $lines, string $key): void
    {
        app(InventoryService::class)->openingStock($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'lines' => $lines, 'idempotency_key' => $key,
        ]);
    }

    private function balance(Tenant $tenant, Branch $branch, Warehouse $warehouse, Product $product, int $batchId = 0): ?StockBalance
    {
        return StockBalance::where('tenant_id', $tenant->id)
            ->where('branch_id', $branch->id)->where('warehouse_id', $warehouse->id)
            ->where('product_id', $product->id)->where('variant_id', 0)->where('batch_id', $batchId)->first();
    }

    private function makeBom(Tenant $tenant, User $owner, Product $finished, array $lines, float $productionQuantity = 10): Bom
    {
        $bom = app(ManufacturingService::class)->createBom($tenant, $owner, [
            'product_id' => $finished->id, 'production_quantity' => $productionQuantity, 'lines' => $lines,
        ]);
        $svc = app(ManufacturingService::class);
        $svc->transitionBom($tenant, $owner, $bom->fresh(), 'approve');
        $svc->transitionBom($tenant, $owner, $bom->fresh(), 'activate');

        return $bom->fresh();
    }

    private function makeOrder(Tenant $tenant, User $owner, Branch $branch, Warehouse $warehouse, Product $finished, Bom $bom, float $qty = 10): ProductionOrder
    {
        $svc = app(ManufacturingService::class);
        $order = $svc->createOrder($tenant, $owner, [
            'product_id' => $finished->id, 'bom_id' => $bom->id, 'planned_quantity' => $qty,
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
        ]);
        $svc->transitionOrder($tenant, $owner, $order->fresh(), 'approve');
        $svc->transitionOrder($tenant, $owner, $order->fresh(), 'release');
        $svc->transitionOrder($tenant, $owner, $order->fresh(), 'start');

        return $order->fresh();
    }

    private function accountBalance(Tenant $tenant, string $code): string
    {
        $account = \App\Models\Account::where('tenant_id', $tenant->id)->where('code', $code)->firstOrFail();
        $total = JournalLine::join('journal_entries', 'journal_lines.journal_entry_id', '=', 'journal_entries.id')
            ->where('journal_entries.tenant_id', $tenant->id)
            ->where('journal_lines.account_id', $account->id)
            ->whereIn('journal_entries.status', [JournalEntry::POSTED, JournalEntry::REVERSED])
            ->selectRaw('COALESCE(SUM(journal_lines.debit), 0) - COALESCE(SUM(journal_lines.credit), 0) as net')
            ->value('net');

        return number_format((float) $total, 2, '.', '');
    }

    // ------------------------------------------------------------------
    // Classification and BOMs
    // ------------------------------------------------------------------

    public function test_product_classification_and_invalid_type_rejected(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $product = $this->makeProduct($tenant, $owner);
        $svc = app(ManufacturingService::class);
        $classified = $svc->setManufacturingType($tenant, $owner, $product->id, 'raw_material');
        $this->assertSame('raw_material', $classified->manufacturing_type);
        try {
            $svc->setManufacturingType($tenant, $owner, $product->id, 'not_a_type');
            $this->fail('Invalid manufacturing type was accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    public function test_bom_lifecycle_and_versioning(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $finished = $this->makeProduct($tenant, $owner, ['name' => 'Chair']);
        $wood = $this->makeProduct($tenant, $owner, ['name' => 'Wood']);
        $svc = app(ManufacturingService::class);
        $bom = $svc->createBom($tenant, $owner, [
            'product_id' => $finished->id, 'production_quantity' => 10,
            'lines' => [['product_id' => $wood->id, 'quantity' => 20, 'wastage_percent' => 5]],
        ]);
        $this->assertSame(Bom::DRAFT, $bom->status);
        $this->assertSame(1, $bom->version);
        $svc->transitionBom($tenant, $owner, $bom->fresh(), 'approve');
        $this->assertSame(Bom::APPROVED, $bom->fresh()->status);
        try {
            $svc->updateBom($tenant, $owner, $bom->fresh(), ['lines' => [['product_id' => $wood->id, 'quantity' => 30]]]);
            $this->fail('Approved BOM was editable.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $v2 = $svc->copyBomAsNewVersion($tenant, $owner, $bom->fresh());
        $this->assertSame(2, $v2->version);
        $this->assertSame(Bom::DRAFT, $v2->status);
        $this->assertCount(1, $v2->lines);
        $this->assertSame('20.0000', (string) $v2->lines->first()->quantity);
    }

    public function test_circular_bom_rejected(): void
    {
        [$tenant, $owner] = $this->setupTenant();
        $a = $this->makeProduct($tenant, $owner, ['name' => 'A']);
        $b = $this->makeProduct($tenant, $owner, ['name' => 'B']);
        $svc = app(ManufacturingService::class);
        $svc->setManufacturingType($tenant, $owner, $a->id, 'semi_finished');
        $svc->setManufacturingType($tenant, $owner, $b->id, 'semi_finished');
        $this->makeBom($tenant, $owner, $a, [['product_id' => $b->id, 'quantity' => 1]]);
        try {
            $svc->createBom($tenant, $owner, [
                'product_id' => $b->id, 'production_quantity' => 1,
                'lines' => [['product_id' => $a->id, 'quantity' => 1]],
            ]);
            $this->fail('Circular BOM was accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    // ------------------------------------------------------------------
    // Planning and MRP
    // ------------------------------------------------------------------

    public function test_plan_does_not_reserve_stock_and_mrp_shows_shortage(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $finished = $this->makeProduct($tenant, $owner, ['name' => 'Table']);
        $wood = $this->makeProduct($tenant, $owner, ['name' => 'Wood', 'purchase_price' => 50]);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $wood->id, 'quantity' => 10, 'unit_cost' => 50]], 'mfg-plan-stock');
        $bom = $this->makeBom($tenant, $owner, $finished, [['product_id' => $wood->id, 'quantity' => 20, 'wastage_percent' => 0]]);
        $svc = app(ManufacturingService::class);
        $plan = $svc->createPlan($tenant, $owner, [
            'product_id' => $finished->id, 'planned_quantity' => 10,
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'bom_id' => $bom->id,
        ]);
        $this->assertSame('10.0000', (string) $this->balance($tenant, $branch, $warehouse, $wood)->quantity);
        $rows = $svc->materialRequirements($tenant, $owner, $plan);
        $this->assertCount(1, $rows);
        $this->assertSame(20.0, $rows[0]['required']);
        $this->assertSame(10.0, $rows[0]['available']);
        $this->assertSame(10.0, $rows[0]['shortage']);
        $this->assertSame(10.0, $rows[0]['suggested_purchase']);
        $planned = $svc->plannedCost($tenant, $owner, $plan);
        $this->assertSame('1000.00', $planned['total']);
    }

    public function test_released_order_keeps_bom_snapshot_after_new_version(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $finished = $this->makeProduct($tenant, $owner, ['name' => 'Desk']);
        $wood = $this->makeProduct($tenant, $owner, ['name' => 'Wood']);
        $bom = $this->makeBom($tenant, $owner, $finished, [['product_id' => $wood->id, 'quantity' => 20]]);
        $order = $this->makeOrder($tenant, $owner, $branch, $warehouse, $finished, $bom);
        $this->assertSame(1, $order->bom_snapshot['version']);
        $this->assertSame(20.0, (float) $order->bom_snapshot['lines'][0]['quantity']);
        $svc = app(ManufacturingService::class);
        $v2 = $svc->copyBomAsNewVersion($tenant, $owner, $bom->fresh());
        $svc->updateBom($tenant, $owner, $v2->fresh(), ['lines' => [['product_id' => $wood->id, 'quantity' => 99]]]);
        $svc->transitionBom($tenant, $owner, $v2->fresh(), 'approve');
        $svc->transitionBom($tenant, $owner, $v2->fresh(), 'activate');
        $this->assertSame(20.0, (float) $order->fresh()->bom_snapshot['lines'][0]['quantity']);
        $this->assertSame(1, $order->fresh()->bom_snapshot['version']);
    }

    public function test_subassembly_explosion_in_mrp(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $finished = $this->makeProduct($tenant, $owner, ['name' => 'Bicycle']);
        $frame = $this->makeProduct($tenant, $owner, ['name' => 'Frame']);
        $steel = $this->makeProduct($tenant, $owner, ['name' => 'Steel']);
        $svc = app(ManufacturingService::class);
        $svc->setManufacturingType($tenant, $owner, $frame->id, 'semi_finished');
        $this->makeBom($tenant, $owner, $frame, [['product_id' => $steel->id, 'quantity' => 5]], 1);
        $bom = $this->makeBom($tenant, $owner, $finished, [['product_id' => $frame->id, 'quantity' => 2]], 1);
        $plan = $svc->createPlan($tenant, $owner, [
            'product_id' => $finished->id, 'planned_quantity' => 10,
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'bom_id' => $bom->id,
        ]);
        $rows = $svc->materialRequirements($tenant, $owner, $plan);
        $this->assertCount(1, $rows);
        $this->assertSame($steel->id, $rows[0]['product']->id);
        $this->assertSame(100.0, $rows[0]['required']); // 10 bikes x 2 frames x 5 steel
    }

    // ------------------------------------------------------------------
    // Issues, returns, failure recovery
    // ------------------------------------------------------------------

    public function test_issue_guards_and_expired_batch_blocked(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $finished = $this->makeProduct($tenant, $owner, ['name' => 'Shelf']);
        $wood = $this->makeProduct($tenant, $owner, ['name' => 'Wood']);
        $other = $this->makeProduct($tenant, $owner, ['name' => 'Paint']);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $wood->id, 'quantity' => 50, 'unit_cost' => 10]], 'mfg-issue-stock');
        $bom = $this->makeBom($tenant, $owner, $finished, [['product_id' => $wood->id, 'quantity' => 20]]);
        $order = $this->makeOrder($tenant, $owner, $branch, $warehouse, $finished, $bom);
        $svc = app(ManufacturingService::class);
        try {
            $svc->issueMaterial($tenant, $owner, $order->fresh(), [['product_id' => $wood->id, 'quantity' => 25]]);
            $this->fail('Over-issue was accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        try {
            $svc->issueMaterial($tenant, $owner, $order->fresh(), [['product_id' => $other->id, 'quantity' => 1]]);
            $this->fail('Non-BOM product was issued.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $this->assertSame(0, \App\Models\MaterialIssue::where('tenant_id', $tenant->id)->count());
        $this->assertSame('50.0000', (string) $this->balance($tenant, $branch, $warehouse, $wood)->quantity);
        // Expired batch: a batch-tracked material stocked with a future
        // expiry, then backdated (test-only manipulation), cannot issue.
        $wood2 = $this->makeProduct($tenant, $owner, ['name' => 'Varnish', 'track_batch' => true]);
        $finished2 = $this->makeProduct($tenant, $owner, ['name' => 'Shelf 2']);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $wood2->id, 'quantity' => 5, 'unit_cost' => 10, 'batch_number' => 'OLD-1', 'expiry_date' => now()->addYear()->toDateString()]], 'mfg-issue-batch');
        $bom2 = $this->makeBom($tenant, $owner, $finished2, [['product_id' => $wood2->id, 'quantity' => 1]], 1);
        $order2 = $this->makeOrder($tenant, $owner, $branch, $warehouse, $finished2, $bom2, 1);
        $batch = Batch::where('tenant_id', $tenant->id)->where('batch_number', 'OLD-1')->firstOrFail();
        $batch->update(['expiry_date' => now()->subDay()->toDateString()]);
        try {
            $svc->issueMaterial($tenant, $owner, $order2->fresh(), [['product_id' => $wood2->id, 'quantity' => 1, 'batch_id' => $batch->id]]);
            $this->fail('Expired batch was issued.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('expired', strtolower(implode(' ', array_merge(...array_values($e->errors())))));
        }
    }

    public function test_failed_multi_line_issue_rolls_back_everything(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $finished = $this->makeProduct($tenant, $owner, ['name' => 'Lamp']);
        $a = $this->makeProduct($tenant, $owner, ['name' => 'Metal']);
        $b = $this->makeProduct($tenant, $owner, ['name' => 'Glass']);
        $this->stock($tenant, $owner, $branch, $warehouse, [
            ['product_id' => $a->id, 'quantity' => 50, 'unit_cost' => 10],
            ['product_id' => $b->id, 'quantity' => 50, 'unit_cost' => 10],
        ], 'mfg-rollback-stock');
        $bom = $this->makeBom($tenant, $owner, $finished, [
            ['product_id' => $a->id, 'quantity' => 10],
            ['product_id' => $b->id, 'quantity' => 10],
        ]);
        $order = $this->makeOrder($tenant, $owner, $branch, $warehouse, $finished, $bom);
        $svc = app(ManufacturingService::class);
        try {
            $svc->issueMaterial($tenant, $owner, $order->fresh(), [
                ['product_id' => $a->id, 'quantity' => 5],
                ['product_id' => $b->id, 'quantity' => 99],
            ]);
            $this->fail('Invalid multi-line issue was accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $this->assertSame(0, \App\Models\MaterialIssue::where('tenant_id', $tenant->id)->count());
        $this->assertSame('50.0000', (string) $this->balance($tenant, $branch, $warehouse, $a)->quantity);
        $this->assertSame(0, StockMovement::where('tenant_id', $tenant->id)->where('movement_type', StockMovement::PRODUCTION_OUT)->count());
    }

    public function test_duplicate_issue_idempotency_and_material_return(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $finished = $this->makeProduct($tenant, $owner, ['name' => 'Stool']);
        $wood = $this->makeProduct($tenant, $owner, ['name' => 'Wood']);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $wood->id, 'quantity' => 50, 'unit_cost' => 10]], 'mfg-dup-stock');
        $bom = $this->makeBom($tenant, $owner, $finished, [['product_id' => $wood->id, 'quantity' => 20]]);
        $order = $this->makeOrder($tenant, $owner, $branch, $warehouse, $finished, $bom);
        $svc = app(ManufacturingService::class);
        $key = 'issue-'.uniqid();
        $first = $svc->issueMaterial($tenant, $owner, $order->fresh(), [['product_id' => $wood->id, 'quantity' => 10]], ['idempotency_key' => $key]);
        $second = $svc->issueMaterial($tenant, $owner, $order->fresh(), [['product_id' => $wood->id, 'quantity' => 10]], ['idempotency_key' => $key]);
        $this->assertSame($first[0]->id, $second[0]->id);
        $this->assertSame(1, \App\Models\MaterialIssue::where('tenant_id', $tenant->id)->where('kind', 'issue')->count());
        $this->assertSame('40.0000', (string) $this->balance($tenant, $branch, $warehouse, $wood)->quantity);
        $svc->returnMaterial($tenant, $owner, $order->fresh(), [['product_id' => $wood->id, 'quantity' => 4]]);
        $this->assertSame('44.0000', (string) $this->balance($tenant, $branch, $warehouse, $wood)->quantity);
        $remaining = $svc->remainingRequired($order->fresh());
        $this->assertSame(14.0, $remaining[$wood->id]);
    }

    // ------------------------------------------------------------------
    // Complete lifecycle: purchase -> BOM -> order -> issue -> QC -> receipt -> GL
    // ------------------------------------------------------------------

    public function test_complete_lifecycle_with_purchase_qc_and_accounting(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $svc = app(ManufacturingService::class);
        $finished = $this->makeProduct($tenant, $owner, ['name' => 'Dining Table', 'selling_price' => 5000, 'purchase_price' => 0, 'track_batch' => true]);
        $wood = $this->makeProduct($tenant, $owner, ['name' => 'Teak Wood', 'purchase_price' => 100]);
        $svc->setManufacturingType($tenant, $owner, $wood->id, 'raw_material');
        $svc->setManufacturingType($tenant, $owner, $finished->id, 'finished_product');

        // 1. Raw-material purchase and receipt.
        $supplier = app(SupplierService::class)->createSupplier($tenant, $owner, ['name' => 'Timber Co', 'phone' => '01700000000', 'opening_balance' => 0]);
        $purchase = app(PurchaseService::class)->createPurchase($tenant, $owner, [
            'supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id,
            'order_date' => now()->toDateString(), 'lines' => [['product_id' => $wood->id, 'quantity' => 30, 'unit_cost' => 100]],
        ]);
        $purchase = app(PurchaseService::class)->orderPurchase($purchase, $owner);
        app(PurchaseService::class)->receivePurchase($purchase->fresh(), $owner, ['lines' => [['purchase_item_id' => $purchase->items()->first()->id, 'quantity' => 30, 'unit_cost' => 100]]]);
        $this->assertSame('30.0000', (string) $this->balance($tenant, $branch, $warehouse, $wood)->quantity);

        // 2. BOM: 10 tables need 20 wood (2 per table).
        $bom = $this->makeBom($tenant, $owner, $finished, [['product_id' => $wood->id, 'quantity' => 20]]);
        // 3. Plan (no stock effect) then order.
        $plan = $svc->createPlan($tenant, $owner, ['product_id' => $finished->id, 'planned_quantity' => 10, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'bom_id' => $bom->id]);
        $svc->transitionPlan($tenant, $owner, $plan, 'approve');
        $order = $svc->releasePlan($tenant, $owner, $plan->fresh());
        $this->assertSame(ProductionOrder::RELEASED, $order->status);
        $svc->transitionOrder($tenant, $owner, $order->fresh(), 'start');

        // 4. Issue 12 wood (enough for 6 tables), labour cost, partial completion of 6 with 1 rejected.
        $svc->issueMaterial($tenant, $owner, $order->fresh(), [['product_id' => $wood->id, 'quantity' => 12]], ['idempotency_key' => 'lc-issue-'.uniqid()]);
        $this->assertSame('18.0000', (string) $this->balance($tenant, $branch, $warehouse, $wood)->quantity);
        $labour = $svc->recordCost($tenant, $owner, $order->fresh(), ['cost_type' => 'labour', 'amount' => 300, 'is_estimate' => false, 'source' => 'payroll']);
        $this->assertNotNull($labour->journal_entry_id);
        $completion = $svc->completeProduction($tenant, $owner, $order->fresh(), ['quantity_good' => 6, 'quantity_rejected' => 1, 'quantity_damaged' => 0, 'batch_number' => 'FG-001'], 'lc-complete-'.uniqid());
        // Cost: 1200 materials + 300 labour = 1500 over 7 units; FG value 6/7, scrap 1/7.
        $this->assertSame('1285.71', (string) $completion->total_cost);
        $this->assertSame('6.0000', (string) $this->balance($tenant, $branch, $warehouse, $finished, $completion->batch_id)->quantity);
        $this->assertSame(ProductionOrder::PARTIALLY_COMPLETED, $order->fresh()->status);
        $this->assertSame(1, ScrapRecord::where('tenant_id', $tenant->id)->count());

        // 5. QC: fail then pass — batch quarantined, sale blocked, then released.
        $qsvc = app(QualityService::class);
        $template = $qsvc->createTemplate($tenant, $owner, ['name' => 'Table QC', 'stage' => 'finished_goods', 'checkpoints' => [['name' => 'Finish check']]]);
        $inspection = $qsvc->createInspection($tenant, $owner, $order->fresh(), ['quality_template_id' => $template->id, 'production_completion_id' => $completion->id]);
        $qsvc->recordInspection($tenant, $owner, $inspection->fresh(), ['status' => 'failed', 'results' => [['quality_checkpoint_id' => $template->checkpoints->first()->id, 'passed' => false]]]);
        $this->assertSame(Batch::QUARANTINED, Batch::find($completion->batch_id)->status);
        try {
            app(SaleService::class)->checkout($tenant, $owner, ['branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'lines' => [['product_id' => $finished->id, 'quantity' => 1, 'unit_price' => 5000]], 'payments' => [['payment_method' => 'cash', 'amount' => 5000]]]);
            $this->fail('Quarantined finished goods were sold.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
        $inspection2 = $qsvc->createInspection($tenant, $owner, $order->fresh(), ['quality_template_id' => $template->id, 'production_completion_id' => $completion->id]);
        $qsvc->recordInspection($tenant, $owner, $inspection2->fresh(), ['status' => 'passed', 'results' => [['quality_checkpoint_id' => $template->checkpoints->first()->id, 'passed' => true]]]);
        $this->assertSame(Batch::ACTIVE, Batch::find($completion->batch_id)->status);

        // 6. Finish: issue remaining 8 wood, complete final 4 tables.
        $svc->issueMaterial($tenant, $owner, $order->fresh(), [['product_id' => $wood->id, 'quantity' => 8]], ['idempotency_key' => 'lc-issue2-'.uniqid()]);
        $completion2 = $svc->completeProduction($tenant, $owner, $order->fresh(), ['quantity_good' => 4, 'quantity_rejected' => 0, 'batch_number' => 'FG-002'], 'lc-complete2-'.uniqid());
        $this->assertSame('800.01', (string) $completion2->total_cost); // final completion absorbs the bc-truncation cent
        $this->assertSame(ProductionOrder::COMPLETED, $order->fresh()->status);
        $this->assertSame('10.0000', (string) $order->fresh()->produced_quantity);

        // 7. Reconciliation: WIP clears; inventory holds FG value; journals balance.
        $this->assertSame('0.00', $this->accountBalance($tenant, '1080'));
        // Inventory: +3000 received −1200 issued +1285.71 FG −800 issued +800.01 FG = 3085.72.
        $this->assertSame('3085.72', $this->accountBalance($tenant, '1040'));
        $this->assertSame(6, JournalEntry::where('tenant_id', $tenant->id)->where('type', JournalEntry::PRODUCTION)->where('status', JournalEntry::POSTED)->count());
        $this->assertSame('0.00', $svc->remainingWipCost($order->fresh()));
    }

    public function test_estimate_costs_never_post_and_actual_cost_posts(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $finished = $this->makeProduct($tenant, $owner, ['name' => 'Bench']);
        $wood = $this->makeProduct($tenant, $owner, ['name' => 'Wood']);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $wood->id, 'quantity' => 20, 'unit_cost' => 10]], 'mfg-cost-stock');
        $bom = $this->makeBom($tenant, $owner, $finished, [['product_id' => $wood->id, 'quantity' => 10]]);
        $order = $this->makeOrder($tenant, $owner, $branch, $warehouse, $finished, $bom);
        $svc = app(ManufacturingService::class);
        $estimate = $svc->recordCost($tenant, $owner, $order->fresh(), ['cost_type' => 'overhead', 'amount' => 500, 'is_estimate' => true]);
        $this->assertNull($estimate->journal_entry_id);
        $this->assertSame(0, JournalEntry::where('tenant_id', $tenant->id)->where('type', JournalEntry::PRODUCTION)->count());
        $actual = $svc->recordCost($tenant, $owner, $order->fresh(), ['cost_type' => 'labour', 'amount' => 200, 'is_estimate' => false, 'source' => 'payroll']);
        $this->assertNotNull($actual->journal_entry_id);
        $journal = JournalEntry::find($actual->journal_entry_id);
        $lines = $journal->lines;
        $this->assertSame('200.00', number_format((float) $lines->where('account_id', \App\Models\Account::where('tenant_id', $tenant->id)->where('code', '1080')->first()->id)->first()->debit, 2, '.', ''));
        $this->assertSame('200.00', number_format((float) $lines->where('account_id', \App\Models\Account::where('tenant_id', $tenant->id)->where('code', '2070')->first()->id)->first()->credit, 2, '.', ''));
    }

    public function test_duplicate_completion_and_overproduction_blocked(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $finished = $this->makeProduct($tenant, $owner, ['name' => 'Crate', 'track_batch' => true]);
        $wood = $this->makeProduct($tenant, $owner, ['name' => 'Wood']);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $wood->id, 'quantity' => 50, 'unit_cost' => 10]], 'mfg-dupc-stock');
        $bom = $this->makeBom($tenant, $owner, $finished, [['product_id' => $wood->id, 'quantity' => 10]]);
        $order = $this->makeOrder($tenant, $owner, $branch, $warehouse, $finished, $bom, 10);
        $svc = app(ManufacturingService::class);
        $svc->issueMaterial($tenant, $owner, $order->fresh(), [['product_id' => $wood->id, 'quantity' => 10]], ['idempotency_key' => 'dc-issue-'.uniqid()]);
        $key = 'dc-complete-'.uniqid();
        $first = $svc->completeProduction($tenant, $owner, $order->fresh(), ['quantity_good' => 10, 'batch_number' => 'FG-DUP'], $key);
        $second = $svc->completeProduction($tenant, $owner, $order->fresh(), ['quantity_good' => 10, 'batch_number' => 'FG-DUP'], $key);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, ProductionCompletion::where('tenant_id', $tenant->id)->count());
        $this->assertSame('10.0000', (string) $this->balance($tenant, $branch, $warehouse, $finished, $first->batch_id)->quantity);
        // Overproduction on a fresh order.
        $order2 = $this->makeOrder($tenant, $owner, $branch, $warehouse, $finished, $bom, 5);
        $svc->issueMaterial($tenant, $owner, $order2->fresh(), [['product_id' => $wood->id, 'quantity' => 5]], ['idempotency_key' => 'dc-issue2-'.uniqid()]);
        try {
            $svc->completeProduction($tenant, $owner, $order2->fresh(), ['quantity_good' => 6], 'dc-over-'.uniqid());
            $this->fail('Overproduction was accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    public function test_completion_correction_reverses_journal_and_stock(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $finished = $this->makeProduct($tenant, $owner, ['name' => 'Pallet', 'track_batch' => true]);
        $wood = $this->makeProduct($tenant, $owner, ['name' => 'Wood']);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $wood->id, 'quantity' => 20, 'unit_cost' => 10]], 'mfg-corr-stock');
        $bom = $this->makeBom($tenant, $owner, $finished, [['product_id' => $wood->id, 'quantity' => 10]]);
        $order = $this->makeOrder($tenant, $owner, $branch, $warehouse, $finished, $bom, 10);
        $svc = app(ManufacturingService::class);
        $svc->issueMaterial($tenant, $owner, $order->fresh(), [['product_id' => $wood->id, 'quantity' => 10]], ['idempotency_key' => 'corr-issue-'.uniqid()]);
        $completion = $svc->completeProduction($tenant, $owner, $order->fresh(), ['quantity_good' => 10, 'batch_number' => 'FG-CORR'], 'corr-complete-'.uniqid());
        $this->assertSame(ProductionOrder::COMPLETED, $order->fresh()->status);
        // Correction requires accounting.reverse; the owner (manager) holds it via canManageTenant? JournalService requires the permission key — owner passes as manager.
        $corrected = $svc->correctCompletion($tenant, $owner, $completion->fresh());
        $this->assertTrue($corrected->is_corrected);
        $this->assertSame(ProductionOrder::PARTIALLY_COMPLETED, $order->fresh()->status);
        $this->assertSame('0.0000', (string) ($this->balance($tenant, $branch, $warehouse, $finished, $completion->batch_id)?->quantity ?? '0'));
        $this->assertSame(1, ProductionCompletion::where('tenant_id', $tenant->id)->count()); // history preserved
        $this->assertSame(JournalEntry::REVERSED, JournalEntry::find($completion->journal_entry_id)->status);
        try {
            $svc->correctCompletion($tenant, $owner, $corrected->fresh());
            $this->fail('Double correction was accepted.');
        } catch (ValidationException) {
            $this->assertTrue(true);
        }
    }

    public function test_rework_recovers_rejected_goods_through_scrap_account(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $finished = $this->makeProduct($tenant, $owner, ['name' => 'Vase', 'track_batch' => true]);
        $clay = $this->makeProduct($tenant, $owner, ['name' => 'Clay']);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $clay->id, 'quantity' => 20, 'unit_cost' => 10]], 'mfg-rw-stock');
        $bom = $this->makeBom($tenant, $owner, $finished, [['product_id' => $clay->id, 'quantity' => 10]]);
        $order = $this->makeOrder($tenant, $owner, $branch, $warehouse, $finished, $bom, 10);
        $svc = app(ManufacturingService::class);
        $svc->issueMaterial($tenant, $owner, $order->fresh(), [['product_id' => $clay->id, 'quantity' => 10]], ['idempotency_key' => 'rw-issue-'.uniqid()]);
        $completion = $svc->completeProduction($tenant, $owner, $order->fresh(), ['quantity_good' => 8, 'quantity_rejected' => 2, 'batch_number' => 'FG-RW'], 'rw-complete-'.uniqid());
        $scrap = ScrapRecord::where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertSame('2.0000', (string) $scrap->quantity);
        $qsvc = app(QualityService::class);
        $rework = $qsvc->createReworkOrder($tenant, $owner, $order->fresh(), ['production_completion_id' => $completion->id, 'quantity' => 2, 'reason' => 'Glaze defect']);
        $qsvc->transitionRework($tenant, $owner, $rework->fresh(), 'start');
        $recovered = $qsvc->completeRework($tenant, $owner, $rework->fresh(), 'rw-recover-'.uniqid());
        $this->assertSame('2.0000', (string) $recovered->quantity_good);
        $this->assertSame(Batch::QUARANTINED, Batch::find($recovered->batch_id)->status);
        $this->assertSame(ReworkOrder::COMPLETED, $rework->fresh()->status);
        $this->assertNotNull($recovered->journal_entry_id);
    }

    public function test_tenant_and_branch_isolation_and_permissions(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $finished = $this->makeProduct($tenant, $owner, ['name' => 'Isolated']);
        $wood = $this->makeProduct($tenant, $owner, ['name' => 'Wood']);
        $bom = $this->makeBom($tenant, $owner, $finished, [['product_id' => $wood->id, 'quantity' => 1]]);
        $order = $this->makeOrder($tenant, $owner, $branch, $warehouse, $finished, $bom, 1);
        $svc = app(ManufacturingService::class);
        // Other tenant sees nothing.
        [$tenant2, $owner2, $branch2, $warehouse2] = $this->setupTenant();
        TenantContext::forget();
        $this->assertSame(0, $svc->ordersQuery($tenant2, $owner2)->count());
        $this->assertSame(0, Bom::where('tenant_id', $tenant2->id)->count());
        // Staff without permission cannot create a BOM.
        $staff = User::create([
            'tenant_id' => $tenant->id, 'name' => 'Staff', 'email' => 'staff-'.uniqid().'@acme.test',
            'password' => bcrypt('password123'), 'role' => 'staff', 'status' => 'active',
        ]);
        $staff->forceFill(['email_verified_at' => now()])->save();
        \App\Models\UserBranchAssignment::create(['tenant_id' => $tenant->id, 'user_id' => $staff->id, 'branch_id' => $branch->id]);
        try {
            $svc->createBom($tenant, $staff, ['product_id' => $finished->id, 'lines' => [['product_id' => $wood->id, 'quantity' => 1]]]);
            $this->fail('Unauthorized staff created a BOM.');
        } catch (AuthorizationException) {
            $this->assertTrue(true);
        }
        // Staff assigned to branch 2 only sees no branch-1 orders.
        $branch2b = $tenant->branches()->create(['name' => 'Branch 2', 'code' => 'B2']);
        $warehouse2b = $tenant->warehouses()->create(['branch_id' => $branch2b->id, 'name' => 'WH 2', 'code' => 'W2']);
        $staff2 = User::create([
            'tenant_id' => $tenant->id, 'name' => 'Staff2', 'email' => 'staff2-'.uniqid().'@acme.test',
            'password' => bcrypt('password123'), 'role' => 'staff', 'status' => 'active',
        ]);
        $staff2->forceFill(['email_verified_at' => now()])->save();
        \App\Models\UserBranchAssignment::create(['tenant_id' => $tenant->id, 'user_id' => $staff2->id, 'branch_id' => $branch2b->id]);
        $role = \App\Models\Role::create(['tenant_id' => $tenant->id, 'name' => 'Viewer', 'slug' => 'viewer']);
        $staff2->roles()->attach($role);
        $role->permissions()->attach(\App\Models\Permission::where('key', 'manufacturing.view')->firstOrFail()->id);
        $this->assertSame(0, $svc->ordersQuery($tenant, $staff2)->count());
        $this->assertSame(1, $svc->ordersQuery($tenant, $owner)->count());
    }

    public function test_reports_and_pages(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $finished = $this->makeProduct($tenant, $owner, ['name' => 'ReportProd']);
        $wood = $this->makeProduct($tenant, $owner, ['name' => 'Wood']);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $wood->id, 'quantity' => 20, 'unit_cost' => 10]], 'mfg-rep-stock');
        $bom = $this->makeBom($tenant, $owner, $finished, [['product_id' => $wood->id, 'quantity' => 10]]);
        $order = $this->makeOrder($tenant, $owner, $branch, $warehouse, $finished, $bom, 10);
        $reports = app(\App\Services\ManufacturingReportService::class);
        $orderReport = $reports->orderReport($tenant, $owner);
        $this->assertSame(1, $orderReport['count']);
        $shortage = $reports->shortageReport($tenant, $owner);
        $this->assertCount(1, $shortage['rows']);
        $this->assertSame(10.0, $shortage['rows'][0]['required']);
        TenantContext::forget();
        $this->actingAs($owner)->get(route('app.manufacturing'))->assertOk();
        $this->actingAs($owner)->get(route('app.manufacturing.boms'))->assertOk();
        $this->actingAs($owner)->get(route('app.manufacturing.plans'))->assertOk();
        $this->actingAs($owner)->get(route('app.manufacturing.orders'))->assertOk();
        $this->actingAs($owner)->get(route('app.manufacturing.quality'))->assertOk();
        $this->actingAs($owner)->get(route('app.manufacturing.reports'))->assertOk();
        $this->actingAs($owner)->get(route('app.manufacturing.export', ['report' => 'orders']))->assertOk();
        // Basic plan has no production module. Forget the leaked tenant
        // context from the HTTP requests above before registering tenant 2.
        TenantContext::forget();
        [$basicTenant, $basicOwner] = $this->setupTenant('basic', 'general_retail');
        TenantContext::forget();
        $this->actingAs($basicOwner)->get(route('app.manufacturing'))->assertForbidden();
    }

    public function test_variance_reporting(): void
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant();
        $finished = $this->makeProduct($tenant, $owner, ['name' => 'VarProd']);
        $wood = $this->makeProduct($tenant, $owner, ['name' => 'Wood', 'purchase_price' => 10]);
        $this->stock($tenant, $owner, $branch, $warehouse, [['product_id' => $wood->id, 'quantity' => 30, 'unit_cost' => 10]], 'mfg-var-stock');
        $bom = $this->makeBom($tenant, $owner, $finished, [['product_id' => $wood->id, 'quantity' => 10]]);
        $order = $this->makeOrder($tenant, $owner, $branch, $warehouse, $finished, $bom, 10);
        $svc = app(ManufacturingService::class);
        // Issue 8 of 10 required: favourable usage variance of −20.
        $svc->issueMaterial($tenant, $owner, $order->fresh(), [['product_id' => $wood->id, 'quantity' => 8]], ['idempotency_key' => 'var-issue-'.uniqid()]);
        $variance = $svc->variance($tenant, $owner, $order->fresh());
        $this->assertSame('100.00', $variance['planned_total']);
        $this->assertSame('80.00', $variance['actual_total']);
        $this->assertSame('-20.00', $variance['material_usage_variance']);
    }
}
