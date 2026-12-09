@extends('layouts.app', ['title' => 'Team & Roles', 'tenant' => $tenant, 'modules' => $modules, 'plan' => $plan])
@section('content')
<h1 class="text-2xl font-bold">Team &amp; roles</h1>
<p class="mt-1 text-sm text-slate-500">Users: {{ $users->count() }} of {{ $userLimit }} allowed (pending invitations count toward the limit).</p>
@if(session('invite_url'))<div class="mt-4 break-all rounded-lg bg-slate-50 px-4 py-3 text-sm">Invitation link (shown once): <a class="font-semibold text-[#0F1E3A]" href="{{ session('invite_url') }}">{{ session('invite_url') }}</a></div>@endif
<div class="mt-6 grid gap-4 lg:grid-cols-2">
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">Users</h2>
<div class="mt-3 space-y-4">
@foreach($users as $u)
<div class="border-b border-slate-100 pb-3">
<p class="font-medium">{{ $u->name }} — {{ $u->email }} ({{ $u->role }}, {{ $u->status }})</p>
@if(!$u->isTenantOwner() && $u->id !== auth()->id())
<form method="POST" action="{{ route('app.settings.team.branches') }}" class="mt-2 flex flex-wrap gap-2">@csrf
<input type="hidden" name="user_id" value="{{ $u->id }}">
@foreach($branches as $b)<label class="flex items-center gap-1 text-sm"><input type="checkbox" name="branch_ids[]" value="{{ $b->id }}" @checked($u->branches->contains($b->id))> {{ $b->name }}</label>@endforeach
<button class="rounded-lg border border-slate-300 px-3 py-1 text-sm">Save branches</button></form>
<form method="POST" action="{{ route('app.settings.team.status') }}" class="mt-2">@csrf<input type="hidden" name="user_id" value="{{ $u->id }}"><input type="hidden" name="status" value="{{ $u->status === 'active' ? 'suspended' : 'active' }}"><button class="text-sm underline">{{ $u->status === 'active' ? 'Suspend user' : 'Reactivate user' }}</button></form>
@endif
</div>
@endforeach
</div>
</div>
<div class="space-y-4">
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">Invite a team member</h2>
<form method="POST" action="{{ route('app.settings.team.invitations.store') }}" class="mt-3 space-y-3">@csrf
<input required type="email" name="email" placeholder="Email" class="w-full rounded-lg border border-slate-300 px-3 py-2">
<select name="role" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="manager">Manager</option><option value="cashier">Cashier</option><option value="staff">Staff</option></select>
<button class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-sm font-semibold text-white">Create invitation</button></form>
</div>
<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
<h2 class="font-semibold">Invitations</h2>
<ul class="mt-3 space-y-2 text-sm">@foreach($invitations as $inv)<li class="flex justify-between"><span>{{ $inv->email }} ({{ $inv->role }}) — expires {{ $inv->expires_at->format('d M Y') }}@if($inv->accepted_at) · accepted@endif</span>@if(!$inv->accepted_at && $inv->expires_at->isFuture())<form method="POST" action="{{ route('app.settings.team.invitations.cancel') }}">@csrf<input type="hidden" name="invitation_id" value="{{ $inv->id }}"><button class="text-xs underline">Cancel</button></form>@endif</li>@endforeach</ul>
</div>
</div>
</div>
@endsection
