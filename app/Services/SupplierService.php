<?php

namespace App\Services;

use App\Models\Purchase;
use App\Models\PurchasePayment;
use App\Models\PurchaseReturn;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Supplier master data and the supplier ledger. Balances are always
 * computed from purchases, returns and payments — never stored as
 * editable totals, so the ledger can never drift from its entries.
 */
final class SupplierService
{
    public function __construct(
        private AccountingService $accounting,
        private JournalService $journals,
    ) {}
    public function resolveSupplier(Tenant $tenant, int $supplierId): Supplier
    {
        return Supplier::where('tenant_id', $tenant->id)->findOrFail($supplierId);
    }

    /** @throws ValidationException */
    public function createSupplier(Tenant $tenant, User $actor, array $data): Supplier
    {
        $this->assertCodeAvailable($tenant, $data['code'] ?? null);

        return DB::transaction(function () use ($tenant, $actor, $data) {
            $supplier = Supplier::create($this->attributes($tenant, $data));

            if (empty($supplier->code)) {
                $supplier->code = 'SUP-'.str_pad((string) $supplier->id, 5, '0', STR_PAD_LEFT);
                $supplier->save();
            }

            // Opening balance enters the GL once (Dr Retained Earnings /
            // Cr AP) when accounting is enabled, in this transaction.
            $this->accounting->postPartyOpeningBalance($tenant, $actor, $supplier->fresh(), (float) $supplier->opening_balance, $this->journals);

            AuditService::log('supplier.created', $tenant->id, $actor, Supplier::class, $supplier->id, null, [
                'name' => $supplier->name, 'code' => $supplier->code,
            ]);

            return $supplier;
        });
    }

    /** @throws ValidationException */
    public function updateSupplier(Supplier $supplier, User $actor, array $data): Supplier
    {
        $this->assertCodeAvailable($supplier->tenant, $data['code'] ?? null, $supplier->id);

        return DB::transaction(function () use ($supplier, $actor, $data) {
            $before = $supplier->only(['name', 'code', 'phone', 'email', 'status', 'credit_limit']);
            $oldOpening = (float) $supplier->opening_balance;
            $supplier->update($this->attributes($supplier->tenant, $data, $supplier));
            $fresh = $supplier->fresh();
            if (array_key_exists('opening_balance', $data)) {
                $this->accounting->postOpeningBalanceDelta($supplier->tenant, $actor, $fresh, $oldOpening, (float) $fresh->opening_balance, $this->journals);
            }

            AuditService::log('supplier.updated', $supplier->tenant_id, $actor, Supplier::class, $supplier->id, $before, [
                'name' => $supplier->name, 'code' => $supplier->code, 'status' => $supplier->status,
            ]);

            return $supplier;
        });
    }

    /** @throws ValidationException when the supplier has purchase history. */
    public function deleteSupplier(Supplier $supplier, User $actor): void
    {
        if (Purchase::where('tenant_id', $supplier->tenant_id)->where('supplier_id', $supplier->id)->exists()) {
            throw ValidationException::withMessages(['supplier' => 'This supplier has purchase history and cannot be deleted. Set the status to inactive instead.']);
        }

        DB::transaction(function () use ($supplier, $actor) {
            $before = $supplier->only(['name', 'code']);
            $supplier->delete();
            AuditService::log('supplier.deleted', $supplier->tenant_id, $actor, Supplier::class, $supplier->id, $before, null);
        });
    }

