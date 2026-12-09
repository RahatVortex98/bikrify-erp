<?php

namespace App\Livewire\Tenant;

use App\Models\Customer;
use App\Models\Product;
use App\Models\Tenant;
use App\Services\CustomerService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;

class CustomerManager extends Component
{
    use WithPagination;

    public string $search = '';
    public string $statusFilter = '';
    public bool $showForm = false;
    public ?int $editingId = null;
    public ?int $detailId = null;
    public ?string $message = null;

    public ?string $code = null;
    public string $name = '';
    public ?string $email = null;
    public ?string $phone = null;
    public ?string $address = null;
    public ?string $city = null;
    public string $credit_limit = '0';
    public string $opening_balance = '0';
    public ?string $notes = null;
    public string $status = 'active';

    // Special prices
    public string $priceSearch = '';
    public array $priceResults = [];
    public ?int $priceProductId = null;
    public string $priceProductName = '';
    public int $priceVariantId = 0;
    public array $priceVariants = [];
    public string $priceValue = '';

    private function tenant(): Tenant
    {
        return TenantContext::get() ?? auth()->user()?->tenant;
    }

    public function resetForm(): void
    {
        $this->reset(['editingId', 'code', 'name', 'email', 'phone', 'address', 'city', 'credit_limit', 'opening_balance', 'notes', 'status']);
        $this->name = '';
        $this->status = 'active';
        $this->showForm = false;
    }

    public function edit(int $id, CustomerService $service): void
    {
        $customer = Customer::where('tenant_id', $this->tenant()->id)->findOrFail($id);
        $this->editingId = $customer->id;
        $this->code = $customer->code;
        $this->name = $customer->name;
        $this->email = $customer->email;
        $this->phone = $customer->phone;
        $this->address = $customer->address;
        $this->city = $customer->city;
        $this->credit_limit = (string) $customer->credit_limit;
        $this->opening_balance = (string) $customer->opening_balance;
        $this->notes = $customer->notes;
        $this->status = $customer->status;
        $this->showForm = true;
    }

    public function save(CustomerService $service): void
    {
        try {
            $data = [
                'code' => $this->code, 'name' => $this->name, 'email' => $this->email,
                'phone' => $this->phone, 'address' => $this->address, 'city' => $this->city,
                'credit_limit' => (float) $this->credit_limit, 'opening_balance' => (float) $this->opening_balance,
                'notes' => $this->notes, 'status' => $this->status,
            ];
            if ($this->editingId) {
                $customer = Customer::where('tenant_id', $this->tenant()->id)->findOrFail($this->editingId);
                $service->updateCustomer($customer, auth()->user(), $data);
                $this->message = 'Customer updated.';
            } else {
                $service->createCustomer($this->tenant(), auth()->user(), $data);
                $this->message = 'Customer created.';
            }
            $this->resetForm();
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                foreach ((array) $messages as $msg) {
                    $this->addError($field, $msg);
                }
            }
        }
    }

    public function delete(int $id, CustomerService $service): void
    {
        try {
            $customer = Customer::where('tenant_id', $this->tenant()->id)->findOrFail($id);
            $service->deleteCustomer($customer, auth()->user());
            $this->message = 'Customer deleted.';
            if ($this->detailId === $id) {
                $this->detailId = null;
            }
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                foreach ((array) $messages as $msg) {
                    $this->addError($field, $msg);
                }
            }
        }
    }

    public function updatedPriceSearch(): void
    {
        $term = trim($this->priceSearch);
        $this->priceResults = $term === '' ? [] : Product::where('tenant_id', $this->tenant()->id)->where('status', 'active')
            ->where(function ($q) use ($term): void {
                $q->where('name', 'like', "%{$term}%")->orWhere('sku', 'like', "%{$term}%");
            })->orderBy('name')->limit(8)->get()
            ->map(fn (Product $p) => ['id' => $p->id, 'name' => $p->name, 'sku' => $p->sku])->all();
    }

    public function selectPriceProduct(int $id): void
    {
        $product = Product::where('tenant_id', $this->tenant()->id)->with('variants')->findOrFail($id);
        $this->priceProductId = $product->id;
        $this->priceProductName = $product->name;
        $this->priceVariants = $product->variants->map(fn ($v) => ['id' => $v->id, 'name' => $v->name])->all();
        $this->priceSearch = '';
        $this->priceResults = [];
    }

    public function saveSpecialPrice(CustomerService $service): void
    {
        try {
            $customer = Customer::where('tenant_id', $this->tenant()->id)->findOrFail($this->detailId);
            $service->setSpecialPrice($this->tenant(), auth()->user(), $customer, [
                'product_id' => $this->priceProductId, 'variant_id' => $this->priceVariantId, 'price' => (float) $this->priceValue,
            ]);
            $this->message = 'Special price saved.';
            $this->reset(['priceProductId', 'priceProductName', 'priceVariants', 'priceValue']);
            $this->priceVariantId = 0;
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                foreach ((array) $messages as $msg) {
                    $this->addError($field, $msg);
                }
            }
        }
    }

    public function removeSpecialPrice(int $id, CustomerService $service): void
    {
        $row = \App\Models\CustomerProductPrice::where('tenant_id', $this->tenant()->id)->findOrFail($id);
        $service->removeSpecialPrice($row, auth()->user());
        $this->message = 'Special price removed.';
    }

    public function render(CustomerService $service)
    {
        $customers = $service->customersQuery($this->tenant(), ['search' => $this->search, 'status' => $this->statusFilter])->paginate(15);
        $detail = null;
        $ledger = [];
        $dues = 0.0;
        $storeCredit = 0.0;
        $returns = collect();
        if ($this->detailId) {
            $detail = Customer::where('tenant_id', $this->tenant()->id)->with('specialPrices.product')->find($this->detailId);
            if ($detail) {
                $ledger = $service->ledger($this->tenant(), $detail);
                $dues = $service->duesBalance($this->tenant(), $detail);
                $storeCredit = $service->storeCreditBalance($this->tenant(), $detail);
                $returns = $service->returnHistory($this->tenant(), $detail);
            }
        }

        return view('livewire.tenant.customer-manager', [
            'customers' => $customers, 'detail' => $detail, 'ledger' => $ledger,
            'dues' => $dues, 'storeCredit' => $storeCredit, 'returns' => $returns,
        ]);
    }
}
