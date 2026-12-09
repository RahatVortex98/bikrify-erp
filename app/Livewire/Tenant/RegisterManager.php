<?php

namespace App\Livewire\Tenant;

use App\Models\RegisterSession;
use App\Models\Tenant;
use App\Services\BranchAccess;
use App\Services\RegisterService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;

class RegisterManager extends Component
{
    use WithPagination;

    public int $branch_id = 0;
    public string $openingCash = '0';
    public string $openNotes = '';
    public ?string $message = null;

    public string $movementType = 'deposit';
    public string $movementAmount = '';
    public ?string $movementNotes = null;
    public ?int $movementSessionId = null;

    public string $countedCash = '';
    public ?string $closeNotes = null;
    public ?int $closeSessionId = null;

    public string $statusFilter = '';
    public string $branchFilter = '';

    private function tenant(): Tenant
    {
        return TenantContext::get() ?? auth()->user()?->tenant;
    }

    public function mount(): void
    {
        $branch = BranchAccess::accessibleBranches(auth()->user())->orderBy('id')->first();
        $this->branch_id = $branch?->id ?? 0;
    }

    public function openRegister(RegisterService $service): void
    {
        try {
            $service->openSession($this->tenant(), auth()->user(), [
                'branch_id' => $this->branch_id, 'opening_cash' => (float) $this->openingCash, 'notes' => $this->openNotes ?: null,
            ]);
            $this->message = 'Register opened.';
            $this->reset(['openingCash', 'openNotes']);
            $this->openingCash = '0';
        } catch (ValidationException $e) {
            $this->surface($e);
        }
    }

    public function recordMovementFor(int $sessionId, RegisterService $service): void
    {
        $this->movementSessionId = $sessionId;
        $this->recordMovement($service);
    }

    public function recordMovement(RegisterService $service): void
    {
        try {
            $session = RegisterSession::where('tenant_id', $this->tenant()->id)->findOrFail($this->movementSessionId);
            $service->recordMovement($session, auth()->user(), [
                'type' => $this->movementType, 'amount' => (float) $this->movementAmount, 'notes' => $this->movementNotes,
            ]);
            $this->message = 'Movement recorded.';
            $this->reset(['movementAmount', 'movementNotes']);
        } catch (ValidationException $e) {
            $this->surface($e);
        }
    }

    public function closeRegisterFor(int $sessionId, RegisterService $service): void
    {
        $this->closeSessionId = $sessionId;
        $this->closeRegister($service);
    }

    public function closeRegister(RegisterService $service): void
    {
        try {
            $session = RegisterSession::where('tenant_id', $this->tenant()->id)->findOrFail($this->closeSessionId);
            $closed = $service->closeSession($session, auth()->user(), [
                'counted_cash' => (float) $this->countedCash, 'notes' => $this->closeNotes,
            ]);
            $diff = (float) $closed->difference;
            $this->message = 'Register closed. Expected ৳'.number_format((float) $closed->expected_cash, 2)
                .', counted ৳'.number_format((float) $closed->counted_cash, 2)
                .', difference ৳'.number_format($diff, 2).($diff === 0.0 ? ' (balanced)' : ($diff > 0 ? ' (over)' : ' (short)'));
            $this->reset(['countedCash', 'closeNotes', 'closeSessionId']);
        } catch (ValidationException $e) {
            $this->surface($e);
        }
    }

    private function surface(ValidationException $e): void
    {
        foreach ($e->errors() as $field => $messages) {
            foreach ((array) $messages as $msg) {
                $this->addError($field, $msg);
            }
        }
    }

    public function render(RegisterService $service)
    {
        $branches = BranchAccess::accessibleBranches(auth()->user())->orderBy('name')->get();
        $openSessions = RegisterSession::where('tenant_id', $this->tenant()->id)->where('status', RegisterSession::OPEN)
            ->with(['branch', 'cashier', 'movements'])->orderByDesc('opened_at')->get();
        $sessions = $service->sessionsQuery($this->tenant(), auth()->user(), ['status' => $this->statusFilter, 'branch_id' => $this->branchFilter])->paginate(12);
        $expected = [];
        foreach ($openSessions as $session) {
            $expected[$session->id] = $service->expectedCash($session);
        }

        return view('livewire.tenant.register-manager', [
            'branches' => $branches, 'openSessions' => $openSessions,
            'sessions' => $sessions, 'expected' => $expected,
        ]);
    }
}
