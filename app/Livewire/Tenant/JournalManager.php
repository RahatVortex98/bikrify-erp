<?php

namespace App\Livewire\Tenant;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\Tenant;
use App\Services\JournalService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;
use Livewire\Component;
use Livewire\WithPagination;

class JournalManager extends Component
{
    use WithPagination;

    public string $search = '';
    public string $statusFilter = '';
    public string $typeFilter = '';
    public string $from = '';
    public string $to = '';
    public ?int $selectedId = null;
    public ?string $message = null;

    public string $reference = '';
    public string $entryDate = '';
    public ?int $branchId = null;
    public string $description = '';
    public array $lines = [];

    private function tenant(): Tenant
    {
        return TenantContext::get() ?? auth()->user()?->tenant;
    }

    public function mount(): void
    {
        $this->entryDate = now()->toDateString();
        $this->lines = [
            ['account_id' => '', 'debit' => '', 'credit' => '', 'description' => ''],
            ['account_id' => '', 'debit' => '', 'credit' => '', 'description' => ''],
        ];
    }

    private function surface(ValidationException $e): void
    {
        foreach ($e->errors() as $field => $messages) {
            foreach ((array) $messages as $msg) {
                $this->addError($field, $msg);
            }
        }
    }

    public function addLine(): void
    {
        $this->lines[] = ['account_id' => '', 'debit' => '', 'credit' => '', 'description' => ''];
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
    }

    public function getTotalDebitProperty(): float
    {
        return round(array_sum(array_map(fn ($l) => (float) ($l['debit'] ?: 0), $this->lines)), 2);
    }

    public function getTotalCreditProperty(): float
    {
        return round(array_sum(array_map(fn ($l) => (float) ($l['credit'] ?: 0), $this->lines)), 2);
    }

    public function saveDraft(JournalService $service): void
    {
        try {
            $entry = $service->createDraft($this->tenant(), auth()->user(), [
                'reference' => $this->reference ?: null, 'entry_date' => $this->entryDate,
                'branch_id' => $this->branchId, 'description' => $this->description ?: null,
                'lines' => array_map(fn ($l) => [
                    'account_id' => (int) $l['account_id'], 'debit' => (float) ($l['debit'] ?: 0),
                    'credit' => (float) ($l['credit'] ?: 0), 'description' => $l['description'] ?: null,
                ], $this->lines),
            ]);
            $this->message = 'Draft journal '.$entry->reference.' saved.';
            $this->reset(['reference', 'description']);
            $this->mount();
            $this->resetPage();
        } catch (ValidationException|AuthorizationException $e) {
            if ($e instanceof ValidationException) {
                $this->surface($e);
            } else {
                $this->addError('permission', $e->getMessage());
            }
        }
    }

    public function postEntry(int $id, JournalService $service): void
    {
        try {
            $entry = JournalEntry::where('tenant_id', $this->tenant()->id)->findOrFail($id);
            $service->post($entry, auth()->user());
            $this->message = 'Journal '.$entry->reference.' posted.';
        } catch (ValidationException|AuthorizationException $e) {
            if ($e instanceof ValidationException) {
                $this->surface($e);
            } else {
                $this->addError('permission', $e->getMessage());
            }
        }
    }

    public function reverseEntry(int $id, JournalService $service): void
    {
        try {
            $entry = JournalEntry::where('tenant_id', $this->tenant()->id)->findOrFail($id);
            $reversal = $service->reverse($entry, auth()->user());
            $this->message = 'Reversal '.$reversal->reference.' posted.';
        } catch (ValidationException|AuthorizationException $e) {
            if ($e instanceof ValidationException) {
                $this->surface($e);
            } else {
                $this->addError('permission', $e->getMessage());
            }
        }
    }

    public function deleteEntry(int $id, JournalService $service): void
    {
        try {
            $entry = JournalEntry::where('tenant_id', $this->tenant()->id)->findOrFail($id);
            $service->deleteDraft($entry, auth()->user());
            $this->message = 'Draft deleted.';
        } catch (ValidationException|AuthorizationException $e) {
            if ($e instanceof ValidationException) {
                $this->surface($e);
            } else {
                $this->addError('permission', $e->getMessage());
            }
        }
    }

    public function render(JournalService $service)
    {
        $tenant = $this->tenant();
        $entries = $service->journalsQuery($tenant, auth()->user(), [
            'search' => $this->search, 'status' => $this->statusFilter, 'type' => $this->typeFilter,
            'from' => $this->from, 'to' => $this->to,
        ])->paginate(15);
        $accounts = Account::where('tenant_id', $tenant->id)->where('is_active', true)->orderBy('code')->get();
        $selected = $this->selectedId
            ? JournalEntry::where('tenant_id', $tenant->id)->with('lines.account')->find($this->selectedId) : null;
        $branches = \App\Models\Branch::where('tenant_id', $tenant->id)->orderBy('name')->get();

        return view('livewire.tenant.journal-manager', [
            'entries' => $entries, 'accounts' => $accounts, 'selected' => $selected, 'branches' => $branches,
        ]);
    }
}
