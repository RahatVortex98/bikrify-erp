<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\BankReconciliation;
use App\Models\CashBankAccount;
use App\Models\CashBankTransaction;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cash and bank management. Balances are computed from the General
 * Ledger lines of each account's linked CoA account (opening balance
 * included) — there is no second balance system. Every transaction
 * posts exactly one journal entry; transfers post one entry for both
 * legs and never create income or expenses. No bank, bKash or Nagad
 * API integration is claimed: all transactions are manual records.
 */
final class CashBankService
{
    public function __construct(
        private AccountingService $accounting,
        private JournalService $journals,
        private AccountingPostingService $posting,
        private EntitlementService $entitlements,
    ) {}

    private function requireBankModule(Tenant $tenant): void
    {
        if (! $this->entitlements->moduleEnabled($tenant, 'accounting')) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Cash and bank management requires the accounting module.');
        }
    }

    // ------------------------------------------------------------------
    // Accounts
    // ------------------------------------------------------------------

    public function createAccount(Tenant $tenant, User $actor, array $data): CashBankAccount
    {
        $this->accounting->requirePermission($actor, 'accounting.bank.manage');
        $type = $data['type'] ?? CashBankAccount::CASH;
        if (! in_array($type, [CashBankAccount::CASH, CashBankAccount::BANK], true)) {
            throw ValidationException::withMessages(['type' => 'Account type must be cash or bank.']);
        }
        $parentCode = $type === CashBankAccount::CASH ? '1010' : '1020';
        $parent = Account::where('tenant_id', $tenant->id)->where('code', $parentCode)->firstOrFail();

        return DB::transaction(function () use ($tenant, $actor, $data, $type, $parent) {
            $code = $this->nextChildCode($tenant, $parent);
            $account = Account::create([
                'tenant_id' => $tenant->id, 'parent_id' => $parent->id, 'code' => $code,
                'name' => trim((string) $data['name']), 'type' => Account::ASSET,
                'normal_balance' => 'debit', 'is_system' => false, 'is_active' => true,
            ]);
            $cashBank = CashBankAccount::create([
                'tenant_id' => $tenant->id, 'branch_id' => $data['branch_id'] ?? null,
                'account_id' => $account->id, 'name' => trim((string) $data['name']),
                'type' => $type, 'provider' => $data['provider'] ?? $type,
                'account_number' => $data['account_number'] ?? null,
                'opening_balance' => (float) ($data['opening_balance'] ?? 0), 'is_active' => true,
            ]);
            if ((float) $cashBank->opening_balance > 0) {
                $equity = $this->accounting->mappingAccount($tenant, AccountMapping::OPENING_BALANCE_EQUITY);
                $this->journals->postOnce($tenant, $actor, [
                    'entry_date' => now()->toDateString(), 'type' => JournalEntry::OPENING,
                    'description' => 'Opening balance: '.$cashBank->name,
                    'lines' => [
                        ['account_id' => $account->id, 'debit' => (float) $cashBank->opening_balance, 'credit' => 0, 'description' => 'Opening balance'],
                        ['account_id' => $equity->id, 'debit' => 0, 'credit' => (float) $cashBank->opening_balance, 'description' => 'Opening balance'],
                    ],
                ], 'cashbank-opening:'.$cashBank->id);
            }
            AuditService::log('cashbank.account_created', $tenant->id, $actor, CashBankAccount::class, $cashBank->id, null, ['name' => $cashBank->name]);

            return $cashBank;
        });
    }

    private function nextChildCode(Tenant $tenant, Account $parent): string
    {
        // Portable across SQLite and MySQL: fetch sibling codes and
        // parse the numeric suffix in PHP instead of a GLOB pattern.
        $codes = Account::where('tenant_id', $tenant->id)->where('parent_id', $parent->id)->pluck('code');
        $max = null;
        foreach ($codes as $code) {
            if (str_starts_with($code, $parent->code) && ctype_digit(substr($code, strlen($parent->code)))) {
                $max = $max === null ? (int) $code : max($max, (int) $code);
            }
        }
        if ($max !== null) {
            return (string) ($max + 1);
        }

        return $parent->code.'1';
    }

    /**
     * GL balance for the linked account. When an opening journal was
     * posted for this account it already carries the opening balance,
     * so the field is not added twice.
     */
    public function balance(CashBankAccount $cashBank, ?string $asOf = null): float
    {
        $net = (float) $this->journals->netMovement($cashBank->account, null, $asOf);
        $hasOpeningJournal = JournalEntry::where('tenant_id', $cashBank->tenant_id)
            ->where('idempotency_key', 'cashbank-opening:'.$cashBank->id)->exists();

        return round($hasOpeningJournal ? $net : (float) $cashBank->opening_balance + $net, 2);
    }

    public function accountsQuery(Tenant $tenant, array $filters = []): Builder
    {
        $query = CashBankAccount::where('tenant_id', $tenant->id)->with(['account', 'branch']);
        if (! empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }
        if (! empty($filters['branch_id'])) {
            $query->where('branch_id', (int) $filters['branch_id']);
        }

        return $query->orderBy('name');
    }

    // ------------------------------------------------------------------
    // Transactions
    // ------------------------------------------------------------------

    /** Owner puts money in: Dr Cash/Bank / Cr Owner Capital. */
    public function deposit(Tenant $tenant, User $actor, array $data): CashBankTransaction
    {
        return $this->record($tenant, $actor, CashBankTransaction::DEPOSIT, $data);
    }

    /** Owner takes money out: Dr Owner Drawings / Cr Cash/Bank. */
    public function withdraw(Tenant $tenant, User $actor, array $data): CashBankTransaction
    {
        return $this->record($tenant, $actor, CashBankTransaction::WITHDRAWAL, $data);
    }

    /** Generic receipt voucher: Dr Cash/Bank / Cr counterpart account. */
    public function receiptVoucher(Tenant $tenant, User $actor, array $data): CashBankTransaction
    {
        return $this->record($tenant, $actor, CashBankTransaction::RECEIPT, $data);
    }

    /** Generic payment voucher: Dr counterpart account / Cr Cash/Bank. */
    public function paymentVoucher(Tenant $tenant, User $actor, array $data): CashBankTransaction
    {
        return $this->record($tenant, $actor, CashBankTransaction::PAYMENT, $data);
    }

    /** Customer advance received: Dr Cash/Bank / Cr Customer Advances. */
    public function recordCustomerAdvance(Tenant $tenant, User $actor, array $data): CashBankTransaction
    {
        $customer = Customer::where('tenant_id', $tenant->id)->findOrFail((int) $data['customer_id']);

        return $this->record($tenant, $actor, CashBankTransaction::ADVANCE_IN, array_merge($data, ['customer_id' => $customer->id]));
    }

    /** Supplier advance paid: Dr Supplier Advances / Cr Cash/Bank. */
    public function recordSupplierAdvance(Tenant $tenant, User $actor, array $data): CashBankTransaction
    {
        $supplier = Supplier::where('tenant_id', $tenant->id)->findOrFail((int) $data['supplier_id']);

        return $this->record($tenant, $actor, CashBankTransaction::ADVANCE_OUT, array_merge($data, ['supplier_id' => $supplier->id]));
    }

    private function record(Tenant $tenant, User $actor, string $type, array $data): CashBankTransaction
    {
        $this->requireBankModule($tenant);
        $this->accounting->requirePermission($actor, 'accounting.bank.manage');
        $cashBank = CashBankAccount::where('tenant_id', $tenant->id)->findOrFail((int) $data['cash_bank_account_id']);
        $amount = (float) ($data['amount'] ?? 0);
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be greater than zero.']);
        }
        $date = $data['transaction_date'] ?? now()->toDateString();

        return DB::transaction(function () use ($tenant, $actor, $type, $data, $cashBank, $amount, $date) {
            if (! empty($data['idempotency_key'])) {
                $existing = CashBankTransaction::where('tenant_id', $tenant->id)->where('idempotency_key', $data['idempotency_key'])->first();
                if ($existing) {
                    return $existing;
                }
            }
            $counterpart = $this->counterpartAccount($tenant, $type, $data);
            $txn = CashBankTransaction::create([
                'tenant_id' => $tenant->id, 'cash_bank_account_id' => $cashBank->id,
                'type' => $type, 'amount' => $amount, 'transaction_date' => $date,
                'reference' => $data['reference'] ?? null, 'description' => $data['description'] ?? null,
                'customer_id' => $data['customer_id'] ?? null, 'supplier_id' => $data['supplier_id'] ?? null,
                'recorded_by' => $actor->id, 'idempotency_key' => $data['idempotency_key'] ?? null,
            ]);
            $cashLine = ['account_id' => $cashBank->account_id, 'branch_id' => $cashBank->branch_id, 'description' => $data['description'] ?? $type];
            $counterLine = ['account_id' => $counterpart->id, 'branch_id' => $cashBank->branch_id, 'description' => $data['description'] ?? $type];
            if (isset($data['customer_id'])) {
                $counterLine['customer_id'] = (int) $data['customer_id'];
                $cashLine['customer_id'] = (int) $data['customer_id'];
            }
            if (isset($data['supplier_id'])) {
                $counterLine['supplier_id'] = (int) $data['supplier_id'];
                $cashLine['supplier_id'] = (int) $data['supplier_id'];
            }
            $moneyIn = in_array($type, [CashBankTransaction::DEPOSIT, CashBankTransaction::RECEIPT, CashBankTransaction::ADVANCE_IN], true);
            $lines = $moneyIn
                ? [array_merge($cashLine, ['debit' => $amount, 'credit' => 0]), array_merge($counterLine, ['debit' => 0, 'credit' => $amount])]
                : [array_merge($counterLine, ['debit' => $amount, 'credit' => 0]), array_merge($cashLine, ['debit' => 0, 'credit' => $amount])];
            $journal = $this->posting->postCashBank($tenant, $actor, [
                'branch_id' => $cashBank->branch_id, 'entry_date' => $date,
                'type' => in_array($type, [CashBankTransaction::RECEIPT, CashBankTransaction::PAYMENT, CashBankTransaction::ADVANCE_IN, CashBankTransaction::ADVANCE_OUT], true) ? JournalEntry::PAYMENT : JournalEntry::TRANSFER,
                'source_type' => CashBankTransaction::class, 'source_id' => $txn->id,
                'description' => $data['description'] ?? ucfirst($type).' — '.$cashBank->name, 'lines' => $lines,
            ], 'cashbank:'.$txn->id);
            if ($journal) {
                $txn->update(['journal_entry_id' => $journal->id]);
            }
            AuditService::log('cashbank.transaction', $tenant->id, $actor, CashBankTransaction::class, $txn->id, null, ['type' => $type, 'amount' => $amount]);

            return $txn->fresh();
        });
    }

    private function counterpartAccount(Tenant $tenant, string $type, array $data): Account
    {
        if (! empty($data['counterpart_account_id'])) {
            return Account::where('tenant_id', $tenant->id)->findOrFail((int) $data['counterpart_account_id']);
        }
        return match ($type) {
            CashBankTransaction::DEPOSIT => $this->accountByCode($tenant, '3010'),
            CashBankTransaction::WITHDRAWAL => $this->accountByCode($tenant, '3030'),
            CashBankTransaction::ADVANCE_IN => $this->accounting->mappingAccount($tenant, AccountMapping::CUSTOMER_ADVANCES),
            CashBankTransaction::ADVANCE_OUT => $this->accounting->mappingAccount($tenant, AccountMapping::SUPPLIER_ADVANCES),
            CashBankTransaction::RECEIPT => $this->accounting->mappingAccount($tenant, AccountMapping::OTHER_INCOME),
            CashBankTransaction::PAYMENT => $this->accounting->mappingAccount($tenant, AccountMapping::ACCOUNTS_PAYABLE),
            default => throw ValidationException::withMessages(['type' => 'Unknown cash/bank transaction type.']),
        };
    }

    private function accountByCode(Tenant $tenant, string $code): Account
    {
        return Account::where('tenant_id', $tenant->id)->where('code', $code)->firstOrFail();
    }

    /** Transfer between two cash/bank accounts: one journal, two transaction legs, no income/expense. */
    public function transfer(Tenant $tenant, User $actor, array $data): array
    {
        $this->requireBankModule($tenant);
        $this->accounting->requirePermission($actor, 'accounting.bank.manage');
        $from = CashBankAccount::where('tenant_id', $tenant->id)->findOrFail((int) $data['from_account_id']);
        $to = CashBankAccount::where('tenant_id', $tenant->id)->findOrFail((int) $data['to_account_id']);
        if ($from->id === $to->id) {
            throw ValidationException::withMessages(['to_account_id' => 'Transfer destination must be a different account.']);
        }
        $amount = (float) ($data['amount'] ?? 0);
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be greater than zero.']);
        }
        $date = $data['transaction_date'] ?? now()->toDateString();

        return DB::transaction(function () use ($tenant, $actor, $from, $to, $amount, $date, $data) {
            if (! empty($data['idempotency_key'])) {
                $existing = CashBankTransaction::where('tenant_id', $tenant->id)->where('idempotency_key', $data['idempotency_key'])->first();
                if ($existing) {
                    $other = CashBankTransaction::where('tenant_id', $tenant->id)
                        ->where('counterpart_cash_bank_account_id', $existing->cash_bank_account_id)
                        ->where('idempotency_key', $data['idempotency_key'].':leg')->first();

                    return ['out' => $existing, 'in' => $other];
                }
            }
            $out = CashBankTransaction::create([
                'tenant_id' => $tenant->id, 'cash_bank_account_id' => $from->id,
                'counterpart_cash_bank_account_id' => $to->id, 'type' => CashBankTransaction::TRANSFER_OUT,
                'amount' => $amount, 'transaction_date' => $date, 'reference' => $data['reference'] ?? null,
                'description' => $data['description'] ?? 'Transfer to '.$to->name,
                'recorded_by' => $actor->id, 'idempotency_key' => $data['idempotency_key'] ?? null,
            ]);
            $in = CashBankTransaction::create([
                'tenant_id' => $tenant->id, 'cash_bank_account_id' => $to->id,
                'counterpart_cash_bank_account_id' => $from->id, 'type' => CashBankTransaction::TRANSFER_IN,
                'amount' => $amount, 'transaction_date' => $date, 'reference' => $data['reference'] ?? null,
                'description' => $data['description'] ?? 'Transfer from '.$from->name,
                'recorded_by' => $actor->id, 'idempotency_key' => ! empty($data['idempotency_key']) ? $data['idempotency_key'].':leg' : null,
            ]);
            $journal = $this->posting->postCashBank($tenant, $actor, [
                'branch_id' => $from->branch_id ?? $to->branch_id, 'entry_date' => $date, 'type' => JournalEntry::TRANSFER,
                'source_type' => CashBankTransaction::class, 'source_id' => $out->id,
                'description' => 'Transfer '.$from->name.' → '.$to->name,
                'lines' => [
                    ['account_id' => $to->account_id, 'branch_id' => $to->branch_id, 'debit' => $amount, 'credit' => 0, 'description' => 'Transfer in'],
                    ['account_id' => $from->account_id, 'branch_id' => $from->branch_id, 'debit' => 0, 'credit' => $amount, 'description' => 'Transfer out'],
                ],
            ], 'cashbank:'.$out->id.':transfer');
            if ($journal) {
                $out->update(['journal_entry_id' => $journal->id]);
                $in->update(['journal_entry_id' => $journal->id]);
            }
            AuditService::log('cashbank.transfer', $tenant->id, $actor, CashBankTransaction::class, $out->id, null, ['from' => $from->name, 'to' => $to->name, 'amount' => $amount]);

            return ['out' => $out->fresh(), 'in' => $in->fresh()];
        });
    }

    // ------------------------------------------------------------------
    // Reconciliation
    // ------------------------------------------------------------------

    public function reconcile(Tenant $tenant, User $actor, CashBankAccount $account, array $data): BankReconciliation
    {
        $this->requireBankModule($tenant);
        $this->accounting->requirePermission($actor, 'accounting.bank.manage');
        $statementBalance = (float) ($data['statement_balance'] ?? 0);
        $statementDate = $data['statement_date'] ?? now()->toDateString();

        return DB::transaction(function () use ($tenant, $actor, $account, $statementBalance, $statementDate, $data) {
            $book = $this->balance($account, $statementDate);
            $reconciliation = BankReconciliation::create([
                'tenant_id' => $tenant->id, 'cash_bank_account_id' => $account->id,
                'statement_date' => $statementDate, 'statement_balance' => $statementBalance,
                'book_balance' => $book, 'difference' => round($statementBalance - $book, 2),
                'notes' => $data['notes'] ?? null, 'reconciled_by' => $actor->id,
            ]);
            CashBankTransaction::where('tenant_id', $tenant->id)->where('cash_bank_account_id', $account->id)
                ->whereDate('transaction_date', '<=', $statementDate)->whereNull('reconciled_at')
                ->update(['reconciled_at' => now()]);
            AuditService::log('cashbank.reconciled', $tenant->id, $actor, BankReconciliation::class, $reconciliation->id, null, [
                'account' => $account->name, 'statement_balance' => $statementBalance, 'book_balance' => $book,
            ]);

            return $reconciliation;
        });
    }

    public function transactionsQuery(Tenant $tenant, array $filters = []): Builder
    {
        $query = CashBankTransaction::where('tenant_id', $tenant->id)->with(['cashBankAccount']);
        if (! empty($filters['cash_bank_account_id'])) {
            $query->where('cash_bank_account_id', (int) $filters['cash_bank_account_id']);
        }
        if (! empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('transaction_date', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('transaction_date', '<=', $filters['to']);
        }

        return $query->orderByDesc('transaction_date')->orderByDesc('id');
    }
}
