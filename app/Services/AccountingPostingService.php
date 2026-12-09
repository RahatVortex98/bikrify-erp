<?php

namespace App\Services;

use App\Models\AccountMapping;
use App\Models\CashBankAccount;
use App\Models\MaterialIssue;
use App\Models\ProductionCompletion;
use App\Models\ProductionCost;
use App\Models\ProductionOrder;
use App\Models\ScrapRecord;
use App\Models\Expense;
use App\Models\JournalEntry;
use App\Models\Purchase;
use App\Models\PurchasePayment;
use App\Models\PurchaseReceipt;
use App\Models\PurchaseReturn;
use App\Models\RegisterSession;
use App\Models\Sale;
use App\Models\SalePayment;
use App\Models\SaleReturn;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * Automatic accounting integration.
 *
 * Every method is a no-op when the tenant's subscription does not
 * include the accounting module — operational flows must keep working
 * exactly as in Phases 4–5. When accounting is enabled, a missing
 * mapping fails loudly (ValidationException) so the enclosing
 * operational transaction rolls back instead of silently dropping the
 * entry. All postings are idempotent by deterministic keys, so a
 * retried operational request can never double-post.
 *
 * Purchase receipts post Dr Inventory / Cr Accounts Payable for the
 * received value; supplier payments then post Dr AP / Cr Cash-Bank.
 * The net effect for an immediately-paid purchase is identical to the
 * split presentation in the Phase 6 brief, without double-counting
 * cash. Register movements do not post (sales already posted); only
 * the closing cash difference posts.
 */
final class AccountingPostingService
{
    public function __construct(
        private AccountingService $accounting,
        private JournalService $journals,
        private EntitlementService $entitlements,
    ) {}

    public function accountingEnabled(Tenant $tenant): bool
    {
        return $this->entitlements->moduleEnabled($tenant, 'accounting');
    }

    // ------------------------------------------------------------------
    // Payment-method resolution
    // ------------------------------------------------------------------

    /** GL account for money received/paid by method. E-money wallets (bKash/Nagad/card) record under the bank mapping. */
    private function moneyAccount(Tenant $tenant, string $method, int $branchId = 0): \App\Models\Account
    {
        $key = match ($method) {
            'cash' => AccountMapping::CASH,
            default => AccountMapping::BANK,
        };

        return $this->accounting->mappingAccount($tenant, $key, $branchId);
    }

    private function money(string $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }

    // ------------------------------------------------------------------
    // Sales
    // ------------------------------------------------------------------

    /** Sale + COGS journals for a completed sale. Call once, inside the checkout transaction. */
    public function postSale(Sale $sale, User $actor): void
    {
        $tenant = $sale->tenant;
        if (! $this->accountingEnabled($tenant)) {
            return;
        }
        $sale->loadMissing(['payments', 'items']);
        $grandTotal = $this->money($sale->grand_total);
        $taxTotal = $this->money($sale->tax_total);
        $revenue = bcsub($grandTotal, $taxTotal, 2);
        if (bccomp($grandTotal, '0', 2) <= 0 && bccomp($revenue, '0', 2) <= 0) {
            return;
        }
        $revenueAccount = $this->accounting->mappingAccount($tenant, AccountMapping::SALES_REVENUE, $sale->branch_id);
        $arAccount = $this->accounting->mappingAccount($tenant, AccountMapping::ACCOUNTS_RECEIVABLE, $sale->branch_id);
        $advancesAccount = $this->accounting->mappingAccount($tenant, AccountMapping::CUSTOMER_ADVANCES, $sale->branch_id);

        $debits = [];
        foreach ($sale->payments->where('kind', SalePayment::PAYMENT) as $payment) {
            $amount = $this->money($payment->amount);
            if (bccomp($amount, '0', 2) <= 0) {
                continue;
            }
            $method = $payment->payment_method;
            if (in_array($method, ['store_credit', 'exchange_credit', 'advance'], true)) {
                $account = $advancesAccount;
            } else {
                $account = $this->moneyAccount($tenant, $method, $sale->branch_id);
            }
            $key = $account->id.':'.($sale->customer_id ?? 0);
            $debits[$key] = $debits[$key] ?? ['account_id' => $account->id, 'customer_id' => $sale->customer_id, 'amount' => '0'];
            $debits[$key]['amount'] = bcadd($debits[$key]['amount'], $amount, 2);
        }
        $due = $this->money($sale->dueAmount());
        if (bccomp($due, '0', 2) > 0) {
            $key = $arAccount->id.':'.($sale->customer_id ?? 0);
            $debits[$key] = ['account_id' => $arAccount->id, 'customer_id' => $sale->customer_id, 'amount' => $due];
        }
        $lines = [];
        foreach ($debits as $row) {
            $lines[] = ['account_id' => $row['account_id'], 'branch_id' => $sale->branch_id, 'debit' => (float) $row['amount'], 'credit' => 0, 'customer_id' => $row['customer_id'] ?: null, 'description' => 'Sale '.$sale->invoice_no];
        }
        if (bccomp($revenue, '0', 2) > 0) {
            $lines[] = ['account_id' => $revenueAccount->id, 'branch_id' => $sale->branch_id, 'debit' => 0, 'credit' => (float) $revenue, 'description' => 'Sale '.$sale->invoice_no];
        }
        if (bccomp($taxTotal, '0', 2) > 0) {
            $vatAccount = $this->accounting->mappingAccount($tenant, AccountMapping::VAT_PAYABLE, $sale->branch_id);
            $lines[] = ['account_id' => $vatAccount->id, 'branch_id' => $sale->branch_id, 'debit' => 0, 'credit' => (float) $taxTotal, 'description' => 'VAT on sale '.$sale->invoice_no];
        }
        if (count($lines) < 2) {
            return;
        }
        $this->journals->postOnce($tenant, $actor, [
            'branch_id' => $sale->branch_id, 'entry_date' => $sale->sold_at?->toDateString() ?? now()->toDateString(),
            'type' => JournalEntry::SALE, 'source_type' => Sale::class, 'source_id' => $sale->id,
            'description' => 'POS sale '.$sale->invoice_no, 'lines' => $lines,
        ], 'sale:'.$sale->id.':main');

        $this->postSaleCogs($sale, $actor);
    }

