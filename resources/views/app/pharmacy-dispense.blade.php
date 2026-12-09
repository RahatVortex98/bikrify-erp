@extends('layouts.app', ['title' => 'Dispense'])
@section('content')
<h1 class="text-2xl font-bold">Dispense</h1>
<p class="mt-1 text-sm text-slate-500">Dispense verified prescriptions through the POS checkout. Quantities are checked transactionally.</p>
<div class="mt-4"><livewire:tenant.dispensing-manager /></div>
@endsection
