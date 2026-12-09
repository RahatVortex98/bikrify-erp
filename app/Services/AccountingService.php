<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AccountingPeriod;
use App\Models\AccountMapping;
use App\Models\CashBankAccount;
use App\Models\Customer;
use App\Models\ExpenseCategory;
use App\Models\FiscalYear;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Supplier;
use App\Models\TaxRate;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Chart of Accounts, fiscal years/periods, account mappings and opening
 * balances. Every tenant gets the default chart (Bangladesh defaults,
 * BDT) at registration; tenants may add custom accounts. System
 * accounts are protected from deletion. No package names are hardcoded:
 * access is gated by the entitlement engine in the calling code.
 */
final class AccountingService
{
    public function __construct(private EntitlementService $entitlements) {}

    /** [code, name, type, normal, parent code, mapping key] */
    public const DEFAULT_ACCOUNTS = [
        ['1000', 'Assets', Account::ASSET, 'debit', null, null],
        ['1010', 'Cash in Hand', Account::ASSET, 'debit', '1000', AccountMapping::CASH],
        ['1020', 'Bank Accounts', Account::ASSET, 'debit', '1000', AccountMapping::BANK],
        ['1030', 'Accounts Receivable', Account::ASSET, 'debit', '1000', AccountMapping::ACCOUNTS_RECEIVABLE],
        ['1040', 'Inventory', Account::ASSET, 'debit', '1000', AccountMapping::INVENTORY],
        ['1050', 'Fixed Assets', Account::ASSET, 'debit', '1000', null],
        ['1060', 'Other Current Assets', Account::ASSET, 'debit', '1000', null],
        ['2000', 'Liabilities', Account::LIABILITY, 'credit', null, null],
        ['2010', 'Accounts Payable', Account::LIABILITY, 'credit', '2000', AccountMapping::ACCOUNTS_PAYABLE],
        ['2020', 'Customer Advances', Account::LIABILITY, 'credit', '2000', AccountMapping::CUSTOMER_ADVANCES],
        ['2030', 'Supplier Advances', Account::LIABILITY, 'credit', '2000', AccountMapping::SUPPLIER_ADVANCES],
        ['2040', 'Loans Payable', Account::LIABILITY, 'credit', '2000', null],
        ['2050', 'VAT / Tax Payable', Account::LIABILITY, 'credit', '2000', AccountMapping::VAT_PAYABLE],
        ['2060', 'Other Liabilities', Account::LIABILITY, 'credit', '2000', null],
        ['3000', 'Equity', Account::EQUITY, 'credit', null, null],
        ['3010', 'Owner Capital', Account::EQUITY, 'credit', '3000', null],
        ['3020', 'Retained Earnings', Account::EQUITY, 'credit', '3000', AccountMapping::RETAINED_EARNINGS],
        ['3030', 'Owner Drawings', Account::EQUITY, 'debit', '3000', null],
        ['4000', 'Income', Account::INCOME, 'credit', null, null],
        ['4010', 'Sales Revenue', Account::INCOME, 'credit', '4000', AccountMapping::SALES_REVENUE],
        ['4020', 'Sales Return', Account::INCOME, 'debit', '4000', AccountMapping::SALES_RETURN],
        ['4030', 'Other Income', Account::INCOME, 'credit', '4000', AccountMapping::OTHER_INCOME],
        ['5000', 'Expenses', Account::EXPENSE, 'debit', null, null],
        ['5010', 'Cost of Goods Sold', Account::EXPENSE, 'debit', '5000', AccountMapping::COGS],
        ['5020', 'Rent', Account::EXPENSE, 'debit', '5000', null],
        ['5030', 'Salaries', Account::EXPENSE, 'debit', '5000', null],
        ['5040', 'Utilities', Account::EXPENSE, 'debit', '5000', null],
        ['5050', 'Transportation', Account::EXPENSE, 'debit', '5000', null],
        ['5060', 'Marketing', Account::EXPENSE, 'debit', '5000', null],
        ['5070', 'Office Expenses', Account::EXPENSE, 'debit', '5000', null],
        ['5080', 'Purchase-related Expenses', Account::EXPENSE, 'debit', '5000', null],
        ['5090', 'Other Expenses', Account::EXPENSE, 'debit', '5000', null],
    ];