    /** COGS from the cost snapshots stored on sale items at checkout — never today's product cost. */
    public function postSaleCogs(Sale $sale, User $actor): void
    {
        $tenant = $sale->tenant;
        if (! $this->accountingEnabled($tenant)) {
            return;
        }
        $cogs = '0';
        foreach ($sale->items as $item) {
            $qty = max(0, (float) $item->base_quantity - (float) $item->returned_quantity);
            $cogs = bcadd($cogs, number_format($qty * (float) $item->unit_cost, 2, '.', ''), 2);
        }
        if (bccomp($cogs, '0', 2) <= 0) {
            return;
        }
        $cogsAccount = $this->accounting->mappingAccount($tenant, AccountMapping::COGS, $sale->branch_id);
        $inventoryAccount = $this->accounting->mappingAccount($tenant, AccountMapping::INVENTORY, $sale->branch_id);
        $this->journals->postOnce($tenant, $actor, [
            'branch_id' => $sale->branch_id, 'entry_date' => $sale->sold_at?->toDateString() ?? now()->toDateString(),
            'type' => JournalEntry::SALE, 'source_type' => Sale::class, 'source_id' => $sale->id,
            'description' => 'Cost of goods sold for '.$sale->invoice_no,
            'lines' => [
                ['account_id' => $cogsAccount->id, 'branch_id' => $sale->branch_id, 'debit' => (float) $cogs, 'credit' => 0, 'description' => 'COGS '.$sale->invoice_no],
                ['account_id' => $inventoryAccount->id, 'branch_id' => $sale->branch_id, 'debit' => 0, 'credit' => (float) $cogs, 'description' => 'COGS '.$sale->invoice_no],
            ],
        ], 'sale:'.$sale->id.':cogs');
    }

    /** Dues collection: Dr Cash/Bank (or advances) / Cr Accounts Receivable. Refund rows are covered by the return journal. */
    public function postCustomerPayment(SalePayment $payment, User $actor): void
    {
        $tenant = $payment->sale->tenant;
        if (! $this->accountingEnabled($tenant) || $payment->kind !== SalePayment::PAYMENT) {
            return;
        }
        $sale = $payment->sale;
        $amount = $this->money($payment->amount);
        if (bccomp($amount, '0', 2) <= 0) {
            return;
        }
        $arAccount = $this->accounting->mappingAccount($tenant, AccountMapping::ACCOUNTS_RECEIVABLE, $sale->branch_id);
        if ($payment->payment_method === 'advance') {
            $debitAccount = $this->accounting->mappingAccount($tenant, AccountMapping::CUSTOMER_ADVANCES, $sale->branch_id);
        } else {
            $debitAccount = $this->moneyAccount($tenant, $payment->payment_method, $sale->branch_id);
        }
        $this->journals->postOnce($tenant, $actor, [
            'branch_id' => $sale->branch_id, 'entry_date' => $payment->paid_at->toDateString(),
            'type' => JournalEntry::PAYMENT, 'source_type' => SalePayment::class, 'source_id' => $payment->id,
            'description' => 'Customer payment for '.$sale->invoice_no,
            'lines' => [
                ['account_id' => $debitAccount->id, 'branch_id' => $sale->branch_id, 'debit' => (float) $amount, 'credit' => 0, 'customer_id' => $sale->customer_id, 'description' => 'Payment '.$sale->invoice_no],
                ['account_id' => $arAccount->id, 'branch_id' => $sale->branch_id, 'debit' => 0, 'credit' => (float) $amount, 'customer_id' => $sale->customer_id, 'description' => 'Payment '.$sale->invoice_no],
            ],
        ], 'sale-payment:'.$payment->id);
    }

    /** Sale cancellation: reverse revenue/VAT, redirecting the paid portion to customer advances (credit held), plus COGS reversal. */
    public function postSaleCancellation(Sale $sale, User $actor): void
    {
        $tenant = $sale->tenant;
        if (! $this->accountingEnabled($tenant)) {
            return;
        }
        if (! $this->journals->findPostedForSource($tenant, Sale::class, $sale->id, JournalEntry::SALE)) {
            return; // Never posted originally: nothing to cancel in the GL.
        }
        $grandTotal = $this->money($sale->grand_total);
        $taxTotal = $this->money($sale->tax_total);
        $revenue = bcsub($grandTotal, $taxTotal, 2);
        $paid = $this->money($sale->paid);
        $due = bcsub(bcsub($grandTotal, $this->money($sale->returned_total), 2), $paid, 2);
        if (bccomp($due, '0', 2) < 0) {
            $due = '0';
        }
        $revenueAccount = $this->accounting->mappingAccount($tenant, AccountMapping::SALES_REVENUE, $sale->branch_id);
        $arAccount = $this->accounting->mappingAccount($tenant, AccountMapping::ACCOUNTS_RECEIVABLE, $sale->branch_id);
        $advancesAccount = $this->accounting->mappingAccount($tenant, AccountMapping::CUSTOMER_ADVANCES, $sale->branch_id);
        $lines = [];
        if (bccomp($revenue, '0', 2) > 0) {
            $lines[] = ['account_id' => $revenueAccount->id, 'branch_id' => $sale->branch_id, 'debit' => (float) $revenue, 'credit' => 0, 'description' => 'Cancelled sale '.$sale->invoice_no];
        }
        if (bccomp($taxTotal, '0', 2) > 0) {
            $vatAccount = $this->accounting->mappingAccount($tenant, AccountMapping::VAT_PAYABLE, $sale->branch_id);
            $lines[] = ['account_id' => $vatAccount->id, 'branch_id' => $sale->branch_id, 'debit' => (float) $taxTotal, 'credit' => 0, 'description' => 'Cancelled sale '.$sale->invoice_no];
        }
        if (bccomp($due, '0', 2) > 0) {
            $lines[] = ['account_id' => $arAccount->id, 'branch_id' => $sale->branch_id, 'debit' => 0, 'credit' => (float) $due, 'customer_id' => $sale->customer_id, 'description' => 'Cancelled sale '.$sale->invoice_no];
        }
        if (bccomp($paid, '0', 2) > 0) {
            $lines[] = ['account_id' => $advancesAccount->id, 'branch_id' => $sale->branch_id, 'debit' => 0, 'credit' => (float) $paid, 'customer_id' => $sale->customer_id, 'description' => 'Credit held for cancelled sale '.$sale->invoice_no];
        }
        if (count($lines) >= 2) {
            $this->journals->postOnce($tenant, $actor, [
                'branch_id' => $sale->branch_id, 'entry_date' => now()->toDateString(),
                'type' => JournalEntry::SALE, 'source_type' => Sale::class, 'source_id' => $sale->id,
                'description' => 'Cancellation of sale '.$sale->invoice_no, 'lines' => $lines,
            ], 'sale-cancel:'.$sale->id.':main');
        }

        $cogs = '0';
        foreach ($sale->items as $item) {
            $cogs = bcadd($cogs, number_format((float) $item->base_quantity * (float) $item->unit_cost, 2, '.', ''), 2);
        }
        if (bccomp($cogs, '0', 2) > 0) {
            $cogsAccount = $this->accounting->mappingAccount($tenant, AccountMapping::COGS, $sale->branch_id);
            $inventoryAccount = $this->accounting->mappingAccount($tenant, AccountMapping::INVENTORY, $sale->branch_id);
            $this->journals->postOnce($tenant, $actor, [
                'branch_id' => $sale->branch_id, 'entry_date' => now()->toDateString(),
                'type' => JournalEntry::SALE, 'source_type' => Sale::class, 'source_id' => $sale->id,
                'description' => 'COGS reversal for cancelled sale '.$sale->invoice_no,
                'lines' => [
                    ['account_id' => $inventoryAccount->id, 'branch_id' => $sale->branch_id, 'debit' => (float) $cogs, 'credit' => 0, 'description' => 'COGS reversal '.$sale->invoice_no],
                    ['account_id' => $cogsAccount->id, 'branch_id' => $sale->branch_id, 'debit' => 0, 'credit' => (float) $cogs, 'description' => 'COGS reversal '.$sale->invoice_no],
                ],
            ], 'sale-cancel:'.$sale->id.':cogs');
        }
    }

