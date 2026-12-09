@extends('layouts.admin', ['title' => 'Industry Profiles'])
@section('content')
<h1 class="text-2xl font-bold">Industry profiles</h1>
<p class="mt-1 text-sm text-slate-500">Industry configuration is data, not code. Editing a profile changes what new tenants see for that industry; existing tenants keep their records.</p>
<div class="mt-6"><livewire:admin.industry-profile-manager /></div>
@endsection
