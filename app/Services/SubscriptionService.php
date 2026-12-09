<?php

namespace App\Services;

use App\Models\Subscription;
use App\Models\SubscriptionHistory;
use App\Models\SubscriptionPayment;
use App\Models\SubscriptionPlan;
use App\Models\Tenant;
use Illuminate\Support\Facades\DB;

/**
 * Subscription lifecycle: trial → active → grace → expired, plus manual
 * payment verification. History is retained for every transition.
 * No data is ever deleted on expiry.
 */
final class SubscriptionService
{
    public function __construct(private EntitlementService $entitlements) {}

    public function startTrial(Tenant $tenant, SubscriptionPlan $plan): Subscription
    {
        return DB::transaction(function () use ($tenant, $plan): Subscription {
            $trialEnds = now()->addDays($plan->trial_days);
            $sub = Subscription::create([
                'tenant_id' => $tenant->id, 'plan_id' => $plan->id,
                'status' => Subscription::STATUS_TRIAL, 'billing_cycle' => 'monthly',
                'starts_at' => now(), 'ends_at' => $trialEnds, 'trial_ends_at' => $trialEnds,
            ]);
            $this->recordHistory($sub, null, $sub->status, null, 'Trial started on registration.');
            $this->entitlements->syncPlanEntitlements($tenant, $plan);
            return $sub;
        });
    }

    public function approvePayment(SubscriptionPayment $payment, $reviewer, ?string $note = null): Subscription
    {
        return DB::transaction(function () use ($payment, $reviewer, $note): Subscription {
            $payment->update([
                'status' => SubscriptionPayment::STATUS_APPROVED,
                'reviewed_by' => $reviewer->id, 'reviewed_at' => now(), 'review_note' => $note,
            ]);

            $tenant = $payment->tenant;
            $plan = $payment->plan;
            $sub = $payment->subscription ?? $tenant->subscriptions()->latest()->first();

            $from = $sub?->status;
            $months = $payment->subscription && $payment->subscription->billing_cycle === 'yearly' ? 12 : 1;
            $base = ($sub && $sub->ends_at && $sub->ends_at->isFuture()) ? $sub->ends_at : now();

            if ($sub) {
                $sub->update([
                    'plan_id' => $plan->id,
                    'status' => Subscription::STATUS_ACTIVE,
                    'starts_at' => $sub->starts_at ?? now(),
                    'ends_at' => $base->copy()->addMonths($months),
                    'grace_ends_at' => null,
                    'price_paid' => $payment->amount,
                ]);
            } else {
                $sub = Subscription::create([
                    'tenant_id' => $tenant->id, 'plan_id' => $plan->id,
                    'status' => Subscription::STATUS_ACTIVE, 'billing_cycle' => 'monthly',
                    'starts_at' => now(), 'ends_at' => now()->addMonths($months),
                    'price_paid' => $payment->amount,
                ]);
                $payment->update(['subscription_id' => $sub->id]);
            }

            $this->recordHistory($sub, $from, $sub->status, $reviewer->id, $note ?? 'Payment approved.');
            $this->entitlements->syncPlanEntitlements($tenant, $plan);
            return $sub;
        });
    }

    public function rejectPayment(SubscriptionPayment $payment, $reviewer, ?string $note = null): void
    {
        $payment->update([
            'status' => SubscriptionPayment::STATUS_REJECTED,
            'reviewed_by' => $reviewer->id, 'reviewed_at' => now(), 'review_note' => $note,
        ]);
    }

