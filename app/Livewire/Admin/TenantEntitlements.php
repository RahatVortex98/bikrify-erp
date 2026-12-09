<?php

namespace App\Livewire\Admin;

use App\Models\CustomAgreement;
use App\Models\FeatureRegistry;
use App\Models\ModuleRegistry;
use App\Models\Tenant;
use App\Models\TenantEntitlement;
use App\Services\AuditService;
use App\Services\EntitlementManagerService;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

/**
 * Per-tenant entitlements + custom agreements (Super Admin only).
 * Shows the effective grant per module/feature (plan / agreement / manual)
 * and lets the admin grant/revoke MANUAL rows and maintain the tenant's
 * active custom agreement. Plan rows are never edited here — edit the
 * package in PackageManager instead.
 */
final class TenantEntitlements extends Component
{
    public int $tenantId;

    // Agreement form
    public ?int $agreementId = null;
    public string $agreementName = '';
    public array $agreementModules = [];
    public array $agreementFeatures = [];
    public ?int $agreementUserLimit = null;
    public ?int $agreementBranchLimit = null;
    public ?int $agreementStorageMb = null;
    public float|string $agreementPrice = '';
    public string $agreementCycle = 'monthly';
    public ?string $agreementStartsAt = null;
    public ?string $agreementEndsAt = null;
    public string $agreementSupport = '';
    public string $agreementContractRef = '';
    public string $agreementNotes = '';
    public bool $agreementActive = true;
    public string $message = '';

    public function mount(int $tenantId): void
    {
        $this->tenantId = $tenantId;
        $agreement = CustomAgreement::where('tenant_id', $tenantId)->latest()->first();
        if ($agreement) {
            $this->loadAgreement($agreement);
        }
    }

    private function loadAgreement(CustomAgreement $agreement): void
    {
        $this->agreementId = $agreement->id;
        $this->agreementName = $agreement->name;
        $this->agreementModules = (array) ($agreement->modules ?? []);
        $this->agreementFeatures = (array) ($agreement->features ?? []);
        $this->agreementUserLimit = $agreement->user_limit;
        $this->agreementBranchLimit = $agreement->branch_limit;
        $this->agreementStorageMb = $agreement->storage_limit_mb;
        $this->agreementPrice = (float) $agreement->price;
        $this->agreementCycle = $agreement->billing_cycle;
        $this->agreementStartsAt = $agreement->starts_at?->format('Y-m-d');
        $this->agreementEndsAt = $agreement->ends_at?->format('Y-m-d');
        $this->agreementSupport = $agreement->support_level ?? '';
        $this->agreementContractRef = $agreement->contract_reference ?? '';
        $this->agreementNotes = $agreement->notes ?? '';
        $this->agreementActive = $agreement->is_active;
    }

    public function grantModule(string $key, EntitlementManagerService $manager): void
    {
        $tenant = Tenant::findOrFail($this->tenantId);
        $manager->grantManual($tenant, $key, null, auth()->user());
        $this->message = "Manual entitlement granted: {$key}.";
    }

    public function revokeManual(int $entitlementId, EntitlementManagerService $manager): void
    {
        $row = TenantEntitlement::where('tenant_id', $this->tenantId)->findOrFail($entitlementId);
        $manager->revokeManual($row, auth()->user());
        $this->message = 'Manual entitlement revoked.';
    }

    public function grantFeature(string $key, EntitlementManagerService $manager): void
    {
        $tenant = Tenant::findOrFail($this->tenantId);
        $manager->grantManual($tenant, null, $key, auth()->user());
        $this->message = "Manual feature granted: {$key}.";
    }

    public function saveAgreement(EntitlementManagerService $manager): void
    {
        $this->validate([
            'agreementName' => ['required', 'string', 'max:255'],
            'agreementModules' => ['array'],
            'agreementModules.*' => ['exists:module_registries,key'],
            'agreementFeatures' => ['array'],
            'agreementFeatures.*' => ['exists:feature_registries,key'],
            'agreementUserLimit' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'agreementBranchLimit' => ['nullable', 'integer', 'min:1', 'max:1000'],
            'agreementStorageMb' => ['nullable', 'integer', 'min:1', 'max:1048576'],
            'agreementPrice' => ['required', 'numeric', 'min:0'],
            'agreementCycle' => ['required', 'in:monthly,yearly'],
            'agreementStartsAt' => ['nullable', 'date'],
            'agreementEndsAt' => ['nullable', 'date', 'after_or_equal:agreementStartsAt'],
            'agreementSupport' => ['nullable', 'string', 'max:255'],
            'agreementContractRef' => ['nullable', 'string', 'max:255'],
            'agreementNotes' => ['nullable', 'string', 'max:2000'],
        ]);

        DB::transaction(function () use ($manager): void {
            $tenant = Tenant::findOrFail($this->tenantId);
            $before = null;
            if ($this->agreementId) {
                $agreement = CustomAgreement::where('tenant_id', $this->tenantId)->findOrFail($this->agreementId);
                $before = $agreement->only(['name', 'modules', 'features', 'price', 'is_active']);
            }
            $attributes = [
                'tenant_id' => $this->tenantId,
                'name' => $this->agreementName,
                'modules' => $this->agreementModules,
                'features' => $this->agreementFeatures,
                'user_limit' => $this->agreementUserLimit,
                'branch_limit' => $this->agreementBranchLimit,
                'storage_limit_mb' => $this->agreementStorageMb,
                'price' => $this->agreementPrice,
                'billing_cycle' => $this->agreementCycle,
                'starts_at' => $this->agreementStartsAt,
                'ends_at' => $this->agreementEndsAt,
                'support_level' => $this->agreementSupport ?: null,
                'contract_reference' => $this->agreementContractRef ?: null,
                'notes' => $this->agreementNotes ?: null,
                'is_active' => $this->agreementActive,
            ];
            if ($this->agreementId) {
                $agreement = CustomAgreement::where('tenant_id', $this->tenantId)->findOrFail($this->agreementId);
                $agreement->update($attributes);
            } else {
                $agreement = CustomAgreement::create($attributes);
            }
            $this->agreementId = $agreement->id;
            $manager->syncAgreementEntitlements($tenant, $agreement->fresh());
            AuditService::log('custom_agreement.saved', $this->tenantId, auth()->user(), CustomAgreement::class, $agreement->id, $before, $agreement->only(['name', 'modules', 'features', 'price', 'is_active']));
            $this->message = 'Custom agreement saved and its entitlements synced.';
        });
    }

    public function render()
    {
        $tenant = Tenant::findOrFail($this->tenantId);
        $entitlements = TenantEntitlement::where('tenant_id', $this->tenantId)->where('enabled', true)->get();
        $moduleSources = [];
        foreach ($entitlements as $row) {
            if ($row->module_key) {
                $moduleSources[$row->module_key][] = $row->source;
            }
        }
        $featureSources = [];
        foreach ($entitlements as $row) {
            if ($row->feature_key) {
                $featureSources[$row->feature_key][] = $row->source;
            }
        }
        $manualRows = TenantEntitlement::where('tenant_id', $this->tenantId)->where('source', 'manual')->orderByDesc('id')->get();

        return view('livewire.admin.tenant-entitlements', [
            'tenant' => $tenant,
            'modules' => ModuleRegistry::where('is_active', true)->orderBy('sort_order')->get(),
            'features' => FeatureRegistry::where('is_active', true)->orderBy('module_key')->orderBy('name')->get(),
            'moduleSources' => $moduleSources,
            'featureSources' => $featureSources,
            'manualRows' => $manualRows,
        ]);
    }
}