    public const MAPPING_DEFAULTS = [
        AccountMapping::CASH => '1010',
        AccountMapping::BANK => '1020',
        AccountMapping::ACCOUNTS_RECEIVABLE => '1030',
        AccountMapping::INVENTORY => '1040',
        AccountMapping::ACCOUNTS_PAYABLE => '2010',
        AccountMapping::CUSTOMER_ADVANCES => '2020',
        AccountMapping::SUPPLIER_ADVANCES => '2030',
        AccountMapping::VAT_PAYABLE => '2050',
        AccountMapping::RETAINED_EARNINGS => '3020',
        AccountMapping::SALES_REVENUE => '4010',
        AccountMapping::SALES_RETURN => '4020',
        AccountMapping::OTHER_INCOME => '4030',
        AccountMapping::COGS => '5010',
        AccountMapping::CASH_SHORTAGE_EXPENSE => '5090',
        AccountMapping::CASH_OVERAGE_INCOME => '4030',
        AccountMapping::OPENING_BALANCE_EQUITY => '3020',
    ];

    // ------------------------------------------------------------------
    // Initialization (idempotent)
    // ------------------------------------------------------------------

    public function ensureChartOfAccounts(Tenant $tenant): void
    {
        if (Account::where('tenant_id', $tenant->id)->exists()) {
            $this->ensureFiscalYear($tenant);
            $this->ensureMappings($tenant);

            return;
        }

        DB::transaction(function () use ($tenant): void {
            $byCode = [];
            foreach (self::DEFAULT_ACCOUNTS as [$code, $name, $type, $normal, $parentCode, $mapping]) {
                $account = Account::create([
                    'tenant_id' => $tenant->id,
                    'parent_id' => $parentCode ? $byCode[$parentCode]->id : null,
                    'code' => $code, 'name' => $name, 'type' => $type,
                    'normal_balance' => $normal, 'is_system' => true, 'is_active' => true,
                ]);
                $byCode[$code] = $account;
            }
            $this->ensureMappings($tenant);
            $this->ensureFiscalYear($tenant);

            CashBankAccount::firstOrCreate(
                ['tenant_id' => $tenant->id, 'name' => 'Cash in Hand'],
                ['account_id' => $byCode['1010']->id, 'type' => CashBankAccount::CASH, 'provider' => 'cash', 'is_active' => true],
            );
            CashBankAccount::firstOrCreate(
                ['tenant_id' => $tenant->id, 'name' => 'Bank Account'],
                ['account_id' => $byCode['1020']->id, 'type' => CashBankAccount::BANK, 'provider' => 'bank', 'is_active' => true],
            );
            foreach ([
                ['Rent', '5020'], ['Salaries', '5030'], ['Utilities', '5040'],
                ['Transportation', '5050'], ['Marketing', '5060'],
                ['Office Expenses', '5070'], ['Other Expenses', '5090'],
            ] as [$name, $code]) {
                ExpenseCategory::firstOrCreate(
                    ['tenant_id' => $tenant->id, 'name' => $name],
                    ['account_id' => $byCode[$code]->id, 'is_active' => true],
                );
            }
            TaxRate::firstOrCreate(
                ['tenant_id' => $tenant->id, 'name' => 'VAT 15%'],
                ['rate' => 15, 'account_id' => $byCode['2050']->id,
                    'effective_from' => now()->toDateString(), 'is_active' => true],
            );
        });
    }

    private function ensureMappings(Tenant $tenant): void
    {
        foreach (self::MAPPING_DEFAULTS as $key => $code) {
            $account = Account::where('tenant_id', $tenant->id)->where('code', $code)->first();
            if ($account) {
                AccountMapping::firstOrCreate(
                    ['tenant_id' => $tenant->id, 'key' => $key, 'branch_id' => 0],
                    ['account_id' => $account->id],
                );
            }
        }
        // Shortage/overage mappings share the defaults above.
        AccountMapping::firstOrCreate(
            ['tenant_id' => $tenant->id, 'key' => AccountMapping::CASH_SHORTAGE_EXPENSE, 'branch_id' => 0],
            ['account_id' => Account::where('tenant_id', $tenant->id)->where('code', '5090')->first()?->id],
        );
        AccountMapping::firstOrCreate(
            ['tenant_id' => $tenant->id, 'key' => AccountMapping::CASH_OVERAGE_INCOME, 'branch_id' => 0],
            ['account_id' => Account::where('tenant_id', $tenant->id)->where('code', '4030')->first()?->id],
        );
    }