    /** Sales return: Dr Sales Return / Cr AR (due part) + Cr Cash/Bank or Advances (paid part); restock reverses COGS. */
    public function postSaleReturn(SaleReturn $return, User $actor): void
    {
        $tenant = $return->sale->tenant;
        if (! $this->accountingEnabled($tenant)) {
            return;
        }
        $sale = $return->sale;
        $total = $this->money($return->total_value);
        $refund = $this->money($return->refund_amount);
        $storeCredit = $this->money($return->store_credit_amount);
        // The return first reduces dues: recover the pre-return due from
        // the stored totals (which already include this return and its
        // refund row), then the remainder is what was already paid.
        $dueBefore = max(0, (float) $sale->grand_total - (float) $sale->returned_total - (float) $sale->paid + (float) $return->total_value - (float) $return->refund_amount);
        $dueReduction = $this->money(min((float) $total, $dueBefore));
        $remainder = bcsub($total, $dueReduction, 2);

        $returnAccount = $this->accounting->mappingAccount($tenant, AccountMapping::SALES_RETURN, $sale->branch_id);
        $arAccount = $this->accounting->mappingAccount($tenant, AccountMapping::ACCOUNTS_RECEIVABLE, $sale->branch_id);
        $advancesAccount = $this->accounting->mappingAccount($tenant, AccountMapping::CUSTOMER_ADVANCES, $sale->branch_id);
        $vatAccount = $this->accounting->mappingAccount($tenant, AccountMapping::VAT_PAYABLE, $sale->branch_id);

        // Split the tax-inclusive return total into its net and tax parts,
        // per returned line, from the original sale item's tax rate and
        // the same rounding the return itself used (value = round(net *
        // (1 + tax%)). The tax originally recognized in VAT Payable is
        // reversed (Dr VAT Payable); only the net amount reverses revenue
        // (Dr Sales Return). Multiple tax rates are handled line by line.
        $netTotal = '0';
        $taxTotal = '0';
        foreach ($return->items as $returnItem) {
            $item = $returnItem->saleItem;
            $gross = (float) $returnItem->base_quantity * (float) $item->unit_price;
            $discountShare = (float) $item->discount_amount * ((float) $returnItem->base_quantity / (float) $item->base_quantity);
            $netRaw = $gross - $discountShare;
            $value = round($netRaw * (1 + (float) $item->tax_percent / 100), 2);
            $net = round($netRaw, 2);
            $netTotal = bcadd($netTotal, number_format($net, 2, '.', ''), 2);
            $taxTotal = bcadd($taxTotal, number_format($value - $net, 2, '.', ''), 2);
        }
        // Guard against drift between the recomputed split and the
        // stored return total: the split must sum to the total exactly.
        if (bccomp(bcadd($netTotal, $taxTotal, 2), $total, 2) !== 0) {
            $taxTotal = bcsub($total, $netTotal, 2);
        }

        $lines = [];
        if (bccomp($netTotal, '0', 2) > 0) {
            $lines[] = ['account_id' => $returnAccount->id, 'branch_id' => $sale->branch_id, 'debit' => (float) $netTotal, 'credit' => 0, 'customer_id' => $sale->customer_id, 'description' => 'Sales return '.$return->return_no];
        }
        if (bccomp($taxTotal, '0', 2) > 0) {
            $lines[] = ['account_id' => $vatAccount->id, 'branch_id' => $sale->branch_id, 'debit' => (float) $taxTotal, 'credit' => 0, 'customer_id' => $sale->customer_id, 'description' => 'VAT reversal '.$return->return_no];
        }
        if (bccomp($dueReduction, '0', 2) > 0) {
            $lines[] = ['account_id' => $arAccount->id, 'branch_id' => $sale->branch_id, 'debit' => 0, 'credit' => (float) $dueReduction, 'customer_id' => $sale->customer_id, 'description' => 'Return '.$return->return_no];
        }
        if ($return->refund_method === 'exchange_settlement') {
            if (bccomp($remainder, '0', 2) > 0) {
                $lines[] = ['account_id' => $advancesAccount->id, 'branch_id' => $sale->branch_id, 'debit' => 0, 'credit' => (float) $remainder, 'customer_id' => $sale->customer_id, 'description' => 'Exchange credit '.$return->return_no];
            }
        } else {
            if (bccomp($refund, '0', 2) > 0) {
                $moneyAccount = $this->moneyAccount($tenant, $return->refund_method, $sale->branch_id);
                $lines[] = ['account_id' => $moneyAccount->id, 'branch_id' => $sale->branch_id, 'debit' => 0, 'credit' => (float) $refund, 'customer_id' => $sale->customer_id, 'description' => 'Refund '.$return->return_no];
            }
            if (bccomp($storeCredit, '0', 2) > 0) {
                $lines[] = ['account_id' => $advancesAccount->id, 'branch_id' => $sale->branch_id, 'debit' => 0, 'credit' => (float) $storeCredit, 'customer_id' => $sale->customer_id, 'description' => 'Store credit '.$return->return_no];
            }
        }
        if (count($lines) >= 2) {
            $this->journals->postOnce($tenant, $actor, [
                'branch_id' => $sale->branch_id, 'entry_date' => now()->toDateString(),
                'type' => JournalEntry::RETURN, 'source_type' => SaleReturn::class, 'source_id' => $return->id,
                'description' => 'Sales return '.$return->return_no, 'lines' => $lines,
            ], 'sale-return:'.$return->id.':main');
        }

        // Restock only: Dr Inventory / Cr COGS at original snapshot costs.
        // Damaged (non-restocked) goods never increase inventory.
        $restockValue = '0';
        foreach ($return->items as $returnItem) {
            if (! $returnItem->restock) {
                continue;
            }
            $item = $returnItem->saleItem;
            $restockValue = bcadd($restockValue, number_format((float) $returnItem->base_quantity * (float) $item->unit_cost, 2, '.', ''), 2);
        }
        if (bccomp($restockValue, '0', 2) > 0) {
            $cogsAccount = $this->accounting->mappingAccount($tenant, AccountMapping::COGS, $sale->branch_id);
            $inventoryAccount = $this->accounting->mappingAccount($tenant, AccountMapping::INVENTORY, $sale->branch_id);
            $this->journals->postOnce($tenant, $actor, [
                'branch_id' => $sale->branch_id, 'entry_date' => now()->toDateString(),
                'type' => JournalEntry::RETURN, 'source_type' => SaleReturn::class, 'source_id' => $return->id,
                'description' => 'Restock from return '.$return->return_no,
                'lines' => [
                    ['account_id' => $inventoryAccount->id, 'branch_id' => $sale->branch_id, 'debit' => (float) $restockValue, 'credit' => 0, 'description' => 'Restock '.$return->return_no],
                    ['account_id' => $cogsAccount->id, 'branch_id' => $sale->branch_id, 'debit' => 0, 'credit' => (float) $restockValue, 'description' => 'Restock '.$return->return_no],
                ],
            ], 'sale-return:'.$return->id.':restock');
        }
    }

