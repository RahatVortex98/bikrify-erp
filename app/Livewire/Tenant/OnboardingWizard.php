<?php

namespace App\Livewire\Tenant;

use App\Models\Branch;
use App\Models\Customer;
use App\Models\IndustryProfile;
use App\Models\Product;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\Warehouse;
use App\Services\AuditService;
use App\Services\EntitlementService;
use App\Services\InvitationService;
use App\Services\TenantProfileService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

/**
 * Guided onboarding wizard (Livewire 3). Progress is saved to the database
 * at every step (tenant.onboarding_step), so the wizard can be closed and
 * resumed. Every write is tenant-scoped via TenantContext and runs in a
 * transaction. Steps map to entities that exist today; stock opening
 * balances arrive with Phase 3 inventory and are NOT faked here.
 */
final class OnboardingWizard extends Component
{
    public int $step = 1;
    public const TOTAL_STEPS = 9;

    // Step 1 — company
    public string $businessName = '';
    public string $phone = '';
    public string $address = '';
    public string $city = '';
    public string $country = 'Bangladesh';
    public string $taxId = '';

    // Step 2 — industry
    public string $industrySlug = '';
    public array $hybridSlugs = [];

    // Step 3 — branch
    public ?int $mainBranchId = null;
    public string $branchName = '';
    public string $branchAddress = '';
    public string $branchCity = '';
    public string $branchPhone = '';
    public string $newBranchName = '';

    // Step 4 — warehouse
    public ?int $mainWarehouseId = null;
    public string $warehouseName = '';
    public string $newWarehouseName = '';

    // Step 5 — settings
    public string $currency = 'BDT';
    public string $timezone = 'Asia/Dhaka';
    public string $defaultTaxPercent = '0';
    public string $invoicePrefix = 'INV-';

    // Steps 6-8 — single-entry forms
    public string $productName = '';
    public string $productSku = '';
    public string $productSellingPrice = '';
    public string $productPurchasePrice = '';
    public string $productUnit = 'pcs';
    public string $customerName = '';
    public string $customerPhone = '';
    public string $customerEmail = '';
    public string $customerCreditLimit = '0';
    public string $supplierName = '';
    public string $supplierPhone = '';
    public string $supplierEmail = '';

    // Step 9 — team
    public string $inviteEmail = '';
    public string $inviteRole = 'staff';
    public ?string $lastInviteUrl = null;

    public string $message = '';

    public function mount(): void
    {
        $tenant = $this->tenant();
        abort_unless(auth()->user()->canManageTenant(), 403);
        $this->step = (int) min(max($tenant->onboarding_step, 1), self::TOTAL_STEPS);
        if ($tenant->onboarding_completed_at) {
            $this->step = self::TOTAL_STEPS;
        }
        $this->businessName = $tenant->name;
        $this->phone = $tenant->phone ?? '';
        $this->address = $tenant->address ?? '';
        $this->city = $tenant->city ?? '';
        $this->country = $tenant->country;
        $this->taxId = $tenant->tax_id ?? '';
        $this->industrySlug = $tenant->industryProfile?->slug ?? '';
        $this->hybridSlugs = $tenant->hybridIndustrySlugs();
        $mainBranch = $tenant->branches()->where('is_main', true)->first() ?? $tenant->branches()->first();
        if ($mainBranch) {
            $this->mainBranchId = $mainBranch->id;
            $this->branchName = $mainBranch->name;
            $this->branchAddress = $mainBranch->address ?? '';
            $this->branchCity = $mainBranch->city ?? '';
            $this->branchPhone = $mainBranch->phone ?? '';
        }
        $mainWarehouse = $tenant->warehouses()->first();
        if ($mainWarehouse) {
            $this->mainWarehouseId = $mainWarehouse->id;
            $this->warehouseName = $mainWarehouse->name;
        }
        $this->currency = $tenant->currency;
        $this->timezone = $tenant->timezone;
        $this->defaultTaxPercent = $tenant->setting('default_tax_percent') ?? '0';
        $this->invoicePrefix = $tenant->setting('invoice_prefix') ?? 'INV-';
    }

    private function tenant(): Tenant
    {
        // ResolveTenant middleware normally sets this, but Livewire update
        // requests in tests (and any non-web entry) may mount the component
        // without it. Fall back to the authenticated user's tenant — never
        // to request input. Platform admins have no tenant and are blocked.
        $tenant = TenantContext::get() ?? auth()->user()?->tenant;
        abort_unless($tenant && ! auth()->user()->isPlatformAdmin(), 403, 'No workspace resolved.');
        return $tenant;
    }

    public function goToStep(int $step): void
    {
        $tenant = $this->tenant();
        // Can only jump to steps already reached (progress saved in DB).
        $max = max($tenant->onboarding_step, 1);
        $this->step = (int) min(max($step, 1), min($max, self::TOTAL_STEPS));
    }

