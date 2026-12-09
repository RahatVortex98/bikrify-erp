<?php
/**
 * Genuine-concurrency worker for Phase 10 verification.
 *
 * Usage: php tests/Concurrency/worker.php <payload.json> <barrier-dir> <result.json>
 *
 * The worker bootstraps Laravel, waits for the barrier "go" file so all
 * sibling workers start at the same moment, executes ONE contended
 * operation against the shared MySQL database, and writes a JSON result.
 * It is never run against SQLite: row locking and isolation are the
 * properties under test.
 */
declare(strict_types=1);

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\Prescription;
use App\Models\ProductionOrder;
use App\Models\Purchase;
use App\Models\PayrollRun;
use App\Models\ReworkOrder;
use App\Models\Sale;
use App\Models\StockTransfer;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\InventoryService;
use App\Services\JournalService;
use App\Services\ManufacturingService;
use App\Services\PayrollService;
use App\Services\PharmacyDispensingService;
use App\Services\PurchaseService;
use App\Services\QualityService;
use App\Services\SaleService;
use App\Support\Tenancy\TenantContext;

[$script, $payloadFile, $barrierDir, $resultFile] = $argv;
$payload = json_decode((string) file_get_contents($payloadFile), true);

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

// Fresh connection in this process: never inherit the parent's PDO handle.
DB::purge('mysql');

$tenant = Tenant::findOrFail((int) $payload['tenant_id']);
$actor = User::findOrFail((int) $payload['user_id']);
TenantContext::set($tenant);
$app['auth']->guard('web')->setUser($actor);

// Barrier: signal readiness, then wait for the go file.
file_put_contents($barrierDir.'/ready-'.getmypid(), 'ready');
$deadline = microtime(true) + 20;
while (! file_exists($barrierDir.'/go') && microtime(true) < $deadline) {
    usleep(20000);
}

$result = ['ok' => false, 'error' => null, 'ids' => []];
try {
    match ($payload['scenario']) {
        'sale' => $result = runSale($tenant, $actor, $payload),
        'dispense' => $result = runDispense($tenant, $actor, $payload),
        'journal' => $result = runJournal($tenant, $actor, $payload),
        'completion' => $result = runCompletion($tenant, $actor, $payload),
        'issue' => $result = runIssue($tenant, $actor, $payload),
        'payroll_approve' => $result = runPayrollApprove($actor, $payload),
        'payroll_pay' => $result = runPayrollPay($actor, $payload),
        'supplier_payment' => $result = runSupplierPayment($actor, $payload),
        'customer_payment' => $result = runCustomerPayment($actor, $payload),
        'receive' => $result = runReceive($actor, $payload),
        'transfer_complete' => $result = runTransferComplete($actor, $payload),
        'rework' => $result = runRework($tenant, $actor, $payload),
        default => throw new RuntimeException('Unknown scenario: '.$payload['scenario']),
    };
} catch (Throwable $e) {
    $result = ['ok' => false, 'error' => get_class($e).': '.$e->getMessage(), 'ids' => []];
}
file_put_contents($resultFile, json_encode($result));

function runSale(Tenant $tenant, User $actor, array $p): array
{
    $sale = app(SaleService::class)->checkout($tenant, $actor, [
        'branch_id' => $p['branch_id'], 'warehouse_id' => $p['warehouse_id'],
        'lines' => [['product_id' => $p['product_id'], 'quantity' => $p['quantity']]],
        'payments' => [['payment_method' => 'cash', 'amount' => 100000]],
    ]);
    return ['ok' => true, 'error' => null, 'ids' => ['sale' => $sale->id, 'status' => $sale->status]];
}

function runDispense(Tenant $tenant, User $actor, array $p): array
{
    $rx = Prescription::findOrFail((int) $p['prescription_id']);
    $sale = app(PharmacyDispensingService::class)->dispense($tenant, $actor, $rx, [
        'branch_id' => $p['branch_id'], 'warehouse_id' => $p['warehouse_id'],
        'lines' => [['prescription_item_id' => $p['prescription_item_id'], 'quantity' => $p['quantity']]],
        'payments' => [['payment_method' => 'cash', 'amount' => 100000]],
        'idempotency_key' => $p['key'],
    ]);
    return ['ok' => true, 'error' => null, 'ids' => ['sale' => $sale->id]];
}

