<?php

namespace App\Livewire\Tenant;

use App\Models\Account;
use App\Models\AccountMapping;
use App\Models\Tenant;
use App\Services\AccountingService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

class ChartOfAccountsManager extends Component
{
    public ?string $message = null;

    public string $code = '';
    public string $name = '';
    public string $type = 'asset';
    public ?int $parent_id = null;
    public ?string $description = null;

    public ?int $editId = null;
    public string $editName = '';
    public ?string $editDescription = null;
    public bool $editActive = true;
    public ?int $editParentId = null;

    public string $mappingKey = '';
    public ?int $mappingAccountId = null;

    private function tenant(): Tenant
    {
        return TenantContext::get() ?? auth()->user()?->tenant;
    }

    private function surface(ValidationException $e): void
    {
        foreach ($e->errors() as $field => $messages) {
            foreach ((array) $messages as $msg) {
                $this->addError($field, $msg);
            }
        }
    }

    public function createAccount(AccountingService $service): void
    {
        try {
            $service->createAccount($this->tenant(), auth()->user(), [
                'code' => $this->code, 'name' => $this->name, 'type' => $this->type,
                'parent_id' => $this->parent_id, 'description' => $this->description,
            ]);
            $this->message = 'Account created.';
            $this->reset(['code', 'name', 'description', 'parent_id']);
        } catch (ValidationException $e) {
            $this->surface($e);
        }
    }

    public function startEdit(int $id): void
    {
        $account = Account::where('tenant_id', $this->tenant()->id)->findOrFail($id);
        $this->editId = $account->id;
        $this->editName = $account->name;
        $this->editDescription = $account->description;
        $this->editActive = (bool) $account->is_active;
        $this->editParentId = $account->parent_id;
    }

    public function saveEdit(AccountingService $service): void
    {
        try {
            $account = Account::where('tenant_id', $this->tenant()->id)->findOrFail($this->editId);
            $service->updateAccount($account, auth()->user(), [
                'name' => $this->editName, 'description' => $this->editDescription,
                'is_active' => $this->editActive, 'parent_id' => $this->editParentId,
            ]);
            $this->message = 'Account updated.';
            $this->editId = null;
        } catch (ValidationException $e) {
            $this->surface($e);
        }
    }

    public function deleteAccount(int $id, AccountingService $service): void
    {
        try {
            $account = Account::where('tenant_id', $this->tenant()->id)->findOrFail($id);
            $service->deleteAccount($account, auth()->user());
            $this->message = 'Account deleted.';
        } catch (ValidationException $e) {
            $this->surface($e);
        }
    }

    public function saveMapping(AccountingService $service): void
    {
        try {
            $service->setMapping($this->tenant(), auth()->user(), $this->mappingKey, (int) $this->mappingAccountId);
            $this->message = 'Account mapping updated.';
        } catch (ValidationException $e) {
            $this->surface($e);
        }
    }

    public function render(AccountingService $service)
    {
        $tenant = $this->tenant();
        $service->ensureChartOfAccounts($tenant);
        $accounts = Account::where('tenant_id', $tenant->id)->with('parent')->orderBy('code')->get();
        $mappings = AccountMapping::where('tenant_id', $tenant->id)->with('account')->orderBy('key')->get();

        return view('livewire.tenant.chart-of-accounts-manager', [
            'accounts' => $accounts, 'mappings' => $mappings, 'mappingKeys' => AccountMapping::KEYS,
        ]);
    }
}
