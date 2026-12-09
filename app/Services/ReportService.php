<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Customer;
use App\Models\Sale;
use App\Models\SaleItem;
use App\Models\SalePayment;
use App\Models\SaleReturn;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Sales reporting. Revenue is recognised from completed and
 * fully/partially returned invoices only — cancelled and draft sales
 * never count. Gross profit uses the inventory cost snapshots stored
 * on sale items at checkout. Net profit is deliberately NOT calculated:
 * it needs expense and accounting integration, which is a later phase.
 */
final class ReportService
{
    public function __construct(private CustomerService $customers) {}

    private function revenueQuery(Tenant $tenant, User $actor, array $filters = []): Builder
    {
        $query = Sale::where('tenant_id', $tenant->id)
            ->whereIn('status', [Sale::COMPLETED, Sale::RETURNED]);
        $accessible = $actor->accessibleBranchIds();
        if (! $actor->isTenantOwner() && ! $actor->isTenantAdmin()) {
            $query->whereIn('branch_id', $accessible);
        }
        if (! empty($filters['branch_id'])) {
            $query->where('branch_id', (int) $filters['branch_id']);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('sold_at', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('sold_at', '<=', $filters['to']);
        }

        return $query;
    }

    private function revenueOf(Sale $sale): float
    {
        return round((float) $sale->grand_total - (float) $sale->returned_total, 2);
    }

    private function cogsFor(Collection $sales): float
    {
        $ids = $sales->pluck('id')->all();
        if ($ids === []) {
            return 0.0;
        }
        $items = SaleItem::whereIn('sale_id', $ids)->get();
        $cogs = 0.0;
        foreach ($items as $item) {
            $sold = max(0, (float) $item->base_quantity - (float) $item->returned_quantity);
            $cogs += $sold * (float) $item->unit_cost;
        }

        return round($cogs, 2);
    }

    private function summarize(Collection $sales): array
    {
        $revenue = $sales->sum(fn (Sale $s) => $this->revenueOf($s));
        $cogs = $this->cogsFor($sales);

        return [
            'orders' => $sales->count(),
            'revenue' => round($revenue, 2),
            'discounts' => round($sales->sum(fn (Sale $s) => (float) $s->discount_total), 2),
            'tax' => round($sales->sum(fn (Sale $s) => (float) $s->tax_total), 2),
            'cogs' => $cogs,
            'gross_profit' => round($revenue - $cogs, 2),
        ];
    }

    public function dailySales(Tenant $tenant, User $actor, array $filters = []): array
    {
        $sales = $this->revenueQuery($tenant, $actor, $filters)->with('items')->get();
        $grouped = $sales->groupBy(fn (Sale $s) => $s->sold_at?->toDateString() ?? $s->created_at->toDateString());

        return $grouped->map(fn (Collection $day, string $date) => array_merge(['date' => $date], $this->summarize($day)))
            ->sortKeys()->values()->all();
    }

    public function monthlySales(Tenant $tenant, User $actor, array $filters = []): array
    {
        $sales = $this->revenueQuery($tenant, $actor, $filters)->with('items')->get();
        $grouped = $sales->groupBy(fn (Sale $s) => $s->sold_at?->format('Y-m') ?? $s->created_at->format('Y-m'));

        return $grouped->map(fn (Collection $month, string $key) => array_merge(['month' => $key], $this->summarize($month)))
            ->sortKeys()->values()->all();
    }

    public function salesByProduct(Tenant $tenant, User $actor, array $filters = []): array
    {
        $sales = $this->revenueQuery($tenant, $actor, $filters)->get();
        $items = SaleItem::whereIn('sale_id', $sales->pluck('id')->all())->with('product')->get();
        $grouped = $items->groupBy('product_id');

        return $grouped->map(function (Collection $rows, int $productId) {
            $revenue = 0.0;
            $cogs = 0.0;
            $qty = 0.0;
            foreach ($rows as $item) {
                $sold = max(0, (float) $item->base_quantity - (float) $item->returned_quantity);
                $share = (float) $item->base_quantity > 0 ? $sold / (float) $item->base_quantity : 0;
                $revenue += (float) $item->line_total * $share;
                $cogs += $sold * (float) $item->unit_cost;
                $qty += $sold;
            }

            return [
                'product_id' => $productId,
                'name' => $rows->first()->product?->name ?? 'Unknown product',
                'sku' => $rows->first()->product?->sku,
                'quantity' => round($qty, 4),
                'revenue' => round($revenue, 2),
                'cogs' => round($cogs, 2),
                'gross_profit' => round($revenue - $cogs, 2),
            ];
        })->sortByDesc('revenue')->values()->all();
    }

    public function salesByCategory(Tenant $tenant, User $actor, array $filters = []): array
    {
        $byProduct = $this->salesByProduct($tenant, $actor, $filters);
        $categories = Category::where('tenant_id', $tenant->id)->pluck('name', 'id')->all();
        $productCategories = \App\Models\Product::where('tenant_id', $tenant->id)->pluck('category_id', 'id')->all();
        $grouped = [];
        foreach ($byProduct as $row) {
            $categoryId = $productCategories[$row['product_id']] ?? null;
            $name = $categoryId ? ($categories[$categoryId] ?? 'Uncategorized') : 'Uncategorized';
            $grouped[$name] ??= ['category' => $name, 'quantity' => 0.0, 'revenue' => 0.0, 'gross_profit' => 0.0];
            $grouped[$name]['quantity'] += $row['quantity'];
            $grouped[$name]['revenue'] += $row['revenue'];
            $grouped[$name]['gross_profit'] += $row['gross_profit'];
        }
        foreach ($grouped as &$row) {
            $row['quantity'] = round($row['quantity'], 4);
            $row['revenue'] = round($row['revenue'], 2);
            $row['gross_profit'] = round($row['gross_profit'], 2);
        }

        return collect($grouped)->sortByDesc('revenue')->values()->all();
    }

    public function salesByCustomer(Tenant $tenant, User $actor, array $filters = []): array
    {
        $sales = $this->revenueQuery($tenant, $actor, $filters)->with('customer')->get();
        $grouped = $sales->groupBy(fn (Sale $s) => $s->customer_id ?? 0);

        return $grouped->map(function (Collection $rows, int $customerId) use ($tenant) {
            $customer = $rows->first()->customer;
            $dues = 0.0;
            if ($customer) {
                $dues = $this->customers->duesBalance($tenant, $customer);
            }

            return [
                'customer_id' => $customerId ?: null,
                'name' => $customer?->name ?? 'Walk-in',
                'orders' => $rows->count(),
                'revenue' => round($rows->sum(fn (Sale $s) => $this->revenueOf($s)), 2),
                'outstanding_dues' => $dues,
            ];
        })->sortByDesc('revenue')->values()->all();
    }

    public function salesByCashier(Tenant $tenant, User $actor, array $filters = []): array
    {
        $sales = $this->revenueQuery($tenant, $actor, $filters)->with('cashier')->get();

        return $sales->groupBy('cashier_id')->map(function (Collection $rows, ?int $cashierId) {
            return [
                'cashier_id' => $cashierId,
                'name' => $rows->first()->cashier?->name ?? 'Unknown',
                'orders' => $rows->count(),
                'revenue' => round($rows->sum(fn (Sale $s) => $this->revenueOf($s)), 2),
            ];
        })->sortByDesc('revenue')->values()->all();
    }

    public function salesByBranch(Tenant $tenant, User $actor, array $filters = []): array
    {
        $sales = $this->revenueQuery($tenant, $actor, $filters)->with('branch')->get();

        return $sales->groupBy('branch_id')->map(function (Collection $rows, int $branchId) {
            return [
                'branch_id' => $branchId,
                'name' => $rows->first()->branch?->name ?? 'Unknown branch',
                'orders' => $rows->count(),
                'revenue' => round($rows->sum(fn (Sale $s) => $this->revenueOf($s)), 2),
            ];
        })->sortByDesc('revenue')->values()->all();
    }

    public function paymentMethodBreakdown(Tenant $tenant, User $actor, array $filters = []): array
    {
        $sales = $this->revenueQuery($tenant, $actor, $filters)->get();
        $payments = SalePayment::where('tenant_id', $tenant->id)->whereIn('sale_id', $sales->pluck('id')->all())->get();
        $grouped = $payments->groupBy('payment_method');

        return $grouped->map(function (Collection $rows, string $method) {
            $paid = $rows->where('kind', SalePayment::PAYMENT)->sum('amount');
            $refunded = $rows->where('kind', SalePayment::REFUND)->sum('amount');

            return [
                'method' => $method, 'payments' => round((float) $paid, 2),
                'refunds' => round((float) $refunded, 2),
                'net' => round((float) $paid - (float) $refunded, 2),
                'count' => $rows->where('kind', SalePayment::PAYMENT)->count(),
            ];
        })->sortByDesc('net')->values()->all();
    }

    public function discountsAndTax(Tenant $tenant, User $actor, array $filters = []): array
    {
        $sales = $this->revenueQuery($tenant, $actor, $filters)->get();

        return [
            'orders' => $sales->count(),
            'discounts' => round($sales->sum(fn (Sale $s) => (float) $s->discount_total), 2),
            'tax' => round($sales->sum(fn (Sale $s) => (float) $s->tax_total), 2),
            'discounted_orders' => $sales->where('discount_total', '>', 0)->count(),
            'revenue' => round($sales->sum(fn (Sale $s) => $this->revenueOf($s)), 2),
        ];
    }

    public function returnsAndRefunds(Tenant $tenant, User $actor, array $filters = []): array
    {
        $sales = $this->revenueQuery($tenant, $actor, $filters)->get();
        $returns = SaleReturn::where('tenant_id', $tenant->id)->whereIn('sale_id', $sales->pluck('id')->all())->get();

        return [
            'return_count' => $returns->count(),
            'returned_value' => round($returns->sum('total_value'), 2),
            'cash_refunds' => round($returns->sum('refund_amount'), 2),
            'store_credit_issued' => round($returns->sum('store_credit_amount'), 2),
        ];
    }

    public function grossProfitSummary(Tenant $tenant, User $actor, array $filters = []): array
    {
        $sales = $this->revenueQuery($tenant, $actor, $filters)->with('items')->get();
        $summary = $this->summarize($sales);
        $summary['margin_percent'] = $summary['revenue'] > 0
            ? round($summary['gross_profit'] / $summary['revenue'] * 100, 2) : 0.0;

        return $summary;
    }

    /** Customers with money still owed, plus every open invoice. */
    public function outstandingDues(Tenant $tenant, User $actor, array $filters = []): array
    {
        $customers = Customer::where('tenant_id', $tenant->id)->get();
        $rows = [];
        foreach ($customers as $customer) {
            $dues = $this->customers->duesBalance($tenant, $customer);
            if ($dues > 0.005) {
                $rows[] = [
                    'customer_id' => $customer->id, 'name' => $customer->name,
                    'code' => $customer->code, 'phone' => $customer->phone,
                    'credit_limit' => (float) $customer->credit_limit,
                    'store_credit' => $this->customers->storeCreditBalance($tenant, $customer),
                    'outstanding_dues' => $dues,
                ];
            }
        }
        usort($rows, fn ($a, $b) => $b['outstanding_dues'] <=> $a['outstanding_dues']);

        $openSales = $this->revenueQuery($tenant, $actor, $filters)->with('customer')->get()
            ->filter(fn (Sale $s) => $s->dueAmount() > 0.005)
            ->map(fn (Sale $s) => [
                'invoice_no' => $s->invoice_no, 'customer' => $s->customer?->name ?? 'Walk-in',
                'sold_at' => $s->sold_at?->toDateString(), 'grand_total' => (float) $s->grand_total,
                'paid' => (float) $s->paid, 'due' => $s->dueAmount(),
            ])->values()->all();

        return ['customers' => $rows, 'open_invoices' => $openSales];
    }
}
