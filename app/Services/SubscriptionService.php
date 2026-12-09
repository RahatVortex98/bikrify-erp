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
