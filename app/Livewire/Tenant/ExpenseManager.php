<?php

namespace App\Livewire\Tenant;

use App\Models\CashBankAccount;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Services\BranchAccess;
use App\Services\ExpenseService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

class ExpenseManager extends Component
{
    use WithPagination, WithFileUploads;

    public string $statusFilter = '';
    public string $branchFilter = '';
    public string $from = '';
    public string $to = '';
    public ?string $message = null;

    public string $title = '';
    public ?int $categoryId = null;
    public int $branch_id = 0;
    public string $amount = '';
    public string $expenseDate = '';
    public ?string $payee = null;
    public ?int $supplierId = null;
    public ?int $cashBankAccountId = null;
    public string $paymentMethod = 'cash';
    public ?string $description = null;
    public $attachment = null;
    public bool $isRecurring = false;
    public ?string $recurrence = null;

    public string $categoryName = '';
    public ?int $categoryAccountId = null;

    public ?int $payExpenseId = null;
    public ?int $payAccountId = null;
    public string $payMethod = 'cash';

    private function tenant(): Tenant
    {
        return TenantContext::get() ?? auth()->user()?->tenant;
    }

    public function mount(): void
    {
        $this->expenseDate = now()->toDateString();
        $branch = BranchAccess::accessibleBranches(auth()->user())->orderBy('id')->first();
        $this->branch_id = $branch?->id ?? 0;
    }

    private function surface(ValidationException $e): void
    {
        foreach ($e->errors() as $field => $messages) {
            foreach ((array) $messages as $msg) {
                $this->addError($field, $msg);
            }
        }
    }

    public function createExpense(ExpenseService $service): void
    {
        try {
            $data = [
                'title' => $this->title, 'expense_category_id' => $this->categoryId,
                'branch_id' => $this->branch_id, 'amount' => (float) $this->amount,
                'expense_date' => $this->expenseDate, 'payee' => $this->payee,
                'supplier_id' => $this->supplierId, 'cash_bank_account_id' => $this->cashBankAccountId,
                'payment_method' => $this->paymentMethod, 'description' => $this->description,
                'is_recurring' => $this->isRecurring, 'recurrence' => $this->recurrence,
            ];
            if ($this->attachment) {
                $data['attachment_contents'] = $this->attachment->get();
                $data['attachment_name'] = $this->attachment->getClientOriginalName();
            }
            $service->createExpense($this->tenant(), auth()->user(), $data);
            $this->message = 'Expense created as draft. It posts only when paid or accrued.';
            $this->reset(['title', 'amount', 'payee', 'description', 'attachment', 'recurrence']);
            $this->resetPage();
        } catch (ValidationException|AuthorizationException $e) {
            if ($e instanceof ValidationException) {
                $this->surface($e);
            } else {
                $this->addError('permission', $e->getMessage());
            }
        }
    }

    public function createCategory(ExpenseService $service): void
    {
        try {
            $service->createCategory($this->tenant(), auth()->user(), [
                'name' => $this->categoryName, 'account_id' => $this->categoryAccountId,
            ]);
            $this->message = 'Expense category created.';
            $this->reset(['categoryName', 'categoryAccountId']);
        } catch (ValidationException $e) {
            $this->surface($e);
        }
    }

    public function approve(int $id, ExpenseService $service): void
    {
        try {
            $expense = Expense::where('tenant_id', $this->tenant()->id)->findOrFail($id);
            $service->approveExpense($expense, auth()->user());
            $this->message = 'Expense approved.';
        } catch (ValidationException $e) {
            $this->surface($e);
        }
    }

    public function reject(int $id, ExpenseService $service): void
    {
        try {
            $expense = Expense::where('tenant_id', $this->tenant()->id)->findOrFail($id);
            $service->rejectExpense($expense, auth()->user());
            $this->message = 'Expense rejected.';
        } catch (ValidationException $e) {
            $this->surface($e);
        }
    }

    public function accrue(int $id, ExpenseService $service): void
    {
        try {
            $expense = Expense::where('tenant_id', $this->tenant()->id)->findOrFail($id);
            $service->accrueExpense($expense, auth()->user());
            $this->message = 'Expense accrued as payable (Dr expense / Cr Accounts Payable).';
        } catch (ValidationException $e) {
            $this->surface($e);
        }
    }

    public function pay(int $id, ExpenseService $service): void
    {
        try {
            $expense = Expense::where('tenant_id', $this->tenant()->id)->findOrFail($id);
            $service->payExpense($expense, auth()->user(), [
                'cash_bank_account_id' => $this->payAccountId, 'payment_method' => $this->payMethod,
            ]);
            $this->message = 'Expense paid and journal posted.';
            $this->payExpenseId = null;
        } catch (ValidationException $e) {
            $this->surface($e);
        }
    }

    public function render(ExpenseService $service)
    {
        $expenses = $service->expensesQuery($this->tenant(), auth()->user(), [
            'status' => $this->statusFilter, 'branch_id' => $this->branchFilter,
            'from' => $this->from, 'to' => $this->to,
        ])->paginate(15);
        $tenant = $this->tenant();
        $categories = ExpenseCategory::where('tenant_id', $tenant->id)->orderBy('name')->get();
        $accounts = \App\Models\Account::where('tenant_id', $tenant->id)->where('type', 'expense')->where('is_active', true)->orderBy('code')->get();
        $cashBankAccounts = CashBankAccount::where('tenant_id', $tenant->id)->where('is_active', true)->orderBy('name')->get();
        $suppliers = Supplier::where('tenant_id', $tenant->id)->orderBy('name')->get();
        $branches = BranchAccess::accessibleBranches(auth()->user())->orderBy('name')->get();

        return view('livewire.tenant.expense-manager', [
            'expenses' => $expenses, 'categories' => $categories, 'accounts' => $accounts,
            'cashBankAccounts' => $cashBankAccounts, 'suppliers' => $suppliers, 'branches' => $branches,
        ]);
    }
}
