<?php

namespace App\Http\Controllers;

use App\Services\ProductImportExportService;
use App\Support\Tenancy\TenantContext;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProductExportController extends Controller
{
    public function export(ProductImportExportService $service): StreamedResponse
    {
        $tenant = TenantContext::get();
        abort_unless($tenant, 403);
        $csv = $service->exportCsv($tenant);

        return response()->streamDownload(
            function () use ($csv) {
                echo $csv;
            },
            'products-'.$tenant->slug.'-'.now()->format('Y-m-d').'.csv',
            ['Content-Type' => 'text/csv']
        );
    }
}
