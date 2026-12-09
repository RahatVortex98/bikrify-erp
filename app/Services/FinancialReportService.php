<?php

namespace App\Services;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Customer;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Purchase;
use App\Models\PurchasePayment;
use App\Models\PurchaseReceiptItem;
use App\Models\PurchaseReturn;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Financial reports, computed only from POSTED journal entries (drafts
 * never count), except AR/AP aging which is operational detail
 * reconciled back to the GL. Net profit is only reported here, now
 * that expense and accounting integration exist; the Phase 5 sales
 * reports deliberately did not calculate it.
 */
final class FinancialReportService
{
    public function __construct(
        private JournalService $journals,
        private AccountingService $accounting,
        private CustomerService $customers,
        private SupplierService $suppliers,
        private EntitlementService $entitlements,
    ) {}

    private function requireReports(Tenant $tenant, User $actor): void
    {
        if (! $this->entitlements->featureEnabled($tenant, 'accounting.reports')) {
            throw ValidationException::withMessages(['feature' => 'Financial reports are not included in your package. Please upgrade.']);
        }
        $this->accounting->requirePermission($actor, 'accounting.reports');
    }

    private function branchScope(Builder $query, User $actor): Builder
    {
        if ($actor->isTenantOwner() || $actor->isTenantAdmin()) {
            return $query;
        }
        $ids = $actor->accessibleBranchIds();

        return $query->where(function (Builder $q) use ($ids): void {
            $q->whereIn('branch_id', $ids)->orWhereNull('branch_id');
        });
    }

    /** Sums of posted debits/credits per account in range. Returns [accountId => ['debit'=>string,'credit'=>string]]. */
    private function accountSums(Tenant $tenant, ?string $from, ?string $to, ?int $branchId, ?User $actor = null): array
    {
        $query = $this->journals->postedLinesQuery($tenant, ['from' => $from, 'to' => $to, 'branch_id' => $branchId]);
        if ($actor) {
            $query = $this->branchScope($query, $actor);
        }
        $rows = $query->selectRaw('account_id, SUM(debit) as debit, SUM(credit) as credit')->groupBy('account_id')->get();
        $out = [];
        foreach ($rows as $row) {
            $out[$row->account_id] = [
                'debit' => number_format((float) $row->debit, 2, '.', ''),
                'credit' => number_format((float) $row->credit, 2, '.', ''),
            ];
        }

        return $out;
    }

    // ------------------------------------------------------------------
    // Trial Balance & Ledger
    // ------------------------------------------------------------------

    public function trialBalance(Tenant $tenant, User $actor, array $filters = []): array
    {
        $this->requireReports($tenant, $actor);
        $to = $filters['to'] ?? now()->toDateString();
        $branchId = ! empty($filters['branch_id']) ? (int) $filters['branch_id'] : null;
        $sums = $this->accountSums($tenant, null, $to, $branchId, $actor);
        $rows = [];
        $totalDebit = '0';
        $totalCredit = '0';
        foreach (Account::where('tenant_id', $tenant->id)->orderBy('code')->get() as $account) {
            $sum = $sums[$account->id] ?? ['debit' => '0', 'credit' => '0'];
            $net = bcsub($sum['debit'], $sum['credit'], 2);
            if (bccomp($net, '0', 2) === 0) {
                continue;
            }
            $debit = bccomp($net, '0', 2) > 0 ? $net : '0';
            $credit = bccomp($net, '0', 2) < 0 ? bcmul($net, '-1', 2) : '0';
            $totalDebit = bcadd($totalDebit, $debit, 2);
            $totalCredit = bcadd($totalCredit, $credit, 2);
            $rows[] = ['account' => $account, 'debit' => $debit, 'credit' => $credit];
        }

        return ['rows' => $rows, 'total_debit' => number_format((float) $totalDebit, 2, '.', ''), 'total_credit' => number_format((float) $totalCredit, 2, '.', ''), 'balanced' => bccomp($totalDebit, $totalCredit, 2) === 0, 'as_of' => $to];
    }

