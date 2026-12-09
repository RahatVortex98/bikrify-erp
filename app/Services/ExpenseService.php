<?php

namespace App\Services;

use App\Models\Account;
use App\Models\Expense;
use App\Models\ExpenseCategory;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Expenses: draft → approved → paid. A journal entry is created only
 * when the expense is paid (Dr expense account / Cr cash-bank account)
 * or approved as payable (Dr expense / Cr Accounts Payable). Drafts
 * never post. When the expenses.approvals feature is enabled, payment
 * requires prior approval; otherwise an owner/admin may pay directly.
 * Attachments live on the private disk and are served tenant-gated.
 */
final class ExpenseService
{
    public function __construct(
        private EntitlementService $entitlements,
        private AccountingPostingService $posting,
    ) {}

    private function requireExpensesModule(Tenant $tenant): void
    {
        if (! $this->entitlements->moduleEnabled($tenant, 'expenses')) {
            throw new \Illuminate\Auth\Access\AuthorizationException('The expenses module is not enabled for this subscription.');
        }
    }

    private function approvalsRequired(Tenant $tenant): bool
    {
        return $this->entitlements->featureEnabled($tenant, 'expenses.approvals');
    }

    // ------------------------------------------------------------------
    // Categories
    // ------------------------------------------------------------------

    public function createCategory(Tenant $tenant, User $actor, array $data): ExpenseCategory
    {
        $this->requireExpensesModule($tenant);
        $account = Account::where('tenant_id', $tenant->id)->findOrFail((int) $data['account_id']);
        if ($account->type !== Account::EXPENSE) {
            throw ValidationException::withMessages(['account_id' => 'An expense category must point to an expense account.']);
        }
        $category = ExpenseCategory::create([
            'tenant_id' => $tenant->id, 'name' => trim((string) $data['name']),
            'account_id' => $account->id, 'is_active' => $data['is_active'] ?? true,
        ]);
        AuditService::log('expense.category_created', $tenant->id, $actor, ExpenseCategory::class, $category->id, null, ['name' => $category->name]);

        return $category;
    }

    public function categoriesQuery(Tenant $tenant): Builder
    {
        return ExpenseCategory::where('tenant_id', $tenant->id)->orderBy('name');
    }

    // ------------------------------------------------------------------
    // Expenses
    // ------------------------------------------------------------------

    public function createExpense(Tenant $tenant, User $actor, array $data): Expense
    {
        $this->requireExpensesModule($tenant);
        BranchAccess::assertCanAccessBranch($actor, (int) $data['branch_id']);
        $category = ExpenseCategory::where('tenant_id', $tenant->id)->findOrFail((int) $data['expense_category_id']);
        if (! $category->is_active) {
            throw ValidationException::withMessages(['expense_category_id' => 'This expense category is inactive.']);
        }
        $amount = (float) ($data['amount'] ?? 0);
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Expense amount must be greater than zero.']);
        }

