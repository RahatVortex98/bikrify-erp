<?php

namespace App\Services;

use App\Models\Account;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Double-entry journal engine.
 *
 * Invariants: every posted entry balances (total debit = total credit,
 * verified with bcmath on 2-decimal strings); every entry has at least
 * two lines with positive amounts; posted entries are never edited or
 * deleted — corrections are reversal entries; postings into locked
 * periods are rejected; duplicate posting for the same source is
 * prevented by idempotency keys plus a unique constraint. Money lives
 * in decimal(15,2) columns; the engine compares formatted 2-decimal
 * strings with bcmath, never raw floats.
 */
final class JournalService
{
    public function __construct(private AccountingService $accounting) {}

    // ------------------------------------------------------------------
    // Drafts
    // ------------------------------------------------------------------

    /** @throws ValidationException|AuthorizationException */
    public function createDraft(Tenant $tenant, User $actor, array $data): JournalEntry
    {
        $this->accounting->requirePermission($actor, 'accounting.post');
        if (! empty($data['branch_id'])) {
            BranchAccess::assertCanAccessBranch($actor, (int) $data['branch_id']);
        }
        $lines = $this->validatedLines($tenant, $data['lines'] ?? []);
        $entry = DB::transaction(function () use ($tenant, $actor, $data, $lines) {
            $entry = JournalEntry::create([
                'tenant_id' => $tenant->id, 'branch_id' => $data['branch_id'] ?? null,
                'reference' => $this->nextReference($tenant, $data['reference'] ?? null),
                'entry_date' => $data['entry_date'] ?? now()->toDateString(),
                'type' => JournalEntry::MANUAL, 'status' => JournalEntry::DRAFT,
                'description' => $data['description'] ?? null, 'created_by' => $actor->id,
                'idempotency_key' => $data['idempotency_key'] ?? null,
            ]);
            $this->syncLines($entry, $lines);
            AuditService::log('journal.created', $tenant->id, $actor, JournalEntry::class, $entry->id, null, ['reference' => $entry->reference]);

            return $entry;
        });

        return $entry->fresh();
    }

    /** @throws ValidationException|AuthorizationException */
    public function updateDraft(JournalEntry $entry, User $actor, array $data): JournalEntry
    {
        $this->accounting->requirePermission($actor, 'accounting.post');
        if (! $entry->isDraft()) {
            throw ValidationException::withMessages(['journal' => 'Only draft journal entries can be edited. Posted entries must be corrected with a reversal.']);
        }
        $lines = $this->validatedLines($entry->tenant, $data['lines'] ?? []);

        return DB::transaction(function () use ($entry, $actor, $data, $lines) {
            $before = $entry->only(['reference', 'description']);
            $entry->update([
                'branch_id' => $data['branch_id'] ?? $entry->branch_id,
                'entry_date' => $data['entry_date'] ?? $entry->entry_date,
                'description' => $data['description'] ?? $entry->description,
            ]);
            $entry->lines()->delete();
            $this->syncLines($entry, $lines);
            AuditService::log('journal.updated', $entry->tenant_id, $actor, JournalEntry::class, $entry->id, $before, ['reference' => $entry->reference]);

            return $entry->fresh();
        });
    }

    /** @throws ValidationException|AuthorizationException */
    public function deleteDraft(JournalEntry $entry, User $actor): void
    {
        $this->accounting->requirePermission($actor, 'accounting.post');
        if (! $entry->isDraft()) {
            throw ValidationException::withMessages(['journal' => 'Only draft journal entries can be deleted. Posted entries must be corrected with a reversal.']);
        }
        DB::transaction(function () use ($entry, $actor): void {
            $before = $entry->only(['reference']);
            $entry->lines()->delete();
            $entry->delete();
            AuditService::log('journal.deleted', $entry->tenant_id, $actor, JournalEntry::class, $entry->id, $before, null);
        });
    }

    // ------------------------------------------------------------------
    // Posting
    // ------------------------------------------------------------------

    /**
     * Post a draft entry. Balanced, open-period and minimum-lines rules
     * are enforced here — never in the UI alone.
     */
    public function post(JournalEntry $entry, User $actor): JournalEntry
    {
        $this->accounting->requirePermission($actor, 'accounting.post');

        return DB::transaction(function () use ($entry, $actor) {
            $locked = JournalEntry::where('tenant_id', $entry->tenant_id)->where('id', $entry->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === JournalEntry::POSTED) {
                return $locked;
            }
            if (! $locked->isDraft()) {
                throw ValidationException::withMessages(['journal' => 'This journal entry cannot be posted in its current status.']);
            }
            $this->assertPostable($locked);
            $locked->update(['status' => JournalEntry::POSTED, 'posted_by' => $actor->id, 'posted_at' => now()]);
            AuditService::log('journal.posted', $locked->tenant_id, $actor, JournalEntry::class, $locked->id, ['status' => JournalEntry::DRAFT], ['status' => JournalEntry::POSTED, 'reference' => $locked->reference]);

            return $locked->fresh();
        });
    }

