<?php
namespace App\Livewire\Tenant;
use App\Models\CashBankAccount;
use App\Models\Employee;
use App\Models\SalaryAdvance;
use App\Models\Tenant;
use App\Services\PayrollService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
class SalaryAdvanceManager extends Component
{
    public ?string $message = null;
    public ?int $employeeId = null;
    public string $amount = '';
    public string $advanceDate = '';
    public string $paymentMethod = 'cash';
    public ?int $accountId = null;
    public ?string $notes = null;
    private function tenant(): Tenant { return TenantContext::get() ?? auth()->user()?->tenant; }
    public function mount(): void { $this->advanceDate = now()->toDateString(); }
    private function surface(ValidationException $e): void { foreach ($e->errors() as $f => $ms) { foreach ((array) $ms as $m) { $this->addError($f, $m); } } }
    public function create(PayrollService $service): void
    {
        try {
            $employee = Employee::where('tenant_id', $this->tenant()->id)->findOrFail($this->employeeId);
            $service->createAdvance($employee, auth()->user(), ['amount' => (float) $this->amount, 'advance_date' => $this->advanceDate, 'payment_method' => $this->paymentMethod, 'cash_bank_account_id' => $this->accountId, 'notes' => $this->notes]);
            $this->message = 'Salary advance created as a draft. Approve it, then pay it to post Dr Employee Advances / Cr Cash-Bank.';
            $this->reset(['amount', 'notes']);
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function approve(int $id, PayrollService $service): void
    {
        try { $service->approveAdvance(SalaryAdvance::where('tenant_id', $this->tenant()->id)->findOrFail($id), auth()->user()); $this->message = 'Advance approved.'; }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function reject(int $id, PayrollService $service): void
    {
        try { $service->rejectAdvance(SalaryAdvance::where('tenant_id', $this->tenant()->id)->findOrFail($id), auth()->user()); $this->message = 'Advance rejected.'; }
        catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function pay(int $id, PayrollService $service): void
    {
        try {
            $advance = $service->payAdvance(SalaryAdvance::where('tenant_id', $this->tenant()->id)->findOrFail($id), auth()->user(), []);
            $this->message = 'Advance paid. Journal: '.($advance->journal_entry_id ? '#'.$advance->journal_entry_id : 'none — accounting module is disabled.');
        } catch (ValidationException|AuthorizationException $e) { $e instanceof ValidationException ? $this->surface($e) : $this->addError('permission', $e->getMessage()); }
    }
    public function render(PayrollService $service)
    {
        $tenant = $this->tenant();
        $advances = SalaryAdvance::where('tenant_id', $tenant->id)->with('employee')->orderByDesc('id')->paginate(15);
        return view('livewire.tenant.salary-advance-manager', [
            'advances' => $advances,
            'employees' => Employee::where('tenant_id', $tenant->id)->where('status', Employee::ACTIVE)->orderBy('name')->get(),
            'accounts' => CashBankAccount::where('tenant_id', $tenant->id)->where('is_active', true)->orderBy('name')->get(),
            'outstanding' => $advances->getCollection()->sum(fn ($a) => (float) $a->outstanding()),
        ]);
    }
}