    /**
     * Tenant requests a plan change. Creates a pending change request + a
     * pending manual payment in one transaction. Nothing changes until a
     * Super Admin approves (via payment review or change-request review).
     */
    public function requestPlanChange(Tenant $tenant, SubscriptionPlan $toPlan, string $billingCycle, $requester, array $paymentData): \App\Models\SubscriptionChangeRequest
    {
        if (! $toPlan->is_active || $toPlan->is_archived) {
            throw new \InvalidArgumentException('The selected package is not available.');
        }
        if ($tenant->changeRequests()->where('status', \App\Models\SubscriptionChangeRequest::STATUS_PENDING)->exists()) {
            throw new \InvalidArgumentException('A plan change request is already pending for this business.');
        }

        return DB::transaction(function () use ($tenant, $toPlan, $billingCycle, $requester, $paymentData): \App\Models\SubscriptionChangeRequest {
            $current = $this->entitlements->currentSubscription($tenant);
            $payment = SubscriptionPayment::create([
                'tenant_id' => $tenant->id,
                'subscription_id' => $current?->id,
                'plan_id' => $toPlan->id,
                'method' => $paymentData['method'],
                'amount' => $paymentData['amount'],
                'transaction_reference' => $paymentData['transaction_reference'] ?? null,
                'sender_number' => $paymentData['sender_number'] ?? null,
                'status' => SubscriptionPayment::STATUS_PENDING,
                'submitted_by' => $requester->id,
            ]);
            $request = \App\Models\SubscriptionChangeRequest::create([
                'tenant_id' => $tenant->id,
                'from_plan_id' => $current?->plan_id,
                'to_plan_id' => $toPlan->id,
                'billing_cycle' => $billingCycle,
                'status' => \App\Models\SubscriptionChangeRequest::STATUS_PENDING,
                'payment_id' => $payment->id,
                'requested_by' => $requester->id,
                'request_note' => $paymentData['request_note'] ?? null,
            ]);
            AuditService::log('subscription.change_requested', $tenant->id, $requester, \App\Models\SubscriptionChangeRequest::class, $request->id, null, ['to_plan' => $toPlan->slug, 'billing_cycle' => $billingCycle]);
            return $request;
        });
    }

    /**
     * Downgrade guard: the new plan must not be below current usage, otherwise
     * the tenant would instantly exceed its limits. Returns [ok, message].
     */
    public function canApplyPlan(Tenant $tenant, SubscriptionPlan $plan): array
    {
        $users = $tenant->users()->count();
        $branches = $tenant->branches()->count();
        $products = \App\Models\Product::withoutGlobalScope(\App\Support\Tenancy\TenantScope::class)->where('tenant_id', $tenant->id)->count();
        if ($users > $plan->user_limit) {
            return [false, "This package allows {$plan->user_limit} users, but the business currently has {$users}."];
        }
        if ($branches > $plan->branch_limit) {
            return [false, "This package allows {$plan->branch_limit} branches, but the business currently has {$branches}."];
        }
        if ($products > $plan->product_limit) {
            return [false, "This package allows {$plan->product_limit} products, but the business currently has {$products}."];
        }
        return [true, ''];
    }

