<?php

namespace App\Livewire\Admin;

use App\Models\FeatureRegistry;
use App\Models\ModuleRegistry;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Services\AuditService;
use App\Services\EntitlementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Component;

/**
 * Super Admin package manager (Livewire 3 class component).
 * Create/edit/activate/deactivate/archive packages with their modules,
 * features and limits. Saving re-syncs plan-derived entitlements for
 * tenants currently on that plan, inside a transaction.
 */
final class PackageManager extends Component
{
    public ?int $editingId = null;
    public string $name = '';
    public string $description = '';
    public float|string $monthly_price = '';
    public float|string $yearly_price = '';
    public int $trial_days = 14;
    public int $user_limit = 3;
    public int $branch_limit = 1;
    public int $product_limit = 500;
    public int $storage_limit_mb = 1024;
    public int $grace_period_days = 7;
    public float|string $discount_percent = 0;
    public bool $is_active = true;
    public array $selectedModules = [];
    public array $selectedFeatures = [];
    public string $message = '';

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'monthly_price' => ['required', 'numeric', 'min:0'],
            'yearly_price' => ['required', 'numeric', 'min:0'],
            'trial_days' => ['required', 'integer', 'min:0', 'max:90'],
            'user_limit' => ['required', 'integer', 'min:1', 'max:10000'],
            'branch_limit' => ['required', 'integer', 'min:1', 'max:1000'],
            'product_limit' => ['required', 'integer', 'min:1', 'max:1000000'],
            'storage_limit_mb' => ['required', 'integer', 'min:1', 'max:1048576'],
            'grace_period_days' => ['required', 'integer', 'min:0', 'max:60'],
            'discount_percent' => ['required', 'numeric', 'min:0', 'max:100'],
            'is_active' => ['boolean'],
            'selectedModules' => ['array'],
            'selectedModules.*' => ['exists:module_registries,key'],
            'selectedFeatures' => ['array'],
            'selectedFeatures.*' => ['exists:feature_registries,key'],
        ];
    }

    public function edit(int $id): void
    {
        $plan = SubscriptionPlan::with(['modules', 'features'])->findOrFail($id);
        $this->editingId = $plan->id;
        $this->name = $plan->name;
        $this->description = $plan->description ?? '';
        $this->monthly_price = (float) $plan->monthly_price;
        $this->yearly_price = (float) $plan->yearly_price;
        $this->trial_days = $plan->trial_days;
        $this->user_limit = $plan->user_limit;
        $this->branch_limit = $plan->branch_limit;
        $this->product_limit = $plan->product_limit;
        $this->storage_limit_mb = $plan->storage_limit_mb;
        $this->grace_period_days = $plan->grace_period_days;
        $this->discount_percent = (float) $plan->discount_percent;
        $this->is_active = $plan->is_active;
        $this->selectedModules = $plan->modules->pluck('key')->all();
        $this->selectedFeatures = $plan->features->pluck('key')->all();
        $this->message = '';
    }

    public function resetForm(): void
    {
        $this->reset(['editingId', 'name', 'description', 'monthly_price', 'yearly_price', 'trial_days', 'user_limit', 'branch_limit', 'product_limit', 'storage_limit_mb', 'grace_period_days', 'discount_percent', 'is_active', 'selectedModules', 'selectedFeatures', 'message']);
        $this->trial_days = 14;
        $this->user_limit = 3;
        $this->branch_limit = 1;
        $this->product_limit = 500;
        $this->storage_limit_mb = 1024;
        $this->grace_period_days = 7;
        $this->discount_percent = 0;
        $this->is_active = true;
    }

    public function save(EntitlementService $entitlements): void
    {
        $this->validate();

        DB::transaction(function () use ($entitlements): void {
            $before = null;
            if ($this->editingId) {
                $plan = SubscriptionPlan::findOrFail($this->editingId);
                $before = $plan->only(['name', 'monthly_price', 'yearly_price', 'user_limit', 'branch_limit', 'product_limit', 'is_active']);
            }
            $attributes = [
                'name' => $this->name,
                'description' => $this->description ?: null,
                'monthly_price' => $this->monthly_price,
                'yearly_price' => $this->yearly_price,
                'trial_days' => $this->trial_days,
                'user_limit' => $this->user_limit,
                'branch_limit' => $this->branch_limit,
                'product_limit' => $this->product_limit,
                'storage_limit_mb' => $this->storage_limit_mb,
                'grace_period_days' => $this->grace_period_days,
                'discount_percent' => $this->discount_percent,
                'is_active' => $this->is_active,
            ];
            if ($this->editingId) {
                $plan = SubscriptionPlan::findOrFail($this->editingId);
                $plan->update($attributes);
            } else {
                $attributes['slug'] = $this->uniqueSlug();
                $attributes['sort_order'] = (SubscriptionPlan::max('sort_order') ?? 0) + 1;
                $plan = SubscriptionPlan::create($attributes);
            }
            $plan->modules()->sync(ModuleRegistry::whereIn('key', $this->selectedModules)->pluck('id'));
            $plan->features()->sync(FeatureRegistry::whereIn('key', $this->selectedFeatures)->pluck('id'));

            AuditService::log(
                $this->editingId ? 'plan.updated' : 'plan.created', null, auth()->user(),
                SubscriptionPlan::class, $plan->id, $before,
                $plan->only(['name', 'monthly_price', 'yearly_price', 'user_limit', 'branch_limit', 'product_limit', 'is_active']) + ['modules' => $this->selectedModules, 'features' => $this->selectedFeatures]
            );

            // Existing tenants on this plan get the new entitlement set.
            $tenantIds = Subscription::where('plan_id', $plan->id)
                ->whereIn('status', [Subscription::STATUS_TRIAL, Subscription::STATUS_ACTIVE, Subscription::STATUS_GRACE])
                ->distinct()->pluck('tenant_id');
            foreach ($tenantIds as $tenantId) {
                $tenant = \App\Models\Tenant::find($tenantId);
                if ($tenant) {
                    $entitlements->syncPlanEntitlements($tenant, $plan->fresh(['modules', 'features']));
                }
            }
            $this->editingId = $plan->id;
            $this->message = 'Package saved. Entitlements for current subscribers on this package were re-synced.';
        });
    }

    public function toggleActive(int $id): void
    {
        $plan = SubscriptionPlan::findOrFail($id);
        if ($plan->is_active) {
            $activeCount = Subscription::where('plan_id', $plan->id)
                ->whereIn('status', [Subscription::STATUS_TRIAL, Subscription::STATUS_ACTIVE, Subscription::STATUS_GRACE])->count();
            if ($activeCount > 0) {
                $this->addError('toggle', "Cannot deactivate: {$activeCount} subscription(s) currently use this package. Reassign those businesses first.");
                return;
            }
        }
        $before = ['is_active' => $plan->is_active];
        $plan->update(['is_active' => ! $plan->is_active]);
        AuditService::log('plan.status_changed', null, auth()->user(), SubscriptionPlan::class, $plan->id, $before, ['is_active' => $plan->is_active]);
        $this->message = 'Package status updated.';
    }

    public function archive(int $id): void
    {
        $plan = SubscriptionPlan::findOrFail($id);
        $plan->update(['is_archived' => true]);
        AuditService::log('plan.archived', null, auth()->user(), SubscriptionPlan::class, $plan->id, ['is_archived' => false], ['is_archived' => true]);
        $this->message = 'Package archived. Existing subscribers keep their entitlements; new registrations can no longer select it.';
    }

    public function unarchive(int $id): void
    {
        $plan = SubscriptionPlan::findOrFail($id);
        $plan->update(['is_archived' => false, 'is_active' => true]);
        AuditService::log('plan.unarchived', null, auth()->user(), SubscriptionPlan::class, $plan->id, ['is_archived' => true], ['is_archived' => false]);
        $this->message = 'Package restored.';
    }

    private function uniqueSlug(): string
    {
        $base = Str::slug($this->name) ?: 'package';
        $slug = $base;
        $i = 2;
        while (SubscriptionPlan::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }
        return $slug;
    }

    public function render()
    {
        return view('livewire.admin.package-manager', [
            'plans' => SubscriptionPlan::withCount(['subscriptions' => fn ($q) => $q->whereIn('status', [Subscription::STATUS_TRIAL, Subscription::STATUS_ACTIVE, Subscription::STATUS_GRACE])])->with(['modules', 'features'])->orderBy('sort_order')->get(),
            'modules' => ModuleRegistry::where('is_active', true)->orderBy('sort_order')->get(),
            'features' => FeatureRegistry::where('is_active', true)->orderBy('module_key')->orderBy('name')->get(),
        ]);
    }
}