    /** Bangladesh fiscal year: 1 July – 30 June, covering today. */
    public function ensureFiscalYear(Tenant $tenant): FiscalYear
    {
        $today = now()->toDateString();
        $existing = FiscalYear::where('tenant_id', $tenant->id)
            ->where('start_date', '<=', $today)->where('end_date', '>=', $today)->first();
        if ($existing) {
            return $existing;
        }

        $year = (int) now()->format('Y');
        $startYear = (int) now()->format('m') >= 7 ? $year : $year - 1;
        $start = sprintf('%04d-07-01', $startYear);
        $end = sprintf('%04d-06-30', $startYear + 1);

        return DB::transaction(function () use ($tenant, $start, $end, $startYear): FiscalYear {
            $fy = FiscalYear::firstOrCreate(
                ['tenant_id' => $tenant->id, 'start_date' => $start, 'end_date' => $end],
                ['name' => 'FY '.($startYear).'-'.substr((string) ($startYear + 1), 2), 'status' => FiscalYear::OPEN, 'is_default' => true],
            );
            $cursor = \Carbon\Carbon::parse($start);
            while ($cursor->toDateString() <= $end) {
                AccountingPeriod::firstOrCreate(
                    ['tenant_id' => $tenant->id, 'fiscal_year_id' => $fy->id, 'start_date' => $cursor->copy()->startOfMonth()->toDateString()],
                    ['name' => $cursor->format('F Y'), 'end_date' => $cursor->copy()->endOfMonth()->toDateString(), 'status' => AccountingPeriod::OPEN],
                );
                $cursor->addMonth();
            }

            return $fy;
        });
    }

    // ------------------------------------------------------------------
    // Mappings
    // ------------------------------------------------------------------

    /**
     * @throws ValidationException when the mapping (or its account) is missing.
     * Failing safely here is what keeps a broken mapping from silently
     * dropping an automatic journal entry.
     */
    public function mappingAccount(Tenant $tenant, string $key, int $branchId = 0): Account
    {
        $this->ensureChartOfAccounts($tenant);
        $mapping = AccountMapping::where('tenant_id', $tenant->id)->where('key', $key)
            ->whereIn('branch_id', [$branchId, 0])->orderByDesc('branch_id')->first();
        $account = $mapping?->account;
        if (! $account || ! $account->is_active) {
            throw ValidationException::withMessages(['account_mapping' => "Accounting is not set up for '{$key}'. Ask an admin to map an account for it in Accounting Settings before completing this transaction."]);
        }

        return $account;
    }

    public function setMapping(Tenant $tenant, User $actor, string $key, int $accountId, int $branchId = 0): AccountMapping
    {
        $this->requirePermission($actor, 'accounting.accounts.manage');
        if (! in_array($key, AccountMapping::KEYS, true)) {
            throw ValidationException::withMessages(['key' => 'Unknown account mapping key.']);
        }
        $account = Account::where('tenant_id', $tenant->id)->findOrFail($accountId);
        $mapping = AccountMapping::updateOrCreate(
            ['tenant_id' => $tenant->id, 'key' => $key, 'branch_id' => $branchId],
            ['account_id' => $account->id],
        );
        AuditService::log('accounting.mapping_changed', $tenant->id, $actor, AccountMapping::class, $mapping->id, null, ['key' => $key, 'account_id' => $account->id, 'branch_id' => $branchId]);

        return $mapping;
    }

    // ------------------------------------------------------------------
    // Periods
    // ------------------------------------------------------------------