    /** Apply an approved change request: new plan, new term, synced entitlements. */
    public function applyPlanChange(\App\Models\SubscriptionChangeRequest $changeRequest, $reviewer, ?string $note = null): Subscription
    {
        return DB::transaction(function () use ($changeRequest, $reviewer, $note): Subscription {
            $tenant = $changeRequest->tenant;
            $plan = $changeRequest->toPlan;
            [$ok, $message] = $this->canApplyPlan($tenant, $plan);
            if (! $ok) {
                throw new \InvalidArgumentException($message);
            }
            $sub = $this->entitlements->currentSubscription($tenant)
                ?? Subscription::create(['tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'status' => Subscription::STATUS_ACTIVE, 'billing_cycle' => $changeRequest->billing_cycle, 'starts_at' => now()]);
            $from = $sub->status;
            $months = $changeRequest->billing_cycle === 'yearly' ? 12 : 1;
            $sub->update([
                'plan_id' => $plan->id,
                'billing_cycle' => $changeRequest->billing_cycle,
                'status' => Subscription::STATUS_ACTIVE,
                'starts_at' => now(),
                'ends_at' => now()->addMonths($months),
                'grace_ends_at' => null,
            ]);
            $changeRequest->update([
                'status' => \App\Models\SubscriptionChangeRequest::STATUS_APPROVED,
                'reviewed_by' => $reviewer->id, 'reviewed_at' => now(), 'review_note' => $note,
            ]);
            if ($changeRequest->payment && $changeRequest->payment->status === SubscriptionPayment::STATUS_PENDING) {
                $changeRequest->payment->update(['status' => SubscriptionPayment::STATUS_APPROVED, 'reviewed_by' => $reviewer->id, 'reviewed_at' => now(), 'review_note' => $note, 'subscription_id' => $sub->id]);
            }
            $this->recordHistory($sub, $from, $sub->status, $reviewer->id, "Plan changed to {$plan->name} ({$changeRequest->billing_cycle}).");
            $this->entitlements->syncPlanEntitlements($tenant, $plan);
            AuditService::log('subscription.plan_changed', $tenant->id, $reviewer, Subscription::class, $sub->id, ['plan_id' => $changeRequest->from_plan_id], ['plan_id' => $plan->id, 'billing_cycle' => $changeRequest->billing_cycle]);
            return $sub;
        });
    }

    /** Super Admin directly assigns a plan (manual/custom cases). Payment optional. */
    public function assignPlan(Tenant $tenant, SubscriptionPlan $plan, $admin, ?string $note = null, string $billingCycle = 'monthly'): Subscription
    {
        return DB::transaction(function () use ($tenant, $plan, $admin, $note, $billingCycle): Subscription {
            [$ok, $message] = $this->canApplyPlan($tenant, $plan);
            if (! $ok) {
                throw new \InvalidArgumentException($message);
            }
            $sub = $this->entitlements->currentSubscription($tenant);
            $fromPlan = $sub?->plan_id;
            if ($sub) {
                $from = $sub->status;
                $sub->update([
                    'plan_id' => $plan->id, 'billing_cycle' => $billingCycle,
                    'status' => Subscription::STATUS_ACTIVE, 'starts_at' => now(),
                    'ends_at' => now()->addMonths($billingCycle === 'yearly' ? 12 : 1),
                    'grace_ends_at' => null,
                ]);
                $this->recordHistory($sub, $from, $sub->status, $admin->id, $note ?? "Plan assigned by Super Admin: {$plan->name}.");
            } else {
                $sub = Subscription::create([
                    'tenant_id' => $tenant->id, 'plan_id' => $plan->id, 'status' => Subscription::STATUS_ACTIVE,
                    'billing_cycle' => $billingCycle, 'starts_at' => now(),
                    'ends_at' => now()->addMonths($billingCycle === 'yearly' ? 12 : 1),
                ]);
                $this->recordHistory($sub, null, $sub->status, $admin->id, $note ?? "Plan assigned by Super Admin: {$plan->name}.");
            }
            $this->entitlements->syncPlanEntitlements($tenant, $plan);
            AuditService::log('subscription.plan_assigned', $tenant->id, $admin, Subscription::class, $sub->id, ['plan_id' => $fromPlan], ['plan_id' => $plan->id]);
            return $sub;
        });
    }

    /** Scheduler entry: advance expired trials/subscriptions into grace, then expired. */
    public function advanceExpired(): array
    {
        $moved = ['grace' => 0, 'expired' => 0];
        $now = now();

        $toGrace = Subscription::whereIn('status', [Subscription::STATUS_TRIAL, Subscription::STATUS_ACTIVE])
            ->where('ends_at', '<=', $now)->get();
        foreach ($toGrace as $sub) {
            $graceDays = $sub->plan->grace_period_days ?? 7;
            $from = $sub->status;
            $sub->update(['status' => Subscription::STATUS_GRACE, 'grace_ends_at' => $now->copy()->addDays($graceDays)]);
            $this->recordHistory($sub, $from, Subscription::STATUS_GRACE, null, 'Subscription ended; grace period applied.');
            $moved['grace']++;
        }

        $toExpired = Subscription::where('status', Subscription::STATUS_GRACE)
            ->where('grace_ends_at', '<=', $now)->get();
        foreach ($toExpired as $sub) {
            $sub->update(['status' => Subscription::STATUS_EXPIRED]);
            $this->recordHistory($sub, Subscription::STATUS_GRACE, Subscription::STATUS_EXPIRED, null, 'Grace period ended.');
            $moved['expired']++;
        }
        return $moved;
    }

    private function recordHistory(Subscription $sub, ?string $from, string $to, $changedBy, ?string $note): void
    {
        SubscriptionHistory::create([
            'tenant_id' => $sub->tenant_id, 'subscription_id' => $sub->id,
            'from_status' => $from, 'to_status' => $to, 'changed_by' => $changedBy, 'note' => $note,
        ]);
    }
}
