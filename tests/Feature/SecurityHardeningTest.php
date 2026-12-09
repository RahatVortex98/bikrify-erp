<?php

namespace Tests\Feature;

use App\Http\Middleware\SecurityHeaders;
use App\Models\EmployeeDocument;
use App\Models\Prescription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\TenantService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Phase 10: security headers on real HTTP responses + download filename sanitization. */
class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\PlatformSeeder::class);
    }

    private function tenant(): array
    {
        $tenant = app(TenantService::class)->registerTenant([
            'name' => 'Sec', 'email' => 'sec-'.uniqid().'@example.com', 'password' => 'password123',
            'business_name' => 'Sec Co', 'industry_slug' => 'pharmacy', 'plan_slug' => 'enterprise',
        ]);
        $owner = $tenant->users()->firstOrFail();
        $owner->forceFill(['email_verified_at' => now()])->save();

        return [$tenant, $owner];
    }

    public function test_security_headers_present_on_http_responses()
    {
        $response = $this->get('/');
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
        $this->assertFalse($response->headers->has('Strict-Transport-Security'), 'HSTS must not be sent over plain HTTP.');
    }

    public function test_hsts_sent_only_over_https()
    {
        $middleware = app(SecurityHeaders::class);
        $secure = $middleware->handle(Request::create('https://example.test/', 'GET'), fn () => response('ok'));
        $this->assertSame('max-age=31536000; includeSubDomains', $secure->headers->get('Strict-Transport-Security'));
        $plain = $middleware->handle(Request::create('http://example.test/', 'GET'), fn () => response('ok'));
        $this->assertFalse($plain->headers->has('Strict-Transport-Security'));
    }

    /** @dataProvider maliciousFileNames */
    public function test_prescription_download_filename_is_sanitized(string $evil, string $mustNotContain)
    {
        [$tenant, $owner] = $this->tenant();
        Storage::fake('local');
        $path = 'pharmacy-prescriptions/'.$tenant->id.'/1/abc_file.pdf';
        Storage::disk('local')->put($path, 'contents');
        $branch = $tenant->branches()->firstOrFail();
        $rx = Prescription::create([
            'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'reference' => 'RX-'.uniqid(),
            'patient_name' => 'Patient', 'prescriber_name' => 'Dr', 'prescription_date' => now()->toDateString(),
            'status' => 'verified', 'attachment_path' => $path, 'attachment_name' => $evil,
            'created_by' => $owner->id,
        ]);
        $response = $this->actingAs($owner)->get(route('app.pharmacy.prescription.attachment', $rx));
        $response->assertOk();
        $disposition = $response->headers->get('Content-Disposition');
        $this->assertStringNotContainsString("\r", $disposition);
        $this->assertStringNotContainsString("\n", $disposition);
        $this->assertStringNotContainsString($mustNotContain, $disposition);
        $this->assertStringContainsString('attachment;', $disposition);
    }

    public static function maliciousFileNames(): array
    {
        return [
            'quote injection' => ['evil" ; filename="pwned.pdf', '" ;'],
            'crlf injection' => ["evil.pdf\r\nSet-Cookie: hacked=1", "\r\n"],
            'path traversal' => ['../../etc/passwd', '../'],
            'backslash traversal' => ['..\\..\\secret.txt', '\\'],
        ];
    }

    public function test_hr_document_download_filename_is_sanitized()
    {
        [$tenant, $owner] = $this->tenant();
        Storage::fake('local');
        Storage::disk('local')->put('hr-docs/evil.pdf', 'contents');
        $branch = $tenant->branches()->firstOrFail();
        $employee = \App\Models\Employee::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'employee_code' => 'E1', 'name' => 'Test', 'joining_date' => '2026-01-01']);
        $doc = EmployeeDocument::create([
            'tenant_id' => $tenant->id, 'employee_id' => $employee->id, 'name' => 'Contract',
            'file_name' => 'a"b.pdf', 'file_path' => 'hr-docs/evil.pdf',
            'uploaded_by' => $owner->id,
        ]);
        $response = $this->actingAs($owner)->get(route('app.hr.document', $doc));
        $response->assertOk();
        $this->assertStringNotContainsString('a"b.pdf', (string) $response->headers->get('Content-Disposition'));
    }

    public function test_prescription_upload_rejects_oversized_and_executable_files()
    {
        [$tenant, $owner] = $this->tenant();
        Storage::fake('local');
        $branch = $tenant->branches()->firstOrFail();
        $rx = Prescription::create([
            'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'reference' => 'RX-TEST-1',
            'patient_name' => 'Karim', 'prescriber_name' => 'Dr. Ayesha',
            'prescription_date' => now()->toDateString(), 'status' => 'draft', 'created_by' => $owner->id,
        ]);
        $svc = app(\App\Services\PharmacyService::class);

        try {
            $svc->uploadPrescriptionAttachment($rx, $owner, str_repeat('x', 5 * 1024 * 1024 + 1), 'scan.pdf');
            $this->fail('Oversized prescription attachment was accepted.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('attachment', $e->errors());
        }
        try {
            $svc->uploadPrescriptionAttachment($rx, $owner, 'MZ...', 'malware.exe');
            $this->fail('Executable prescription attachment was accepted.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('attachment', $e->errors());
        }
        $saved = $svc->uploadPrescriptionAttachment($rx, $owner, '%PDF-1.4 fake', 'scan.pdf');
        $this->assertSame('scan.pdf', $saved->attachment_name);
    }

    public function test_hr_document_upload_rejects_oversized_files()
    {
        [$tenant, $owner] = $this->tenant();
        Storage::fake('local');
        $branch = $tenant->branches()->firstOrFail();
        $employee = \App\Models\Employee::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'employee_code' => 'E2', 'name' => 'Test', 'joining_date' => '2026-01-01']);
        try {
            app(\App\Services\HrService::class)->uploadDocument($employee, $owner, str_repeat('x', 5 * 1024 * 1024 + 1), 'contract.pdf', 'Contract');
            $this->fail('Oversized HR document was accepted.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('document', $e->errors());
        }
    }
}