    /** Supplier ledger: opening balance, purchases, returns, payments, running balance. */
    public function ledger(Tenant $tenant, Supplier $supplier): array
    {
        $entries = [];
        $balance = (float) $supplier->opening_balance;

        $entries[] = [
            'date' => $supplier->created_at?->toDateString(), 'type' => 'opening_balance',
            'reference' => $supplier->code, 'description' => 'Opening balance',
            'debit' => $balance, 'credit' => 0.0, 'balance' => $balance,
        ];

        $events = [];
        foreach (Purchase::where('tenant_id', $tenant->id)->where('supplier_id', $supplier->id)->orderBy('order_date')->orderBy('id')->get() as $purchase) {
            $events[] = ['date' => $purchase->order_date->toDateString(), 'sort' => $purchase->id, 'type' => 'purchase',
                'reference' => $purchase->reference, 'description' => 'Purchase order '.$purchase->reference,
                'debit' => (float) $purchase->grand_total, 'credit' => 0.0];
        }
        foreach (PurchaseReturn::where('tenant_id', $tenant->id)->whereHas('purchase', fn ($q) => $q->where('supplier_id', $supplier->id))->orderBy('created_at')->orderBy('id')->get() as $return) {
            $events[] = ['date' => $return->created_at->toDateString(), 'sort' => $return->id, 'type' => 'return',
                'reference' => $return->return_no, 'description' => 'Return to supplier ('.($return->reason ?: 'no reason').')',
                'debit' => 0.0, 'credit' => (float) $return->total_value];
        }
        foreach (PurchasePayment::where('tenant_id', $tenant->id)->where('supplier_id', $supplier->id)->orderBy('paid_at')->orderBy('id')->get() as $payment) {
            $events[] = ['date' => $payment->paid_at->toDateString(), 'sort' => $payment->id, 'type' => 'payment',
                'reference' => $payment->reference ?: ('PAY-'.$payment->id), 'description' => 'Payment ('.$payment->payment_method.')',
                'debit' => 0.0, 'credit' => (float) $payment->amount];
        }

        usort($events, fn ($a, $b) => [$a['date'], $a['sort']] <=> [$b['date'], $b['sort']]);

        foreach ($events as $event) {
            $balance += $event['debit'] - $event['credit'];
            $entries[] = $event + ['balance' => $balance];
        }

        return ['entries' => $entries, 'balance' => $balance];
    }

    public function balanceDue(Tenant $tenant, Supplier $supplier): float
    {
        return (float) $this->ledger($tenant, $supplier)['balance'];
    }

    /** @throws ValidationException */
    private function assertCodeAvailable(Tenant $tenant, ?string $code, ?int $excludeId = null): void
    {
        if ($code === null || trim($code) === '') {
            return;
        }
        $hit = Supplier::where('tenant_id', $tenant->id)
            ->whereRaw('LOWER(code) = ?', [mb_strtolower(trim($code))])
            ->when($excludeId, fn ($q) => $q->where('id', '!=', $excludeId))
            ->exists();
        if ($hit) {
            throw ValidationException::withMessages(['code' => 'This supplier code is already used in your business.']);
        }
    }

    private function attributes(Tenant $tenant, array $data, ?Supplier $existing = null): array
    {
        return [
            'tenant_id' => $tenant->id,
            'code' => isset($data['code']) && trim((string) $data['code']) !== '' ? trim((string) $data['code']) : ($existing?->code ?? null),
            'name' => trim((string) $data['name']),
            'contact_person' => $data['contact_person'] ?? $existing?->contact_person,
            'email' => $data['email'] ?? $existing?->email,
            'phone' => $data['phone'] ?? $existing?->phone,
            'address' => $data['address'] ?? $existing?->address,
            'city' => $data['city'] ?? $existing?->city,
            'tax_id' => $data['tax_id'] ?? $existing?->tax_id,
            'credit_limit' => (float) ($data['credit_limit'] ?? $existing?->credit_limit ?? 0),
            'payment_terms_days' => (int) ($data['payment_terms_days'] ?? $existing?->payment_terms_days ?? 0),
            'opening_balance' => (float) ($data['opening_balance'] ?? $existing?->opening_balance ?? 0),
            'notes' => $data['notes'] ?? $existing?->notes,
            'status' => $data['status'] ?? $existing?->status ?? 'active',
        ];
    }
}