    /** @throws ValidationException when no open period covers the date. */
    public function assertPeriodOpen(Tenant $tenant, string $date): AccountingPeriod
    {
        $this->ensureFiscalYear($tenant);
        $period = AccountingPeriod::where('tenant_id', $tenant->id)
            ->where('start_date', '<=', $date)->where('end_date', '>=', $date)->first();
        if (! $period) {
            throw ValidationException::withMessages(['entry_date' => "No accounting period covers {$date}. Create a fiscal year covering this date before posting."]);
        }
        if ($period->isLocked()) {
            throw ValidationException::withMessages(['entry_date' => "The accounting period {$period->name} is locked. Postings into locked periods are not allowed."]);
        }

        return $period;
    }

    public function createFiscalYear(Tenant $tenant, User $actor, array $data): FiscalYear
    {
        $this->requirePermission($actor, 'accounting.periods.manage');
        $start = $data['start_date'];
        $end = $data['end_date'];
        if ($start >= $end) {
            throw ValidationException::withMessages(['end_date' => 'Fiscal year end date must be after the start date.']);
        }
        if (FiscalYear::where('tenant_id', $tenant->id)->where('start_date', $start)->exists()) {
            throw ValidationException::withMessages(['start_date' => 'A fiscal year already starts on this date.']);
        }

        return DB::transaction(function () use ($tenant, $actor, $data, $start, $end) {
            $fy = FiscalYear::create([
                'tenant_id' => $tenant->id, 'name' => trim((string) $data['name']),
                'start_date' => $start, 'end_date' => $end, 'status' => FiscalYear::OPEN, 'is_default' => false,
            ]);
            $cursor = \Carbon\Carbon::parse($start);
            while ($cursor->toDateString() <= $end) {
                AccountingPeriod::create([
                    'tenant_id' => $tenant->id, 'fiscal_year_id' => $fy->id,
                    'name' => $cursor->format('F Y'), 'start_date' => $cursor->copy()->startOfMonth()->toDateString(),
                    'end_date' => $cursor->copy()->endOfMonth()->toDateString(), 'status' => AccountingPeriod::OPEN,
                ]);
                $cursor->addMonth();
            }
            AuditService::log('accounting.fiscal_year_created', $tenant->id, $actor, FiscalYear::class, $fy->id, null, ['name' => $fy->name]);

            return $fy;
        });
    }

    public function lockPeriod(AccountingPeriod $period, User $actor): AccountingPeriod
    {
        $this->requirePermission($actor, 'accounting.periods.manage');
        $period->update(['status' => AccountingPeriod::LOCKED]);
        AuditService::log('accounting.period_locked', $period->tenant_id, $actor, AccountingPeriod::class, $period->id, null, ['name' => $period->name]);

        return $period->fresh();
    }

    public function unlockPeriod(AccountingPeriod $period, User $actor): AccountingPeriod
    {
        $this->requirePermission($actor, 'accounting.periods.manage');
        $period->update(['status' => AccountingPeriod::OPEN]);
        AuditService::log('accounting.period_unlocked', $period->tenant_id, $actor, AccountingPeriod::class, $period->id, null, ['name' => $period->name]);

        return $period->fresh();
    }

    public function closeFiscalYear(FiscalYear $fy, User $actor): FiscalYear
    {
        $this->requirePermission($actor, 'accounting.periods.manage');
        $fy->periods()->update(['status' => AccountingPeriod::LOCKED]);
        $fy->update(['status' => FiscalYear::CLOSED]);
        AuditService::log('accounting.fiscal_year_closed', $fy->tenant_id, $actor, FiscalYear::class, $fy->id, null, ['name' => $fy->name]);

        return $fy->fresh();
    }

    // ------------------------------------------------------------------
    // Chart of Accounts management
    // ------------------------------------------------------------------