    public function accountLedger(Tenant $tenant, User $actor, Account $account, array $filters = []): array
    {
        $this->requireReports($tenant, $actor);
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? now()->toDateString();
        $branchId = ! empty($filters['branch_id']) ? (int) $filters['branch_id'] : null;
        $openingNet = $from ? $this->journals->netMovement($account, null, date('Y-m-d', strtotime($from.' -1 day')), $branchId) : '0';
        $opening = $account->isDebitNormal() ? $openingNet : bcsub('0', $openingNet, 2);
        $query = $this->journals->postedLinesQuery($tenant, ['account_id' => $account->id, 'from' => $from, 'to' => $to, 'branch_id' => $branchId])
            ->with(['entry'])->join('journal_entries', 'journal_lines.journal_entry_id', '=', 'journal_entries.id')
            ->orderBy('journal_entries.entry_date')->orderBy('journal_lines.id')
            ->select('journal_lines.*');
        $query = $this->branchScope($query, $actor);
        $running = $opening;
        $entries = [];
        foreach ($query->get() as $line) {
            $net = bcsub(number_format((float) $line->debit, 2, '.', ''), number_format((float) $line->credit, 2, '.', ''), 2);
            $running = bcadd($running, $account->isDebitNormal() ? $net : bcsub('0', $net, 2), 2);
            $entries[] = [
                'date' => $line->entry->entry_date->toDateString(), 'reference' => $line->entry->reference,
                'description' => $line->description ?? $line->entry->description,
                'debit' => number_format((float) $line->debit, 2, '.', ''), 'credit' => number_format((float) $line->credit, 2, '.', ''),
                'balance' => $running,
            ];
        }

        return ['account' => $account, 'opening' => $opening, 'entries' => $entries, 'closing' => $running];
    }

    // ------------------------------------------------------------------
    // Profit & Loss / Balance Sheet / Cash Flow
    // ------------------------------------------------------------------

    public function profitAndLoss(Tenant $tenant, User $actor, array $filters = []): array
    {
        $this->requireReports($tenant, $actor);
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? now()->toDateString();
        $branchId = ! empty($filters['branch_id']) ? (int) $filters['branch_id'] : null;
        $sums = $this->accountSums($tenant, $from, $to, $branchId, $actor);
        $creditMinusDebit = fn (?Account $a): string => $a ? bcsub($sums[$a->id]['credit'] ?? '0', $sums[$a->id]['debit'] ?? '0', 2) : '0';
        $debitMinusCredit = fn (?Account $a): string => $a ? bcsub($sums[$a->id]['debit'] ?? '0', $sums[$a->id]['credit'] ?? '0', 2) : '0';

        $revenueAccount = $this->accounting->mappingAccount($tenant, AccountMapping::SALES_REVENUE);
        $returnAccount = $this->accounting->mappingAccount($tenant, AccountMapping::SALES_RETURN);
        $cogsAccount = $this->accounting->mappingAccount($tenant, AccountMapping::COGS);
        $otherIncomeAccount = $this->accounting->mappingAccount($tenant, AccountMapping::OTHER_INCOME);

        $grossRevenue = $creditMinusDebit($revenueAccount);
        $salesReturns = $debitMinusCredit($returnAccount);
        $netRevenue = bcsub($grossRevenue, $salesReturns, 2);
        $cogs = $debitMinusCredit($cogsAccount);
        $grossProfit = bcsub($netRevenue, $cogs, 2);

        $expenseRows = [];
        $operatingExpenses = '0';
        foreach (Account::where('tenant_id', $tenant->id)->where('type', Account::EXPENSE)->orderBy('code')->get() as $account) {
            if ($account->id === $cogsAccount->id) {
                continue;
            }
            $amount = $debitMinusCredit($account);
            if (bccomp($amount, '0', 2) === 0) {
                continue;
            }
            $expenseRows[] = ['account' => $account, 'amount' => $amount];
            $operatingExpenses = bcadd($operatingExpenses, $amount, 2);
        }
        // Other income: the mapped account plus any other income accounts.
        $otherIncome = '0';
        $otherIncomeRows = [];
        foreach (Account::where('tenant_id', $tenant->id)->where('type', Account::INCOME)->orderBy('code')->get() as $account) {
            if (in_array($account->id, [$revenueAccount->id, $returnAccount->id], true)) {
                continue;
            }
            $amount = $creditMinusDebit($account);
            if (bccomp($amount, '0', 2) === 0) {
                continue;
            }
            $otherIncomeRows[] = ['account' => $account, 'amount' => $amount];
            $otherIncome = bcadd($otherIncome, $amount, 2);
        }
        $netProfit = bcadd(bcsub($grossProfit, $operatingExpenses, 2), $otherIncome, 2);

        return [
            'gross_revenue' => $grossRevenue, 'sales_returns' => $salesReturns, 'net_revenue' => $netRevenue,
            'cogs' => $cogs, 'gross_profit' => $grossProfit, 'expense_rows' => $expenseRows,
            'operating_expenses' => $operatingExpenses, 'other_income_rows' => $otherIncomeRows,
            'other_income' => $otherIncome, 'net_profit' => $netProfit, 'from' => $from, 'to' => $to,
        ];
    }

