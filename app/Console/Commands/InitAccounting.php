<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\AccountingService;
use Illuminate\Console\Command;

/**
 * Safe, repeatable initialization of default accounting records for
 * tenants created before Phase 6 (or any tenant with incomplete
 * defaults). Idempotent: only missing default accounts, cash/bank
 * accounts, expense categories and tax rates are created; existing
 * records, custom settings, journals and balances are never touched.
 * Each tenant is initialized as its owner (for audit logging) and
 * tenant isolation is enforced by the service.
 *
 * Usage:
 *   php artisan bikrify:init-accounting --tenant=123
 *   php artisan bikrify:init-accounting --all
 */
final class InitAccounting extends Command
{
    protected $signature = 'bikrify:init-accounting {--tenant= : Tenant ID to initialize} {--all : Initialize every tenant}';
    protected $description = 'Initialize missing default accounting records (chart, cash/bank, categories, tax rates) for existing tenants. Idempotent.';

    public function handle(AccountingService $service): int
    {
        $query = Tenant::query();
        if ($this->option('tenant')) {
            $query->where('id', (int) $this->option('tenant'));
        } elseif (! $this->option('all')) {
            $this->error('Pass --tenant=<id> or --all.');

            return self::FAILURE;
        }

        $tenants = $query->get();
        if ($tenants->isEmpty()) {
            $this->warn('No tenants matched.');

            return self::SUCCESS;
        }

        foreach ($tenants as $tenant) {
            $owner = $tenant->users()->orderBy('id')->first();
            if (! $owner) {
                $this->warn("Tenant {$tenant->id} ({$tenant->name}): no users, skipped.");

                continue;
            }
            $created = $service->initializeAccounting($tenant, $owner);
            $this->info("Tenant {$tenant->id} ({$tenant->name}): created ".json_encode($created));
        }

        return self::SUCCESS;
    }
}
