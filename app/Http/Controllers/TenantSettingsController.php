<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\IndustryProfile;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\AuditService;
use App\Services\EntitlementService;
use App\Services\InvitationService;
use App\Services\TenantProfileService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class TenantSettingsController extends Controller
{
    private function tenant()
    {
        $tenant = TenantContext::get();
        abort_unless($tenant, 403);
        abort_unless(auth()->user()->canManageTenant(), 403);
        return $tenant;
    }

    public function profile()
    {
        $tenant = $this->tenant();
        return view('app.settings.profile', [
            'tenant' => $tenant,
            'profiles' => IndustryProfile::where('is_active', true)->orderBy('sort_order')->get(),
            'modules' => app(EntitlementService::class)->visibleModules($tenant),
            'plan' => app(EntitlementService::class)->currentPlan($tenant),
        ]);
    }

    public function updateProfile(Request $request, TenantProfileService $profiles)
    {
        $tenant = $this->tenant();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
            'country' => ['required', 'string', 'max:100'],
            'tax_id' => ['nullable', 'string', 'max:100'],
            'currency' => ['required', 'in:BDT,USD,EUR,INR'],
            'timezone' => ['required', 'in:Asia/Dhaka,Asia/Kolkata,UTC'],
            'logo' => ['nullable', 'image', 'mimes:png,jpg,jpeg,webp', 'max:2048'],
        ]);
        $logo = $request->file('logo');
        $update = $data;
        unset($update['logo']);
        // Pass the request through for audit IP/UA by logging inside the
        // service with the actor only; request context is added by the
        // controller-level audit below for profile changes without a file.
        $profiles->updateProfile($tenant, $update, $request->user(), $logo);
        return back()->with('status', 'Business profile updated.');
    }

    public function updateIndustry(Request $request, TenantProfileService $profiles)
    {
        $tenant = $this->tenant();
        $data = $request->validate([
            'industry_slug' => ['required', 'exists:industry_profiles,slug'],
            'hybrid_slugs' => ['array'],
            'hybrid_slugs.*' => ['exists:industry_profiles,slug'],
        ]);
        $profile = IndustryProfile::where('slug', $data['industry_slug'])->where('is_active', true)->firstOrFail();
        $profiles->changeIndustry($tenant, $profile, $request->user());
        $profiles->setHybridIndustries($tenant, array_diff($data['hybrid_slugs'] ?? [], [$data['industry_slug']]), $request->user(), app(EntitlementService::class));
        return back()->with('status', 'Industry configuration updated. Existing records were preserved.');
    }

    public function logo(TenantProfileService $profiles)
    {
        $tenant = TenantContext::get();
        abort_unless($tenant, 403);
        abort_unless($tenant->id === auth()->user()->tenant_id || auth()->user()->isPlatformAdmin(), 403);
        return $profiles->serveLogo($tenant);
    }

    public function branches(EntitlementService $entitlements)
    {
        $tenant = $this->tenant();
        return view('app.settings.branches', [
            'tenant' => $tenant,
            'branches' => $tenant->branches()->with('warehouses')->orderBy('is_main', 'desc')->get(),
            'modules' => $entitlements->visibleModules($tenant),
            'plan' => $entitlements->currentPlan($tenant),
            'branchLimit' => $entitlements->limit($tenant, 'branches'),
        ]);
    }

    public function storeBranch(Request $request, EntitlementService $entitlements)
    {
        $tenant = $this->tenant();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
            'city' => ['nullable', 'string', 'max:100'],
            'phone' => ['nullable', 'string', 'max:30'],
            'email' => ['nullable', 'email', 'max:255'],
        ]);
        if (! $entitlements->checkLimit($tenant, 'branches', $tenant->branches()->count())) {
            return back()->withErrors(['name' => 'Branch limit for this package reached. Upgrade or contact Bikrify.']);
        }
        $branch = DB::transaction(fn () => Branch::create(array_merge($data, ['tenant_id' => $tenant->id])));
        AuditService::log('branch.created', $tenant->id, $request->user(), Branch::class, $branch->id, null, ['name' => $branch->name], $request);
        return back()->with('status', 'Branch created.');
    }

    public function storeWarehouse(Request $request)
    {
        $tenant = $this->tenant();
        $data = $request->validate([
            'branch_id' => ['required', 'exists:branches,id'],
            'name' => ['required', 'string', 'max:255'],
            'address' => ['nullable', 'string', 'max:500'],
        ]);
        $branch = Branch::where('tenant_id', $tenant->id)->findOrFail($data['branch_id']);
        $warehouse = DB::transaction(fn () => Warehouse::create(['tenant_id' => $tenant->id, 'branch_id' => $branch->id, 'name' => $data['name'], 'address' => $data['address'] ?? null]));
        AuditService::log('warehouse.created', $tenant->id, $request->user(), Warehouse::class, $warehouse->id, null, ['name' => $warehouse->name], $request);
        return back()->with('status', 'Warehouse created.');
    }

    public function team(EntitlementService $entitlements)
    {
        $tenant = $this->tenant();
        return view('app.settings.team', [
            'tenant' => $tenant,
            'users' => $tenant->users()->orderBy('name')->get(),
            'branches' => $tenant->branches()->orderBy('name')->get(),
            'invitations' => $tenant->invitations()->latest()->limit(20)->get(),
            'modules' => $entitlements->visibleModules($tenant),
            'plan' => $entitlements->currentPlan($tenant),
            'userLimit' => $entitlements->limit($tenant, 'users'),
        ]);
    }

    public function updateUserBranches(Request $request)
    {
        $tenant = $this->tenant();
        $data = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'branch_ids' => ['array'],
            'branch_ids.*' => ['exists:branches,id'],
        ]);
        $user = User::where('tenant_id', $tenant->id)->findOrFail($data['user_id']);
        if ($user->id === $request->user()->id) {
            return back()->withErrors(['user_id' => 'You cannot change your own branch assignments here.']);
        }
        $branchIds = Branch::where('tenant_id', $tenant->id)->whereIn('id', $data['branch_ids'] ?? [])->pluck('id')->all();
        DB::transaction(function () use ($tenant, $user, $branchIds): void {
            $user->branchAssignments()->delete();
            foreach ($branchIds as $branchId) {
                $user->branchAssignments()->create(['tenant_id' => $tenant->id, 'branch_id' => $branchId]);
            }
        });
        AuditService::log('user.branches_updated', $tenant->id, $request->user(), User::class, $user->id, null, ['branch_ids' => $branchIds], $request);
        return back()->with('status', 'Branch assignments updated.');
    }

    public function updateUserStatus(Request $request)
    {
        $tenant = $this->tenant();
        $data = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'status' => ['required', 'in:active,suspended'],
        ]);
        $user = User::where('tenant_id', $tenant->id)->findOrFail($data['user_id']);
        if ($user->id === $request->user()->id || $user->isTenantOwner()) {
            return back()->withErrors(['user_id' => 'The owner account cannot be suspended here.']);
        }
        $before = ['status' => $user->status];
        $user->update(['status' => $data['status']]);
        AuditService::log('user.status_changed', $tenant->id, $request->user(), User::class, $user->id, $before, ['status' => $data['status']], $request);
        return back()->with('status', 'User status updated.');
    }

    public function storeInvitation(Request $request, InvitationService $invitations, EntitlementService $entitlements)
    {
        $tenant = $this->tenant();
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255'],
            'role' => ['required', 'in:manager,cashier,staff'],
        ]);
        try {
            $result = $invitations->invite($tenant, $data['email'], $data['role'], $request->user(), $entitlements);
        } catch (\InvalidArgumentException $e) {
            return back()->withErrors(['email' => $e->getMessage()]);
        }
        return back()->with('status', 'Invitation created.')
            ->with('invite_url', route('invitations.accept', ['token' => $result['plainToken']]));
    }

    public function cancelInvitation(Request $request)
    {
        $tenant = $this->tenant();
        $data = $request->validate(['invitation_id' => ['required', 'exists:invitations,id']]);
        $invitation = $tenant->invitations()->whereNull('accepted_at')->findOrFail($data['invitation_id']);
        $invitation->update(['expires_at' => now()]);
        AuditService::log('invitation.cancelled', $tenant->id, $request->user(), \App\Models\Invitation::class, $invitation->id, null, ['email' => $invitation->email], $request);
        return back()->with('status', 'Invitation cancelled.');
    }
}
