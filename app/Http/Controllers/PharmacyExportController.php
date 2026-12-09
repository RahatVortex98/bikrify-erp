<?php

namespace App\Http\Controllers;

use App\Services\PharmacyService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** CSV exports for pharmacy reports; all rows come from the branch-scoped report services. */
class PharmacyExportController extends Controller
{
    public function export(Request $request, string $report, PharmacyService $pharmacy): StreamedResponse
    {
        $tenant = TenantContext::get() ?? auth()->user()->tenant;
        $actor = auth()->user();
        $filters = $request->only(['from', 'to', 'branch_id', 'product_id', 'warning_days']);

        [$headers, $rows, $filename] = match ($report) {
            'batch-stock' => $this->batchStock($tenant, $actor, $filters, $pharmacy),
            'expiry' => $this->expiry($tenant, $actor, $filters, $pharmacy),
            'medicine-sales' => $this->medicineSales($tenant, $actor, $filters, $pharmacy),
            'dispensing' => $this->dispensing($tenant, $actor, $filters, $pharmacy),
            default => abort(404),
        };
        $csv = $pharmacy->toCsv($headers, $rows);

        return response()->streamDownload(function () use ($csv): void {
            echo $csv;
        }, $filename);
    }

    private function batchStock($tenant, $actor, $filters, PharmacyService $pharmacy): array
    {
        $rows = [];
        foreach ($pharmacy->batchStockReport($tenant, $actor, $filters) as $row) {
            $rows[] = [$row['batch']->batch_number, $row['product']->name, $row['status'], $row['quantity'], $row['available'], $row['batch']->expiry_date?->toDateString()];
        }

        return [['Batch', 'Product', 'Status', 'Quantity', 'Available', 'Expiry'], $rows, 'batch-stock.csv'];
    }

    private function expiry($tenant, $actor, $filters, PharmacyService $pharmacy): array
    {
        $report = $pharmacy->expiryReport($tenant, $actor, $filters);
        $rows = [];
        foreach ([...$report['near_expiry'], ...$report['expired']] as $row) {
            $rows[] = [$row['batch']->batch_number, $row['product']->name, $row['batch']->expiry_date?->toDateString(), $row['stock']['available'], $row['batch']->isExpired() ? 'Expired' : 'Near expiry'];
        }

        return [['Batch', 'Product', 'Expiry', 'Available', 'State'], $rows, 'expiry-report.csv'];
    }

    private function medicineSales($tenant, $actor, $filters, PharmacyService $pharmacy): array
    {
        $rows = [];
        foreach ($pharmacy->medicineSalesReport($tenant, $actor, $filters) as $row) {
            $rows[] = [$row['product']->name, $row['generic_name'], $row['quantity'], $row['revenue'], $row['cogs'], $row['gross_profit']];
        }

        return [['Medicine', 'Generic', 'Quantity', 'Revenue', 'COGS', 'Gross profit'], $rows, 'medicine-sales.csv'];
    }

    private function dispensing($tenant, $actor, $filters, PharmacyService $pharmacy): array
    {
        $rows = [];
        foreach ($pharmacy->dispensingReport($tenant, $actor, $filters) as $row) {
            $rows[] = [$row->prescription->reference, $row->prescription->patient_name, $row->item->product->name, $row->batch?->batch_number, $row->quantity, $row->dispensed_at?->toDateTimeString(), $row->sale->invoice_no];
        }

        return [['Prescription', 'Patient', 'Medicine', 'Batch', 'Quantity', 'Dispensed at', 'Invoice'], $rows, 'dispensing-report.csv'];
    }
}
