<div class="rounded-xl border border-slate-200 bg-white p-5 shadow-sm">
    <h2 class="font-semibold">POS settings</h2>
    <p class="mt-1 text-sm text-slate-500">Tenant-level settings enforced by the backend — never by the interface alone. Every change is audit-logged.</p>
    @if($message)<p class="mt-2 text-sm text-emerald-700">{{ $message }}</p>@endif
    <form wire:submit="save" class="mt-3 space-y-3 text-sm">
        <label class="flex items-start gap-2">
            <input type="checkbox" wire:model="allowNegativeStock" class="mt-0.5">
            <span><strong>Allow negative stock at checkout</strong> (default off). When on, plain products may sell below zero and the negative balance is recorded transparently in the stock ledger. Batch-tracked and serial-tracked products can never bypass their allocation rules.</span>
        </label>
        <label class="flex items-start gap-2">
            <input type="checkbox" wire:model="requirePrescriptionRecord" class="mt-0.5">
            <span><strong>Require a prescription reference</strong> for medicines flagged as prescription-only. Checkout is blocked without one. This is a record-keeping control only — it is not a claim of regulatory compliance.</span>
        </label>
        <div class="grid gap-2 sm:grid-cols-2">
            <label class="block">Receipt header
                <input type="text" wire:model="receiptHeader" placeholder="Business name on receipts" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
            </label>
            <label class="block">Receipt footer
                <input type="text" wire:model="receiptFooter" placeholder="Thank-you message" class="mt-1 w-full rounded-lg border border-slate-300 px-3 py-2">
            </label>
        </div>
        <button type="submit" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Save settings</button>
    </form>
</div>
