<?php
namespace App\Http\Controllers;
use App\Services\ManufacturingReportService;
use App\Services\ManufacturingService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
class ManufacturingExportController extends Controller
{
    public function export(Request $request, string $report, ManufacturingReportService $reports, ManufacturingService $service): StreamedResponse
    {
        $tenant = TenantContext::get() ?? auth()->user()->tenant;
        $actor = auth()->user();
        $service->requireProduction($tenant, $actor);
        $service->requirePermission($actor, 'manufacturing.reports');
        $data = match ($report) {
            'orders' => $reports->orderReport($tenant, $actor),
            'consumption' => $reports->consumptionReport($tenant, $actor),
            'production' => $reports->productionReport($tenant, $actor),
            'cost' => $reports->costReport($tenant, $actor),
            'qc' => $reports->qcReport($tenant, $actor),
            'shortage' => $reports->shortageReport($tenant, $actor),
            default => abort(404),
        };
        $rows = $data['rows'] ?? [];
        $headers = $rows ? array_keys($rows[0]) : ['reference'];
        $csv = $reports->toCsv($headers, $rows);
        return response()->streamDownload(fn () => print($csv), 'manufacturing-'.$report.'.csv', ['Content-Type' => 'text/csv']);
    }
}