    // ------------------------------------------------------------------
    // Purchases
    // ------------------------------------------------------------------

    /** Goods receipt: Dr Inventory / Cr Accounts Payable for the received value (discount/tax allocated by quantity). */
    public function postPurchaseReceipt(PurchaseReceipt $receipt, User $actor): void
    {
        $tenant = $receipt->purchase->tenant;
        if (! $this->accountingEnabled($tenant)) {
            return;
        }
        $purchase = $receipt->purchase;
        $value = $this->receivedValue($purchase, $receipt);
        if (bccomp($value, '0', 2) <= 0) {
            return;
        }
        $inventoryAccount = $this->accounting->mappingAccount($tenant, AccountMapping::INVENTORY, $purchase->branch_id);
        $apAccount = $this->accounting->mappingAccount($tenant, AccountMapping::ACCOUNTS_PAYABLE, $purchase->branch_id);
        $this->journals->postOnce($tenant, $actor, [
            'branch_id' => $purchase->branch_id, 'entry_date' => $receipt->received_at?->toDateString() ?? now()->toDateString(),
            'type' => JournalEntry::PURCHASE, 'source_type' => PurchaseReceipt::class, 'source_id' => $receipt->id,
            'description' => 'Goods received: '.$purchase->reference,
            'lines' => [
                ['account_id' => $inventoryAccount->id, 'branch_id' => $purchase->branch_id, 'debit' => (float) $value, 'credit' => 0, 'supplier_id' => $purchase->supplier_id, 'description' => 'Receipt '.$receipt->receipt_no],
                ['account_id' => $apAccount->id, 'branch_id' => $purchase->branch_id, 'debit' => 0, 'credit' => (float) $value, 'supplier_id' => $purchase->supplier_id, 'description' => 'Receipt '.$receipt->receipt_no],
            ],
        ], 'purchase-receipt:'.$receipt->id);
    }

    /** Received value: line totals allocated by received quantity; a completing receipt absorbs rounding to the PO total. */
    private function receivedValue(Purchase $purchase, PurchaseReceipt $receipt): string
    {
        $value = '0';
        $items = $receipt->items()->with('purchaseItem')->get();
        foreach ($items as $item) {
            $poItem = $item->purchaseItem;
            $share = (float) $poItem->quantity > 0 ? (float) $item->quantity / (float) $poItem->quantity : 0;
            $value = bcadd($value, number_format((float) $poItem->line_total * $share, 2, '.', ''), 2);
        }
        $purchase->refresh();
        if ($purchase->status === Purchase::RECEIVED) {
            $already = $this->alreadyReceivedValue($purchase, $receipt->id);
            $remaining = bcsub($this->money($purchase->grand_total), $already, 2);
            if (bccomp($remaining, '0', 2) > 0) {
                return $remaining;
            }
        }

        return $value;
    }

    private function alreadyReceivedValue(Purchase $purchase, int $excludeReceiptId): string
    {
        $total = '0';
        $entries = JournalEntry::where('tenant_id', $purchase->tenant_id)
            ->where('source_type', PurchaseReceipt::class)
            ->where('status', JournalEntry::POSTED)
            ->whereHas('lines', fn ($q) => $q->where('supplier_id', $purchase->supplier_id))
            ->get();
        foreach ($entries as $entry) {
            $receipt = PurchaseReceipt::find($entry->source_id);
            if (! $receipt || $receipt->id === $excludeReceiptId || $receipt->purchase_id !== $purchase->id) {
                continue;
            }
            foreach ($entry->lines as $line) {
                $total = bcadd($total, number_format((float) $line->debit, 2, '.', ''), 2);
            }
        }

        return $total;
    }

    // ------------------------------------------------------------------
    // Manufacturing (Phase 9). No-op when accounting is disabled.
    // Estimates are never posted: only actual, source-backed costs
    // reach the ledger. All postings are idempotent by source id.
    // ------------------------------------------------------------------

    /** Material issue: Dr Work in Progress / Cr Inventory at ledger cost. */
    public function postMaterialConsumption(MaterialIssue $issue, string $value, User $actor): void
    {
        $tenant = $issue->tenant;
        if (! $this->accountingEnabled($tenant) || bccomp($value, '0', 2) <= 0) {
            return;
        }
        $order = $issue->order;
        $wip = $this->accounting->mappingAccount($tenant, AccountMapping::WORK_IN_PROGRESS, $order->branch_id);
        $inv = $this->accounting->mappingAccount($tenant, AccountMapping::INVENTORY, $order->branch_id);
        $this->journals->postOnce($tenant, $actor, [
            'branch_id' => $order->branch_id, 'entry_date' => $issue->issue_date->toDateString(),
            'type' => JournalEntry::PRODUCTION, 'source_type' => MaterialIssue::class, 'source_id' => $issue->id,
            'description' => 'Material consumption: '.$order->reference,
            'lines' => [
                ['account_id' => $wip->id, 'branch_id' => $order->branch_id, 'debit' => (float) $value, 'credit' => 0, 'description' => 'Issue '.$issue->reference],
                ['account_id' => $inv->id, 'branch_id' => $order->branch_id, 'debit' => 0, 'credit' => (float) $value, 'description' => 'Issue '.$issue->reference],
            ],
        ], 'production-issue:'.$issue->id);
    }

