<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerProductPrice;
use App\Models\Product;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SaleReturn;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Customer master data, computed dues ledger and special prices.
 * Balances are computed from sales, returns and payments — never stored
 * as editable totals, so the ledger can never drift from history.
 */
final class CustomerService
{
    public function __construct(
        private SaleService $sales,
        private AccountingService $accounting,
        private JournalService $journals,
    ) {}

    public function customersQuery(Tenant $tenant, array $filters = []): Builder
    {
        $query = Customer::where('tenant_id', $tenant->id);
        if (! empty($filters['search'])) {
            $search = trim((string) $filters['search']);
            $query->where(function (Builder $q) use ($search): void {
                $q->where('name', 'like', "%{$search}%")->orWhere('phone', 'like', "%{$search}%")
                    ->orWhere('code', 'like', "%{$search}%");
            });
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->orderBy('name');
    }

    public function createCustomer(Tenant $tenant, User $actor, array $data): Customer
    {
        $code = isset($data['code']) && trim((string) $data['code']) !== '' ? strtoupper(trim((string) $data['code'])) : null;
        if ($code !== null && Customer::where('tenant_id', $tenant->id)->whereRaw('upper(code) = ?', [$code])->exists()) {
            throw ValidationException::withMessages(['code' => 'This customer code is already used in your business.']);
        }

        return DB::transaction(function () use ($tenant, $actor, $data, $code) {
            $customer = Customer::create([
                'tenant_id' => $tenant->id, 'code' => $code, 'name' => trim((string) $data['name']),
                'email' => $data['email'] ?? null, 'phone' => $data['phone'] ?? null,
                'address' => $data['address'] ?? null, 'city' => $data['city'] ?? null,
                'credit_limit' => $data['credit_limit'] ?? 0, 'opening_balance' => $data['opening_balance'] ?? 0,
                'notes' => $data['notes'] ?? null, 'status' => $data['status'] ?? 'active',
            ]);
            if ($code === null) {
                $customer->update(['code' => 'CUS-'.str_pad((string) $customer->id, 5, '0', STR_PAD_LEFT)]);
            }
            // Opening balance enters the GL once (Dr AR / Cr Retained
            // Earnings) when accounting is enabled, in this transaction.
            $this->accounting->postPartyOpeningBalance($tenant, $actor, $customer->fresh(), (float) $customer->opening_balance, $this->journals);
            AuditService::log('customer.created', $tenant->id, $actor, Customer::class, $customer->id, null, $customer->only(['code', 'name']));

            return $customer->fresh();
        });
    }

    public function updateCustomer(Customer $customer, User $actor, array $data): Customer
    {
        $before = $customer->only(['code', 'name', 'credit_limit', 'status']);
        $oldOpening = (float) $customer->opening_balance;
        if (isset($data['code'])) {
            $code = trim((string) $data['code']) !== '' ? strtoupper(trim((string) $data['code'])) : null;
            if ($code !== null && Customer::where('tenant_id', $customer->tenant_id)->where('id', '!=', $customer->id)
                    ->whereRaw('upper(code) = ?', [$code])->exists()) {
                throw ValidationException::withMessages(['code' => 'This customer code is already used in your business.']);
            }
            $data['code'] = $code;
        }

        return DB::transaction(function () use ($customer, $actor, $data, $before, $oldOpening) {
            $customer->update($data);
            $fresh = $customer->fresh();
            if (array_key_exists('opening_balance', $data)) {
                $this->accounting->postOpeningBalanceDelta($customer->tenant, $actor, $fresh, $oldOpening, (float) $fresh->opening_balance, $this->journals);
            }
            AuditService::log('customer.updated', $customer->tenant_id, $actor, Customer::class, $customer->id, $before, $fresh->only(['code', 'name', 'credit_limit', 'status']));

            return $fresh;
        });
    }

    public function deleteCustomer(Customer $customer, User $actor): void
    {
        if ($customer->sales()->exists()) {
            throw ValidationException::withMessages(['customer' => 'This customer has sales history and cannot be deleted. Set the status to inactive instead.']);
        }
        $customer->specialPrices()->delete();
        AuditService::log('customer.deleted', $customer->tenant_id, $actor, Customer::class, $customer->id, $customer->only(['code', 'name']), null);
        $customer->delete();
    }

    /** Amount the customer still owes: opening balance + unpaid invoice dues. */
    public function duesBalance(Tenant $tenant, Customer $customer): float
    {
        $invoiceDues = Sale::where('tenant_id', $tenant->id)->where('customer_id', $customer->id)
            ->whereIn('status', [Sale::COMPLETED, Sale::RETURNED])->get()->sum(fn (Sale $s) => $s->dueAmount());

        return round((float) $customer->opening_balance + $invoiceDues, 2);
    }

    public function storeCreditBalance(Tenant $tenant, Customer $customer): float
    {
        return $this->sales->storeCreditBalance($tenant, $customer);
    }

    /**
     * Chronological ledger: opening balance, invoices, returns, payments
     * and refunds, with a running balance. Cancelled sales are excluded
     * from dues but shown as voided entries for transparency.
     */
    public function ledger(Tenant $tenant, Customer $customer): array
    {
        $entries = [];
        $entries[] = [
            'date' => $customer->created_at->toDateString(), 'type' => 'opening',
            'reference' => 'Opening balance', 'debit' => (float) $customer->opening_balance,
            'credit' => 0.0, 'sale_id' => null,
        ];
        $sales = Sale::where('tenant_id', $tenant->id)->where('customer_id', $customer->id)
            ->with(['returns', 'payments'])->orderBy('sold_at')->orderBy('id')->get();
        foreach ($sales as $sale) {
            if ($sale->status === Sale::CANCELLED) {
                $entries[] = ['date' => $sale->cancelled_at?->toDateString() ?? $sale->created_at->toDateString(),
                    'type' => 'voided', 'reference' => $sale->invoice_no.' (cancelled)', 'debit' => 0.0, 'credit' => 0.0, 'sale_id' => $sale->id];
                continue;
            }
            $entries[] = ['date' => $sale->sold_at?->toDateString() ?? $sale->created_at->toDateString(),
                'type' => 'sale', 'reference' => $sale->invoice_no, 'debit' => (float) $sale->grand_total, 'credit' => 0.0, 'sale_id' => $sale->id];
            foreach ($sale->returns as $return) {
                $entries[] = ['date' => $return->created_at->toDateString(), 'type' => 'return',
                    'reference' => $return->return_no, 'debit' => 0.0, 'credit' => (float) $return->total_value, 'sale_id' => $sale->id];
            }
            foreach ($sale->payments as $payment) {
                if ($payment->kind === SalePayment::PAYMENT) {
                    $entries[] = ['date' => $payment->paid_at->toDateString(), 'type' => 'payment',
                        'reference' => $sale->invoice_no.' — '.$payment->payment_method, 'debit' => 0.0, 'credit' => (float) $payment->amount, 'sale_id' => $sale->id];
                } else {
                    $entries[] = ['date' => $payment->paid_at->toDateString(), 'type' => 'refund',
                        'reference' => $sale->invoice_no.' — refund', 'debit' => (float) $payment->amount, 'credit' => 0.0, 'sale_id' => $sale->id];
                }
            }
        }
        $balance = 0.0;
        foreach ($entries as &$entry) {
            $balance += $entry['debit'] - $entry['credit'];
            $entry['balance'] = round($balance, 2);
        }

        return $entries;
    }

    public function setSpecialPrice(Tenant $tenant, User $actor, Customer $customer, array $data): CustomerProductPrice
    {
        $product = Product::where('tenant_id', $tenant->id)->findOrFail((int) $data['product_id']);
        $variantId = (int) ($data['variant_id'] ?? 0);
        if ($variantId > 0 && ! $product->variants()->where('id', $variantId)->exists()) {
            throw ValidationException::withMessages(['variant' => 'Variant does not belong to this product.']);
        }
        $price = (float) ($data['price'] ?? 0);
        if ($price < 0) {
            throw ValidationException::withMessages(['price' => 'Price cannot be negative.']);
        }
        $row = CustomerProductPrice::updateOrCreate(
            ['tenant_id' => $tenant->id, 'customer_id' => $customer->id, 'product_id' => $product->id, 'variant_id' => $variantId],
            ['price' => $price],
        );
        AuditService::log('customer.price_set', $tenant->id, $actor, Customer::class, $customer->id, null, [
            'product_id' => $product->id, 'variant_id' => $variantId, 'price' => $price,
        ]);

        return $row;
    }

    public function removeSpecialPrice(CustomerProductPrice $row, User $actor): void
    {
        AuditService::log('customer.price_removed', $row->tenant_id, $actor, Customer::class, $row->customer_id, null, ['product_id' => $row->product_id]);
        $row->delete();
    }

    public function returnHistory(Tenant $tenant, Customer $customer)
    {
        return SaleReturn::where('tenant_id', $tenant->id)
            ->whereHas('sale', fn ($q) => $q->where('customer_id', $customer->id))
            ->with(['sale', 'items'])->orderByDesc('created_at')->get();
    }
}
