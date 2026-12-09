<?php

namespace App\Http\Controllers;

use App\Models\BatchRecall;
use App\Models\Prescription;
use App\Services\PharmacyService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Tenant-isolated, access-controlled delivery of prescription
 * attachments and recall documents from private storage. Neither is
 * ever served by a guessable public URL.
 */
class PharmacyAccessController extends Controller
{
    private static function safeFileName(string $name): string
    {
        return preg_replace('/["\r\n\/\\\\]/', '_', basename($name)) ?: 'file';
    }

    public function prescriptionAttachment(Prescription $prescription, PharmacyService $pharmacy): Response
    {
        $tenant = TenantContext::get() ?? auth()->user()->tenant;
        $actor = auth()->user();
        if ($prescription->tenant_id !== $tenant->id) {
            abort(404);
        }
        try {
            $contents = $pharmacy->attachmentContents($prescription, $actor);
        } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
            abort(403, $e->getMessage());
        } catch (\Illuminate\Validation\ValidationException $e) {
            abort(404, 'No attachment.');
        }

        return response($contents, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="'.self::safeFileName($prescription->attachment_name ?? 'prescription').'"',
        ]);
    }

    public function recallDocument(BatchRecall $recall, PharmacyService $pharmacy): Response
    {
        $tenant = TenantContext::get() ?? auth()->user()->tenant;
        $actor = auth()->user();
        if ($recall->tenant_id !== $tenant->id) {
            abort(404);
        }
        $pharmacy->requirePharmacy($tenant, $actor);
        $pharmacy->requirePermission($actor, 'pharmacy.recall.manage');
        if (! $recall->document_path) {
            abort(404, 'No document.');
        }

        return response(Storage::disk('local')->get($recall->document_path), 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Disposition' => 'attachment; filename="'.self::safeFileName($recall->document_name ?? 'recall-document').'"',
        ]);
    }
}