    /** Material return to stock: Dr Inventory / Cr Work in Progress. */
    public function postMaterialReturn(MaterialIssue $issue, string $value, User $actor): void
    {
        $tenant = $issue->tenant;
        if (! $this->accountingEnabled($tenant) || bccomp($value, '0', 2) <= 0) {
            return;
        }
        $order = $issue->order;
        $wip = $this->accounting->mappingAccount($tenant, AccountMapping::WORK_IN_PROGRESS, $order->branch_id);
        $inv = $this->accounting->mappingAccount($tenant, AccountMapping::INVENTORY, $order->branch_id);
        $this->journals->postOnce($tenant, $actor, [
            'branch_id' => $order->branch_id, 'entry_date' => $issue->issue_date->toDateString(),
            'type' => JournalEntry::PRODUCTION, 'source_type' => MaterialIssue::class, 'source_id' => $issue->id,
            'description' => 'Material return: '.$order->reference,
            'lines' => [
                ['account_id' => $inv->id, 'branch_id' => $order->branch_id, 'debit' => (float) $value, 'credit' => 0, 'description' => 'Return '.$issue->reference],
                ['account_id' => $wip->id, 'branch_id' => $order->branch_id, 'debit' => 0, 'credit' => (float) $value, 'description' => 'Return '.$issue->reference],
            ],
        ], 'production-return:'.$issue->id);
    }

    /** Finished-goods receipt: Dr Inventory (finished goods) / Cr Work in Progress. */
    public function postFinishedGoods(ProductionCompletion $completion, string $value, User $actor): void
    {
        $tenant = $completion->tenant;
        if (! $this->accountingEnabled($tenant) || bccomp($value, '0', 2) <= 0) {
            return;
        }
        $order = $completion->order;
        $fg = $this->accounting->mappingAccount($tenant, AccountMapping::FINISHED_GOODS, $order->branch_id);
        $wip = $this->accounting->mappingAccount($tenant, AccountMapping::WORK_IN_PROGRESS, $order->branch_id);
        $this->journals->postOnce($tenant, $actor, [
            'branch_id' => $order->branch_id, 'entry_date' => $completion->completed_at->toDateString(),
            'type' => JournalEntry::PRODUCTION, 'source_type' => ProductionCompletion::class, 'source_id' => $completion->id,
            'description' => 'Finished goods: '.$order->reference,
            'lines' => [
                ['account_id' => $fg->id, 'branch_id' => $order->branch_id, 'debit' => (float) $value, 'credit' => 0, 'description' => 'Completion '.$completion->id],
                ['account_id' => $wip->id, 'branch_id' => $order->branch_id, 'debit' => 0, 'credit' => (float) $value, 'description' => 'Completion '.$completion->id],
            ],
        ], 'production-completion:'.$completion->id);
    }

    /** Standalone warehouse scrap: Dr Scrap & Wastage Loss / Cr Inventory. Used only for material that never entered WIP. */
    public function postInventoryScrap(ScrapRecord $scrap, User $actor): void
    {
        $tenant = $scrap->tenant;
        if (! $this->accountingEnabled($tenant) || bccomp((string) $scrap->cost_amount, '0', 2) <= 0) {
            return;
        }
        $order = $scrap->order;
        $branchId = $order?->branch_id ?? 0;
        $loss = $this->accounting->mappingAccount($tenant, AccountMapping::SCRAP_LOSS, $branchId);
        $inv = $this->accounting->mappingAccount($tenant, AccountMapping::INVENTORY, $branchId);
        $this->journals->postOnce($tenant, $actor, [
            'branch_id' => $branchId, 'entry_date' => $scrap->recorded_at->toDateString(),
            'type' => JournalEntry::PRODUCTION, 'source_type' => ScrapRecord::class, 'source_id' => $scrap->id,
            'description' => 'Warehouse scrap: '.$scrap->reason,
            'lines' => [
                ['account_id' => $loss->id, 'branch_id' => $branchId, 'debit' => (float) $scrap->cost_amount, 'credit' => 0, 'description' => 'Scrap '.$scrap->id],
                ['account_id' => $inv->id, 'branch_id' => $branchId, 'debit' => 0, 'credit' => (float) $scrap->cost_amount, 'description' => 'Scrap '.$scrap->id],
            ],
        ], 'production-scrap:'.$scrap->id);
    }

    /** Scrap / rejected output: Dr Scrap & Wastage Loss / Cr Work in Progress. */
    public function postScrap(ScrapRecord $scrap, User $actor): void
    {
        $tenant = $scrap->tenant;
        if (! $this->accountingEnabled($tenant) || bccomp((string) $scrap->cost_amount, '0', 2) <= 0) {
            return;
        }
        $order = $scrap->order;
        $branchId = $order?->branch_id ?? 0;
        $loss = $this->accounting->mappingAccount($tenant, AccountMapping::SCRAP_LOSS, $branchId);
        $wip = $this->accounting->mappingAccount($tenant, AccountMapping::WORK_IN_PROGRESS, $branchId);
        $this->journals->postOnce($tenant, $actor, [
            'branch_id' => $branchId, 'entry_date' => $scrap->recorded_at->toDateString(),
            'type' => JournalEntry::PRODUCTION, 'source_type' => ScrapRecord::class, 'source_id' => $scrap->id,
            'description' => 'Scrap: '.$scrap->reason,
            'lines' => [
                ['account_id' => $loss->id, 'branch_id' => $branchId, 'debit' => (float) $scrap->cost_amount, 'credit' => 0, 'description' => 'Scrap '.$scrap->id],
                ['account_id' => $wip->id, 'branch_id' => $branchId, 'debit' => 0, 'credit' => (float) $scrap->cost_amount, 'description' => 'Scrap '.$scrap->id],
            ],
        ], 'production-scrap:'.$scrap->id);
    }

