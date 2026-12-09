<?php

namespace App\Http\Controllers;

use App\Models\Expense;
use App\Services\ExpenseService;
use App\Services\FinancialReportService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CSV exports of financial reports (native fputcsv, consistent with
 * Phase 3) and the tenant-gated expense attachment download.
 */
class AccountingExportController extends Controller
{
    public function export(Request $request, FinancialReportService $reports)
    {
        $tenant = TenantContext::get() ?? auth()->user()->tenant;
        $actor = auth()->user();
        $filters = ['from' => $request->query('from'), 'to' => $request->query('to'), 'branch_id' => $request->query('branch_id')];
        $report = $request->query('report', 'trial_balance');

        [$headers, $rows, $filename] = match ($report) {
            'profit_loss' => $this->profitLossRows($reports->profitAndLoss($tenant, $actor, $filters)),
            'balance_sheet' => $this->balanceSheetRows($reports->balanceSheet($tenant, $actor, $filters)),
            'ar_aging' => $this->agingRows($reports->arAging($tenant, $actor, $filters), 'customer'),
            'ap_aging' => $this->agingRows($reports->apAging($tenant, $actor, $filters), 'supplier'),
            default => $this->trialBalanceRows($reports->trialBalance($tenant, $actor, $filters)),
        };

        $csv = $reports->toCsv($headers, $rows);

        return response($csv, 200, [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    private function trialBalanceRows(array $data): array
    {
        $rows = [];
        foreach ($data['rows'] as $row) {
            $rows[] = [$row['account']->code, $row['account']->name, $row['account']->type, $row['debit'], $row['credit']];
        }
        $rows[] = ['', 'Totals', '', $data['total_debit'], $data['total_credit']];

        return [['Code', 'Account', 'Type', 'Debit', 'Credit'], $rows, 'trial-balance.csv'];
    }

    private function profitLossRows(array $data): array
    {
        $rows = [
            ['Sales revenue', $data['gross_revenue']],
            ['Sales returns', '-'.$data['sales_returns']],
            ['Net revenue', $data['net_revenue']],
            ['Cost of goods sold', '-'.$data['cogs']],
            ['Gross profit', $data['gross_profit']],
        ];
        foreach ($data['expense_rows'] as $row) {
            $rows[] = [$row['account']->name, '-'.$row['amount']];
        }
        $rows[] = ['Operating expenses', '-'.$data['operating_expenses']];
        foreach ($data['other_income_rows'] as $row) {
            $rows[] = [$row['account']->name, $row['amount']];
        }
        $rows[] = ['Net profit', $data['net_profit']];

        return [['Item', 'Amount (BDT)'], $rows, 'profit-and-loss.csv'];
    }

    private function balanceSheetRows(array $data): array
    {
        $rows = [];
        foreach ($data['sections'] as $label => $sectionRows) {
            $rows[] = [ucfirst($label), ''];
            foreach ($sectionRows as $row) {
                $rows[] = [$row['account']->code.' '.$row['account']->name, $row['balance']];
            }
        }
        $rows[] = ['Current-period profit (in equity)', $data['current_profit']];
        $rows[] = ['Difference (must be 0)', $data['difference']];

        return [['Account', 'Balance (BDT)'], $rows, 'balance-sheet.csv'];
    }

    private function agingRows(array $data, string $partyKey): array
    {
        $rows = [];
        foreach ($data['rows'] as $row) {
            $party = $row[$partyKey];
            $rows[] = [$party?->name ?? 'Walk-in', $row['buckets']['current'], $row['buckets']['d30'], $row['buckets']['d60'], $row['buckets']['d90'], $row['buckets']['over90'], $row['total'], $row['advances']];
        }
        $rows[] = ['Totals', $data['totals']['current'], $data['totals']['d30'], $data['totals']['d60'], $data['totals']['d90'], $data['totals']['over90'], $data['totals']['total'], $data['totals']['advances']];

        return [['Party', 'Current', '1-30', '31-60', '61-90', '90+', 'Total', 'Advances'], $rows, $partyKey.'-aging.csv'];
    }

    public function expenseAttachment(Expense $expense, ExpenseService $service)
    {
        $tenant = TenantContext::get() ?? auth()->user()->tenant;
        if ((int) $expense->tenant_id !== (int) $tenant->id) {
            abort(404);
        }
        $contents = $service->attachmentContents($expense, auth()->user());
        if ($contents === null) {
            abort(404);
        }

        return response($contents, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="'.preg_replace('/["\r\n\/\\\\]/', '_', basename($expense->attachment_path)).'"',
        ]);
    }
}
