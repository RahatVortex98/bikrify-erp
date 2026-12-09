<?php
namespace App\Livewire\Tenant;
use App\Models\Branch;
use App\Models\CashBankAccount;
use App\Models\Employee;
use App\Models\PayrollRun;
use App\Models\Tenant;
use App\Services\PayrollService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
class PayrollManager extends Component
{
    public ?string $message = null;
    public string $month = '';
    public ?int $branchId = null;
    public ?int $selectedId = null;
    public ?int $payAccountId = null;
    public string $payMethod = 'bank';
    public bool $showSupplementary = false;
    public ?int $suppCorrectsId = null;
    public string $suppMonth = '';
    public array $suppItems = [];
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    public function mount(): void { $this->month = now()->format('Y-m'); $this->suppMonth = now()->format('Y-m'); $this->suppItems = [['employee_id' => null, 'earning_name' => '', 'earning_amount' => '', 'deduction_name' => '', 'deduction_amount' => '', 'notes' => '']]; }
    private function surface(ValidationException $e): void { foreach ($e->errors() as $f => $ms) { foreach ((array) $ms as $m) { $this->addError($f, $m); } } }
    public function generate(PayrollService $service): void
    {
        try {
            $result = $service->generateRun($this->tenant(), auth()->user(), ['month' => $this->month, 'branch_id' => $this->branchId]);
            $this->selectedId = $result['run']->id;
            $this->message = 'Payroll run generated for '.$this->month.'.'.($result['skipped'] ? ' Skipped: '.implode('; ', $result['skipped']) : '');
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function selectRun(int $id): void { $this->selectedId = $id; }
    public function regenerate(PayrollService $service): void
    {
        try { $service->regenerateDraftRun(PayrollRun::where('tenant_id', $this->tenant()->id)->findOrFail($this->selectedId), auth()->user()); $this->message = 'Draft run regenerated from current structures, attendance and leave.'; }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function approve(PayrollService $service): void
    {
        try {
            $run = $service->approveRun(PayrollRun::where('tenant_id', $this->tenant()->id)->findOrFail($this->selectedId), auth()->user());
            $this->message = 'Payroll approved. Journal: '.($run->journal_entry_id ? '#'.$run->journal_entry_id.' (Dr Salary Expense / Cr Salary Payable)' : 'none — accounting module is disabled for this tenant.');
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function pay(PayrollService $service): void
    {
        try {
            $run = $service->payRun(PayrollRun::where('tenant_id', $this->tenant()->id)->findOrFail($this->selectedId), auth()->user(), ['payment_method' => $this->payMethod, 'cash_bank_account_id' => $this->payAccountId]);
            $this->message = 'Payroll paid. Journal: '.($run->payment_journal_entry_id ? '#'.$run->payment_journal_entry_id.' (Dr Salary Payable / Cr Cash-Bank / Cr Employee Advances)' : 'none — accounting module is disabled.');
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function deleteRun(PayrollService $service): void
    {
        try { $service->deleteDraftRun(PayrollRun::where('tenant_id', $this->tenant()->id)->findOrFail($this->selectedId), auth()->user()); $this->selectedId = null; $this->message = 'Draft run deleted.'; }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function addSuppRow(): void { $this->suppItems[] = ['employee_id' => null, 'earning_name' => '', 'earning_amount' => '', 'deduction_name' => '', 'deduction_amount' => '', 'notes' => '']; }
    public function createSupplementary(PayrollService $service): void
    {
        try {
            $items = [];
            foreach ($this->suppItems as $row) {
                if (empty($row['employee_id'])) { continue; }
                $items[] = ['employee_id' => (int) $row['employee_id'],
                    'earnings' => $row['earning_name'] !== '' ? [['name' => $row['earning_name'], 'amount' => (float) ($row['earning_amount'] ?: 0)]] : [],
                    'deductions' => $row['deduction_name'] !== '' ? [['name' => $row['deduction_name'], 'amount' => (float) ($row['deduction_amount'] ?: 0)]] : [],
                    'notes' => $row['notes'] ?? ''];
            }
            $run = $service->createSupplementaryRun($this->tenant(), auth()->user(), ['month' => $this->suppMonth, 'corrects_run_id' => $this->suppCorrectsId, 'items' => $items]);
            $this->selectedId = $run->id; $this->showSupplementary = false;
            $this->message = 'Supplementary run created as a draft. Approve and pay it like a normal run; the original run is never edited.';
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function render(PayrollService $service)
    {
        $tenant = $this->tenant();
        $runs = $service->runsQuery($tenant, auth()->user())->paginate(10);
        $selected = $this->selectedId ? PayrollRun::where('tenant_id', $tenant->id)->with(['items.employee', 'branch'])->find($this->selectedId) : null;
        return view('livewire.tenant.payroll-manager', [
            'runs' => $runs, 'selected' => $selected,
            'branches' => Branch::where('tenant_id', $tenant->id)->orderBy('name')->get(),
            'employees' => Employee::where('tenant_id', $tenant->id)->where('status', Employee::ACTIVE)->orderBy('name')->get(),
            'accounts' => CashBankAccount::where('tenant_id', $tenant->id)->where('is_active', true)->orderBy('name')->get(),
        ]);
    }
}