    /** Rework recovery: Dr Inventory / Cr Scrap & Wastage Loss at the scrap value already charged. */
    public function postReworkRecovery(ProductionCompletion $completion, string $value, User $actor): void
    {
        $tenant = $completion->tenant;
        if (! $this->accountingEnabled($tenant) || bccomp($value, '0', 2) <= 0) {
            return;
        }
        $order = $completion->order;
        $fg = $this->accounting->mappingAccount($tenant, AccountMapping::FINISHED_GOODS, $order->branch_id);
        $loss = $this->accounting->mappingAccount($tenant, AccountMapping::SCRAP_LOSS, $order->branch_id);
        $this->journals->postOnce($tenant, $actor, [
            'branch_id' => $order->branch_id, 'entry_date' => $completion->completed_at->toDateString(),
            'type' => JournalEntry::PRODUCTION, 'source_type' => ProductionCompletion::class, 'source_id' => $completion->id,
            'description' => 'Rework recovery: '.$order->reference,
            'lines' => [
                ['account_id' => $fg->id, 'branch_id' => $order->branch_id, 'debit' => (float) $value, 'credit' => 0, 'description' => 'Rework completion '.$completion->id],
                ['account_id' => $loss->id, 'branch_id' => $order->branch_id, 'debit' => 0, 'credit' => (float) $value, 'description' => 'Rework completion '.$completion->id],
            ],
        ], 'production-rework:'.$completion->id);
    }

    /** Actual labour/other cost with a cash/bank source: Dr WIP / Cr Cash-Bank. Estimates and sourceless costs are never posted. */
    public function postProductionCost(ProductionCost $cost, User $actor): void
    {
        $tenant = $cost->tenant;
        if (! $this->accountingEnabled($tenant) || $cost->is_estimate || bccomp((string) $cost->amount, '0', 2) <= 0) {
            return;
        }
        $order = $cost->order;
        $wip = $this->accounting->mappingAccount($tenant, AccountMapping::WORK_IN_PROGRESS, $order->branch_id);
        if ($cost->cost_type === ProductionCost::LABOUR && $cost->source === 'payroll') {
            $credit = $this->accounting->mappingAccount($tenant, AccountMapping::SALARY_PAYABLE, $order->branch_id);
        } elseif ($cost->cash_bank_account_id) {
            $credit = $cost->cashBankAccount->account;
        } else {
            return;
        }
        $this->journals->postOnce($tenant, $actor, [
            'branch_id' => $order->branch_id, 'entry_date' => now()->toDateString(),
            'type' => JournalEntry::PRODUCTION, 'source_type' => ProductionCost::class, 'source_id' => $cost->id,
            'description' => 'Production cost: '.$order->reference.' ('.$cost->cost_type.')',
            'lines' => [
                ['account_id' => $wip->id, 'branch_id' => $order->branch_id, 'debit' => (float) $cost->amount, 'credit' => 0, 'description' => $cost->description ?? $cost->cost_type],
                ['account_id' => $credit->id, 'branch_id' => $order->branch_id, 'debit' => 0, 'credit' => (float) $cost->amount, 'description' => $cost->description ?? $cost->cost_type],
            ],
        ], 'production-cost:'.$cost->id);
    }

    /** Supplier payment: Dr AP / Cr Cash-Bank; method 'advance' applies a recorded supplier advance instead. */
    public function postPurchasePayment(PurchasePayment $payment, User $actor): void
    {
        $tenant = $payment->purchase->tenant;
        if (! $this->accountingEnabled($tenant)) {
            return;
        }
        $purchase = $payment->purchase;
        $amount = $this->money($payment->amount);
        if (bccomp($amount, '0', 2) <= 0) {
            return;
        }
        $apAccount = $this->accounting->mappingAccount($tenant, AccountMapping::ACCOUNTS_PAYABLE, $purchase->branch_id);
        if ($payment->payment_method === 'advance') {
            $creditAccount = $this->accounting->mappingAccount($tenant, AccountMapping::SUPPLIER_ADVANCES, $purchase->branch_id);
        } else {
            $creditAccount = $this->moneyAccount($tenant, $payment->payment_method, $purchase->branch_id);
        }
        $this->journals->postOnce($tenant, $actor, [
            'branch_id' => $purchase->branch_id, 'entry_date' => $payment->paid_at->toDateString(),
            'type' => JournalEntry::PAYMENT, 'source_type' => PurchasePayment::class, 'source_id' => $payment->id,
            'description' => 'Supplier payment for '.$purchase->reference,
            'lines' => [
                ['account_id' => $apAccount->id, 'branch_id' => $purchase->branch_id, 'debit' => (float) $amount, 'credit' => 0, 'supplier_id' => $purchase->supplier_id, 'description' => 'Payment '.$purchase->reference],
                ['account_id' => $creditAccount->id, 'branch_id' => $purchase->branch_id, 'debit' => 0, 'credit' => (float) $amount, 'supplier_id' => $purchase->supplier_id, 'description' => 'Payment '.$purchase->reference],
            ],
        ], 'purchase-payment:'.$payment->id);
    }

    /** Return to supplier: Dr AP / Cr Inventory at the original purchase cost. */
    public function postPurchaseReturn(PurchaseReturn $return, User $actor): void
    {
        $tenant = $return->purchase->tenant;
        if (! $this->accountingEnabled($tenant)) {
            return;
        }
        $purchase = $return->purchase;
        $value = $this->money($return->total_value);
        if (bccomp($value, '0', 2) <= 0) {
            return;
        }
        $apAccount = $this->accounting->mappingAccount($tenant, AccountMapping::ACCOUNTS_PAYABLE, $purchase->branch_id);
        $inventoryAccount = $this->accounting->mappingAccount($tenant, AccountMapping::INVENTORY, $purchase->branch_id);
        $this->journals->postOnce($tenant, $actor, [
            'branch_id' => $purchase->branch_id, 'entry_date' => now()->toDateString(),
            'type' => JournalEntry::RETURN, 'source_type' => PurchaseReturn::class, 'source_id' => $return->id,
            'description' => 'Return to supplier: '.$purchase->reference,
            'lines' => [
                ['account_id' => $apAccount->id, 'branch_id' => $purchase->branch_id, 'debit' => (float) $value, 'credit' => 0, 'supplier_id' => $purchase->supplier_id, 'description' => 'Return '.$return->return_no],
                ['account_id' => $inventoryAccount->id, 'branch_id' => $purchase->branch_id, 'debit' => 0, 'credit' => (float) $value, 'supplier_id' => $purchase->supplier_id, 'description' => 'Return '.$return->return_no],
            ],
        ], 'purchase-return:'.$return->id);
    }

    // ------------------------------------------------------------------
    // Expenses, cash/bank, registers, advances
    // ------------------------------------------------------------------

