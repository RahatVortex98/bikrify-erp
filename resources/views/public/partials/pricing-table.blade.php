<section class="mx-auto max-w-7xl px-4 py-12 sm:px-6">
    <h2 class="text-2xl font-bold text-[#0F1E3A]">Packages</h2>
    <p class="mt-2 text-slate-500">One codebase, four access levels. Upgrade as your business grows — your data stays with you. Prices in BDT (৳).</p>
    <div class="mt-6 grid gap-4 md:grid-cols-2 lg:grid-cols-4">
        @foreach($plans as $plan)
        <div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
            <h3 class="text-lg font-bold">{{ $plan->name }}</h3>
            <p class="mt-1 text-3xl font-bold">৳{{ number_format($plan->monthly_price) }}<span class="text-sm font-normal text-slate-500">/month</span></p>
            <p class="text-sm text-slate-500">৳{{ number_format($plan->yearly_price) }}/year · {{ $plan->trial_days }}-day trial</p>
            <p class="mt-2 text-sm text-slate-600">{{ $plan->description ?? 'Full ERP access at this level.' }}</p>
            <ul class="mt-3 space-y-1 text-sm text-slate-600">
                <li>Up to {{ $plan->user_limit }} users</li>
                <li>Up to {{ $plan->branch_limit }} branch(es)</li>
                <li>Up to {{ number_format($plan->product_limit) }} products</li>
                <li>{{ $plan->modules->count() }} modules included</li>
            </ul>
            <a href="{{ route('register', ['plan' => $plan->slug]) }}" class="mt-4 block rounded-lg bg-[#0F1E3A] px-4 py-2 text-center text-sm font-semibold text-white">Choose {{ $plan->name }}</a>
        </div>
        @endforeach
    </div>
    <p class="mt-4 text-sm text-slate-500">Payment is verified manually (bKash, Nagad, bank transfer or cash) by the Bikrify team. No payment gateway is claimed until it is configured and tested.</p>
</section>