    public function balanceSheet(Tenant $tenant, User $actor, array $filters = []): array
    {
        $this->requireReports($tenant, $actor);
        $asOf = $filters['to'] ?? now()->toDateString();
        $branchId = ! empty($filters['branch_id']) ? (int) $filters['branch_id'] : null;
        $fy = $this->accounting->ensureFiscalYear($tenant);
        $pnl = $this->profitAndLoss($tenant, $actor, ['from' => $fy->start_date->toDateString(), 'to' => $asOf, 'branch_id' => $branchId]);
        $sections = [];
        $totals = [];
        foreach ([Account::ASSET => 'assets', Account::LIABILITY => 'liabilities', Account::EQUITY => 'equity'] as $type => $key) {
            $rows = [];
            $total = '0';
            foreach (Account::where('tenant_id', $tenant->id)->where('type', $type)->orderBy('code')->get() as $account) {
                $balance = $this->journals->accountBalance($account, $asOf, $branchId);
                if (bccomp($balance, '0', 2) === 0) {
                    continue;
                }
                $rows[] = ['account' => $account, 'balance' => $balance];
                $total = bcadd($total, $balance, 2);
            }
            $sections[$key] = $rows;
            $totals[$key] = $total;
        }
        $equityTotal = bcadd($totals['equity'], $pnl['net_profit'], 2);
        $difference = bcsub($totals['assets'], bcadd($totals['liabilities'], $equityTotal, 2), 2);

        return [
            'sections' => $sections, 'assets' => $totals['assets'], 'liabilities' => $totals['liabilities'],
            'equity' => $totals['equity'], 'current_profit' => $pnl['net_profit'], 'equity_total' => $equityTotal,
            'difference' => $difference, 'balanced' => bccomp($difference, '0', 2) === 0, 'as_of' => $asOf,
        ];
    }

    /** Simplified direct-method cash flow from GL movements of cash/bank accounts. */
    public function cashFlow(Tenant $tenant, User $actor, array $filters = []): array
    {
        $this->requireReports($tenant, $actor);
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? now()->toDateString();
        $cashAccountIds = Account::where('tenant_id', $tenant->id)->whereIn('code', ['1010', '1020'])
            ->pluck('id')->all();
        $childIds = Account::where('tenant_id', $tenant->id)->whereIn('parent_id', $cashAccountIds)->pluck('id')->all();
        $cashIds = array_merge($cashAccountIds, $childIds);
        $opening = '0';
        foreach ($cashIds as $id) {
            $account = Account::find($id);
            // With no start date the flows below already cover all time,
            // so the opening balance must be zero to avoid double-counting.
            $opening = bcadd($opening, $from ? $this->journals->accountBalance($account, date('Y-m-d', strtotime($from.' -1 day'))) : '0', 2);
        }
        $lines = $this->journals->postedLinesQuery($tenant, ['from' => $from, 'to' => $to])
            ->whereIn('account_id', $cashIds)->with(['entry.lines.account'])->get();
        $seen = [];
        $flows = ['operating' => '0', 'investing' => '0', 'financing' => '0'];
        foreach ($lines as $line) {
            $entryId = $line->journal_entry_id;
            if (isset($seen[$entryId])) {
                continue;
            }
            $seen[$entryId] = true;
            $entry = $line->entry;
            $otherAccounts = $entry->lines->where('account_id', '!=', $line->account_id)->map(fn ($l) => $l->account);
            // Internal transfers between cash accounts net to zero: skip.
            if ($otherAccounts->isNotEmpty() && $otherAccounts->every(fn ($a) => in_array($a->id, $cashIds, true))) {
                continue;
            }
            $category = 'operating';
            if ($otherAccounts->contains(fn ($a) => $a->type === Account::EQUITY || $a->code === '2040')) {
                $category = 'financing';
            } elseif ($otherAccounts->contains(fn ($a) => $a->code === '1050' || $a->parent_id === Account::where('tenant_id', $tenant->id)->where('code', '1050')->first()?->id)) {
                $category = 'investing';
            }
            $cashEffect = '0';
            foreach ($entry->lines->whereIn('account_id', $cashIds) as $cashLine) {
                $cashEffect = bcadd($cashEffect, bcsub(number_format((float) $cashLine->debit, 2, '.', ''), number_format((float) $cashLine->credit, 2, '.', ''), 2), 2);
            }
            $flows[$category] = bcadd($flows[$category], $cashEffect, 2);
        }
        $net = bcadd(bcadd($flows['operating'], $flows['investing'], 2), $flows['financing'], 2);
        $closing = bcadd($opening, $net, 2);

        return ['opening' => $opening, 'operating' => $flows['operating'], 'investing' => $flows['investing'], 'financing' => $flows['financing'], 'net' => $net, 'closing' => $closing, 'from' => $from, 'to' => $to];
    }

