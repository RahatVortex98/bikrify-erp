<?php

namespace App\Livewire\Tenant;

use App\Models\CashBankAccount;
use App\Models\Customer;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Services\CashBankService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;

class CashBankManager extends Component
{
    use WithPagination;

    public ?string $message = null;

    public string $accountName = '';
    public string $accountType = 'cash';
    public string $provider = 'cash';
    public ?string $accountNumber = null;
    public string $openingBalance = '0';
    public ?int $accountBranchId = null;

    public string $txnType = 'deposit';
    public ?int $txnAccountId = null;
    public ?int $toAccountId = null;
    public string $txnAmount = '';
    public string $txnDate = '';
    public ?string $txnReference = null;
    public ?string $txnDescription = null;
    public ?int $txnCounterpartId = null;
    public ?int $txnCustomerId = null;
    public ?int $txnSupplierId = null;

    public ?int $reconcileAccountId = null;
    public string $statementBalance = '';
    public string $statementDate = '';
    public ?string $reconcileNotes = null;

    public string $txnFilter = '';
    public ?int $txnAccountFilter = null;

    private function tenant(): Tenant
    {
        return TenantContext::get() ?? auth()->user()?->tenant;
    }

    public function mount(): void
    {
        $this->txnDate = now()->toDateString();
        $this->statementDate = now()->toDateString();
    }

    private function surface(ValidationException $e): void
    {
        foreach ($e->errors() as $field => $messages) {
            foreach ((array) $messages as $msg) {
                $this->addError($field, $msg);
            }
        }
    }

    public function createAccount(CashBankService $service): void
    {
        try {
            $service->createAccount($this->tenant(), auth()->user(), [
                'name' => $this->accountName, 'type' => $this->accountType, 'provider' => $this->provider,
                'account_number' => $this->accountNumber, 'opening_balance' => (float) $this->openingBalance,
                'branch_id' => $this->accountBranchId,
            ]);
            $this->message = 'Cash/bank account created with its own ledger account.';
            $this->reset(['accountName', 'accountNumber', 'openingBalance']);
        } catch (ValidationException|AuthorizationException $e) {
            if ($e instanceof ValidationException) {
                $this->surface($e);
            } else {
                $this->addError('permission', $e->getMessage());
            }
        }
    }

    public function recordTransaction(CashBankService $service): void
    {
        try {
            $data = [
                'cash_bank_account_id' => $this->txnAccountId, 'amount' => (float) $this->txnAmount,
                'transaction_date' => $this->txnDate, 'reference' => $this->txnReference,
                'description' => $this->txnDescription, 'counterpart_account_id' => $this->txnCounterpartId,
                'customer_id' => $this->txnCustomerId, 'supplier_id' => $this->txnSupplierId,
            ];
            match ($this->txnType) {
                'deposit' => $service->deposit($this->tenant(), auth()->user(), $data),
                'withdrawal' => $service->withdraw($this->tenant(), auth()->user(), $data),
                'receipt' => $service->receiptVoucher($this->tenant(), auth()->user(), $data),
                'payment' => $service->paymentVoucher($this->tenant(), auth()->user(), $data),
                'advance_in' => $service->recordCustomerAdvance($this->tenant(), auth()->user(), $data),
                'advance_out' => $service->recordSupplierAdvance($this->tenant(), auth()->user(), $data),
                default => throw ValidationException::withMessages(['txnType' => 'Unknown transaction type.']),
            };
            $this->message = 'Transaction recorded and journal posted.';
            $this->reset(['txnAmount', 'txnReference', 'txnDescription']);
            $this->resetPage();
        } catch (ValidationException|AuthorizationException $e) {
            if ($e instanceof ValidationException) {
                $this->surface($e);
            } else {
                $this->addError('permission', $e->getMessage());
            }
        }
    }

    public function transfer(CashBankService $service): void
    {
        try {
            $service->transfer($this->tenant(), auth()->user(), [
                'from_account_id' => $this->txnAccountId, 'to_account_id' => $this->toAccountId,
                'amount' => (float) $this->txnAmount, 'transaction_date' => $this->txnDate,
                'reference' => $this->txnReference, 'description' => $this->txnDescription,
            ]);
            $this->message = 'Transfer recorded. No income or expense was created.';
            $this->reset(['txnAmount', 'txnReference', 'txnDescription']);
        } catch (ValidationException|AuthorizationException $e) {
            if ($e instanceof ValidationException) {
                $this->surface($e);
            } else {
                $this->addError('permission', $e->getMessage());
            }
        }
    }

    public function reconcile(CashBankService $service): void
    {
        try {
            $account = CashBankAccount::where('tenant_id', $this->tenant()->id)->findOrFail($this->reconcileAccountId);
            $rec = $service->reconcile($this->tenant(), auth()->user(), $account, [
                'statement_balance' => (float) $this->statementBalance, 'statement_date' => $this->statementDate,
                'notes' => $this->reconcileNotes,
            ]);
            $this->message = 'Reconciled. Book ৳'.number_format((float) $rec->book_balance, 2).', statement ৳'.number_format((float) $rec->statement_balance, 2).', difference ৳'.number_format((float) $rec->difference, 2).'.';
        } catch (ValidationException|AuthorizationException $e) {
            if ($e instanceof ValidationException) {
                $this->surface($e);
            } else {
                $this->addError('permission', $e->getMessage());
            }
        }
    }

    public function render(CashBankService $service)
    {
        $tenant = $this->tenant();
        $accounts = $service->accountsQuery($tenant)->get();
        $balances = [];
        foreach ($accounts as $account) {
            $balances[$account->id] = $service->balance($account);
        }
        $transactions = $service->transactionsQuery($tenant, [
            'type' => $this->txnFilter, 'cash_bank_account_id' => $this->txnAccountFilter,
        ])->paginate(15);
        $customers = Customer::where('tenant_id', $tenant->id)->orderBy('name')->get();
        $suppliers = Supplier::where('tenant_id', $tenant->id)->orderBy('name')->get();
        $glAccounts = \App\Models\Account::where('tenant_id', $tenant->id)->where('is_active', true)->orderBy('code')->get();
        $branches = \App\Models\Branch::where('tenant_id', $tenant->id)->orderBy('name')->get();

        return view('livewire.tenant.cash-bank-manager', [
            'accounts' => $accounts, 'balances' => $balances, 'transactions' => $transactions,
            'customers' => $customers, 'suppliers' => $suppliers, 'glAccounts' => $glAccounts, 'branches' => $branches,
        ]);
    }
}
