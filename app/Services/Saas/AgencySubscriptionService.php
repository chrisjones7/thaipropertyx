<?php

namespace App\Services\Saas;

use App\Models\Agency;
use App\Models\AgencySubscription;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPrice;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class AgencySubscriptionService
{
    public function __construct(
        private readonly SaasSettingsService $settings,
        private readonly SubscriptionEventService $events,
        private readonly SubscriptionPricingService $pricing
    ) {
    }

    public function getSubscription(
        Agency $agency
    ): ?AgencySubscription {
        return $agency->subscription()->first();
    }

    public function isLegacyAgency(
        Agency $agency
    ): bool {
        return !$agency->subscription()->exists();
    }

    public function hasSubscriptionAccess(
        Agency $agency
    ): bool {
        if ($agency->status !== 'active') {
            return false;
        }

        $subscription = $this->getSubscription($agency);

        // Preserve existing agency access.
        if ($subscription === null) {
            return true;
        }

        if (
            $subscription->starts_at !== null
            && $subscription->starts_at->isFuture()
        ) {
            return false;
        }

        if ($subscription->isExpired()) {
            return false;
        }

        if ($subscription->isTrialling()) {
            return !$subscription->hasTrialExpired();
        }

        return $subscription->isActive();
    }

    public function createManualSubscription(
        Agency $agency,
        ?SubscriptionPlan $plan = null,
        string $subscriptionType = 'trial',
        ?int $trialDays = null
    ): AgencySubscription {
        if (!in_array(
            $subscriptionType,
            ['free', 'trial', 'complimentary'],
            true
        )) {
            throw new InvalidArgumentException(
                'Invalid manual subscription type.'
            );
        }

        if ($trialDays !== null && $trialDays < 1) {
            throw new InvalidArgumentException(
                'Trial duration must be positive or null.'
            );
        }

        if (
            $subscriptionType !== 'trial'
            && $trialDays !== null
        ) {
            throw new InvalidArgumentException(
                'Trial duration applies only to trials.'
            );
        }

        return DB::transaction(function () use (
            $agency,
            $plan,
            $subscriptionType,
            $trialDays
        ) {
            $agency = Agency::query()
                ->lockForUpdate()
                ->findOrFail($agency->id);

            if ($agency->subscription()->exists()) {
                throw new RuntimeException(
                    'This agency already has a subscription.'
                );
            }

            $now = now();

            $subscription = $agency->subscription()->create([
                'subscription_plan_id' => $plan?->id,
                'onboarding_method' => 'manual',
                'subscription_type' => $subscriptionType,
                'status' => $subscriptionType === 'trial'
                    ? 'trialling'
                    : 'active',
                'billing_method' => 'none',
                'billing_interval' => 'none',
                'starts_at' => $now,
                'trial_ends_at' => (
                    $subscriptionType === 'trial'
                    && $trialDays !== null
                )
                    ? $now->copy()->addDays($trialDays)
                    : null,
                'expires_at' => null,
                'auto_renew' => false,
                'cancel_at_period_end' => false,
            ]);

            $this->events->recordSystemEvent(
                eventType: 'manual_subscription_created',
                eventCategory: 'subscription',
                agency: $agency,
                subscription: $subscription,
                description: 'Manual subscription created.',
                metadata: [
                    'subscription_type' => $subscriptionType,
                    'trial_days' => $trialDays,
                    'plan_id' => $plan?->id,
                ]
            );

            return $subscription;
        });
    }

    public function createSelfServiceSubscription(
        Agency $agency,
        SubscriptionPlanPrice $price
    ): AgencySubscription {
        if (!$this->settings->isSelfServiceEnabled()) {
            throw new RuntimeException(
                'Self-service registration is disabled.'
            );
        }

        return DB::transaction(function () use (
            $agency,
            $price
        ) {
            $agency = Agency::query()
                ->lockForUpdate()
                ->findOrFail($agency->id);

            if ($agency->subscription()->exists()) {
                throw new RuntimeException(
                    'This agency already has a subscription.'
                );
            }

            $price = SubscriptionPlanPrice::query()
                ->publiclyAvailable()
                ->with(['plan', 'currency'])
                ->lockForUpdate()
                ->findOrFail($price->id);

            $plan = $price->plan;
            $currency = $price->currency;

            $amount = $this->pricing
                ->validateCurrencyAmount(
                    (string) $price->amount,
                    $currency
                );

            $isFree = $this->pricing->isFree($price);

            $subscription = $agency->subscription()->create([
                'subscription_plan_id' => $plan->id,
                'subscription_plan_price_id' => $price->id,
                'onboarding_method' => 'self_service',
                'subscription_type' => $isFree
                    ? 'free'
                    : 'paid',
                'status' => 'pending',
                'billing_method' => 'none',
                'billing_interval' => $isFree
                    ? 'none'
                    : $price->billing_interval,
                'currency' => $currency->iso_code,
                'subscription_price' => $amount,
                'auto_renew' => false,
                'cancel_at_period_end' => false,
            ]);

            $this->events->record(
                eventType: 'self_service_subscription_created',
                eventCategory: 'subscription',
                source: 'self_service',
                agency: $agency,
                subscription: $subscription,
                description: 'Self-service subscription created.',
                metadata: [
                    'plan_id' => $plan->id,
                    'price_id' => $price->id,
                    'is_free' => $isFree,
                ],
                amount: $amount,
                currency: $currency->iso_code
            );

            return $subscription;
        });
    }

    public function getAccessStatus(
        Agency $agency
    ): string {
        if ($agency->status !== 'active') {
            return 'agency_inactive';
        }

        $subscription = $this->getSubscription($agency);

        if ($subscription === null) {
            return 'legacy';
        }

        if (
            $subscription->starts_at !== null
            && $subscription->starts_at->isFuture()
        ) {
            return 'not_started';
        }

        if ($subscription->isExpired()) {
            return 'expired';
        }

        if (
            $subscription->isTrialling()
            && $subscription->hasTrialExpired()
        ) {
            return 'trial_expired';
        }

        return $subscription->status;
    }
}
