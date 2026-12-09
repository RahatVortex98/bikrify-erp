<?php

namespace App\Http\Controllers;

use App\Models\EmployeeDocument;
use App\Models\PayrollItem;
use App\Services\HrService;
use App\Services\PayrollService;
use App\Support\Tenancy\TenantContext;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tenant-isolated, access-controlled delivery of payslips and employee
 * documents. Payslip data lives in the tenant-scoped payroll snapshot;
 * documents live on the private disk. Neither is ever served by a
 * guessable public URL.
 */
class HrAccessController extends Controller
{
    public function payslip(PayrollItem $item, PayrollService $payroll)
    {
        $tenant = TenantContext::get() ?? auth()->user()->tenant;
        $actor = auth()->user();
        if ($item->tenant_id !== $tenant->id) {
            abort(404);
        }
        if (! $payroll->canViewPayslip($item, $actor)) {
            abort(403, 'You do not have access to this payslip.');
        }
        $item->load(['employee', 'run']);

        return view('app.payslip', ['item' => $item, 'tenant' => $tenant]);
    }

    public function document(EmployeeDocument $document, HrService $hr): Response
    {
        $tenant = TenantContext::get() ?? auth()->user()->tenant;
        $actor = auth()->user();
        if ($document->tenant_id !== $tenant->id) {
            abort(404);
        }
        try {
            $contents = $hr->documentContents($document, $actor);
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            abort(403, $e->getMessage());
        }

        return response($contents, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="'.preg_replace('/["\r\n\/\\\\]/', '_', basename($document->file_name)).'"',
        ]);
    }
}