    // ------------------------------------------------------------------
    // AR / AP aging & statements
    // ------------------------------------------------------------------

    public function arAging(Tenant $tenant, User $actor, array $filters = []): array
    {
        $this->requireReports($tenant, $actor);
        $asOf = $filters['to'] ?? now()->toDateString();
        $rows = [];
        $totals = ['current' => '0', 'd30' => '0', 'd60' => '0', 'd90' => '0', 'over90' => '0', 'total' => '0', 'advances' => '0'];
        $sales = Sale::where('tenant_id', $tenant->id)->whereIn('status', [Sale::COMPLETED, Sale::RETURNED])
            ->whereDate('sold_at', '<=', $asOf)->with('customer')->get();
        $byCustomer = [];
        foreach ($sales as $sale) {
            $due = $sale->dueAmount();
            if ($due <= 0) {
                continue;
            }
            $age = (int) (strtotime($asOf) - strtotime($sale->sold_at->toDateString())) / 86400;
            $bucket = $age <= 0 ? 'current' : ($age <= 30 ? 'd30' : ($age <= 60 ? 'd60' : ($age <= 90 ? 'd90' : 'over90')));
            $cid = $sale->customer_id ?? 0;
            $byCustomer[$cid] = $byCustomer[$cid] ?? ['customer' => $sale->customer, 'buckets' => ['current' => '0', 'd30' => '0', 'd60' => '0', 'd90' => '0', 'over90' => '0'], 'total' => '0', 'advances' => '0'];
            $byCustomer[$cid]['buckets'][$bucket] = bcadd($byCustomer[$cid]['buckets'][$bucket], number_format($due, 2, '.', ''), 2);
            $byCustomer[$cid]['total'] = bcadd($byCustomer[$cid]['total'], number_format($due, 2, '.', ''), 2);
        }
        foreach (Customer::where('tenant_id', $tenant->id)->get() as $customer) {
            $opening = (float) $customer->opening_balance;
            if ($opening > 0) {
                $age = (int) (strtotime($asOf) - strtotime($customer->created_at->toDateString())) / 86400;
                $bucket = $age <= 0 ? 'current' : ($age <= 30 ? 'd30' : ($age <= 60 ? 'd60' : ($age <= 90 ? 'd90' : 'over90')));
                $byCustomer[$customer->id] = $byCustomer[$customer->id] ?? ['customer' => $customer, 'buckets' => ['current' => '0', 'd30' => '0', 'd60' => '0', 'd90' => '0', 'over90' => '0'], 'total' => '0', 'advances' => '0'];
                $byCustomer[$customer->id]['buckets'][$bucket] = bcadd($byCustomer[$customer->id]['buckets'][$bucket], number_format($opening, 2, '.', ''), 2);
                $byCustomer[$customer->id]['total'] = bcadd($byCustomer[$customer->id]['total'], number_format($opening, 2, '.', ''), 2);
            }
            $advance = $this->accounting->customerAdvanceBalance($tenant, $customer);
            if (isset($byCustomer[$customer->id])) {
                $byCustomer[$customer->id]['advances'] = number_format($advance, 2, '.', '');
            } elseif ($advance > 0) {
                $byCustomer[$customer->id] = ['customer' => $customer, 'buckets' => ['current' => '0', 'd30' => '0', 'd60' => '0', 'd90' => '0', 'over90' => '0'], 'total' => '0', 'advances' => number_format($advance, 2, '.', '')];
            }
        }
        foreach ($byCustomer as $row) {
            $rows[] = $row;
            foreach (['current', 'd30', 'd60', 'd90', 'over90'] as $b) {
                $totals[$b] = bcadd($totals[$b], $row['buckets'][$b], 2);
            }
            $totals['total'] = bcadd($totals['total'], $row['total'], 2);
            $totals['advances'] = bcadd($totals['advances'], $row['advances'], 2);
        }
        $arAccount = $this->accounting->mappingAccount($tenant, AccountMapping::ACCOUNTS_RECEIVABLE);
        $glBalance = $this->journals->accountBalance($arAccount, $asOf);

        return ['rows' => $rows, 'totals' => $totals, 'gl_balance' => $glBalance, 'difference' => bcsub($totals['total'], $glBalance, 2), 'as_of' => $asOf];
    }