    public function saveStep(TenantProfileService $profiles, EntitlementService $entitlements): void
    {
        $tenant = $this->tenant();
        match ($this->step) {
            1 => $this->saveCompany($tenant, $profiles),
            2 => $this->saveIndustry($tenant, $profiles),
            3 => $this->saveBranch($tenant, $entitlements),
            4 => $this->saveWarehouse($tenant),
            5 => $this->saveSettings($tenant),
            default => null,
        };
        $this->advance($tenant);
    }

    private function advance(Tenant $tenant): void
    {
        $tenant->update(['onboarding_step' => min($this->step + 1, self::TOTAL_STEPS)]);
        $this->step = min($this->step + 1, self::TOTAL_STEPS);
        $this->message = 'Progress saved.';
    }

    private function saveCompany(Tenant $tenant, TenantProfileService $profiles): void
    {
        $this->validate([
            'businessName' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
            'country' => ['required', 'string', 'max:100'],
            'taxId' => ['nullable', 'string', 'max:100'],
        ]);
        $profiles->updateProfile($tenant, [
            'name' => $this->businessName, 'phone' => $this->phone ?: null,
            'address' => $this->address ?: null, 'city' => $this->city ?: null,
            'country' => $this->country, 'tax_id' => $this->taxId ?: null,
        ], auth()->user());
    }

    private function saveIndustry(Tenant $tenant, TenantProfileService $profiles): void
    {
        $this->validate([
            'industrySlug' => ['required', 'exists:industry_profiles,slug'],
            'hybridSlugs' => ['array'],
            'hybridSlugs.*' => ['exists:industry_profiles,slug'],
        ]);
        $profile = IndustryProfile::where('slug', $this->industrySlug)->where('is_active', true)->firstOrFail();
        $profiles->changeIndustry($tenant, $profile, auth()->user());
        $profiles->setHybridIndustries($tenant, array_diff($this->hybridSlugs, [$this->industrySlug]), auth()->user(), app(EntitlementService::class));
    }

    private function saveBranch(Tenant $tenant, EntitlementService $entitlements): void
    {
        $this->validate([
            'branchName' => ['required', 'string', 'max:255'],
            'branchAddress' => ['nullable', 'string', 'max:500'],
            'branchCity' => ['nullable', 'string', 'max:100'],
            'branchPhone' => ['nullable', 'string', 'max:30'],
            'newBranchName' => ['nullable', 'string', 'max:255'],
        ]);
        DB::transaction(function () use ($tenant, $entitlements): void {
            $branch = $this->mainBranchId
                ? Branch::where('tenant_id', $tenant->id)->findOrFail($this->mainBranchId)
                : $tenant->branches()->firstOrFail();
            $branch->update(['name' => $this->branchName, 'address' => $this->branchAddress ?: null, 'city' => $this->branchCity ?: null, 'phone' => $this->branchPhone ?: null]);
            if ($this->newBranchName !== '') {
                if (! $entitlements->checkLimit($tenant, 'branches', $tenant->branches()->count())) {
                    throw new \InvalidArgumentException('Branch limit for this package reached.');
                }
                Branch::create(['tenant_id' => $tenant->id, 'name' => $this->newBranchName, 'is_active' => true]);
                $this->newBranchName = '';
            }
            AuditService::log('onboarding.branch_saved', $tenant->id, auth()->user(), Branch::class, $branch->id);
        });
    }

    private function saveWarehouse(Tenant $tenant): void
    {
        $this->validate([
            'warehouseName' => ['required', 'string', 'max:255'],
            'newWarehouseName' => ['nullable', 'string', 'max:255'],
        ]);
        DB::transaction(function () use ($tenant): void {
            $warehouse = $this->mainWarehouseId
                ? Warehouse::where('tenant_id', $tenant->id)->findOrFail($this->mainWarehouseId)
                : $tenant->warehouses()->firstOrFail();
            $warehouse->update(['name' => $this->warehouseName]);
            if ($this->newWarehouseName !== '') {
                Warehouse::create(['tenant_id' => $tenant->id, 'branch_id' => $warehouse->branch_id, 'name' => $this->newWarehouseName]);
                $this->newWarehouseName = '';
            }
            AuditService::log('onboarding.warehouse_saved', $tenant->id, auth()->user(), Warehouse::class, $warehouse->id);
        });
    }

    private function saveSettings(Tenant $tenant): void
    {
        $this->validate([
            'currency' => ['required', 'in:BDT,USD,EUR,INR'],
            'timezone' => ['required', 'in:Asia/Dhaka,Asia/Kolkata,UTC'],
            'defaultTaxPercent' => ['required', 'numeric', 'min:0', 'max:100'],
            'invoicePrefix' => ['required', 'string', 'max:20'],
        ]);
        DB::transaction(function () use ($tenant): void {
            $tenant->update(['currency' => $this->currency, 'timezone' => $this->timezone]);
            $tenant->setSetting('default_tax_percent', (string) $this->defaultTaxPercent);
            $tenant->setSetting('invoice_prefix', $this->invoicePrefix);
            AuditService::log('onboarding.settings_saved', $tenant->id, auth()->user(), Tenant::class, $tenant->id);
        });
    }

