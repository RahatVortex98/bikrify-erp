<?php

namespace App\Livewire\Tenant;

use App\Models\Supplier;
use App\Models\Tenant;
use App\Services\SupplierService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;

class SupplierManager extends Component
{
    use WithPagination;

    public string $search = '';
    public string $statusFilter = '';
    public bool $showForm = false;
    public ?int $editingId = null;
    public ?int $ledgerId = null;
    public ?string $message = null;

    public ?string $code = null;
    public string $name = '';
    public ?string $contact_person = null;
    public ?string $email = null;
    public ?string $phone = null;
    public ?string $address = null;
    public ?string $city = null;
    public ?string $tax_id = null;
    public string $credit_limit = '0';
    public string $payment_terms_days = '0';
    public string $opening_balance = '0';
    public ?string $notes = null;
    public string $status = 'active';

    public function resetForm(): void
    {
        $this->reset(['editingId', 'code', 'name', 'contact_person', 'email', 'phone', 'address', 'city', 'tax_id', 'credit_limit', 'payment_terms_days', 'opening_balance', 'notes', 'status']);
        $this->name = '';
        $this->status = 'active';
        $this->showForm = false;
    }

    public function edit(int $id, SupplierService $service): void
    {
        $supplier = $service->resolveSupplier($this->tenant(), $id);
        $this->editingId = $supplier->id;
        $this->code = $supplier->code;
        $this->name = $supplier->name;
        $this->contact_person = $supplier->contact_person;
        $this->email = $supplier->email;
        $this->phone = $supplier->phone;
        $this->address = $supplier->address;
        $this->city = $supplier->city;
        $this->tax_id = $supplier->tax_id;
        $this->credit_limit = (string) $supplier->credit_limit;
        $this->payment_terms_days = (string) $supplier->payment_terms_days;
        $this->opening_balance = (string) $supplier->opening_balance;
        $this->notes = $supplier->notes;
        $this->status = $supplier->status;
        $this->showForm = true;
    }

    public function save(SupplierService $service): void
    {
        $tenant = $this->tenant();
        $this->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'credit_limit' => ['required', 'numeric', 'min:0'],
            'payment_terms_days' => ['required', 'integer', 'min:0'],
            'opening_balance' => ['required', 'numeric'],
        ]);

        $data = [
            'code' => $this->code, 'name' => $this->name, 'contact_person' => $this->contact_person,
            'email' => $this->email, 'phone' => $this->phone, 'address' => $this->address,
            'city' => $this->city, 'tax_id' => $this->tax_id, 'credit_limit' => $this->credit_limit,
            'payment_terms_days' => $this->payment_terms_days, 'opening_balance' => $this->opening_balance,
            'notes' => $this->notes, 'status' => $this->status,
        ];

        try {
            if ($this->editingId) {
                $supplier = $service->resolveSupplier($tenant, $this->editingId);
                $service->updateSupplier($supplier, auth()->user(), $data);
                $this->message = 'Supplier updated.';
            } else {
                $service->createSupplier($tenant, auth()->user(), $data);
                $this->message = 'Supplier created.';
            }
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                foreach ((array) $messages as $msg) {
                    $this->addError($field, $msg);
                }
            }

            return;
        }

        $this->resetForm();
    }

    public function delete(int $id, SupplierService $service): void
    {
        try {
            $supplier = $service->resolveSupplier($this->tenant(), $id);
            $service->deleteSupplier($supplier, auth()->user());
            $this->message = 'Supplier deleted.';
            if ($this->ledgerId === $id) {
                $this->ledgerId = null;
            }
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                foreach ((array) $messages as $msg) {
                    $this->addError($field, $msg);
                }
            }
        }
    }

    public function showLedger(int $id): void
    {
        $this->ledgerId = $this->ledgerId === $id ? null : $id;
    }

    public function render(SupplierService $service)
    {
        $tenant = $this->tenant();
        $suppliers = Supplier::where('tenant_id', $tenant->id)
            ->when($this->search !== '', fn ($q) => $q->where(function ($q2): void {
                $q2->where('name', 'like', '%'.$this->search.'%')
                    ->orWhere('code', 'like', '%'.$this->search.'%')
                    ->orWhere('phone', 'like', '%'.$this->search.'%');
            }))
            ->when($this->statusFilter !== '', fn ($q) => $q->where('status', $this->statusFilter))
            ->orderBy('name')
            ->paginate(15);

        $ledger = null;
        $ledgerSupplier = null;
        if ($this->ledgerId) {
            $ledgerSupplier = $service->resolveSupplier($tenant, $this->ledgerId);
            $ledger = $service->ledger($tenant, $ledgerSupplier);
        }

        return view('livewire.tenant.supplier-manager', [
            'suppliers' => $suppliers,
            'ledger' => $ledger,
            'ledgerSupplier' => $ledgerSupplier,
        ]);
    }

    private function tenant(): Tenant
    {
        $tenant = TenantContext::get() ?? auth()->user()?->tenant;
        abort_unless($tenant && ! auth()->user()->isPlatformAdmin(), 403, 'No workspace resolved.');

        return $tenant;
    }
}
