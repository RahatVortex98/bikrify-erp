<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\RegisterMovement;
use App\Models\RegisterSession;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cashier register sessions. Expected cash is always computed from the
 * opening balance and recorded movements — never typed in — so a
 * closing difference is honest by construction.
 */
final class RegisterService
{
    public function __construct(private AccountingPostingService $posting) {}
    public function openSession(Tenant $tenant, User $actor, array $data): RegisterSession
    {
        BranchAccess::assertCanAccessBranch($actor, (int) $data['branch_id']);
        $branch = Branch::where('tenant_id', $tenant->id)->findOrFail((int) $data['branch_id']);

        return DB::transaction(function () use ($tenant, $actor, $data, $branch) {
            $existing = RegisterSession::where('tenant_id', $tenant->id)
                ->where('branch_id', $branch->id)->where('cashier_id', $actor->id)
                ->where('status', RegisterSession::OPEN)->first();
            if ($existing) {
                throw ValidationException::withMessages(['register' => 'You already have an open register session at this branch. Close it before opening another.']);
            }
            $opening = (float) ($data['opening_cash'] ?? 0);
            if ($opening < 0) {
                throw ValidationException::withMessages(['opening_cash' => 'Opening cash cannot be negative.']);
            }
            $session = RegisterSession::create([
                'tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'cashier_id' => $actor->id,
                'status' => RegisterSession::OPEN, 'opening_cash' => $opening,
                'opened_at' => now(), 'notes' => $data['notes'] ?? null,
            ]);
            AuditService::log('register.opened', $tenant->id, $actor, RegisterSession::class, $session->id, null, [
                'branch_id' => $branch->id, 'opening_cash' => $opening,
            ]);

            return $session;
        });
    }

    public function currentSession(Tenant $tenant, User $actor, int $branchId): ?RegisterSession
    {
        return RegisterSession::where('tenant_id', $tenant->id)->where('branch_id', $branchId)
            ->where('cashier_id', $actor->id)->where('status', RegisterSession::OPEN)->first();
    }

    public function recordMovement(RegisterSession $session, User $actor, array $data): RegisterMovement
    {
        BranchAccess::assertCanAccessBranch($actor, $session->branch_id);
        if ($session->status !== RegisterSession::OPEN) {
            throw ValidationException::withMessages(['register' => 'This register session is closed.']);
        }
        $type = $data['type'] ?? '';
        if (! in_array($type, [RegisterMovement::DEPOSIT, RegisterMovement::WITHDRAWAL, RegisterMovement::EXPENSE], true)) {
            throw ValidationException::withMessages(['type' => 'Only deposits, withdrawals and expenses can be recorded manually. Sales and refunds are recorded automatically.']);
        }
        $amount = (float) ($data['amount'] ?? 0);
        if ($amount <= 0) {
            throw ValidationException::withMessages(['amount' => 'Amount must be greater than zero.']);
        }

        $movement = RegisterMovement::create([
            'tenant_id' => $session->tenant_id, 'register_session_id' => $session->id,
            'type' => $type, 'amount' => $amount, 'notes' => $data['notes'] ?? null,
            'recorded_by' => $actor->id,
        ]);
        AuditService::log('register.movement', $session->tenant_id, $actor, RegisterSession::class, $session->id, null, [
            'type' => $type, 'amount' => $amount, 'notes' => $data['notes'] ?? null,
        ]);

        return $movement;
    }

    /** Cash the drawer should hold, computed from movements only. */
    public function expectedCash(RegisterSession $session): float
    {
        $movements = RegisterMovement::where('register_session_id', $session->id)->get();
        $total = (float) $session->opening_cash;
        foreach ($movements as $movement) {
            $total += match ($movement->type) {
                RegisterMovement::SALE, RegisterMovement::DEPOSIT => (float) $movement->amount,
                RegisterMovement::REFUND, RegisterMovement::WITHDRAWAL, RegisterMovement::EXPENSE => -(float) $movement->amount,
                default => 0.0,
            };
        }

        return round($total, 2);
    }

    public function closeSession(RegisterSession $session, User $actor, array $data): RegisterSession
    {
        BranchAccess::assertCanAccessBranch($actor, $session->branch_id);
        if ($session->status !== RegisterSession::OPEN) {
            throw ValidationException::withMessages(['register' => 'This register session is already closed.']);
        }
        $counted = (float) ($data['counted_cash'] ?? 0);
        if ($counted < 0) {
            throw ValidationException::withMessages(['counted_cash' => 'Counted cash cannot be negative.']);
        }

        return DB::transaction(function () use ($session, $actor, $data, $counted) {
            $expected = $this->expectedCash($session);
            $session->update([
                'status' => RegisterSession::CLOSED, 'expected_cash' => $expected,
                'counted_cash' => $counted, 'difference' => round($counted - $expected, 2),
                'closed_at' => now(), 'notes' => $data['notes'] ?? $session->notes,
            ]);
            // Accounting: only the closing difference posts (shortage /
            // overage). Sales and refunds already posted through the
            // sales flow — posting them again would double-count cash.
            $this->posting->postRegisterDifference($session->fresh(), $actor);
            AuditService::log('register.closed', $session->tenant_id, $actor, RegisterSession::class, $session->id,
                ['status' => RegisterSession::OPEN], [
                    'expected_cash' => $expected, 'counted_cash' => $counted,
                    'difference' => round($counted - $expected, 2),
                ]);

            return $session->fresh();
        });
    }

    public function sessionsQuery(Tenant $tenant, User $actor, array $filters = []): Builder
    {
        $query = RegisterSession::where('tenant_id', $tenant->id)->with(['branch', 'cashier', 'movements']);
        $accessible = $actor->accessibleBranchIds();
        if (! $actor->isTenantOwner() && ! $actor->isTenantAdmin()) {
            $query->whereIn('branch_id', $accessible);
        }
        if (! empty($filters['branch_id'])) {
            $query->where('branch_id', (int) $filters['branch_id']);
        }
        if (! empty($filters['cashier_id'])) {
            $query->where('cashier_id', (int) $filters['cashier_id']);
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        return $query->orderByDesc('opened_at')->orderByDesc('id');
    }
}
