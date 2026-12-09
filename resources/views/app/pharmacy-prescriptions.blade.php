@extends('layouts.app', ['title' => 'Prescriptions'])
@section('content')
<h1 class="text-2xl font-bold">Prescriptions</h1>
<p class="mt-1 text-sm text-slate-500">Prescription records with verification, partial dispensing and private attachments.</p>
<div class="mt-4"><livewire:tenant.prescription-manager /></div>
@endsection
