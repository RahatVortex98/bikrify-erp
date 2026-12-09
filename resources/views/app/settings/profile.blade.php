@extends('layouts.app', ['title' => 'Business Settings', 'tenant' => $tenant, 'modules' => $modules, 'plan' => $plan])
@section('content')
<h1 class="text-2xl font-bold">Business profile &amp; configuration</h1>
@if($tenant->logo_path)<img src="{{ route('app.logo') }}" alt="Company logo" class="mt-4 h-16 w-16 rounded-lg border border-slate-200 object-contain bg-white"> @endif

<div class="mt-6 grid gap-4 lg:grid-cols-2">
<form method="POST" action="{{ route('app.settings.update') }}" enctype="multipart/form-data" class="space-y-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">@csrf @method('PATCH')
<h2 class="font-semibold">Company information</h2>
<div><label class="text-sm font-medium">Business name</label><input required name="name" value="{{ old('name', $tenant->name) }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div class="grid grid-cols-2 gap-4">
<div><label class="text-sm font-medium">Phone</label><input name="phone" value="{{ old('phone', $tenant->phone) }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Tax / VAT ID</label><input name="tax_id" value="{{ old('tax_id', $tenant->tax_id) }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">City</label><input name="city" value="{{ old('city', $tenant->city) }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div><label class="text-sm font-medium">Country</label><input required name="country" value="{{ old('country', $tenant->country) }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
</div>
<div><label class="text-sm font-medium">Address</label><input name="address" value="{{ old('address', $tenant->address) }}" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<div class="grid grid-cols-2 gap-4">
<div><label class="text-sm font-medium">Currency</label><select name="currency" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option @selected($tenant->currency==='BDT')>BDT</option><option @selected($tenant->currency==='USD')>USD</option><option @selected($tenant->currency==='EUR')>EUR</option><option @selected($tenant->currency==='INR')>INR</option></select></div>
<div><label class="text-sm font-medium">Timezone</label><select name="timezone" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"><option @selected($tenant->timezone==='Asia/Dhaka')>Asia/Dhaka</option><option @selected($tenant->timezone==='Asia/Kolkata')>Asia/Kolkata</option><option @selected($tenant->timezone==='UTC')>UTC</option></select></div>
</div>
<div><label class="text-sm font-medium">Company logo (PNG/JPG/WebP, max 2 MB)</label><input type="file" name="logo" accept="image/png,image/jpeg,image/webp" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2"></div>
<button class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Save profile</button>
</form>

<form method="POST" action="{{ route('app.settings.industry') }}" class="space-y-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm">@csrf @method('PATCH')
<h2 class="font-semibold">Industry configuration</h2>
<p class="text-sm text-slate-500">Changing industry never deletes existing records. Hybrid industries add capabilities only where your package entitles them.</p>
<div><label class="text-sm font-medium">Primary industry</label><select required name="industry_slug" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">@foreach($profiles as $p)<option value="{{ $p->slug }}" @selected($tenant->industry_profile_id === $p->id)>{{ $p->name }}</option>@endforeach</select></div>
<div><p class="text-sm font-medium">Hybrid industries</p>
<div class="mt-2 flex flex-wrap gap-2">@foreach($profiles as $p)<label class="flex items-center gap-1.5 rounded-full border border-slate-300 px-3 py-1 text-sm"><input type="checkbox" name="hybrid_slugs[]" value="{{ $p->slug }}" @checked(in_array($p->slug, $tenant->hybridIndustrySlugs()))> {{ $p->name }}</label>@endforeach</div></div>
<button class="rounded-lg bg-[#0F1E3A] px-5 py-2.5 font-semibold text-white">Save industry configuration</button>
<div class="text-sm"><a class="font-semibold text-[#0F1E3A]" href="{{ route('app.settings.branches') }}">Manage branches &amp; warehouses →</a><br><a class="font-semibold text-[#0F1E3A]" href="{{ route('app.settings.team') }}">Manage team &amp; invitations →</a></div>
</form>
</div>
@endsection
