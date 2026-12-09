<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\CashBankAccount;
use App\Models\Employee;
use App\Models\JournalEntry;
use App\Models\Prescription;
use App\Models\Product;
use App\Models\ProductionOrder;
use App\Models\Purchase;
use App\Models\PurchasePayment;
use App\Models\PurchaseReceipt;
use App\Models\QualityTemplate;
use App\Models\ReworkOrder;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\StockBalance;
use App\Models\StockMovement;
use App\Models\StockTransfer;
use App\Models\Tenant;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\BranchAccess;
use App\Services\CustomerService;
use App\Services\HrService;
use App\Services\InventoryService;
use App\Services\ManufacturingService;
use App\Services\PayrollService;
use App\Services\PharmacyService;
use App\Services\PurchaseService;
use App\Services\QualityService;
use App\Services\SaleService;
use App\Services\SupplierService;
use App\Services\TenantService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GENUINE concurrency verification (Phase 10).
 *
 * Runs ONLY when CONCURRENCY_MYSQL=1 and the database is MySQL: two
 * separate OS processes execute the same contended operation at the
 * same moment (file barrier), each with its own MySQL connection.
 * No RefreshDatabase: setup data must be committed for children to see.
 * Run against a dedicated database, e.g.:
 *   CONCURRENCY_MYSQL=1 DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3307 \
 *   DB_DATABASE=bikrify_concurrency DB_USERNAME=bikrify \
 *   DB_PASSWORD='...' php artisan test --filter=ConcurrencyTest
 */
class ConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (env('CONCURRENCY_MYSQL') !== '1' || config('database.default') !== 'mysql') {
            $this->markTestSkipped('Concurrency verification requires CONCURRENCY_MYSQL=1 on MySQL.');
        }
        $this->seed(\Database\Seeders\PlatformSeeder::class);
    }

    private function setupTenant(string $industry, string $plan = 'enterprise'): array
    {
        $suffix = uniqid();
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Conc '.$suffix, 'email' => 'conc-'.$suffix.'@example.com',
            'password' => 'password123', 'business_name' => 'Conc '.$suffix,
            'industry_slug' => $industry, 'plan_slug' => $plan,
        ]);
        $owner = $tenant->users()->firstOrFail();
        $owner->forceFill(['email_verified_at' => now()])->save();

        return [$tenant, $owner, $tenant->branches()->firstOrFail(), $tenant->warehouses()->firstOrFail()];
    }

    private function product(Tenant $tenant, string $name, float $price, bool $batch = false): Product
    {
        return Product::create(['tenant_id' => $tenant->id, 'name' => $name, 'sku' => strtoupper($name).'-'.uniqid(), 'product_type' => 'standard', 'purchase_price' => $price, 'selling_price' => $price * 2, 'track_batch' => $batch, 'track_expiry' => false, 'track_serial' => false, 'status' => 'active', 'created_by' => 1]);
    }

    private function receiveStock(Tenant $tenant, User $owner, $branch, $warehouse, Product $product, float $qty, float $price): void
    {
        $supplier = app(SupplierService::class)->createSupplier($tenant, $owner, ['name' => 'Conc Supplier '.uniqid()]);
        $purchase = app(PurchaseService::class)->createPurchase($tenant, $owner, ['supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'lines' => [['product_id' => $product->id, 'quantity' => $qty, 'unit_cost' => $price]]]);
        $purchase = app(PurchaseService::class)->orderPurchase($purchase, $owner);
        app(PurchaseService::class)->receivePurchase($purchase->fresh(), $owner, ['lines' => [['purchase_item_id' => $purchase->items()->first()->id, 'quantity' => $qty]]]);
    }

    private function balance(Tenant $tenant, $branch, $warehouse, Product $product): float
    {
        return (float) (StockBalance::where('tenant_id', $tenant->id)->where('branch_id', $branch->id)->where('warehouse_id', $warehouse->id)->where('product_id', $product->id)->value('quantity') ?? 0);
    }

    /** Spawn two worker processes behind a barrier; return their JSON results. */
    private function race(string $scenario, array $payload): array
    {
        $dir = sys_get_temp_dir().'/bikrify-concurrency-'.uniqid();
        mkdir($dir, 0777, true);
        $payloadFile = $dir.'/payload.json';
        file_put_contents($payloadFile, json_encode($payload));
        $env = sprintf(
            'DB_CONNECTION=mysql DB_HOST=%s DB_PORT=%s DB_DATABASE=%s DB_USERNAME=%s DB_PASSWORD=%s ',
            escapeshellarg((string) config('database.connections.mysql.host')),
            escapeshellarg((string) config('database.connections.mysql.port')),
            escapeshellarg((string) config('database.connections.mysql.database')),
            escapeshellarg((string) config('database.connections.mysql.username')),
            escapeshellarg((string) env('DB_PASSWORD')),
        );
        $worker = escapeshellarg(base_path('tests/Concurrency/worker.php'));
        for ($i = 0; $i < 2; $i++) {
            $resultFile = $dir."/result-$i.json";
            exec($env.'php '.$worker.' '.escapeshellarg($payloadFile).' '.escapeshellarg($dir).' '.escapeshellarg($resultFile)." > $dir/stderr-$i.log 2>&1 &");
        }
        $deadline = microtime(true) + 30;
        while (count(glob($dir.'/ready-*')) < 2 && microtime(true) < $deadline) {
            usleep(50000);
        }
        $this->assertCount(2, glob($dir.'/ready-*'), 'Both workers must reach the barrier.');
        touch($dir.'/go');
        $results = [];
        $deadline = microtime(true) + 45;
        while (count($results) < 2 && microtime(true) < $deadline) {
            foreach ([0, 1] as $i) {
                $f = $dir."/result-$i.json";
                if (! isset($results[$i]) && file_exists($f)) {
                    $results[$i] = json_decode((string) file_get_contents($f), true);
                }
            }
            usleep(50000);
        }
        $this->assertCount(2, $results, 'Both workers must report. Stderr: '.(string) @file_get_contents($dir.'/stderr-0.log').' / '.(string) @file_get_contents($dir.'/stderr-1.log'));

        return array_values($results);
    }

    public function test_two_cashiers_last_stock_only_one_sale_succeeds()
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('general_retail');
        $product = $this->product($tenant, 'LastUnit', 100);
        $this->receiveStock($tenant, $owner, $branch, $warehouse, $product, 5, 100);
        $this->assertSame(5.0, $this->balance($tenant, $branch, $warehouse, $product));

        $results = $this->race('sale', ['scenario' => 'sale', 'tenant_id' => $tenant->id, 'user_id' => $owner->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'quantity' => 5]);
        $ok = array_filter($results, fn ($r) => $r['ok']);
        $this->assertCount(1, $ok, 'Exactly one checkout must succeed: '.json_encode($results));
        $this->assertSame(0.0, $this->balance($tenant, $branch, $warehouse, $product));
        $this->assertSame(1, Sale::where('tenant_id', $tenant->id)->where('status', Sale::COMPLETED)->count());
        $this->assertGreaterThanOrEqual(0.0, $this->balance($tenant, $branch, $warehouse, $product));
    }

    public function test_duplicate_journal_posting_creates_one_entry()
    {
        [$tenant, $owner, $branch] = $this->setupTenant('general_retail');
        $key = 'conc-journal-'.uniqid();
        $payload = ['scenario' => 'journal', 'tenant_id' => $tenant->id, 'user_id' => $owner->id, 'branch_id' => $branch->id, 'key' => $key];
        $results = $this->race('journal', $payload);
        $this->assertSame(1, JournalEntry::where('tenant_id', $tenant->id)->where('idempotency_key', $key)->count(), json_encode($results));
        // No worker may crash with an unhandled duplicate-key error: both must report ok or a handled replay.
        foreach ($results as $r) {
            $this->assertTrue($r['ok'] || str_contains((string) $r['error'], 'ValidationException'), json_encode($r));
        }
    }

    public function test_duplicate_production_completion_creates_one_receipt()
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('manufacturing');
        $wood = $this->product($tenant, 'ConcWood', 100);
        $table = $this->product($tenant, 'ConcTable', 5000, true);
        $this->receiveStock($tenant, $owner, $branch, $warehouse, $wood, 30, 100);
        $mfg = app(ManufacturingService::class);
        $bom = $mfg->createBom($tenant, $owner, ['product_id' => $table->id, 'production_quantity' => 10, 'lines' => [['product_id' => $wood->id, 'quantity' => 20]]]);
        $mfg->transitionBom($tenant, $owner, $bom, 'submit');
        $mfg->transitionBom($tenant, $owner, $bom, 'approve');
        $mfg->transitionBom($tenant, $owner, $bom, 'activate');
        $order = $mfg->createOrder($tenant, $owner, ['product_id' => $table->id, 'bom_id' => $bom->id, 'planned_quantity' => 10, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'planned_start' => now()->toDateString()]);
        $order = $mfg->transitionOrder($tenant, $owner, $order, 'approve');
        $order = $mfg->transitionOrder($tenant, $owner, $order, 'release');
        $order = $mfg->transitionOrder($tenant, $owner, $order, 'start');
        $mfg->issueMaterial($tenant, $owner, $order->fresh(), [['product_id' => $wood->id, 'quantity' => 20]], ['idempotency_key' => 'conc-setup-'.uniqid()]);

        $key = 'conc-completion-'.uniqid();
        $results = $this->race('completion', ['scenario' => 'completion', 'tenant_id' => $tenant->id, 'user_id' => $owner->id, 'order_id' => $order->id, 'good' => 10, 'batch' => 'CONC-001', 'key' => $key]);
        $this->assertSame(1, \App\Models\ProductionCompletion::where('tenant_id', $tenant->id)->where('idempotency_key', $key)->count(), json_encode($results));
        $this->assertSame(10.0, (float) $order->fresh()->produced_quantity);
        $this->assertSame(10.0, $this->balance($tenant, $branch, $warehouse, $table));
        foreach ($results as $r) {
            $this->assertTrue($r['ok'], json_encode($r));
        }
    }

    public function test_duplicate_material_issue_deducts_once()
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('manufacturing');
        $wood = $this->product($tenant, 'ConcWood2', 100);
        $table = $this->product($tenant, 'ConcTable2', 5000, true);
        $this->receiveStock($tenant, $owner, $branch, $warehouse, $wood, 30, 100);
        $mfg = app(ManufacturingService::class);
        $bom = $mfg->createBom($tenant, $owner, ['product_id' => $table->id, 'production_quantity' => 10, 'lines' => [['product_id' => $wood->id, 'quantity' => 20]]]);
        $mfg->transitionBom($tenant, $owner, $bom, 'submit');
        $mfg->transitionBom($tenant, $owner, $bom, 'approve');
        $mfg->transitionBom($tenant, $owner, $bom, 'activate');
        $order = $mfg->createOrder($tenant, $owner, ['product_id' => $table->id, 'bom_id' => $bom->id, 'planned_quantity' => 10, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'planned_start' => now()->toDateString()]);
        $order = $mfg->transitionOrder($tenant, $owner, $order, 'approve');
        $order = $mfg->transitionOrder($tenant, $owner, $order, 'release');
        $order = $mfg->transitionOrder($tenant, $owner, $order, 'start');

        $key = 'conc-issue-'.uniqid();
        $results = $this->race('issue', ['scenario' => 'issue', 'tenant_id' => $tenant->id, 'user_id' => $owner->id, 'order_id' => $order->id, 'product_id' => $wood->id, 'quantity' => 12, 'key' => $key]);
        $this->assertSame(18.0, $this->balance($tenant, $branch, $warehouse, $wood), json_encode($results));
        $this->assertSame(1, \App\Models\MaterialIssue::where('tenant_id', $tenant->id)->where('idempotency_key', 'like', $key.':%')->count());
        foreach ($results as $r) {
            $this->assertTrue($r['ok'], json_encode($r));
        }
    }

    public function test_prescription_final_quantity_cannot_be_over_dispensed()
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('pharmacy');
        $medicine = $this->product($tenant, 'ConcMed', 50);
        $medicine->update(['requires_prescription' => true, 'generic_name' => 'Paracetamol', 'track_batch' => false]);
        $this->receiveStock($tenant, $owner, $branch, $warehouse, $medicine, 100, 50);
        $pharmacy = app(PharmacyService::class);
        $rx = $pharmacy->createPrescription($tenant, $owner, [
            'branch_id' => $branch->id, 'patient_name' => 'Test Patient', 'prescriber_name' => 'Dr. Test',
            'prescription_date' => now()->toDateString(),
            'items' => [['product_id' => $medicine->id, 'quantity_prescribed' => 10, 'dosage' => '1 tablet']],
        ]);
        $pharmacy->verifyPrescription($rx->fresh(), $owner);
        $item = $rx->fresh()->items()->firstOrFail();

        $key = 'conc-rx-'.uniqid();
        $results = $this->race('dispense', ['scenario' => 'dispense', 'tenant_id' => $tenant->id, 'user_id' => $owner->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'prescription_id' => $rx->id, 'prescription_item_id' => $item->id, 'quantity' => 10, 'key' => $key]);
        $ok = array_filter($results, fn ($r) => $r['ok']);
        $this->assertCount(1, $ok, json_encode($results));
        $this->assertSame(10.0, (float) $item->fresh()->quantity_dispensed);
        $this->assertSame(90.0, $this->balance($tenant, $branch, $warehouse, $medicine));
    }

    public function test_duplicate_payroll_approval_posts_one_journal()
    {
        [$tenant, $owner, $branch] = $this->setupTenant('general_retail');
        $employee = app(HrService::class)->createEmployee($tenant, $owner, ['branch_id' => $branch->id, 'employee_code' => 'EMP-CONC', 'name' => 'Conc Worker', 'phone' => '01700000000', 'joining_date' => '2026-01-01']);
        app(HrService::class)->createSalaryStructure($employee, $owner, ['effective_from' => '2026-01-01', 'basic_salary' => '30000.00', 'components' => [['kind' => 'earning', 'name' => 'House rent', 'calculation' => 'percent_of_basic', 'amount' => 40]]]);
        $run = app(PayrollService::class)->generateRun($tenant, $owner, ['month' => '2026-11'])['run'];

        $results = $this->race('payroll_approve', ['scenario' => 'payroll_approve', 'tenant_id' => $tenant->id, 'user_id' => $owner->id, 'run_id' => $run->id]);
        // approveRun is idempotent by design (row lock + re-check): a
        // concurrent approval returns the approved run instead of
        // erroring. What must hold is exactly one posted journal.
        foreach ($results as $r) {
            $this->assertTrue($r['ok'], json_encode($r));
        }
        $this->assertSame(1, JournalEntry::where('tenant_id', $tenant->id)->where('source_type', \App\Models\PayrollRun::class)->where('source_id', $run->id)->where('status', 'posted')->count());
        $this->assertSame('approved', $run->fresh()->status);
    }

    public function test_duplicate_supplier_payment_records_once()
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('general_retail');
        $wood = $this->product($tenant, 'ConcWood3', 100);
        $supplier = app(SupplierService::class)->createSupplier($tenant, $owner, ['name' => 'Conc Supplier '.uniqid()]);
        $purchase = app(PurchaseService::class)->createPurchase($tenant, $owner, ['supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'lines' => [['product_id' => $wood->id, 'quantity' => 10, 'unit_cost' => 100]]]);
        $purchase = app(PurchaseService::class)->orderPurchase($purchase, $owner);
        app(PurchaseService::class)->receivePurchase($purchase->fresh(), $owner, ['lines' => [['purchase_item_id' => $purchase->items()->first()->id, 'quantity' => 10]]]);
        $cash = CashBankAccount::where('tenant_id', $tenant->id)->where('name', 'Cash in Hand')->firstOrFail();

        $key = 'conc-pay-'.uniqid();
        $results = $this->race('supplier_payment', ['scenario' => 'supplier_payment', 'tenant_id' => $tenant->id, 'user_id' => $owner->id, 'purchase_id' => $purchase->id, 'amount' => 500, 'cash_bank_account_id' => $cash->id, 'key' => $key]);
        $this->assertSame(1, PurchasePayment::where('tenant_id', $tenant->id)->where('idempotency_key', $key)->count(), json_encode($results));
        foreach ($results as $r) {
            $this->assertTrue($r['ok'], json_encode($r));
        }
    }

    public function test_batch_allocation_never_allocates_same_batch_twice()
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('pharmacy');
        $product = $this->product($tenant, 'ConcBatchMed', 50);
        $product->update(['track_batch' => true, 'track_expiry' => true]);
        $supplier = app(SupplierService::class)->createSupplier($tenant, $owner, ['name' => 'Conc Supplier '.uniqid()]);
        $purchase = app(PurchaseService::class)->createPurchase($tenant, $owner, ['supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'lines' => [['product_id' => $product->id, 'quantity' => 5, 'unit_cost' => 50]]]);
        $purchase = app(PurchaseService::class)->orderPurchase($purchase, $owner);
        app(PurchaseService::class)->receivePurchase($purchase->fresh(), $owner, ['lines' => [['purchase_item_id' => $purchase->items()->first()->id, 'quantity' => 5, 'batch_number' => 'CONC-B1', 'expiry_date' => '2027-12-31']]]);
        $this->assertSame(5.0, $this->balance($tenant, $branch, $warehouse, $product));

        $results = $this->race('sale', ['scenario' => 'sale', 'tenant_id' => $tenant->id, 'user_id' => $owner->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'product_id' => $product->id, 'quantity' => 5]);
        $ok = array_filter($results, fn ($r) => $r['ok']);
        $this->assertCount(1, $ok, 'Exactly one checkout must succeed: '.json_encode($results));
        $this->assertSame(0.0, $this->balance($tenant, $branch, $warehouse, $product));
        $this->assertGreaterThanOrEqual(0.0, $this->balance($tenant, $branch, $warehouse, $product));
    }

    public function test_duplicate_transfer_completion_moves_stock_once()
    {
        [$tenant, $owner, $branchA, $warehouseA] = $this->setupTenant('general_retail');
        $branchB = Branch::create(['tenant_id' => $tenant->id, 'name' => 'Branch 2', 'code' => 'B2', 'is_main' => false, 'is_active' => true]);
        $warehouseB = Warehouse::create(['tenant_id' => $tenant->id, 'branch_id' => $branchB->id, 'name' => 'WH 2', 'code' => 'WH2', 'is_active' => true]);
        $product = $this->product($tenant, 'ConcTransfer', 100);
        $this->receiveStock($tenant, $owner, $branchA, $warehouseA, $product, 10, 100);
        $svc = app(InventoryService::class);
        $transfer = $svc->createTransfer($tenant, $owner, [
            'from_branch_id' => $branchA->id, 'from_warehouse_id' => $warehouseA->id,
            'to_branch_id' => $branchB->id, 'to_warehouse_id' => $warehouseB->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 4]],
        ]);
        $svc->approveTransfer($transfer->fresh(), $owner);

        $results = $this->race('transfer_complete', ['scenario' => 'transfer_complete', 'tenant_id' => $tenant->id, 'user_id' => $owner->id, 'transfer_id' => $transfer->id]);
        foreach ($results as $r) {
            $this->assertTrue($r['ok'], json_encode($r));
        }
        $this->assertSame(6.0, $this->balance($tenant, $branchA, $warehouseA, $product));
        $this->assertSame(4.0, $this->balance($tenant, $branchB, $warehouseB, $product));
        $this->assertSame(1, StockMovement::where('tenant_id', $tenant->id)->where('movement_type', 'transfer_out')->count());
        $this->assertSame(1, StockMovement::where('tenant_id', $tenant->id)->where('movement_type', 'transfer_in')->count());
        $this->assertSame('completed', StockTransfer::find($transfer->id)->status);
    }

    public function test_duplicate_purchase_receiving_posts_one_receipt()
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('general_retail');
        $product = $this->product($tenant, 'ConcReceive', 100);
        $supplier = app(SupplierService::class)->createSupplier($tenant, $owner, ['name' => 'Conc Supplier '.uniqid()]);
        $purchase = app(PurchaseService::class)->createPurchase($tenant, $owner, ['supplier_id' => $supplier->id, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'lines' => [['product_id' => $product->id, 'quantity' => 10, 'unit_cost' => 100]]]);
        $purchase = app(PurchaseService::class)->orderPurchase($purchase, $owner);
        $itemId = $purchase->items()->first()->id;

        $key = 'conc-recv-'.uniqid();
        $results = $this->race('receive', ['scenario' => 'receive', 'tenant_id' => $tenant->id, 'user_id' => $owner->id, 'purchase_id' => $purchase->id, 'purchase_item_id' => $itemId, 'quantity' => 10, 'key' => $key]);
        $this->assertSame(1, PurchaseReceipt::where('tenant_id', $tenant->id)->where('idempotency_key', $key)->count(), json_encode($results));
        $this->assertSame(10.0, $this->balance($tenant, $branch, $warehouse, $product));
        foreach ($results as $r) {
            $this->assertTrue($r['ok'], json_encode($r));
        }
    }

    public function test_duplicate_customer_payment_records_once()
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('general_retail');
        $product = $this->product($tenant, 'ConcCustPay', 100);
        $this->receiveStock($tenant, $owner, $branch, $warehouse, $product, 10, 100);
        $customer = app(CustomerService::class)->createCustomer($tenant, $owner, ['name' => 'Conc Customer']);
        $sale = app(SaleService::class)->checkout($tenant, $owner, [
            'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'customer_id' => $customer->id,
            'lines' => [['product_id' => $product->id, 'quantity' => 5]],
            'payments' => [['payment_method' => 'cash', 'amount' => 200]],
        ]);
        $this->assertSame(Sale::COMPLETED, $sale->status);

        $key = 'conc-custpay-'.uniqid();
        $results = $this->race('customer_payment', ['scenario' => 'customer_payment', 'tenant_id' => $tenant->id, 'user_id' => $owner->id, 'sale_id' => $sale->id, 'amount' => 300, 'key' => $key]);
        $this->assertSame(1, SalePayment::where('tenant_id', $tenant->id)->where('idempotency_key', $key.':pay:0')->count(), json_encode($results));
        foreach ($results as $r) {
            $this->assertTrue($r['ok'], json_encode($r));
        }
    }

    public function test_duplicate_payroll_payment_posts_one_journal()
    {
        [$tenant, $owner, $branch] = $this->setupTenant('general_retail');
        $employee = app(HrService::class)->createEmployee($tenant, $owner, ['branch_id' => $branch->id, 'employee_code' => 'EMP-CONCPAY', 'name' => 'Conc Worker 2', 'phone' => '01700000001', 'joining_date' => '2026-01-01']);
        app(HrService::class)->createSalaryStructure($employee, $owner, ['effective_from' => '2026-01-01', 'basic_salary' => '30000.00', 'components' => [['kind' => 'earning', 'name' => 'House rent', 'calculation' => 'percent_of_basic', 'amount' => 40]]]);
        $run = app(PayrollService::class)->generateRun($tenant, $owner, ['month' => '2026-11'])['run'];
        app(PayrollService::class)->approveRun($run->fresh(), $owner);
        $cash = CashBankAccount::where('tenant_id', $tenant->id)->where('name', 'Cash in Hand')->firstOrFail();

        $results = $this->race('payroll_pay', ['scenario' => 'payroll_pay', 'tenant_id' => $tenant->id, 'user_id' => $owner->id, 'run_id' => $run->id, 'cash_bank_account_id' => $cash->id]);
        foreach ($results as $r) {
            $this->assertTrue($r['ok'], json_encode($r));
        }
        $this->assertSame(2, JournalEntry::where('tenant_id', $tenant->id)->where('source_type', \App\Models\PayrollRun::class)->where('source_id', $run->id)->where('type', JournalEntry::PAYROLL)->where('status', 'posted')->count(), 'Approval journal + exactly one payment journal: '.json_encode($results));
        $this->assertSame('paid', $run->fresh()->status);
    }

    public function test_duplicate_rework_recovery_recovers_once()
    {
        [$tenant, $owner, $branch, $warehouse] = $this->setupTenant('manufacturing');
        $wood = $this->product($tenant, 'ConcWood4', 100);
        $table = $this->product($tenant, 'ConcTable4', 5000, true);
        $this->receiveStock($tenant, $owner, $branch, $warehouse, $wood, 30, 100);
        $mfg = app(ManufacturingService::class);
        $bom = $mfg->createBom($tenant, $owner, ['product_id' => $table->id, 'production_quantity' => 10, 'lines' => [['product_id' => $wood->id, 'quantity' => 20]]]);
        $mfg->transitionBom($tenant, $owner, $bom, 'submit');
        $mfg->transitionBom($tenant, $owner, $bom, 'approve');
        $mfg->transitionBom($tenant, $owner, $bom, 'activate');
        $order = $mfg->createOrder($tenant, $owner, ['product_id' => $table->id, 'bom_id' => $bom->id, 'planned_quantity' => 10, 'branch_id' => $branch->id, 'warehouse_id' => $warehouse->id, 'planned_start' => now()->toDateString()]);
        $order = $mfg->transitionOrder($tenant, $owner, $order, 'approve');
        $order = $mfg->transitionOrder($tenant, $owner, $order, 'release');
        $order = $mfg->transitionOrder($tenant, $owner, $order, 'start');
        $mfg->issueMaterial($tenant, $owner, $order->fresh(), [['product_id' => $wood->id, 'quantity' => 20]], ['idempotency_key' => 'conc-setup-'.uniqid()]);
        $completion = $mfg->completeProduction($tenant, $owner, $order->fresh(), ['quantity_good' => 8, 'quantity_rejected' => 2, 'batch_number' => 'CONC-RW'], 'conc-setup-'.uniqid());
        $quality = app(QualityService::class);
        $rework = $quality->createReworkOrder($tenant, $owner, $order->fresh(), ['production_completion_id' => $completion->id, 'quantity' => 2, 'reason' => 'Fix']);
        $quality->transitionRework($tenant, $owner, $rework, 'start');

        $key = 'conc-rework-'.uniqid();
        $results = $this->race('rework', ['scenario' => 'rework', 'tenant_id' => $tenant->id, 'user_id' => $owner->id, 'rework_id' => $rework->id, 'key' => $key]);
        $this->assertSame(1, \App\Models\ProductionCompletion::where('tenant_id', $tenant->id)->where('idempotency_key', $key)->where('is_recovery', true)->count(), json_encode($results));
        $this->assertSame(2.0, (float) ReworkOrder::find($rework->id)->quantity);
        foreach ($results as $r) {
            $this->assertTrue($r['ok'], json_encode($r));
        }
    }
}