    /** Paid expense: Dr expense account / Cr cash-bank account; unpaid (payable) expense: Dr expense / Cr AP. */
    public function postExpense(Expense $expense, User $actor): void
    {
        $tenant = $expense->tenant;
        if (! $this->accountingEnabled($tenant)) {
            return;
        }
        $amount = $this->money($expense->amount);
        if (bccomp($amount, '0', 2) <= 0) {
            return;
        }
        $expenseAccount = $expense->category->account;
        if ($expense->payment_status === 'paid' && $expense->cash_bank_account_id) {
            $creditAccount = $expense->cashBankAccount->account;
        } else {
            $creditAccount = $this->accounting->mappingAccount($tenant, AccountMapping::ACCOUNTS_PAYABLE, $expense->branch_id);
        }
        $this->journals->postOnce($tenant, $actor, [
            'branch_id' => $expense->branch_id, 'entry_date' => $expense->expense_date->toDateString(),
            'type' => JournalEntry::EXPENSE, 'source_type' => Expense::class, 'source_id' => $expense->id,
            'description' => 'Expense: '.$expense->title,
            'lines' => [
                ['account_id' => $expenseAccount->id, 'branch_id' => $expense->branch_id, 'debit' => (float) $amount, 'credit' => 0, 'supplier_id' => $expense->supplier_id, 'description' => $expense->title],
                ['account_id' => $creditAccount->id, 'branch_id' => $expense->branch_id, 'debit' => 0, 'credit' => (float) $amount, 'supplier_id' => $expense->supplier_id, 'description' => $expense->title],
            ],
        ], 'expense:'.$expense->id);
    }

    /**
     * Pay an already-accrued expense: clear the payable created by the
     * accrual journal. Dr Accounts Payable / Cr Cash-Bank.
     */
    public function postExpensePayment(Expense $expense, User $actor): void
    {
        $tenant = $expense->tenant;
        if (! $this->accountingEnabled($tenant)) {
            return;
        }
        $amount = $this->money($expense->amount);
        if (bccomp($amount, '0', 2) <= 0 || ! $expense->cash_bank_account_id) {
            return;
        }
        $apAccount = $this->accounting->mappingAccount($tenant, AccountMapping::ACCOUNTS_PAYABLE, $expense->branch_id);
        $this->journals->postOnce($tenant, $actor, [
            'branch_id' => $expense->branch_id, 'entry_date' => ($expense->paid_at ?? now())->toDateString(),
            'type' => JournalEntry::EXPENSE, 'source_type' => Expense::class, 'source_id' => $expense->id,
            'description' => 'Expense payment: '.$expense->title,
            'lines' => [
                ['account_id' => $apAccount->id, 'branch_id' => $expense->branch_id, 'debit' => (float) $amount, 'credit' => 0, 'supplier_id' => $expense->supplier_id, 'description' => $expense->title],
                ['account_id' => $expense->cashBankAccount->account_id, 'branch_id' => $expense->branch_id, 'debit' => 0, 'credit' => (float) $amount, 'supplier_id' => $expense->supplier_id, 'description' => $expense->title],
            ],
        ], 'expense-pay:'.$expense->id);
    }

    /**
     * Generic cash/bank journal. $lines are already resolved by the
     * caller (CashBankService); this only gates on the entitlement and
     * posts idempotently.
     */
    public function postCashBank(Tenant $tenant, User $actor, array $data, string $idempotencyKey): ?JournalEntry
    {
        if (! $this->accountingEnabled($tenant)) {
            return null;
        }

        return $this->journals->postOnce($tenant, $actor, $data, $idempotencyKey);
    }

    /** Register closing difference only: shortage Dr expense / Cr Cash; overage Dr Cash / Cr Other Income. */
    public function postRegisterDifference(RegisterSession $session, User $actor): void
    {
        $tenant = $session->tenant;
        if (! $this->accountingEnabled($tenant)) {
            return;
        }
        $difference = $this->money($session->difference ?? 0);
        if (bccomp($difference, '0', 2) === 0) {
            return;
        }
        $cashAccount = $this->accounting->mappingAccount($tenant, AccountMapping::CASH, $session->branch_id);
        if (bccomp($difference, '0', 2) < 0) {
            $shortage = $this->accounting->mappingAccount($tenant, AccountMapping::CASH_SHORTAGE_EXPENSE, $session->branch_id);
            $lines = [
                ['account_id' => $shortage->id, 'branch_id' => $session->branch_id, 'debit' => (float) bcmul($difference, '-1', 2), 'credit' => 0, 'description' => 'Cash shortage, register #'.$session->id],
                ['account_id' => $cashAccount->id, 'branch_id' => $session->branch_id, 'debit' => 0, 'credit' => (float) bcmul($difference, '-1', 2), 'description' => 'Cash shortage, register #'.$session->id],
            ];
        } else {
            $income = $this->accounting->mappingAccount($tenant, AccountMapping::CASH_OVERAGE_INCOME, $session->branch_id);
            $lines = [
                ['account_id' => $cashAccount->id, 'branch_id' => $session->branch_id, 'debit' => (float) $difference, 'credit' => 0, 'description' => 'Cash overage, register #'.$session->id],
                ['account_id' => $income->id, 'branch_id' => $session->branch_id, 'debit' => 0, 'credit' => (float) $difference, 'description' => 'Cash overage, register #'.$session->id],
            ];
        }
        $this->journals->postOnce($tenant, $actor, [
            'branch_id' => $session->branch_id, 'entry_date' => $session->closed_at?->toDateString() ?? now()->toDateString(),
            'type' => JournalEntry::REGISTER, 'source_type' => RegisterSession::class, 'source_id' => $session->id,
            'description' => 'Register closing difference #'.$session->id, 'lines' => $lines,
        ], 'register:'.$session->id.':diff');
    }

    /** Validate an advance-application payment against the recorded advance balance. */
    public function assertAdvanceSufficient(Tenant $tenant, string $kind, int $partyId, float $amount): void
    {
        $balance = $kind === 'customer'
            ? $this->accounting->customerAdvanceBalance($tenant, \App\Models\Customer::where('tenant_id', $tenant->id)->findOrFail($partyId))
            : $this->accounting->supplierAdvanceBalance($tenant, \App\Models\Supplier::where('tenant_id', $tenant->id)->findOrFail($partyId));
        if ($amount > $balance + 0.005) {
            throw ValidationException::withMessages(['amount' => 'The recorded advance balance ('.number_format($balance, 2).') is less than this payment. Record the advance first.']);
        }
    }