    public function createAccount(Tenant $tenant, User $actor, array $data): Account
    {
        $this->requirePermission($actor, 'accounting.accounts.manage');
        $type = $data['type'] ?? '';
        if (! in_array($type, Account::TYPES, true)) {
            throw ValidationException::withMessages(['type' => 'Invalid account type.']);
        }
        $code = strtoupper(trim((string) ($data['code'] ?? '')));
        if ($code === '') {
            throw ValidationException::withMessages(['code' => 'Account code is required.']);
        }
        if (Account::where('tenant_id', $tenant->id)->whereRaw('upper(code) = ?', [$code])->exists()) {
            throw ValidationException::withMessages(['code' => 'This account code is already used in your business.']);
        }
        $parent = null;
        if (! empty($data['parent_id'])) {
            $parent = Account::where('tenant_id', $tenant->id)->findOrFail((int) $data['parent_id']);
            if ($parent->type !== $type) {
                throw ValidationException::withMessages(['parent_id' => 'A parent account must have the same account type.']);
            }
        }
        $account = Account::create([
            'tenant_id' => $tenant->id, 'parent_id' => $parent?->id, 'code' => $code,
            'name' => trim((string) $data['name']), 'type' => $type,
            'normal_balance' => $data['normal_balance'] ?? ($type === Account::ASSET || $type === Account::EXPENSE ? 'debit' : 'credit'),
            'description' => $data['description'] ?? null, 'is_system' => false, 'is_active' => true,
        ]);
        AuditService::log('accounting.account_created', $tenant->id, $actor, Account::class, $account->id, null, ['code' => $code, 'name' => $account->name]);

        return $account;
    }

    public function updateAccount(Account $account, User $actor, array $data): Account
    {
        $this->requirePermission($actor, 'accounting.accounts.manage');
        if ($account->is_system && isset($data['code']) && strtoupper(trim((string) $data['code'])) !== $account->code) {
            throw ValidationException::withMessages(['code' => 'System account codes cannot be changed.']);
        }
        if (isset($data['code'])) {
            $code = strtoupper(trim((string) $data['code']));
            if (Account::where('tenant_id', $account->tenant_id)->where('id', '!=', $account->id)->whereRaw('upper(code) = ?', [$code])->exists()) {
                throw ValidationException::withMessages(['code' => 'This account code is already used in your business.']);
            }
            $data['code'] = $code;
        }
        if (array_key_exists('parent_id', $data)) {
            $parentId = $data['parent_id'] ? (int) $data['parent_id'] : null;
            if ($parentId === $account->id || ($parentId && $this->isDescendantOf($account, $parentId))) {
                throw ValidationException::withMessages(['parent_id' => 'A parent account cannot be the account itself or one of its children.']);
            }
            if ($parentId) {
                $parent = Account::where('tenant_id', $account->tenant_id)->findOrFail($parentId);
                if ($parent->type !== $account->type) {
                    throw ValidationException::withMessages(['parent_id' => 'A parent account must have the same account type.']);
                }
            }
            $data['parent_id'] = $parentId;
        }
        if ($account->is_system && isset($data['is_active']) && ! (bool) $data['is_active']) {
            throw ValidationException::withMessages(['is_active' => 'System accounts cannot be deactivated.']);
        }
        // Whitelist: tenant ownership, system flag and account type are
        // immutable through this endpoint and must never come from input.
        $data = array_intersect_key($data, array_flip(['code', 'name', 'description', 'parent_id', 'is_active', 'normal_balance']));
        $before = $account->only(['code', 'name', 'is_active']);
        $account->update($data);
        AuditService::log('accounting.account_updated', $account->tenant_id, $actor, Account::class, $account->id, $before, $account->fresh()->only(['code', 'name', 'is_active']));

        return $account->fresh();
    }

    public function deleteAccount(Account $account, User $actor): void
    {
        $this->requirePermission($actor, 'accounting.accounts.manage');
        if ($account->is_system) {
            throw ValidationException::withMessages(['account' => 'System accounts cannot be deleted.']);
        }
        if ($account->children()->exists()) {
            throw ValidationException::withMessages(['account' => 'This account has child accounts. Delete or move them first.']);
        }
        if (JournalLine::where('tenant_id', $account->tenant_id)->where('account_id', $account->id)->exists()) {
            throw ValidationException::withMessages(['account' => 'This account has journal entries and cannot be deleted. Deactivate it instead.']);
        }
        if (AccountMapping::where('tenant_id', $account->tenant_id)->where('account_id', $account->id)->exists()) {
            throw ValidationException::withMessages(['account' => 'This account is used by an account mapping. Change the mapping first.']);
        }
        $before = $account->only(['code', 'name']);
        $account->delete();
        AuditService::log('accounting.account_deleted', $account->tenant_id, $actor, Account::class, $account->id, $before, null);
    }