    public function addProduct(EntitlementService $entitlements): void
    {
        $tenant = $this->tenant();
        $this->validate([
            'productName' => ['required', 'string', 'max:255'],
            'productSku' => ['nullable', 'string', 'max:100'],
            'productSellingPrice' => ['required', 'numeric', 'min:0'],
            'productPurchasePrice' => ['required', 'numeric', 'min:0'],
            'productUnit' => ['required', 'string', 'max:20'],
        ]);
        if (! $entitlements->checkLimit($tenant, 'products', Product::where('tenant_id', $tenant->id)->count())) {
            $this->addError('productName', 'Product limit for this package reached.');
            return;
        }
        DB::transaction(function () use ($tenant): void {
            Product::create([
                'tenant_id' => $tenant->id, 'name' => $this->productName,
                'sku' => $this->productSku ?: null, 'selling_price' => $this->productSellingPrice,
                'purchase_price' => $this->productPurchasePrice, 'unit' => $this->productUnit,
                'tax_percent' => (float) ($tenant->setting('default_tax_percent') ?? 0),
            ]);
        });
        $this->reset(['productName', 'productSku', 'productSellingPrice', 'productPurchasePrice']);
        $this->productUnit = 'pcs';
        $this->message = 'Product added.';
    }

    public function addCustomer(): void
    {
        $tenant = $this->tenant();
        $this->validate([
            'customerName' => ['required', 'string', 'max:255'],
            'customerPhone' => ['nullable', 'string', 'max:30'],
            'customerEmail' => ['nullable', 'email', 'max:255'],
            'customerCreditLimit' => ['required', 'numeric', 'min:0'],
        ]);
        Customer::create(['tenant_id' => $tenant->id, 'name' => $this->customerName, 'phone' => $this->customerPhone ?: null, 'email' => $this->customerEmail ?: null, 'credit_limit' => $this->customerCreditLimit]);
        $this->reset(['customerName', 'customerPhone', 'customerEmail', 'customerCreditLimit']);
        $this->customerCreditLimit = '0';
        $this->message = 'Customer added.';
    }

    public function addSupplier(): void
    {
        $tenant = $this->tenant();
        $this->validate([
            'supplierName' => ['required', 'string', 'max:255'],
            'supplierPhone' => ['nullable', 'string', 'max:30'],
            'supplierEmail' => ['nullable', 'email', 'max:255'],
        ]);
        Supplier::create(['tenant_id' => $tenant->id, 'name' => $this->supplierName, 'phone' => $this->supplierPhone ?: null, 'email' => $this->supplierEmail ?: null]);
        $this->reset(['supplierName', 'supplierPhone', 'supplierEmail']);
        $this->message = 'Supplier added.';
    }

    public function sendInvite(InvitationService $invitations, EntitlementService $entitlements): void
    {
        $tenant = $this->tenant();
        $this->validate([
            'inviteEmail' => ['required', 'email', 'max:255'],
            'inviteRole' => ['required', 'in:manager,cashier,staff'],
        ]);
        try {
            $result = $invitations->invite($tenant, $this->inviteEmail, $this->inviteRole, auth()->user(), $entitlements);
        } catch (\InvalidArgumentException $e) {
            $this->addError('inviteEmail', $e->getMessage());
            return;
        }
        $this->lastInviteUrl = route('invitations.accept', ['token' => $result['plainToken']]);
        $this->reset(['inviteEmail']);
        $this->inviteRole = 'staff';
        $this->message = 'Invitation created. Share the link below (it is shown once). Email delivery requires MAIL_* configuration.';
    }

    public function finish(): void
    {
        $tenant = $this->tenant();
        $tenant->update(['onboarding_step' => self::TOTAL_STEPS, 'onboarding_completed_at' => now()]);
        AuditService::log('onboarding.completed', $tenant->id, auth()->user(), Tenant::class, $tenant->id);
        $this->redirectRoute('app.dashboard');
    }

    public function render()
    {
        $tenant = $this->tenant();
        return view('livewire.tenant.onboarding-wizard', [
            'tenant' => $tenant,
            'profiles' => IndustryProfile::where('is_active', true)->orderBy('sort_order')->get(),
            'products' => Product::where('tenant_id', $tenant->id)->latest()->limit(10)->get(),
            'customers' => Customer::where('tenant_id', $tenant->id)->latest()->limit(10)->get(),
            'suppliers' => Supplier::where('tenant_id', $tenant->id)->latest()->limit(10)->get(),
            'team' => $tenant->users()->orderBy('name')->get(),
            'invitations' => $tenant->invitations()->latest()->limit(10)->get(),
        ]);
    }
}
