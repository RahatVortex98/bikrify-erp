<?php
namespace App\Livewire\Tenant;
use App\Models\Tenant;
use App\Services\HrService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
class HrSettingsManager extends Component
{
    public array $workingDays = [];
    public string $shiftStart = '09:00';
    public int $lateThreshold = 15;
    public int $latesPerDeduction = 3;
    public float $recoveryCap = 100;
    public ?string $message = null;
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    public function mount(HrService $service): void
    {
        $s = $service->settings($this->tenant());
        $this->workingDays = array_map('strval', $s['working_days']);
        $this->shiftStart = $s['shift_start'];
        $this->lateThreshold = $s['late_threshold_minutes'];
        $this->latesPerDeduction = $s['lates_per_deduction_day'];
        $this->recoveryCap = $s['advance_recovery_cap_percent'];
    }
    public function save(HrService $service): void
    {
        try {
            $service->saveSettings($this->tenant(), auth()->user(), ['working_days' => $this->workingDays, 'shift_start' => $this->shiftStart, 'late_threshold_minutes' => $this->lateThreshold, 'lates_per_deduction_day' => $this->latesPerDeduction, 'advance_recovery_cap_percent' => $this->recoveryCap]);
            $this->message = 'HR rules saved. They apply to payroll runs generated afterwards; already-generated runs keep their snapshots.';
        } catch (ValidationException|AuthorizationException $e) { if ($e instanceof ValidationException) { foreach ($e->errors() as $f => $ms) { foreach ((array) $ms as $m) { $this->addError($f, $m); } } } else { $this->addError('permission', $e->getMessage()); } }
    }
    public function render() { return view('livewire.tenant.hr-settings-manager'); }
}