    private function isDescendantOf(Account $account, int $candidateParentId): bool
    {
        $current = Account::where('tenant_id', $account->tenant_id)->find($candidateParentId);
        while ($current) {
            if ($current->id === $account->id) {
                return true;
            }
            $current = $current->parent_id ? Account::find($current->parent_id) : null;
        }

        return false;
    }

    // ------------------------------------------------------------------
    // Opening balances & advances (GL is the source of truth)
    // ------------------------------------------------------------------

    /**
     * Post a customer/supplier opening balance once (idempotent per party).
     * Customer: Dr AR / Cr Retained Earnings. Supplier: Dr Retained
     * Earnings / Cr AP. The operational opening_balance fields remain the
     * detail; the GL holds the financial truth and must reconcile.
     */
    public function postPartyOpeningBalance(Tenant $tenant, User $actor, Customer|Supplier $party, float $amount, JournalService $journals): ?JournalEntry
    {
        if (abs($amount) < 0.005) {
            return null;
        }
        // Opening balances only enter the GL when the tenant's
        // subscription includes accounting; otherwise the operational
        // opening_balance field is the only record.
        if (! $this->entitlements->moduleEnabled($tenant, 'accounting')) {
            return null;
        }
        $kind = $party instanceof Customer ? 'customer' : 'supplier';
        $key = "opening:{$kind}:".$party->id;
        if (JournalEntry::where('tenant_id', $tenant->id)->where('idempotency_key', $key)->exists()) {
            return JournalEntry::where('tenant_id', $tenant->id)->where('idempotency_key', $key)->first();
        }
        $equity = $this->mappingAccount($tenant, AccountMapping::OPENING_BALANCE_EQUITY);
        if ($party instanceof Customer) {
            $ar = $this->mappingAccount($tenant, AccountMapping::ACCOUNTS_RECEIVABLE);
            $lines = [
                ['account_id' => $ar->id, 'debit' => $amount, 'credit' => 0, 'customer_id' => $party->id, 'description' => 'Opening balance: '.$party->name],
                ['account_id' => $equity->id, 'debit' => 0, 'credit' => $amount, 'description' => 'Opening balance: '.$party->name],
            ];
        } else {
            $ap = $this->mappingAccount($tenant, AccountMapping::ACCOUNTS_PAYABLE);
            $lines = [
                ['account_id' => $equity->id, 'debit' => $amount, 'credit' => 0, 'description' => 'Opening balance: '.$party->name],
                ['account_id' => $ap->id, 'debit' => 0, 'credit' => $amount, 'supplier_id' => $party->id, 'description' => 'Opening balance: '.$party->name],
            ];
        }

        return $journals->postOnce($tenant, $actor, [
            'entry_date' => $party->created_at?->toDateString() ?? now()->toDateString(),
            'type' => JournalEntry::OPENING,
            'description' => 'Opening balance for '.$party->name,
            'lines' => $lines,
        ], $key);
    }

