<?php

namespace App\Livewire\Admin;

use App\Models\IndustryProfile;
use App\Models\ModuleRegistry;
use App\Services\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Component;

/** Super Admin industry-profile configuration (Livewire 3). Profiles are data, never code. */
final class IndustryProfileManager extends Component
{
    public const BEHAVIOURS = [
        'standard', 'expiry_tracked', 'batch_tracked', 'fefo', 'serial_tracked',
        'warranty', 'variant_tracked', 'unit_conversions', 'raw_materials',
        'bom', 'credit', 'prescription_records',
    ];

    public ?int $editingId = null;
    public string $name = '';
    public string $description = '';
    public array $selectedModules = [];
    public array $selectedBehaviours = [];
    public bool $is_active = true;
    public int $sort_order = 0;
    public string $message = '';

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:2000'],
            'selectedModules' => ['array'],
            'selectedModules.*' => ['exists:module_registries,key'],
            'selectedBehaviours' => ['array'],
            'selectedBehaviours.*' => ['in:'.implode(',', self::BEHAVIOURS)],
            'is_active' => ['boolean'],
            'sort_order' => ['required', 'integer', 'min:0', 'max:100'],
        ];
    }

    public function edit(int $id): void
    {
        $profile = IndustryProfile::findOrFail($id);
        $this->editingId = $profile->id;
        $this->name = $profile->name;
        $this->description = $profile->description ?? '';
        $this->selectedModules = (array) ($profile->modules ?? []);
        $this->selectedBehaviours = (array) ($profile->inventory_behaviour ?? []);
        $this->is_active = $profile->is_active;
        $this->sort_order = $profile->sort_order;
        $this->message = '';
    }

    public function resetForm(): void
    {
        $this->reset(['editingId', 'name', 'description', 'selectedModules', 'selectedBehaviours', 'is_active', 'sort_order', 'message']);
        $this->is_active = true;
    }

    public function save(): void
    {
        $this->validate();
        DB::transaction(function (): void {
            $before = null;
            if ($this->editingId) {
                $profile = IndustryProfile::findOrFail($this->editingId);
                $before = $profile->only(['name', 'modules', 'inventory_behaviour', 'is_active']);
                $profile->update([
                    'name' => $this->name, 'description' => $this->description ?: null,
                    'modules' => $this->selectedModules, 'inventory_behaviour' => $this->selectedBehaviours,
                    'is_active' => $this->is_active, 'sort_order' => $this->sort_order,
                ]);
            } else {
                $profile = IndustryProfile::create([
                    'slug' => $this->uniqueSlug(), 'name' => $this->name,
                    'description' => $this->description ?: null,
                    'modules' => $this->selectedModules, 'inventory_behaviour' => $this->selectedBehaviours,
                    'product_attributes' => [], 'pos_layout' => ['standard'], 'report_keys' => ['sales', 'stock'],
                    'is_active' => $this->is_active, 'sort_order' => $this->sort_order,
                ]);
                $this->editingId = $profile->id;
            }
            AuditService::log(
                $before ? 'industry_profile.updated' : 'industry_profile.created', null, auth()->user(),
                IndustryProfile::class, $profile->id, $before,
                $profile->only(['name', 'modules', 'inventory_behaviour', 'is_active'])
            );
            $this->message = 'Industry profile saved. Tenants on this profile keep their records; module visibility follows entitlements.';
        });
    }

    private function uniqueSlug(): string
    {
        $base = Str::slug($this->name) ?: 'industry';
        $slug = $base;
        $i = 2;
        while (IndustryProfile::where('slug', $slug)->exists()) {
            $slug = $base.'-'.$i++;
        }
        return $slug;
    }

    public function render()
    {
        return view('livewire.admin.industry-profile-manager', [
            'profiles' => IndustryProfile::withCount('tenants')->orderBy('sort_order')->get(),
            'modules' => ModuleRegistry::where('is_active', true)->orderBy('sort_order')->get(),
            'behaviours' => self::BEHAVIOURS,
        ]);
    }
}