    public function apAging(Tenant $tenant, User $actor, array $filters = []): array
    {
        $this->requireReports($tenant, $actor);
        $asOf = $filters['to'] ?? now()->toDateString();
        $rows = [];
        $totals = ['current' => '0', 'd30' => '0', 'd60' => '0', 'd90' => '0', 'over90' => '0', 'total' => '0', 'advances' => '0'];
        $bySupplier = [];
        foreach (Purchase::where('tenant_id', $tenant->id)->where('status', '!=', Purchase::CANCELLED)->with('supplier')->get() as $purchase) {
            // AP is on a goods-received basis: only received value is payable.
            $received = $this->receivedValueForPurchase($purchase);
            $due = max(0, $received - (float) $purchase->returned_total - (float) $purchase->paid_amount);
            if ($due <= 0.005) {
                continue;
            }
            $age = (int) (strtotime($asOf) - strtotime($purchase->order_date->toDateString())) / 86400;
            $bucket = $age <= 0 ? 'current' : ($age <= 30 ? 'd30' : ($age <= 60 ? 'd60' : ($age <= 90 ? 'd90' : 'over90')));
            $sid = $purchase->supplier_id;
            $bySupplier[$sid] = $bySupplier[$sid] ?? ['supplier' => $purchase->supplier, 'buckets' => ['current' => '0', 'd30' => '0', 'd60' => '0', 'd90' => '0', 'over90' => '0'], 'total' => '0', 'advances' => '0'];
            $bySupplier[$sid]['buckets'][$bucket] = bcadd($bySupplier[$sid]['buckets'][$bucket], number_format($due, 2, '.', ''), 2);
            $bySupplier[$sid]['total'] = bcadd($bySupplier[$sid]['total'], number_format($due, 2, '.', ''), 2);
        }
        foreach (Supplier::where('tenant_id', $tenant->id)->get() as $supplier) {
            $opening = (float) $supplier->opening_balance;
            if ($opening > 0) {
                $age = (int) (strtotime($asOf) - strtotime($supplier->created_at->toDateString())) / 86400;
                $bucket = $age <= 0 ? 'current' : ($age <= 30 ? 'd30' : ($age <= 60 ? 'd60' : ($age <= 90 ? 'd90' : 'over90')));
                $bySupplier[$supplier->id] = $bySupplier[$supplier->id] ?? ['supplier' => $supplier, 'buckets' => ['current' => '0', 'd30' => '0', 'd60' => '0', 'd90' => '0', 'over90' => '0'], 'total' => '0', 'advances' => '0'];
                $bySupplier[$supplier->id]['buckets'][$bucket] = bcadd($bySupplier[$supplier->id]['buckets'][$bucket], number_format($opening, 2, '.', ''), 2);
                $bySupplier[$supplier->id]['total'] = bcadd($bySupplier[$supplier->id]['total'], number_format($opening, 2, '.', ''), 2);
            }
            $advance = $this->accounting->supplierAdvanceBalance($tenant, $supplier);
            if (isset($bySupplier[$supplier->id])) {
                $bySupplier[$supplier->id]['advances'] = number_format($advance, 2, '.', '');
            } elseif ($advance > 0) {
                $bySupplier[$supplier->id] = ['supplier' => $supplier, 'buckets' => ['current' => '0', 'd30' => '0', 'd60' => '0', 'd90' => '0', 'over90' => '0'], 'total' => '0', 'advances' => number_format($advance, 2, '.', '')];
            }
        }
        foreach ($bySupplier as $row) {
            $rows[] = $row;
            foreach (['current', 'd30', 'd60', 'd90', 'over90'] as $b) {
                $totals[$b] = bcadd($totals[$b], $row['buckets'][$b], 2);
            }
            $totals['total'] = bcadd($totals['total'], $row['total'], 2);
            $totals['advances'] = bcadd($totals['advances'], $row['advances'], 2);
        }
        $apAccount = $this->accounting->mappingAccount($tenant, AccountMapping::ACCOUNTS_PAYABLE);
        $glBalance = $this->journals->accountBalance($apAccount, $asOf);

        return ['rows' => $rows, 'totals' => $totals, 'gl_balance' => $glBalance, 'difference' => bcsub($totals['total'], $glBalance, 2), 'as_of' => $asOf];
    }

