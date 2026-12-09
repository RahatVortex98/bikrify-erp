@extends('layouts.app', ['title' => 'Onboarding', 'tenant' => $tenant, 'modules' => $modules, 'plan' => $plan])
@section('content')
<h1 class="text-2xl font-bold">Set up your workspace</h1>
<p class="mt-1 text-sm text-slate-500">Complete the steps below. Your progress is saved automatically.</p>
<div class="mt-6"><livewire:tenant.onboarding-wizard /></div>
@endsection
