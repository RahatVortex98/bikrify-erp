<?php

namespace App\Services;

use App\Models\Invitation;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Team invitations. Tokens are stored as SHA-256 hashes; the plain token
 * exists only in the accept URL shown once to the inviter (and, once mail is
 * configured, in the invitation email). Tokens expire in 7 days and are
 * single-use. Acceptance is scoped to the invitation's tenant and email.
 */
final class InvitationService
{
    /**
     * @return array{invitation: Invitation, plainToken: string}
     */
    public function invite(Tenant $tenant, string $email, string $role, User $inviter, EntitlementService $entitlements): array
    {
        if (! in_array($role, ['manager', 'cashier', 'staff'], true)) {
            throw new \InvalidArgumentException('Invalid invited role.');
        }
        $pending = $tenant->invitations()->whereNull('accepted_at')->where('expires_at', '>', now())->count();
        $current = $tenant->users()->count();
        if (! $entitlements->checkLimit($tenant, 'users', $current + $pending)) {
            throw new \InvalidArgumentException('The user limit for this package would be exceeded (including pending invitations).');
        }
        if ($tenant->users()->where('email', $email)->exists()) {
            throw new \InvalidArgumentException('A user with this email already belongs to this business.');
        }

        return DB::transaction(function () use ($tenant, $email, $role, $inviter): array {
            $plain = Str::random(64);
            $invitation = Invitation::create([
                'tenant_id' => $tenant->id, 'email' => $email, 'role' => $role,
                'token' => hash('sha256', $plain), 'invited_by' => $inviter->id,
                'expires_at' => now()->addDays(7),
            ]);
            AuditService::log('invitation.created', $tenant->id, $inviter, Invitation::class, $invitation->id, null, ['email' => $email, 'role' => $role]);
            return ['invitation' => $invitation, 'plainToken' => $plain];
        });
    }

    public function findByPlainToken(string $plainToken): ?Invitation
    {
        return Invitation::where('token', hash('sha256', $plainToken))->first();
    }

    public function accept(Invitation $invitation, array $userData): User
    {
        if (! $invitation->isUsable()) {
            throw new \InvalidArgumentException('This invitation has expired or has already been used.');
        }
        if (strtolower($userData['email']) !== strtolower($invitation->email)) {
            throw new \InvalidArgumentException('You must register with the invited email address.');
        }

        return DB::transaction(function () use ($invitation, $userData): User {
            $user = User::create([
                'name' => $userData['name'], 'email' => $userData['email'],
                'password' => Hash::make($userData['password']),
                'tenant_id' => $invitation->tenant_id, 'role' => $invitation->role,
                'email_verified_at' => now(),
            ]);
            $invitation->update(['accepted_at' => now(), 'accepted_user_id' => $user->id]);
            AuditService::log('invitation.accepted', $invitation->tenant_id, $user, Invitation::class, $invitation->id, ['status' => 'pending'], ['status' => 'accepted']);
            return $user;
        });
    }
}