    /**
     * Post a change to a party's opening balance (delta). Positive delta
     * follows the opening-balance direction; negative delta reverses it.
     * The deterministic key makes repeating the same edit idempotent.
     */
    public function postOpeningBalanceDelta(Tenant $tenant, User $actor, Customer|Supplier $party, float $old, float $new, JournalService $journals): ?JournalEntry
    {
        $delta = round($new - $old, 2);
        if (abs($delta) < 0.005 || ! $this->entitlements->moduleEnabled($tenant, 'accounting')) {
            return null;
        }
        $kind = $party instanceof Customer ? 'customer' : 'supplier';
        $key = "opening-delta:{$kind}:".$party->id.':'.$old.':'.$new;
        if (JournalEntry::where('tenant_id', $tenant->id)->where('idempotency_key', $key)->exists()) {
            return JournalEntry::where('tenant_id', $tenant->id)->where('idempotency_key', $key)->first();
        }
        $equity = $this->mappingAccount($tenant, AccountMapping::OPENING_BALANCE_EQUITY);
        $abs = abs($delta);
        if ($party instanceof Customer) {
            $ar = $this->mappingAccount($tenant, AccountMapping::ACCOUNTS_RECEIVABLE);
            $lines = $delta > 0
                ? [['account_id' => $ar->id, 'debit' => $abs, 'credit' => 0, 'customer_id' => $party->id, 'description' => 'Opening balance change: '.$party->name],
                   ['account_id' => $equity->id, 'debit' => 0, 'credit' => $abs, 'description' => 'Opening balance change: '.$party->name]]
                : [['account_id' => $equity->id, 'debit' => $abs, 'credit' => 0, 'description' => 'Opening balance change: '.$party->name],
                   ['account_id' => $ar->id, 'debit' => 0, 'credit' => $abs, 'customer_id' => $party->id, 'description' => 'Opening balance change: '.$party->name]];
        } else {
            $ap = $this->mappingAccount($tenant, AccountMapping::ACCOUNTS_PAYABLE);
            $lines = $delta > 0
                ? [['account_id' => $equity->id, 'debit' => $abs, 'credit' => 0, 'description' => 'Opening balance change: '.$party->name],
                   ['account_id' => $ap->id, 'debit' => 0, 'credit' => $abs, 'supplier_id' => $party->id, 'description' => 'Opening balance change: '.$party->name]]
                : [['account_id' => $ap->id, 'debit' => $abs, 'credit' => 0, 'supplier_id' => $party->id, 'description' => 'Opening balance change: '.$party->name],
                   ['account_id' => $equity->id, 'debit' => 0, 'credit' => $abs, 'description' => 'Opening balance change: '.$party->name]];
        }

        return $journals->postOnce($tenant, $actor, [
            'entry_date' => now()->toDateString(), 'type' => JournalEntry::OPENING,
            'description' => 'Opening balance change for '.$party->name, 'lines' => $lines,
        ], $key);
    }

    /** Unused customer advance credit: credits less debits on the advances account for this customer. */
    public function customerAdvanceBalance(Tenant $tenant, Customer $customer): float
    {
        return $this->advanceBalance($tenant, AccountMapping::CUSTOMER_ADVANCES, 'customer_id', $customer->id);
    }

    public function supplierAdvanceBalance(Tenant $tenant, Supplier $supplier): float
    {
        return $this->advanceBalance($tenant, AccountMapping::SUPPLIER_ADVANCES, 'supplier_id', $supplier->id);
    }

    private function advanceBalance(Tenant $tenant, string $mappingKey, string $dimension, int $partyId): float
    {
        $account = AccountMapping::where('tenant_id', $tenant->id)->where('key', $mappingKey)->where('branch_id', 0)->first()?->account;
        if (! $account) {
            return 0.0;
        }
        $credit = (float) JournalLine::where('tenant_id', $tenant->id)->where('account_id', $account->id)
            ->where($dimension, $partyId)->whereHas('entry', fn ($q) => $q->where('status', JournalEntry::POSTED))->sum('credit');
        $debit = (float) JournalLine::where('tenant_id', $tenant->id)->where('account_id', $account->id)
            ->where($dimension, $partyId)->whereHas('entry', fn ($q) => $q->where('status', JournalEntry::POSTED))->sum('debit');
        if ($mappingKey === AccountMapping::CUSTOMER_ADVANCES) {
            return round($credit - $debit, 2);
        }

        // Supplier advances are a debit-normal asset-style balance here:
        // debits (advance paid out) less credits (advance applied).
        return round($debit - $credit, 2);
    }

    // ------------------------------------------------------------------
    // Permissions
    // ------------------------------------------------------------------

    /** Owners/admins may manage accounting; other staff need the named role permission. */
    public function requirePermission(User $actor, string $permissionKey): void
    {
        if ($actor->canManageTenant() || $actor->hasPermission($permissionKey)) {
            return;
        }
        throw new AuthorizationException('You do not have permission to perform this accounting action.');
    }
}