    /**
     * Idempotent system posting: creates (draft) and posts in one
     * transaction, returning the existing entry when the idempotency
     * key was already used. Used by automatic integrations — no manual
     * posting permission is required because the calling operational
     * flow already enforced module entitlement and branch access.
     * The caller must run inside its own transaction for atomicity with
     * the source record; this method is safe to nest.
     */
    public function postOnce(Tenant $tenant, User $actor, array $data, ?string $idempotencyKey = null): ?JournalEntry
    {
        $lines = $this->validatedLines($tenant, $data['lines'] ?? []);
        $this->assertBalanced($lines);

        // Three attempts: Laravel retries deadlock victims automatically.
        // A concurrent insert of the same idempotency key can still
        // surface as a unique violation (the check above ran before the
        // other transaction committed); the catch below turns that
        // race into a replay instead of a database error.
        try {
            return DB::transaction(function () use ($tenant, $actor, $data, $lines, $idempotencyKey) {
            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                $existing = JournalEntry::where('tenant_id', $tenant->id)->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    if ($existing->isDraft()) {
                        $this->assertPostable($existing);
                        $existing->update(['status' => JournalEntry::POSTED, 'posted_by' => $actor->id, 'posted_at' => now()]);
                    }

                    return $existing->fresh();
                }
            }
            $entryDate = $data['entry_date'] ?? now()->toDateString();
            $this->accounting->assertPeriodOpen($tenant, $entryDate);
            $entry = JournalEntry::create([
                'tenant_id' => $tenant->id, 'branch_id' => $data['branch_id'] ?? null,
                'reference' => $this->nextReference($tenant, $data['reference'] ?? null),
                'entry_date' => $entryDate, 'type' => $data['type'] ?? JournalEntry::MANUAL,
                'source_type' => $data['source_type'] ?? null, 'source_id' => $data['source_id'] ?? null,
                'status' => JournalEntry::POSTED, 'description' => $data['description'] ?? null,
                'created_by' => $actor->id, 'posted_by' => $actor->id, 'posted_at' => now(),
                'idempotency_key' => $idempotencyKey,
            ]);
            $this->syncLines($entry, $lines);
            AuditService::log('journal.posted', $tenant->id, $actor, JournalEntry::class, $entry->id, null, ['reference' => $entry->reference, 'type' => $entry->type, 'source' => $entry->source_type]);

            return $entry->fresh();
        }, 3);
        } catch (UniqueConstraintViolationException $e) {
            if ($idempotencyKey !== null && $idempotencyKey !== '') {
                $existing = JournalEntry::where('tenant_id', $tenant->id)->where('idempotency_key', $idempotencyKey)->first();
                if ($existing) {
                    return $existing->fresh();
                }
            }

            throw $e;
        }
    }

    /**
     * Find a posted journal for a source transaction (any suffix), used
     * to prevent duplicate postings and to reverse originals.
     */
    public function findPostedForSource(Tenant $tenant, string $sourceType, int $sourceId, string $type): ?JournalEntry
    {
        return JournalEntry::where('tenant_id', $tenant->id)
            ->where('source_type', $sourceType)->where('source_id', $sourceId)
            ->where('type', $type)->where('status', JournalEntry::POSTED)->orderBy('id')->first();
    }

    // ------------------------------------------------------------------
    // Reversal
    // ------------------------------------------------------------------

    /** Reverse a posted entry with a new posted entry whose lines are swapped. Idempotent per original. */
    public function reverse(JournalEntry $entry, User $actor, array $data = []): JournalEntry
    {
        $this->accounting->requirePermission($actor, 'accounting.reverse');

        return DB::transaction(function () use ($entry, $actor, $data) {
            $locked = JournalEntry::where('tenant_id', $entry->tenant_id)->where('id', $entry->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === JournalEntry::REVERSED) {
                return $locked->reversals()->orderBy('id')->first() ?? $locked;
            }
            if (! $locked->isPosted()) {
                throw ValidationException::withMessages(['journal' => 'Only posted journal entries can be reversed.']);
            }
            $entryDate = $data['entry_date'] ?? now()->toDateString();
            $this->accounting->assertPeriodOpen($entry->tenant, $entryDate);
            $lines = [];
            foreach ($locked->lines as $line) {
                $lines[] = [
                    'account_id' => $line->account_id, 'branch_id' => $line->branch_id,
                    'debit' => (float) $line->credit, 'credit' => (float) $line->debit,
                    'description' => 'Reversal of '.$locked->reference,
                    'customer_id' => $line->customer_id, 'supplier_id' => $line->supplier_id,
                ];
            }
            $reversal = JournalEntry::create([
                'tenant_id' => $locked->tenant_id, 'branch_id' => $locked->branch_id,
                'reference' => $this->nextReference($locked->tenant, null),
                'entry_date' => $entryDate, 'type' => JournalEntry::REVERSAL,
                'source_type' => $locked->source_type, 'source_id' => $locked->source_id,
                'status' => JournalEntry::POSTED, 'description' => 'Reversal of '.$locked->reference.(($data['description'] ?? '') !== '' ? ' — '.$data['description'] : ''),
                'created_by' => $actor->id, 'posted_by' => $actor->id, 'posted_at' => now(),
                'reversal_of_id' => $locked->id,
                'idempotency_key' => 'reversal:'.$locked->id,
            ]);
            $this->syncLines($reversal, $lines);
            $locked->update(['status' => JournalEntry::REVERSED, 'reversed_by' => $actor->id, 'reversed_at' => now()]);
            AuditService::log('journal.reversed', $locked->tenant_id, $actor, JournalEntry::class, $locked->id, ['status' => JournalEntry::POSTED], ['status' => JournalEntry::REVERSED, 'reversal_reference' => $reversal->reference]);

            return $reversal->fresh();
        });
    }

    // ------------------------------------------------------------------
    // Balances & queries
    // ------------------------------------------------------------------

    /** Posted lines only. Drafts never affect balances or reports. */
    public function postedLinesQuery(Tenant $tenant, array $filters = []): Builder
    {
        $query = JournalLine::where('tenant_id', $tenant->id)
            ->whereHas('entry', fn (Builder $q) => $q->whereIn('status', [JournalEntry::POSTED, JournalEntry::REVERSED]));
        if (! empty($filters['account_id'])) {
            $query->where('account_id', (int) $filters['account_id']);
        }
        if (! empty($filters['branch_id'])) {
            $query->where('branch_id', (int) $filters['branch_id']);
        }
        if (! empty($filters['customer_id'])) {
            $query->where('customer_id', (int) $filters['customer_id']);
        }
        if (! empty($filters['supplier_id'])) {
            $query->where('supplier_id', (int) $filters['supplier_id']);
        }
        if (! empty($filters['from'])) {
            $query->whereHas('entry', fn (Builder $q) => $q->whereDate('entry_date', '>=', $filters['from']));
        }
        if (! empty($filters['to'])) {
            $query->whereHas('entry', fn (Builder $q) => $q->whereDate('entry_date', '<=', $filters['to']));
        }

        return $query;
    }

    /** Net movement (debits − credits) for an account over posted lines. Returned as a 2-decimal string. */
    public function netMovement(Account $account, ?string $from = null, ?string $to = null, ?int $branchId = null): string
    {
        $filters = ['account_id' => $account->id, 'from' => $from, 'to' => $to, 'branch_id' => $branchId];
        $debit = (float) $this->postedLinesQuery($account->tenant, $filters)->sum('debit');
        $credit = (float) $this->postedLinesQuery($account->tenant, $filters)->sum('credit');

        return bcsub(number_format($debit, 2, '.', ''), number_format($credit, 2, '.', ''), 2);
    }

    /** Signed balance in the account's normal-balance direction (positive = normal balance). 2-decimal string. */
    public function accountBalance(Account $account, ?string $asOf = null, ?int $branchId = null): string
    {
        $net = $this->netMovement($account, null, $asOf, $branchId);

        return $account->isDebitNormal() ? $net : bcsub('0', $net, 2);
    }

    public function journalsQuery(Tenant $tenant, User $actor, array $filters = []): Builder
    {
        $query = JournalEntry::where('tenant_id', $tenant->id)->with(['lines.account', 'branch']);
        $accessible = $actor->accessibleBranchIds();
        if (! $actor->isTenantOwner() && ! $actor->isTenantAdmin()) {
            $query->where(function (Builder $q) use ($accessible): void {
                $q->whereIn('branch_id', $accessible)->orWhereNull('branch_id');
            });
        }
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['type'])) {
            $query->where('type', $filters['type']);
        }
        if (! empty($filters['branch_id'])) {
            $query->where('branch_id', (int) $filters['branch_id']);
        }
        if (! empty($filters['from'])) {
            $query->whereDate('entry_date', '>=', $filters['from']);
        }
        if (! empty($filters['to'])) {
            $query->whereDate('entry_date', '<=', $filters['to']);
        }
        if (! empty($filters['search'])) {
            $query->where('reference', 'like', '%'.trim((string) $filters['search']).'%');
        }

        return $query->orderByDesc('entry_date')->orderByDesc('id');
    }

    // ------------------------------------------------------------------
    // Internals
    // ------------------------------------------------------------------

    /** Validate raw lines: ≥2 lines, each with exactly one positive side, tenant-owned active accounts. */
    private function validatedLines(Tenant $tenant, array $lines): array
    {
        if (count($lines) < 2) {
            throw ValidationException::withMessages(['lines' => 'A journal entry must contain at least two lines.']);
        }
        $validated = [];
        foreach ($lines as $line) {
            $account = Account::where('tenant_id', $tenant->id)->find($line['account_id'] ?? 0);
            if (! $account) {
                throw ValidationException::withMessages(['account' => 'One or more accounts do not belong to this business.']);
            }
            if (! $account->is_active) {
                throw ValidationException::withMessages(['account' => "Account {$account->code} {$account->name} is inactive."]);
            }
            if (! $account->is_postable) {
                throw ValidationException::withMessages(['account' => "Account {$account->code} {$account->name} is a group/header account and cannot accept journal lines. Post to a leaf account instead."]);
            }
            // Party dimensions must belong to the same tenant.
            if (! empty($line['customer_id']) && ! \App\Models\Customer::where('tenant_id', $tenant->id)->where('id', (int) $line['customer_id'])->exists()) {
                throw ValidationException::withMessages(['account' => 'A journal line references a customer from another business.']);
            }
            if (! empty($line['supplier_id']) && ! \App\Models\Supplier::where('tenant_id', $tenant->id)->where('id', (int) $line['supplier_id'])->exists()) {
                throw ValidationException::withMessages(['account' => 'A journal line references a supplier from another business.']);
            }
            $debit = round((float) ($line['debit'] ?? 0), 2);
            $credit = round((float) ($line['credit'] ?? 0), 2);
            if ($debit < 0 || $credit < 0) {
                throw ValidationException::withMessages(['amount' => 'Debit and credit amounts must be positive.']);
            }
            if (($debit > 0 && $credit > 0) || ($debit === 0.0 && $credit === 0.0)) {
                throw ValidationException::withMessages(['amount' => 'Each journal line must have either a debit or a credit amount, not both and not neither.']);
            }
            $validated[] = [
                'account_id' => $account->id, 'branch_id' => $line['branch_id'] ?? null,
                'debit' => $debit, 'credit' => $credit,
                'description' => $line['description'] ?? null,
                'customer_id' => $line['customer_id'] ?? null, 'supplier_id' => $line['supplier_id'] ?? null,
            ];
        }

        return $validated;
    }

    private function assertBalanced(array $lines): void
    {
        $debit = '0';
        $credit = '0';
        foreach ($lines as $line) {
            $debit = bcadd($debit, number_format((float) $line['debit'], 2, '.', ''), 2);
            $credit = bcadd($credit, number_format((float) $line['credit'], 2, '.', ''), 2);
        }
        if (bccomp($debit, $credit, 2) !== 0) {
            throw ValidationException::withMessages(['lines' => "Journal entry is unbalanced: total debit {$debit} does not equal total credit {$credit}."]);
        }
    }

    private function assertPostable(JournalEntry $entry): void
    {
        $lines = $entry->lines()->get()->map(fn (JournalLine $l) => [
            'debit' => (float) $l->debit, 'credit' => (float) $l->credit,
        ])->all();
        if (count($lines) < 2) {
            throw ValidationException::withMessages(['lines' => 'A journal entry must contain at least two lines.']);
        }
        $this->assertBalanced($lines);
        $this->accounting->assertPeriodOpen($entry->tenant, $entry->entry_date->toDateString());
    }

    private function syncLines(JournalEntry $entry, array $lines): void
    {
        foreach ($lines as $line) {
            JournalLine::create(['tenant_id' => $entry->tenant_id, 'journal_entry_id' => $entry->id, ...$line]);
        }
    }

    private function nextReference(Tenant $tenant, ?string $supplied): string
    {
        if ($supplied !== null && trim($supplied) !== '') {
            $reference = trim($supplied);
            if (JournalEntry::where('tenant_id', $tenant->id)->where('reference', $reference)->exists()) {
                throw ValidationException::withMessages(['reference' => 'This journal reference is already used in your business.']);
            }

            return $reference;
        }
        $maxId = JournalEntry::where('tenant_id', $tenant->id)->lockForUpdate()->max('id') ?? 0;

        return 'JE-'.str_pad((string) ($maxId + 1), 6, '0', STR_PAD_LEFT);
    }
}
