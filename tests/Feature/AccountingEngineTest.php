<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Branch;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AccountingService;
use App\Services\CashBankService;
use App\Services\ExpenseService;
use App\Services\FinancialReportService;
use App\Services\JournalService;
use App\Services\TenantService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class AccountingEngineTest extends TestCase
{
    use RefreshDatabase;

    private function setupTenant(string $plan = 'professional'): array
    {
        $this->seed(\Database\Seeders\PlatformSeeder::class);
        $suffix = substr(uniqid(), -6);
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Owner', 'email' => 'owner-'.$suffix.'@acme.test',
            'password' => 'password123', 'business_name' => 'Acme Traders '.$suffix,
            'industry_slug' => 'general_retail', 'plan_slug' => $plan,
        ]);
        $owner = $tenant->users()->firstOrFail();
        $owner->forceFill(['email_verified_at' => now()])->save();
        $branch = $tenant->branches()->firstOrFail();

        return [$tenant, $owner, $branch];
    }

    private function account(Tenant $tenant, string $code): Account
    {
        return Account::where('tenant_id', $tenant->id)->where('code', $code)->firstOrFail();
    }

    private function draftData(Tenant $tenant, array $overrides = []): array
    {
        return array_merge([
            'entry_date' => now()->toDateString(),
            'description' => 'Manual entry',
            'lines' => [
                ['account_id' => $this->account($tenant, '1010')->id, 'debit' => '500.00', 'credit' => '0.00'],
                ['account_id' => $this->account($tenant, '3010')->id, 'debit' => '0.00', 'credit' => '500.00'],
            ],
        ], $overrides);
    }

    private function postJournal(Tenant $tenant, User $owner, array $overrides = [], ?string $key = null): JournalEntry
    {
        $svc = app(JournalService::class);

        if ($key !== null) {
            return $svc->postOnce($tenant, $owner, $this->draftData($tenant, $overrides), $key);
        }

        return $svc->post($svc->createDraft($tenant, $owner, $this->draftData($tenant, $overrides)), $owner);
    }

    // ------------------------------------------------------------------
    // Chart of accounts
    // ------------------------------------------------------------------

    public function test_chart_of_accounts_initialized_on_registration(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();

        // 36 default accounts (34 from Phases 6–7 + Work in Progress 1080
        // and Scrap & Wastage Loss 5095 from Phase 9) and 22 mappings.
        $this->assertSame(36, Account::where('tenant_id', $tenant->id)->count());
        $this->assertSame(22, \App\Models\AccountMapping::where('tenant_id', $tenant->id)->count());
        $this->assertSame(12, \App\Models\AccountingPeriod::where('tenant_id', $tenant->id)->count());
        $this->assertNotNull(\App\Models\FiscalYear::where('tenant_id', $tenant->id)->first());
        $this->assertSame(2, \App\Models\CashBankAccount::where('tenant_id', $tenant->id)->count());
        $this->assertSame(1, \App\Models\TaxRate::where('tenant_id', $tenant->id)->count());
        // Default cash/bank accounts are active children of the mapped GL accounts.
        $cash = \App\Models\CashBankAccount::where('tenant_id', $tenant->id)->where('type', 'cash')->firstOrFail();
        $this->assertSame($this->account($tenant, '1010')->id, $cash->account_id);
    }

    public function test_duplicate_account_code_rejected_case_insensitive(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $svc = app(AccountingService::class);

        try {
            $svc->createAccount($tenant, $owner, [
                'code' => 'cash-1', 'name' => 'Cash A', 'type' => 'asset', 'normal_balance' => 'debit',
            ]);
        } catch (ValidationException $e) {
            $this->fail('First custom account creation failed: '.json_encode($e->errors()));
        }

        try {
            $svc->createAccount($tenant, $owner, [
                'code' => 'CASH-1', 'name' => 'Cash B', 'type' => 'asset', 'normal_balance' => 'debit',
            ]);
            $this->fail('Duplicate account code (case-insensitive) was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('code', $e->errors());
        }
    }

    public function test_parent_child_hierarchy_and_circular_prevention(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $svc = app(AccountingService::class);

        $child = $svc->createAccount($tenant, $owner, [
            'code' => '1011', 'name' => 'Petty Cash', 'type' => 'asset', 'normal_balance' => 'debit',
            'parent_id' => $this->account($tenant, '1010')->id,
        ]);
        $this->assertSame($this->account($tenant, '1010')->id, $child->parent_id);

        // Parent of a different type is rejected.
        try {
            $svc->createAccount($tenant, $owner, [
                'code' => '1012', 'name' => 'Wrong Parent', 'type' => 'asset', 'normal_balance' => 'debit',
                'parent_id' => $this->account($tenant, '2010')->id,
            ]);
            $this->fail('Cross-type parent was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('parent_id', $e->errors());
        }

        // Making the parent a child of its own child is circular.
        try {
            $svc->updateAccount($this->account($tenant, '1010'), $owner, ['parent_id' => $child->id]);
            $this->fail('Circular parent relationship was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('parent_id', $e->errors());
        }
    }

    public function test_system_account_protected(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $svc = app(AccountingService::class);
        $cash = $this->account($tenant, '1010');

        try {
            $svc->deleteAccount($cash, $owner);
            $this->fail('System account deletion was allowed.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('account', $e->errors());
        }

        try {
            $svc->updateAccount($cash, $owner, ['code' => '9999']);
            $this->fail('System account code change was allowed.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('code', $e->errors());
        }

        try {
            $svc->updateAccount($cash, $owner, ['is_active' => false]);
            $this->fail('System account deactivation was allowed.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('is_active', $e->errors());
        }
    }

    // ------------------------------------------------------------------
    // Journal engine invariants
    // ------------------------------------------------------------------

    public function test_balanced_journal_posts_and_balances_match(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $entry = $this->postJournal($tenant, $owner);

        $this->assertSame(JournalEntry::POSTED, $entry->status);
        $this->assertSame('500.00', $entry->totalDebit());
        $this->assertSame('500.00', $entry->totalCredit());
        $this->assertNotNull($entry->posted_at);
        $this->assertSame($owner->id, $entry->posted_by);
    }

    public function test_unbalanced_journal_rejected(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();

        try {
            $this->postJournal($tenant, $owner, ['lines' => [
                ['account_id' => $this->account($tenant, '1010')->id, 'debit' => '500.00', 'credit' => '0.00'],
                ['account_id' => $this->account($tenant, '3010')->id, 'debit' => '0.00', 'credit' => '499.99'],
            ]]);
            $this->fail('Unbalanced journal posted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines', $e->errors());
        }
        $this->assertSame(0, JournalEntry::where('tenant_id', $tenant->id)->where('status', JournalEntry::POSTED)->count());
    }

    public function test_minimum_two_lines_and_negative_amounts_rejected(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();

        try {
            $this->postJournal($tenant, $owner, ['lines' => [
                ['account_id' => $this->account($tenant, '1010')->id, 'debit' => '100.00', 'credit' => '0.00'],
            ]]);
            $this->fail('Single-line journal posted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('lines', $e->errors());
        }

        try {
            $this->postJournal($tenant, $owner, ['lines' => [
                ['account_id' => $this->account($tenant, '1010')->id, 'debit' => '-100.00', 'credit' => '0.00'],
                ['account_id' => $this->account($tenant, '3010')->id, 'debit' => '0.00', 'credit' => '-100.00'],
            ]]);
            $this->fail('Negative journal amounts posted.');
        } catch (ValidationException $e) {
            $this->assertNotEmpty($e->errors());
        }
    }

    public function test_duplicate_reference_prevented(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $svc = app(JournalService::class);

        $svc->createDraft($tenant, $owner, $this->draftData($tenant, ['reference' => 'JE-CUSTOM-1']));

        try {
            $svc->createDraft($tenant, $owner, $this->draftData($tenant, ['reference' => 'JE-CUSTOM-1']));
            $this->fail('Duplicate journal reference was accepted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reference', $e->errors());
        }
    }

    public function test_posted_journal_immutable(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $svc = app(JournalService::class);
        $entry = $this->postJournal($tenant, $owner);

        try {
            $svc->updateDraft($entry, $owner, $this->draftData($tenant));
            $this->fail('Posted journal was edited.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('journal', $e->errors());
        }

        try {
            $svc->deleteDraft($entry, $owner);
            $this->fail('Posted journal was deleted.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('journal', $e->errors());
        }

        $this->assertSame(1, JournalEntry::where('tenant_id', $tenant->id)->count());
    }

    public function test_reversal_correctness_and_idempotent_reversal(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $svc = app(JournalService::class);
        $entry = $this->postJournal($tenant, $owner);

        $reversal = $svc->reverse($entry, $owner, ['description' => 'Correction']);
        $this->assertSame(JournalEntry::REVERSED, $entry->fresh()->status);
        $this->assertSame(JournalEntry::POSTED, $reversal->status);
        $this->assertSame($entry->id, $reversal->reversal_of_id);

        // Net movement on the cash account is zero after reversal.
        $this->assertSame('0.00', $svc->accountBalance($this->account($tenant, '1010')));
        $this->assertSame('0.00', $svc->accountBalance($this->account($tenant, '3010')));

        $again = $svc->reverse($entry, $owner);
        $this->assertSame($reversal->id, $again->id);
        $this->assertSame(2, JournalEntry::where('tenant_id', $tenant->id)->count());
    }

    public function test_locked_period_rejection(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $svc = app(AccountingService::class);
        $period = \App\Models\AccountingPeriod::where('tenant_id', $tenant->id)
            ->where('start_date', '<=', now()->toDateString())
            ->where('end_date', '>=', now()->toDateString())->firstOrFail();
        $svc->lockPeriod($period, $owner);

        try {
            $this->postJournal($tenant, $owner);
            $this->fail('Posting into a locked period was allowed.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('entry_date', $e->errors());
        }
    }

    public function test_post_once_idempotency(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();

        $first = $this->postJournal($tenant, $owner, [], 'manual:once:1');
        $second = $this->postJournal($tenant, $owner, [], 'manual:once:1');

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, JournalEntry::where('tenant_id', $tenant->id)->count());
    }

    public function test_staff_without_post_permission_cannot_post(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $staff = User::create([
            'tenant_id' => $tenant->id, 'name' => 'Staff', 'email' => 'staff@acme.test',
            'password' => bcrypt('password123'), 'role' => 'staff',
            'email_verified_at' => now(),
        ]);
        \App\Models\UserBranchAssignment::create(['user_id' => $staff->id, 'branch_id' => $branch->id, 'tenant_id' => $tenant->id]);

        try {
            app(JournalService::class)->createDraft($tenant, $staff, $this->draftData($tenant));
            $this->fail('Staff without accounting.post created a draft.');
        } catch (AuthorizationException $e) {
            $this->assertNotEmpty($e->getMessage());
        }
    }

    public function test_staff_cannot_post_to_unassigned_branch(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $other = \App\Models\Branch::create([
            'tenant_id' => $tenant->id, 'name' => 'Branch 2', 'code' => 'B2', 'is_active' => true,
        ]);
        $staff = User::create([
            'tenant_id' => $tenant->id, 'name' => 'Staff', 'email' => 'staff2@acme.test',
            'password' => bcrypt('password123'), 'role' => 'staff',
            'email_verified_at' => now(),
        ]);
        \App\Models\UserBranchAssignment::create(['user_id' => $staff->id, 'branch_id' => $branch->id, 'tenant_id' => $tenant->id]);
        $role = \App\Models\Role::create(['tenant_id' => $tenant->id, 'name' => 'Accountant', 'slug' => 'accountant']);
        $staff->roles()->attach($role);
        $perm = \App\Models\Permission::where('key', 'accounting.post')->firstOrFail();
        $role->permissions()->attach($perm->id);

        try {
            app(JournalService::class)->createDraft($tenant, $staff, $this->draftData($tenant, ['branch_id' => $other->id]));
            $this->fail('Staff posted to an unassigned branch.');
        } catch (AuthorizationException $e) {
            $this->assertNotEmpty($e->getMessage());
        }
    }

    public function test_tenant_isolation_journals(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant('professional');
        $entry = $this->postJournal($tenant, $owner);

        [$tenantB, $ownerB, $branchB] = $this->setupTenant('enterprise');

        $this->assertSame(0, app(JournalService::class)->journalsQuery($tenantB, $ownerB, [])->count());
        $this->expectException(\Illuminate\Database\Eloquent\ModelNotFoundException::class);
        JournalEntry::where('tenant_id', $tenantB->id)->findOrFail($entry->id);
    }

    public function test_fiscal_year_creation_creates_monthly_periods(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $svc = app(AccountingService::class);

        $fy = $svc->createFiscalYear($tenant, $owner, [
            'name' => 'FY 2030-31', 'start_date' => '2030-07-01', 'end_date' => '2031-06-30',
        ]);
        $this->assertSame(12, $fy->periods()->count());
        $this->assertSame('2030-07-01', $fy->periods()->orderBy('start_date')->first()->start_date->toDateString());
    }

    // ------------------------------------------------------------------
    // Expenses
    // ------------------------------------------------------------------

    public function test_expense_draft_does_not_post_but_payment_does(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $svc = app(ExpenseService::class);
        $category = \App\Models\ExpenseCategory::where('tenant_id', $tenant->id)->where('name', 'Rent')->firstOrFail();
        $cash = \App\Models\CashBankAccount::where('tenant_id', $tenant->id)->where('type', 'cash')->firstOrFail();

        $expense = $svc->createExpense($tenant, $owner, [
            'branch_id' => $branch->id, 'expense_category_id' => $category->id, 'title' => 'Shop rent',
            'amount' => '10000.00', 'expense_date' => now()->toDateString(),
        ]);
        $this->assertSame('draft', $expense->status);
        $this->assertSame(0, JournalEntry::where('tenant_id', $tenant->id)->where('type', JournalEntry::EXPENSE)->count());

        $svc->approveExpense($expense, $owner);
        $paid = $svc->payExpense($expense->fresh(), $owner, ['cash_bank_account_id' => $cash->id, 'payment_method' => 'cash']);
        $this->assertSame('paid', $paid->status);
        $this->assertNotNull($paid->journal_entry_id);

        $lines = JournalLine::where('journal_entry_id', $paid->journal_entry_id)->get();
        $this->assertSame('10000.00', (string) $lines->where('account_id', $this->account($tenant, '5020')->id)->first()->debit);
        $this->assertSame('10000.00', (string) $lines->where('account_id', $this->account($tenant, '1010')->id)->first()->credit);
    }

    public function test_accrued_expense_payment_clears_payable(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $svc = app(ExpenseService::class);
        $category = \App\Models\ExpenseCategory::where('tenant_id', $tenant->id)->where('name', 'Rent')->firstOrFail();
        $cash = \App\Models\CashBankAccount::where('tenant_id', $tenant->id)->where('type', 'cash')->firstOrFail();

        $expense = $svc->createExpense($tenant, $owner, [
            'branch_id' => $branch->id, 'expense_category_id' => $category->id, 'title' => 'Shop rent',
            'amount' => '10000.00', 'expense_date' => now()->toDateString(),
        ]);
        $svc->approveExpense($expense, $owner);
        $accrued = $svc->accrueExpense($expense->fresh(), $owner);
        $this->assertNotNull($accrued->journal_entry_id);
        $this->assertSame('10000.00', app(JournalService::class)->accountBalance($this->account($tenant, '2010')));

        $paid = $svc->payExpense($accrued->fresh(), $owner, ['cash_bank_account_id' => $cash->id, 'payment_method' => 'cash']);
        $this->assertSame('paid', $paid->status);
        // Payable cleared, rent expensed exactly once, cash credited once.
        $this->assertSame('0.00', app(JournalService::class)->accountBalance($this->account($tenant, '2010')));
        $this->assertSame('10000.00', app(JournalService::class)->accountBalance($this->account($tenant, '5020')));
        $this->assertSame('2', (string) JournalEntry::where('tenant_id', $tenant->id)->where('type', JournalEntry::EXPENSE)->count());
    }

    public function test_expense_attachment_isolation(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        [$tenantB, $ownerB, $branchB] = $this->setupTenant('enterprise');
        $svc = app(ExpenseService::class);
        $category = \App\Models\ExpenseCategory::where('tenant_id', $tenant->id)->where('name', 'Rent')->firstOrFail();

        $expense = $svc->createExpense($tenant, $owner, [
            'branch_id' => $branch->id, 'expense_category_id' => $category->id, 'title' => 'Rent receipt',
            'amount' => '500.00', 'expense_date' => now()->toDateString(),
            'attachment_contents' => 'receipt-bytes', 'attachment_name' => 'receipt.pdf',
        ]);
        $this->assertNotNull($expense->attachment_path);
        $this->assertSame('receipt-bytes', $svc->attachmentContents($expense, $owner));

        $this->expectException(AuthorizationException::class);
        $svc->attachmentContents($expense, $ownerB);
    }

    // ------------------------------------------------------------------
    // Cash & bank
    // ------------------------------------------------------------------

    public function test_cash_deposit_withdrawal_and_transfer(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $svc = app(CashBankService::class);
        $cash = \App\Models\CashBankAccount::where('tenant_id', $tenant->id)->where('type', 'cash')->firstOrFail();
        $bank = \App\Models\CashBankAccount::where('tenant_id', $tenant->id)->where('type', 'bank')->firstOrFail();

        $svc->deposit($tenant, $owner, ['cash_bank_account_id' => $cash->id, 'amount' => '5000.00', 'transaction_date' => now()->toDateString()]);
        $this->assertSame(5000.0, $svc->balance($cash));

        $svc->withdraw($tenant, $owner, ['cash_bank_account_id' => $cash->id, 'amount' => '1000.00', 'transaction_date' => now()->toDateString()]);
        $this->assertSame(4000.0, $svc->balance($cash));

        $svc->transfer($tenant, $owner, ['from_account_id' => $cash->id, 'to_account_id' => $bank->id, 'amount' => '2000.00', 'transaction_date' => now()->toDateString()]);
        $this->assertSame(2000.0, $svc->balance($cash));
        $this->assertSame(2000.0, $svc->balance($bank));

        // Transfer journal must not touch income or expense accounts.
        $transferJournal = JournalEntry::where('tenant_id', $tenant->id)->where('type', JournalEntry::TRANSFER)->orderByDesc('id')->firstOrFail();
        $codes = $transferJournal->lines->map(fn ($l) => $l->account->code)->all();
        $this->assertNotContains('4010', $codes);
        $this->assertNotContains('5010', $codes);
        $this->assertSame('2000.00', $transferJournal->totalDebit());
    }

    public function test_duplicate_cash_transaction_prevented_and_reconciliation(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $svc = app(CashBankService::class);
        $cash = \App\Models\CashBankAccount::where('tenant_id', $tenant->id)->where('type', 'cash')->firstOrFail();

        $first = $svc->deposit($tenant, $owner, ['cash_bank_account_id' => $cash->id, 'amount' => '1000.00', 'transaction_date' => now()->toDateString(), 'idempotency_key' => 'dep:1']);
        $second = $svc->deposit($tenant, $owner, ['cash_bank_account_id' => $cash->id, 'amount' => '1000.00', 'transaction_date' => now()->toDateString(), 'idempotency_key' => 'dep:1']);
        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, \App\Models\CashBankTransaction::where('tenant_id', $tenant->id)->count());

        $rec = $svc->reconcile($tenant, $owner, $cash, [
            'statement_date' => now()->toDateString(), 'statement_balance' => '900.00',
        ]);
        $this->assertSame(-100.0, (float) $rec->difference);
        $this->assertSame(1000.0, (float) $rec->book_balance);
    }

    // ------------------------------------------------------------------
    // Reports
    // ------------------------------------------------------------------

    public function test_trial_balance_balances_and_profit_loss_and_balance_sheet_equation(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $reports = app(FinancialReportService::class);

        // Capital introduced, a sale-like receipt, and rent paid.
        $this->postJournal($tenant, $owner, ['lines' => [
            ['account_id' => $this->account($tenant, '1010')->id, 'debit' => '50000.00', 'credit' => '0.00'],
            ['account_id' => $this->account($tenant, '3010')->id, 'debit' => '0.00', 'credit' => '50000.00'],
        ]], 'cap:1');
        $this->postJournal($tenant, $owner, ['lines' => [
            ['account_id' => $this->account($tenant, '1010')->id, 'debit' => '1000.00', 'credit' => '0.00'],
            ['account_id' => $this->account($tenant, '4010')->id, 'debit' => '0.00', 'credit' => '1000.00'],
        ]], 'rev:1');
        $this->postJournal($tenant, $owner, ['lines' => [
            ['account_id' => $this->account($tenant, '5020')->id, 'debit' => '200.00', 'credit' => '0.00'],
            ['account_id' => $this->account($tenant, '1010')->id, 'debit' => '0.00', 'credit' => '200.00'],
        ]], 'exp:1');

        $tb = $reports->trialBalance($tenant, $owner, []);
        $this->assertTrue($tb['balanced']);
        $this->assertSame('51000.00', $tb['total_debit']);
        $this->assertSame('51000.00', $tb['total_credit']);

        $pl = $reports->profitAndLoss($tenant, $owner, []);
        $this->assertSame('1000.00', $pl['gross_revenue']);
        $this->assertSame('800.00', $pl['net_profit']);
        $this->assertSame('1000.00', $pl['gross_profit']);

        $bs = $reports->balanceSheet($tenant, $owner, []);
        $this->assertTrue($bs['balanced']);
        $this->assertSame('0.00', $bs['difference']);
        $this->assertSame('50800.00', $bs['assets']);
        $this->assertSame('50800.00', bcadd($bs['liabilities'], $bs['equity_total'], 2));

        $cf = $reports->cashFlow($tenant, $owner, ['from' => now()->toDateString(), 'to' => now()->toDateString()]);
        $this->assertSame('50800.00', $cf['closing']);
        $this->assertSame('50000.00', $cf['financing']);
    }

    public function test_branch_filtered_trial_balance(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $reports = app(FinancialReportService::class);
        $this->postJournal($tenant, $owner, ['branch_id' => $branch->id], 'br:1');

        $other = \App\Models\Branch::create([
            'tenant_id' => $tenant->id, 'name' => 'Branch 2', 'code' => 'B2', 'is_active' => true,
        ]);
        $filtered = $reports->trialBalance($tenant, $owner, ['branch_id' => $other->id]);
        $this->assertSame('0.00', $filtered['total_debit']);
        $unfiltered = $reports->trialBalance($tenant, $owner, []);
        $this->assertSame('500.00', $unfiltered['total_debit']);
    }

    public function test_livewire_accounting_pages_render(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant();
        $this->actingAs($owner);

        $this->get(route('app.accounting'))->assertOk();
        $this->get(route('app.accounting.chart'))->assertOk();
        $this->get(route('app.accounting.journals'))->assertOk();
        $this->get(route('app.accounting.ledger'))->assertOk();
        $this->get(route('app.accounting.reports'))->assertOk();
        $this->get(route('app.accounting.cash-bank'))->assertOk();
        $this->get(route('app.accounting.receivables'))->assertOk();
        $this->get(route('app.accounting.payables'))->assertOk();
        $this->get(route('app.accounting.settings'))->assertOk();
        $this->get(route('app.expenses'))->assertOk();
        $this->get(route('app.accounting.export', ['report' => 'trial_balance']))->assertOk();
    }

    public function test_basic_tenant_accounting_routes_blocked(): void
    {
        [$tenant, $owner, $branch] = $this->setupTenant('basic');
        $this->actingAs($owner);

        // Basic plan has no accounting module: entitled middleware blocks.
        $this->get(route('app.accounting'))->assertStatus(403);
        $this->get(route('app.expenses'))->assertOk();
    }
}