    /** Received value of a purchase, allocated by quantity share of each PO line total. */
    private function receivedValueForPurchase(Purchase $purchase): float
    {
        $value = 0.0;
        foreach (PurchaseReceiptItem::where('tenant_id', $purchase->tenant_id)->whereHas('receipt', fn ($q) => $q->where('purchase_id', $purchase->id))->with('purchaseItem')->get() as $item) {
            $poItem = $item->purchaseItem;
            $share = (float) $poItem->quantity > 0 ? (float) $item->quantity / (float) $poItem->quantity : 0;
            $value += round((float) $poItem->line_total * $share, 2);
        }

        return round($value, 2);
    }

    public function customerStatement(Tenant $tenant, User $actor, Customer $customer, array $filters = []): array
    {
        $this->requireReports($tenant, $actor);
        $arAccount = $this->accounting->mappingAccount($tenant, AccountMapping::ACCOUNTS_RECEIVABLE);

        return [
            'customer' => $customer,
            'ledger' => $this->customers->ledger($tenant, $customer),
            'dues' => $this->customers->duesBalance($tenant, $customer),
            'store_credit' => $this->customers->storeCreditBalance($tenant, $customer),
            'advances' => $this->accounting->customerAdvanceBalance($tenant, $customer),
            'gl_balance' => $this->journals->accountBalance($arAccount, $filters['to'] ?? null),
            'gl_customer_balance' => $this->glPartyBalance($tenant, $arAccount, 'customer_id', $customer->id, $filters['to'] ?? null),
        ];
    }

    public function supplierStatement(Tenant $tenant, User $actor, Supplier $supplier, array $filters = []): array
    {
        $this->requireReports($tenant, $actor);
        $apAccount = $this->accounting->mappingAccount($tenant, AccountMapping::ACCOUNTS_PAYABLE);

        return [
            'supplier' => $supplier,
            'ledger' => $this->suppliers->ledger($tenant, $supplier),
            'balance_due' => $this->suppliers->balanceDue($tenant, $supplier),
            'advances' => $this->accounting->supplierAdvanceBalance($tenant, $supplier),
            'gl_balance' => $this->journals->accountBalance($apAccount, $filters['to'] ?? null),
            'gl_supplier_balance' => $this->glPartyBalance($tenant, $apAccount, 'supplier_id', $supplier->id, $filters['to'] ?? null),
        ];
    }

    /** GL balance for one party dimension on an account (normal-direction signed). */
    private function glPartyBalance(Tenant $tenant, Account $account, string $dimension, int $partyId, ?string $asOf): string
    {
        $debit = (float) $this->journals->postedLinesQuery($tenant, ['account_id' => $account->id, $dimension => $partyId, 'to' => $asOf])->sum('debit');
        $credit = (float) $this->journals->postedLinesQuery($tenant, ['account_id' => $account->id, $dimension => $partyId, 'to' => $asOf])->sum('credit');
        $net = bcsub(number_format($debit, 2, '.', ''), number_format($credit, 2, '.', ''), 2);

        return $account->isDebitNormal() ? $net : bcsub('0', $net, 2);
    }