        return DB::transaction(function () use ($tenant, $actor, $data, $amount) {
            $attachmentPath = null;
            if (! empty($data['attachment_contents']) && ! empty($data['attachment_name'])) {
                // Upload guard (Phase 10 hardening): bound private-storage abuse.
                if (strlen((string) $data['attachment_contents']) > 5 * 1024 * 1024) {
                    throw ValidationException::withMessages(['attachment' => 'Expense attachment must not exceed 5 MB.']);
                }
                $attachmentPath = 'expenses/'.$tenant->id.'/'.uniqid('', true).'-'.basename((string) $data['attachment_name']);
                Storage::disk('local')->put($attachmentPath, $data['attachment_contents']);
            }
            $expense = Expense::create([
                'tenant_id' => $tenant->id, 'branch_id' => (int) $data['branch_id'],
                'expense_category_id' => (int) $data['expense_category_id'],
                'cash_bank_account_id' => $data['cash_bank_account_id'] ?? null,
                'supplier_id' => $data['supplier_id'] ?? null,
                'title' => trim((string) $data['title']), 'amount' => $amount,
                'expense_date' => $data['expense_date'] ?? now()->toDateString(),
                'payment_method' => $data['payment_method'] ?? null,
                'payment_status' => 'unpaid', 'status' => Expense::DRAFT,
                'payee' => $data['payee'] ?? null, 'description' => $data['description'] ?? null,
                'attachment_path' => $attachmentPath,
                'is_recurring' => (bool) ($data['is_recurring'] ?? false),
                'recurrence' => $data['recurrence'] ?? null,
                'created_by' => $actor->id,
                'idempotency_key' => $data['idempotency_key'] ?? null,
            ]);
            AuditService::log('expense.created', $tenant->id, $actor, Expense::class, $expense->id, null, ['title' => $expense->title, 'amount' => $amount]);

            return $expense->fresh();
        });
    }

    public function approveExpense(Expense $expense, User $actor): Expense
    {
        $this->requireExpensesModule($expense->tenant);
        if ($expense->status !== Expense::DRAFT) {
            throw ValidationException::withMessages(['expense' => 'Only draft expenses can be approved.']);
        }
        BranchAccess::assertCanAccessBranch($actor, $expense->branch_id);
        $expense->update(['status' => Expense::APPROVED, 'approved_by' => $actor->id]);
        AuditService::log('expense.approved', $expense->tenant_id, $actor, Expense::class, $expense->id, ['status' => Expense::DRAFT], ['status' => Expense::APPROVED]);

        return $expense->fresh();
    }

    public function rejectExpense(Expense $expense, User $actor): Expense
    {
        $this->requireExpensesModule($expense->tenant);
        if ($expense->status !== Expense::DRAFT) {
            throw ValidationException::withMessages(['expense' => 'Only draft expenses can be rejected.']);
        }
        BranchAccess::assertCanAccessBranch($actor, $expense->branch_id);
        $expense->update(['status' => Expense::REJECTED]);
        AuditService::log('expense.rejected', $expense->tenant_id, $actor, Expense::class, $expense->id, ['status' => Expense::DRAFT], ['status' => Expense::REJECTED]);

        return $expense->fresh();
    }

    /** Pay an expense and post its journal in the same transaction. */
    public function payExpense(Expense $expense, User $actor, array $data = []): Expense
    {
        $this->requireExpensesModule($expense->tenant);
        if ($expense->status === Expense::PAID) {
            return $expense;
        }
        if ($expense->status === Expense::REJECTED) {
            throw ValidationException::withMessages(['expense' => 'A rejected expense cannot be paid.']);
        }
        if ($this->approvalsRequired($expense->tenant) && $expense->status !== Expense::APPROVED && ! $actor->canManageTenant()) {
            throw ValidationException::withMessages(['expense' => 'This expense must be approved before payment (expense approvals are enabled for this business).']);
        }
        BranchAccess::assertCanAccessBranch($actor, $expense->branch_id);
        $cashBankAccountId = $data['cash_bank_account_id'] ?? $expense->cash_bank_account_id;
        $paymentMethod = $data['payment_method'] ?? $expense->payment_method;
        if (! $cashBankAccountId) {
            throw ValidationException::withMessages(['cash_bank_account_id' => 'Choose the cash or bank account this expense is paid from.']);
        }
        \App\Models\CashBankAccount::where('tenant_id', $expense->tenant_id)->findOrFail((int) $cashBankAccountId);

        return DB::transaction(function () use ($expense, $actor, $cashBankAccountId, $paymentMethod) {
            $wasAccrued = $expense->journal_entry_id !== null;
            $expense->update([
                'status' => Expense::PAID, 'payment_status' => 'paid',
                'cash_bank_account_id' => $cashBankAccountId, 'payment_method' => $paymentMethod,
                'approved_by' => $expense->approved_by ?? $actor->id, 'paid_at' => now(),
            ]);
            $fresh = $expense->fresh();
            if ($wasAccrued) {
                // The accrual journal (Dr expense / Cr AP) already exists.
                // Paying it clears the payable instead of re-posting the
                // expense: Dr AP / Cr Cash-Bank under its own key.
                $this->posting->postExpensePayment($fresh, $actor);
                $journal = \App\Models\JournalEntry::where('tenant_id', $fresh->tenant_id)
                    ->where('idempotency_key', 'expense-pay:'.$fresh->id)->first();
            } else {
                $this->posting->postExpense($fresh, $actor);
                $journal = \App\Models\JournalEntry::where('tenant_id', $fresh->tenant_id)
                    ->where('idempotency_key', 'expense:'.$fresh->id)->first();
            }
            if ($journal) {
                $fresh->update(['journal_entry_id' => $journal->id]);
            }
            AuditService::log('expense.paid', $expense->tenant_id, $actor, Expense::class, $expense->id, ['status' => $expense->status], ['status' => Expense::PAID, 'amount' => (float) $expense->amount]);

            return $fresh->fresh();
        });
    }

    /** Approve as payable without paying: posts Dr expense / Cr AP. */
    public function accrueExpense(Expense $expense, User $actor): Expense
    {
        $this->requireExpensesModule($expense->tenant);
        if ($expense->status !== Expense::APPROVED) {
            throw ValidationException::withMessages(['expense' => 'Only approved expenses can be accrued as payable.']);
        }
        BranchAccess::assertCanAccessBranch($actor, $expense->branch_id);

        return DB::transaction(function () use ($expense, $actor) {
            $fresh = $expense->fresh();
            $this->posting->postExpense($fresh, $actor);
            $journal = \App\Models\JournalEntry::where('tenant_id', $fresh->tenant_id)
                ->where('idempotency_key', 'expense:'.$fresh->id)->first();
            if ($journal) {
                $fresh->update(['journal_entry_id' => $journal->id]);
            }
            AuditService::log('expense.accrued', $expense->tenant_id, $actor, Expense::class, $expense->id, null, ['amount' => (float) $expense->amount]);

            return $fresh->fresh();
        });
    }

    public function expensesQuery(Tenant $tenant, User $actor, array $filters = []): Builder
    {
        $query = Expense::where('tenant_id', $tenant->id)->with(['category', 'branch', 'supplier']);
        $accessible = $actor->accessibleBranchIds();
        if (! $actor->isTenantOwner() && ! $actor->isTenantAdmin()) {
            $query->whereIn('branch_id', $accessible);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['branch_id'])) {
            $query->where('branch_id', (int) $filters['branch_id']);
        }
        if (! empty($filters['category_id'])) {
            $query->where('expense_category_id', (int) $filters['category_id']);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('expense_date', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('expense_date', '<=', $filters['to']);
        }

        return $query->orderByDesc('expense_date')->orderByDesc('id');
    }

    /** Tenant-gated attachment read: the path alone never grants access. */
    public function attachmentContents(Expense $expense, User $actor): ?string
    {
        BranchAccess::assertCanAccessBranch($actor, $expense->branch_id);
        if (! $expense->attachment_path) {
            return null;
        }

        return Storage::disk('local')->get($expense->attachment_path);
    }
}