function runJournal(Tenant $tenant, User $actor, array $p): array
{
    $cash = Account::where('tenant_id', $tenant->id)->where('code', '1010')->firstOrFail();
    $capital = Account::where('tenant_id', $tenant->id)->where('code', '3010')->firstOrFail();
    $entry = app(JournalService::class)->postOnce($tenant, $actor, [
        'branch_id' => $p['branch_id'], 'entry_date' => now()->toDateString(),
        'type' => JournalEntry::MANUAL, 'description' => 'Concurrency probe',
        'lines' => [
            ['account_id' => $cash->id, 'debit' => 100, 'credit' => 0],
            ['account_id' => $capital->id, 'debit' => 0, 'credit' => 100],
        ],
    ], $p['key']);
    return ['ok' => true, 'error' => null, 'ids' => ['entry' => $entry?->id]];
}

function runCompletion(Tenant $tenant, User $actor, array $p): array
{
    $order = ProductionOrder::findOrFail((int) $p['order_id']);
    $c = app(ManufacturingService::class)->completeProduction($tenant, $actor, $order, [
        'quantity_good' => $p['good'], 'batch_number' => $p['batch'],
    ], $p['key']);
    return ['ok' => true, 'error' => null, 'ids' => ['completion' => $c->id]];
}

function runIssue(Tenant $tenant, User $actor, array $p): array
{
    $order = ProductionOrder::findOrFail((int) $p['order_id']);
    $issues = app(ManufacturingService::class)->issueMaterial($tenant, $actor, $order, [
        ['product_id' => $p['product_id'], 'quantity' => $p['quantity']],
    ], ['idempotency_key' => $p['key']]);
    return ['ok' => true, 'error' => null, 'ids' => ['issues' => count($issues)]];
}

function runPayrollApprove(User $actor, array $p): array
{
    $run = PayrollRun::findOrFail((int) $p['run_id']);
    $run = app(PayrollService::class)->approveRun($run, $actor);
    return ['ok' => true, 'error' => null, 'ids' => ['run' => $run->id, 'status' => $run->status]];
}

function runPayrollPay(User $actor, array $p): array
{
    $run = PayrollRun::findOrFail((int) $p['run_id']);
    $run = app(PayrollService::class)->payRun($run, $actor, [
        'cash_bank_account_id' => (int) $p['cash_bank_account_id'], 'payment_method' => 'bank',
    ]);
    return ['ok' => true, 'error' => null, 'ids' => ['run' => $run->id, 'status' => $run->status]];
}

function runCustomerPayment(User $actor, array $p): array
{
    $sale = Sale::findOrFail((int) $p['sale_id']);
    $payment = app(SaleService::class)->recordPayment($sale, $actor, [
        'amount' => $p['amount'], 'payment_method' => 'cash', 'idempotency_key' => $p['key'],
    ]);
    return ['ok' => true, 'error' => null, 'ids' => ['payment' => $payment->id]];
}

function runReceive(User $actor, array $p): array
{
    $purchase = Purchase::findOrFail((int) $p['purchase_id']);
    $receipt = app(PurchaseService::class)->receivePurchase($purchase, $actor, [
        'lines' => [['purchase_item_id' => (int) $p['purchase_item_id'], 'quantity' => $p['quantity']]],
        'idempotency_key' => $p['key'],
    ]);
    return ['ok' => true, 'error' => null, 'ids' => ['receipt' => $receipt->id]];
}

function runTransferComplete(User $actor, array $p): array
{
    $transfer = StockTransfer::findOrFail((int) $p['transfer_id']);
    $transfer = app(InventoryService::class)->completeTransfer($transfer, $actor);
    return ['ok' => true, 'error' => null, 'ids' => ['transfer' => $transfer->id, 'status' => $transfer->status]];
}

function runSupplierPayment(User $actor, array $p): array
{
    $purchase = Purchase::findOrFail((int) $p['purchase_id']);
    $payment = app(PurchaseService::class)->recordPayment($purchase, $actor, [
        'amount' => $p['amount'], 'payment_method' => 'cash',
        'cash_bank_account_id' => $p['cash_bank_account_id'],
        'payment_date' => now()->toDateString(),
        'idempotency_key' => $p['key'],
    ]);
    return ['ok' => true, 'error' => null, 'ids' => ['payment' => $payment->id]];
}

function runRework(Tenant $tenant, User $actor, array $p): array
{
    $rework = ReworkOrder::findOrFail((int) $p['rework_id']);
    $c = app(QualityService::class)->completeRework($tenant, $actor, $rework, $p['key']);
    return ['ok' => true, 'error' => null, 'ids' => ['completion' => $c->id]];
}