    // ------------------------------------------------------------------
    // Books & registers
    // ------------------------------------------------------------------

    /** Cash book: posted lines for cash accounts (1010 subtree). Bank book: 1020 subtree. */
    public function cashBook(Tenant $tenant, User $actor, array $filters = []): array
    {
        return $this->book($tenant, $actor, '1010', $filters);
    }

    public function bankBook(Tenant $tenant, User $actor, array $filters = []): array
    {
        return $this->book($tenant, $actor, '1020', $filters);
    }

    private function book(Tenant $tenant, User $actor, string $parentCode, array $filters): array
    {
        $this->requireReports($tenant, $actor);
        $parent = Account::where('tenant_id', $tenant->id)->where('code', $parentCode)->first();
        $ids = [$parent?->id];
        $ids = array_merge($ids, Account::where('tenant_id', $tenant->id)->where('parent_id', $parent?->id)->pluck('id')->all());
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? now()->toDateString();
        $branchId = ! empty($filters['branch_id']) ? (int) $filters['branch_id'] : null;
        $opening = '0';
        foreach ($ids as $id) {
            if (! $id) {
                continue;
            }
            $opening = bcadd($opening, $this->journals->netMovement(Account::find($id), null, $from ? date('Y-m-d', strtotime($from.' -1 day')) : null, $branchId), 2);
        }
        $query = $this->journals->postedLinesQuery($tenant, ['from' => $from, 'to' => $to, 'branch_id' => $branchId])
            ->whereIn('account_id', $ids)->with(['entry'])
            ->join('journal_entries', 'journal_lines.journal_entry_id', '=', 'journal_entries.id')
            ->orderBy('journal_entries.entry_date')->orderBy('journal_lines.id')->select('journal_lines.*');
        $query = $this->branchScope($query, $actor);
        $running = $opening;
        $entries = [];
        foreach ($query->get() as $line) {
            $running = bcadd($running, bcsub(number_format((float) $line->debit, 2, '.', ''), number_format((float) $line->credit, 2, '.', ''), 2), 2);
            $entries[] = [
                'date' => $line->entry->entry_date->toDateString(), 'reference' => $line->entry->reference,
                'description' => $line->description ?? $line->entry->description,
                'debit' => number_format((float) $line->debit, 2, '.', ''), 'credit' => number_format((float) $line->credit, 2, '.', ''),
                'balance' => $running,
            ];
        }

        return ['opening' => $opening, 'entries' => $entries, 'closing' => $running];
    }

    public function journalRegister(Tenant $tenant, User $actor, array $filters = []): Collection
    {
        $this->requireReports($tenant, $actor);

        return $this->journals->journalsQuery($tenant, $actor, $filters)->get();
    }

    public function branchReport(Tenant $tenant, User $actor, array $filters = []): array
    {
        $this->requireReports($tenant, $actor);
        $from = $filters['from'] ?? null;
        $to = $filters['to'] ?? now()->toDateString();
        $rows = [];
        foreach (\App\Models\Branch::where('tenant_id', $tenant->id)->orderBy('id')->get() as $branch) {
            $pnl = $this->profitAndLoss($tenant, $actor, ['from' => $from, 'to' => $to, 'branch_id' => $branch->id]);
            $tb = $this->trialBalance($tenant, $actor, ['to' => $to, 'branch_id' => $branch->id]);
            $rows[] = [
                'branch' => $branch, 'revenue' => $pnl['net_revenue'], 'cogs' => $pnl['cogs'],
                'gross_profit' => $pnl['gross_profit'], 'expenses' => $pnl['operating_expenses'],
                'net_profit' => $pnl['net_profit'], 'trial_balanced' => $tb['balanced'],
            ];
        }

        return ['rows' => $rows, 'from' => $from, 'to' => $to];
    }

    // ------------------------------------------------------------------
    // CSV export (native, consistent with Phase 3 import/export)
    // ------------------------------------------------------------------

    public function toCsv(array $headers, array $rows): string
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, $headers);
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        rewind($handle);
        $contents = stream_get_contents($handle);
        fclose($handle);

        return $contents ?: '';
    }
}
