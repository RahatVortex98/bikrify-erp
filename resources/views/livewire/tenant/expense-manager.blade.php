<div>
    @if($message)<p class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ $message }}</p>@endif
    @if($errors->any())
        <div class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
    @endif
    <div class="mt-3 grid gap-4 lg:grid-cols-2">
        <form wire:submit="createExpense" class="rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
            <h2 class="font-semibold">New expense</h2>
            <p class="mt-1 text-slate-500">Drafts never post. Paying posts Dr expense / Cr cash-bank; accruing posts Dr expense / Cr Accounts Payable.</p>
            <div class="mt-3 space-y-2">
                <input wire:model="title" placeholder="Title" required class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <select wire:model="categoryId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Category…</option>@foreach($categories as $c)<option value="{{ $c->id }}">{{ $c->name }}</option>@endforeach</select>
                <select wire:model="branch_id" class="w-full rounded-lg border border-slate-300 px-3 py-2">@foreach($branches as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select>
                <input type="number" step="0.01" min="0" wire:model="amount" placeholder="Amount ৳" required class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <input type="date" wire:model="expenseDate" class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <input wire:model="payee" placeholder="Payee (optional)" class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <select wire:model="supplierId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Supplier (optional)</option>@foreach($suppliers as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach</select>
                <input wire:model="description" placeholder="Description (optional)" class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <input type="file" wire:model="attachment" class="w-full text-sm">
                <label class="flex items-center gap-1"><input type="checkbox" wire:model="isRecurring"> Recurring (foundation only — nothing is auto-generated)</label>
                @if($isRecurring)<input wire:model="recurrence" placeholder="Recurrence, e.g. monthly" class="w-full rounded-lg border border-slate-300 px-3 py-2">@endif
            </div>
            <button type="submit" class="mt-3 rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Create expense</button>
        </form>
        <form wire:submit="createCategory" class="rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
            <h2 class="font-semibold">New expense category</h2>
            <div class="mt-3 space-y-2">
                <input wire:model="categoryName" placeholder="Category name" required class="w-full rounded-lg border border-slate-300 px-3 py-2">
                <select wire:model="categoryAccountId" class="w-full rounded-lg border border-slate-300 px-3 py-2"><option value="">Expense account…</option>@foreach($accounts as $a)<option value="{{ $a->id }}">{{ $a->code }} — {{ $a->name }}</option>@endforeach</select>
            </div>
            <button type="submit" class="mt-3 rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Create category</button>
        </form>
    </div>
    <div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
        <h2 class="font-semibold">Expenses</h2>
        <div class="mt-3 flex flex-wrap gap-2">
            <select wire:model.live="statusFilter" class="rounded-lg border border-slate-300 px-3 py-2"><option value="">All statuses</option><option value="draft">Draft</option><option value="approved">Approved</option><option value="paid">Paid</option><option value="rejected">Rejected</option></select>
            <input type="date" wire:model.live="from" class="rounded-lg border border-slate-300 px-3 py-2">
            <input type="date" wire:model.live="to" class="rounded-lg border border-slate-300 px-3 py-2">
        </div>
        <table class="mt-3 w-full text-left"><thead><tr class="text-xs text-slate-500 uppercase"><th class="py-1">Date</th><th>Title</th><th>Category</th><th>Amount</th><th>Status</th><th>Paid</th><th></th></tr></thead><tbody>
        @forelse($expenses as $e)
            <tr class="border-t border-slate-100">
                <td class="py-1.5">{{ $e->expense_date->format('d M Y') }}</td><td>{{ $e->title }}</td><td>{{ $e->category?->name }}</td>
                <td>৳{{ number_format((float) $e->amount, 2) }}</td><td>{{ $e->status }}</td><td>{{ $e->payment_status }}</td>
                <td class="text-right whitespace-nowrap">
                    @if($e->attachment_path)<a href="{{ route('app.accounting.expense-attachment', $e->id) }}" class="rounded border border-slate-300 px-2 py-0.5">Attachment</a>@endif
                    @if($e->status === 'draft')
                        <button type="button" wire:click="approve({{ $e->id }})" class="rounded border border-slate-300 px-2 py-0.5">Approve</button>
                        <button type="button" wire:click="reject({{ $e->id }})" class="rounded border border-red-200 px-2 py-0.5 text-red-700">Reject</button>
                    @endif
                    @if($e->status === 'approved')
                        <button type="button" wire:click="accrue({{ $e->id }})" class="rounded border border-slate-300 px-2 py-0.5">Accrue payable</button>
                    @endif
                    @if($e->status !== 'paid' && $e->status !== 'rejected')
                        <select wire:model="payAccountId" class="rounded border border-slate-300 px-2 py-0.5"><option value="">Pay from…</option>@foreach($cashBankAccounts as $a)<option value="{{ $a->id }}">{{ $a->name }}</option>@endforeach</select>
                        <button type="button" wire:click="pay({{ $e->id }})" class="rounded border border-slate-300 px-2 py-0.5">Pay</button>
                    @endif
                </td>
            </tr>
        @empty
            <tr><td colspan="7" class="py-3 text-slate-500">No expenses yet.</td></tr>
        @endforelse
        </tbody></table>
        <div class="mt-3">{{ $expenses->links() }}</div>
    </div>
</div>