    // ------------------------------------------------------------------
    // Payroll (Phase 7)
    //
    // Approval: Dr Salary Expense / Cr Salary Payable.
    //   Expense = gross earnings − all non-advance deductions (absence,
    //   late and configured deductions reduce the amount earned).
    //   Payable = net pay + advance recoveries (settled at payment).
    // Payment:  Dr Salary Payable / Cr Cash-Bank (net) / Cr Employee
    //   Advances (recoveries).
    // Advance:  Dr Employee Advances / Cr Cash-Bank.
    // Signed amounts (supplementary corrections) flip the side of the
    // affected line so the entry stays balanced in every case.
    // ------------------------------------------------------------------

    /** One journal line for a possibly-signed amount. $debitNormal=true means a positive amount debits the account. */
    private function signedLine(int $accountId, ?int $branchId, string $amount, string $description, bool $debitNormal): ?array
    {
        if (bccomp($amount, '0', 2) === 0) {
            return null;
        }
        $positive = bccomp($amount, '0', 2) > 0;
        $value = (float) ($positive ? $amount : bcmul($amount, '-1', 2));
        $debit = $debitNormal === $positive;

        return ['account_id' => $accountId, 'branch_id' => $branchId, 'debit' => $debit ? $value : 0, 'credit' => $debit ? 0 : $value, 'description' => $description];
    }

    public function postPayrollApproval(\App\Models\PayrollRun $run, User $actor): ?JournalEntry
    {
        $tenant = $run->tenant;
        if (! $this->accountingEnabled($tenant)) {
            return null;
        }
        $expense = bcsub($this->money($run->total_gross), $this->money($run->total_deductions), 2);
        $recovery = $this->money($run->items()->sum('advance_recovery'));
        $payable = bcadd($this->money($run->total_net), $recovery, 2);
        if (bccomp($expense, '0', 2) === 0 && bccomp($payable, '0', 2) === 0) {
            return null;
        }
        $expenseAccount = $this->accounting->mappingAccount($tenant, AccountMapping::SALARY_EXPENSE, $run->branch_id ?? 0);
        $payableAccount = $this->accounting->mappingAccount($tenant, AccountMapping::SALARY_PAYABLE, $run->branch_id ?? 0);
        $lines = array_values(array_filter([
            $this->signedLine($expenseAccount->id, $run->branch_id, $expense, 'Payroll '.$run->month, true),
            $this->signedLine($payableAccount->id, $run->branch_id, $payable, 'Payroll '.$run->month, false),
        ]));
        if (count($lines) < 2) {
            return null;
        }

        return $this->journals->postOnce($tenant, $actor, [
            'branch_id' => $run->branch_id, 'entry_date' => $run->period_end->toDateString(),
            'type' => JournalEntry::PAYROLL, 'source_type' => \App\Models\PayrollRun::class, 'source_id' => $run->id,
            'description' => 'Payroll approval '.$run->month, 'lines' => $lines,
        ], 'payroll:'.$run->id.':approval');
    }

    public function postPayrollPayment(\App\Models\PayrollRun $run, User $actor): ?JournalEntry
    {
        $tenant = $run->tenant;
        if (! $this->accountingEnabled($tenant)) {
            return null;
        }
        if (! $run->cash_bank_account_id) {
            return null;
        }
        $net = $this->money($run->total_net);
        $recovery = $this->money($run->items()->sum('advance_recovery'));
        $payable = bcadd($net, $recovery, 2);
        if (bccomp($payable, '0', 2) === 0 && bccomp($net, '0', 2) === 0) {
            return null;
        }
        $payableAccount = $this->accounting->mappingAccount($tenant, AccountMapping::SALARY_PAYABLE, $run->branch_id ?? 0);
        $advancesAccount = $this->accounting->mappingAccount($tenant, AccountMapping::EMPLOYEE_ADVANCES, $run->branch_id ?? 0);
        $lines = array_values(array_filter([
            $this->signedLine($payableAccount->id, $run->branch_id, $payable, 'Payroll payment '.$run->month, true),
            $this->signedLine($run->cashBankAccount->account_id, $run->branch_id, $net, 'Payroll payment '.$run->month, false),
            $this->signedLine($advancesAccount->id, $run->branch_id, $recovery, 'Advance recovery '.$run->month, false),
        ]));
        if (count($lines) < 2) {
            return null;
        }

        return $this->journals->postOnce($tenant, $actor, [
            'branch_id' => $run->branch_id, 'entry_date' => now()->toDateString(),
            'type' => JournalEntry::PAYROLL, 'source_type' => \App\Models\PayrollRun::class, 'source_id' => $run->id,
            'description' => 'Payroll payment '.$run->month, 'lines' => $lines,
        ], 'payroll:'.$run->id.':payment');
    }

    public function postSalaryAdvance(\App\Models\SalaryAdvance $advance, User $actor): ?JournalEntry
    {
        $tenant = $advance->tenant;
        if (! $this->accountingEnabled($tenant)) {
            return null;
        }
        if (! $advance->cash_bank_account_id) {
            return null;
        }
        $amount = $this->money($advance->amount);
        if (bccomp($amount, '0', 2) <= 0) {
            return null;
        }
        $advancesAccount = $this->accounting->mappingAccount($tenant, AccountMapping::EMPLOYEE_ADVANCES, $advance->employee->branch_id);
        $lines = [
            ['account_id' => $advancesAccount->id, 'branch_id' => $advance->employee->branch_id, 'debit' => (float) $amount, 'credit' => 0, 'description' => 'Salary advance: '.$advance->employee->name],
            ['account_id' => $advance->cashBankAccount->account_id, 'branch_id' => $advance->employee->branch_id, 'debit' => 0, 'credit' => (float) $amount, 'description' => 'Salary advance: '.$advance->employee->name],
        ];

        return $this->journals->postOnce($tenant, $actor, [
            'branch_id' => $advance->employee->branch_id, 'entry_date' => $advance->advance_date->toDateString(),
            'type' => JournalEntry::PAYROLL, 'source_type' => \App\Models\SalaryAdvance::class, 'source_id' => $advance->id,
            'description' => 'Salary advance: '.$advance->employee->name, 'lines' => $lines,
        ], 'salary-advance:'.$advance->id);
    }

    public function cashBankAccountForMethod(Tenant $tenant, string $method, int $branchId = 0): CashBankAccount
    {
        $account = $this->moneyAccount($tenant, $method, $branchId);

        return CashBankAccount::where('tenant_id', $tenant->id)->where('account_id', $account->id)->first()
            ?? CashBankAccount::where('tenant_id', $tenant->id)->where('type', $method === 'cash' ? 'cash' : 'bank')->where('is_active', true)->orderBy('id')->first()
            ?? throw new ValidationException(['account_mapping' => 'No cash/bank account is set up for this payment method.']);
    }
}
