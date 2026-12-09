<div>
    @if($message)<p class="rounded-lg bg-emerald-50 px-3 py-2 text-sm text-emerald-800">{{ $message }}</p>@endif
    @if($errors->any())
        <div class="mt-3 rounded-lg bg-red-50 px-3 py-2 text-sm text-red-800">@foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>
    @endif
    <form wire:submit="loadReport" class="mt-3 flex flex-wrap items-end gap-2 rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
        <div><label class="block text-xs text-slate-500">Report</label>
            <select wire:model="report" class="rounded-lg border border-slate-300 px-3 py-2">
                <option value="trial_balance">Trial Balance</option><option value="profit_loss">Profit &amp; Loss</option>
                <option value="balance_sheet">Balance Sheet</option><option value="cash_flow">Cash Flow</option>
                <option value="ar_aging">AR Aging</option><option value="ap_aging">AP Aging</option>
                <option value="cash_book">Cash Book</option><option value="bank_book">Bank Book</option>
                <option value="branch_report">Branch-wise Report</option><option value="journal_register">Journal Register</option>
            </select>
        </div>
        <div><label class="block text-xs text-slate-500">From</label><input type="date" wire:model="from" class="rounded-lg border border-slate-300 px-3 py-2"></div>
        <div><label class="block text-xs text-slate-500">To</label><input type="date" wire:model="to" class="rounded-lg border border-slate-300 px-3 py-2"></div>
        <div><label class="block text-xs text-slate-500">Branch</label>
            <select wire:model="branchFilter" class="rounded-lg border border-slate-300 px-3 py-2"><option value="">All branches</option>@foreach($branches as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</select>
        </div>
        <button type="submit" class="rounded-lg bg-[#0F1E3A] px-4 py-2 text-white">Generate</button>
        <a href="{{ $this->exportUrl() }}" class="rounded-lg border border-slate-300 px-4 py-2">Export CSV</a>
        <button type="button" onclick="window.print()" class="rounded-lg border border-slate-300 px-4 py-2">Print</button>
    </form>
    <p class="mt-2 text-xs text-slate-500">Only posted journal entries are included. Net profit here includes expenses; the Phase 5 sales reports deliberately showed gross profit only.</p>
    @if($data)
    <div class="mt-4 rounded-xl border border-slate-200 bg-white p-5 text-sm shadow-sm">
        @if($report === 'trial_balance')
            <h2 class="font-semibold">Trial Balance @if($data['as_of']) as of {{ $data['as_of'] }} @endif — {{ $data['balanced'] ? 'Balanced' : 'OUT OF BALANCE' }}</h2>
            <table class="mt-3 w-full text-left"><thead><tr class="text-xs text-slate-500 uppercase"><th class="py-1">Code</th><th>Account</th><th>Debit</th><th>Credit</th></tr></thead><tbody>
            @foreach($data['rows'] as $row)<tr class="border-t border-slate-100"><td class="font-mono py-1.5">{{ $row['account']->code }}</td><td>{{ $row['account']->name }}</td><td>{{ $row['debit'] }}</td><td>{{ $row['credit'] }}</td></tr>@endforeach
            <tr class="border-t font-semibold"><td></td><td>Totals</td><td>{{ $data['total_debit'] }}</td><td>{{ $data['total_credit'] }}</td></tr>
            </tbody></table>
        @elseif($report === 'profit_loss')
            <h2 class="font-semibold">Profit &amp; Loss</h2>
            <table class="mt-3 w-full text-left"><tbody>
                <tr class="border-t border-slate-100"><td class="py-1.5">Sales revenue</td><td class="text-right">{{ $data['gross_revenue'] }}</td></tr>
                <tr class="border-t border-slate-100"><td class="py-1.5">Less: sales returns</td><td class="text-right">({{ $data['sales_returns'] }})</td></tr>
                <tr class="border-t font-semibold border-slate-100"><td class="py-1.5">Net revenue</td><td class="text-right">{{ $data['net_revenue'] }}</td></tr>
                <tr class="border-t border-slate-100"><td class="py-1.5">Cost of goods sold</td><td class="text-right">({{ $data['cogs'] }})</td></tr>
                <tr class="border-t font-semibold border-slate-100"><td class="py-1.5">Gross profit</td><td class="text-right">{{ $data['gross_profit'] }}</td></tr>
                @foreach($data['expense_rows'] as $row)<tr class="border-t border-slate-100"><td class="py-1.5">{{ $row['account']->name }}</td><td class="text-right">({{ $row['amount'] }})</td></tr>@endforeach
                <tr class="border-t border-slate-100"><td class="py-1.5">Operating expenses</td><td class="text-right">({{ $data['operating_expenses'] }})</td></tr>
                @foreach($data['other_income_rows'] as $row)<tr class="border-t border-slate-100"><td class="py-1.5">{{ $row['account']->name }}</td><td class="text-right">{{ $row['amount'] }}</td></tr>@endforeach
                <tr class="border-t font-bold border-slate-100"><td class="py-1.5">Net profit / (loss)</td><td class="text-right">{{ $data['net_profit'] }}</td></tr>
            </tbody></table>
        @elseif($report === 'balance_sheet')
            <h2 class="font-semibold">Balance Sheet as of {{ $data['as_of'] }} — {{ $data['balanced'] ? 'Assets = Liabilities + Equity' : (($data['branch_id'] ?? null) && ! $data['branch_complete'] ? 'INCOMPLETE BRANCH STATEMENT — unallocated balances exist (see below)' : 'OUT OF BALANCE by '.$data['difference']) }}</h2>
            @foreach(['assets' => 'Assets', 'liabilities' => 'Liabilities', 'equity' => 'Equity'] as $key => $label)
                <h3 class="mt-4 font-semibold">{{ $label }}</h3>
                <table class="mt-1 w-full text-left"><tbody>
                @foreach($data['sections'][$key] as $row)<tr class="border-t border-slate-100"><td class="py-1.5">{{ $row['account']->code }} {{ $row['account']->name }}</td><td class="text-right">{{ $row['balance'] }}</td></tr>@endforeach
                </tbody></table>
            @endforeach
            <p class="mt-3">Current-period profit included in equity: {{ $data['current_profit'] }} · Assets {{ $data['assets'] }} · Liabilities {{ $data['liabilities'] }} · Equity (incl. current profit) {{ $data['equity_total'] }}</p>
            @if($data['branch_id'] && ! $data['branch_complete'])
                <div class="mt-3 rounded-lg border border-amber-300 bg-amber-50 p-3 text-amber-900">Branch balance sheet is incomplete: shared equity, opening balances and unallocated transactions are not allocated to this branch (unallocated assets {{ $data['unallocated']['assets'] }}, liabilities {{ $data['unallocated']['liabilities'] }}, equity {{ $data['unallocated']['equity'] }}, unallocated current profit {{ $data['unallocated']['current_profit'] }}). These branch figures are not a standalone balanced balance sheet. Inter-branch cash transfers move balances between branch accounts; equity remains at head-office level unless explicitly allocated.</div>
            @endif
        @elseif($report === 'cash_flow')
            <h2 class="font-semibold">Cash Flow Statement</h2>
            <table class="mt-3 w-full text-left"><tbody>
                <tr class="border-t border-slate-100"><td class="py-1.5">Opening cash &amp; bank</td><td class="text-right">{{ $data['opening'] }}</td></tr>
                <tr class="border-t border-slate-100"><td class="py-1.5">Operating activities</td><td class="text-right">{{ $data['operating'] }}</td></tr>
                <tr class="border-t border-slate-100"><td class="py-1.5">Investing activities</td><td class="text-right">{{ $data['investing'] }}</td></tr>
                <tr class="border-t border-slate-100"><td class="py-1.5">Financing activities</td><td class="text-right">{{ $data['financing'] }}</td></tr>
                <tr class="border-t font-semibold border-slate-100"><td class="py-1.5">Net cash flow</td><td class="text-right">{{ $data['net'] }}</td></tr>
                <tr class="border-t font-bold border-slate-100"><td class="py-1.5">Closing cash &amp; bank</td><td class="text-right">{{ $data['closing'] }}</td></tr>
            </tbody></table>
        @elseif(in_array($report, ['ar_aging', 'ap_aging']))
            <h2 class="font-semibold">{{ $report === 'ar_aging' ? 'Accounts Receivable' : 'Accounts Payable' }} Aging as of {{ $data['as_of'] }}</h2>
            <p class="mt-1 text-slate-500">GL balance {{ $data['gl_balance'] }} · Operational total {{ $data['totals']['total'] }} · Difference {{ $data['difference'] }} (0 = reconciled). Advances held: {{ $data['totals']['advances'] }}.</p>
            <table class="mt-3 w-full text-left"><thead><tr class="text-xs text-slate-500 uppercase"><th class="py-1">Party</th><th>Current</th><th>1–30</th><th>31–60</th><th>61–90</th><th>90+</th><th>Total</th><th>Advances</th></tr></thead><tbody>
            @foreach($data['rows'] as $row)
                <tr class="border-t border-slate-100"><td class="py-1.5">{{ $row['customer']->name ?? $row['supplier']->name ?? 'Walk-in' }}</td><td>{{ $row['buckets']['current'] }}</td><td>{{ $row['buckets']['d30'] }}</td><td>{{ $row['buckets']['d60'] }}</td><td>{{ $row['buckets']['d90'] }}</td><td>{{ $row['buckets']['over90'] }}</td><td>{{ $row['total'] }}</td><td>{{ $row['advances'] }}</td></tr>
            @endforeach
            <tr class="border-t font-semibold"><td>Totals</td><td>{{ $data['totals']['current'] }}</td><td>{{ $data['totals']['d30'] }}</td><td>{{ $data['totals']['d60'] }}</td><td>{{ $data['totals']['d90'] }}</td><td>{{ $data['totals']['over90'] }}</td><td>{{ $data['totals']['total'] }}</td><td>{{ $data['totals']['advances'] }}</td></tr>
            </tbody></table>
        @elseif(in_array($report, ['cash_book', 'bank_book']))
            <h2 class="font-semibold">{{ $report === 'cash_book' ? 'Cash Book' : 'Bank Book' }}</h2>
            <p class="mt-1 text-slate-500">Opening {{ $data['opening'] }} · Closing {{ $data['closing'] }}</p>
            <table class="mt-3 w-full text-left"><thead><tr class="text-xs text-slate-500 uppercase"><th class="py-1">Date</th><th>Reference</th><th>Description</th><th>Debit</th><th>Credit</th><th>Balance</th></tr></thead><tbody>
            @foreach($data['entries'] as $e)<tr class="border-t border-slate-100"><td class="py-1.5">{{ $e['date'] }}</td><td class="font-mono">{{ $e['reference'] }}</td><td>{{ $e['description'] }}</td><td>{{ $e['debit'] }}</td><td>{{ $e['credit'] }}</td><td>{{ $e['balance'] }}</td></tr>@endforeach
            </tbody></table>
        @elseif($report === 'branch_report')
            <h2 class="font-semibold">Branch-wise Financial Report</h2>
            <table class="mt-3 w-full text-left"><thead><tr class="text-xs text-slate-500 uppercase"><th class="py-1">Branch</th><th>Revenue</th><th>COGS</th><th>Gross profit</th><th>Expenses</th><th>Net profit</th><th>TB balanced</th></tr></thead><tbody>
            @foreach($data['rows'] as $row)<tr class="border-t border-slate-100"><td class="py-1.5">{{ $row['branch']->name }}</td><td>{{ $row['revenue'] }}</td><td>{{ $row['cogs'] }}</td><td>{{ $row['gross_profit'] }}</td><td>{{ $row['expenses'] }}</td><td>{{ $row['net_profit'] }}</td><td>{{ $row['trial_balanced'] ? 'Yes' : 'No' }}</td></tr>@endforeach
            </tbody></table>
        @elseif($report === 'journal_register')
            <h2 class="font-semibold">Journal Register</h2>
            <table class="mt-3 w-full text-left"><thead><tr class="text-xs text-slate-500 uppercase"><th class="py-1">Date</th><th>Reference</th><th>Type</th><th>Status</th><th>Description</th></tr></thead><tbody>
            @foreach($data['entries'] as $entry)<tr class="border-t border-slate-100"><td class="py-1.5">{{ $entry->entry_date->format('d M Y') }}</td><td class="font-mono">{{ $entry->reference }}</td><td>{{ $entry->type }}</td><td>{{ $entry->status }}</td><td>{{ $entry->description }}</td></tr>@endforeach
            </tbody></table>
        @endif
    </div>
    @endif
</div>
