<?php

namespace App\Services\Saas;

use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Stripe\Price;

class StripePriceService
{
    public function __construct(
        private readonly StripeClientService $stripe,
        private readonly StripeProductService $products,
        private readonly StripeAmountService $amounts,
        private readonly SubscriptionEventService $events
    ) {
    }

    public function getOrCreatePrice(
        SubscriptionPlanPrice $price,
        User $administrator
    ): Price {
        $this->stripe->assertReady();

        $this->authorise($administrator);

        $price = $this->loadPrice($price);

        $mode = $this->stripe->getMode();

        $this->validatePriceMode($price, $mode);

        if ($price->hasStripePrice()) {
            return $this->retrievePrice($price);
        }

        if ($price->stripe_price_id !== null) {
            throw new RuntimeException(
                'Invalid existing Stripe price identifier.'
            );
        }

        $this->validatePriceForCreation($price);

        $product = $this->products->getOrCreateProduct(
            $price->plan,
            $administrator
        );

        if (!$product->active) {
            throw new RuntimeException(
                'The associated Stripe product is inactive.'
            );
        }

        $price = $this->loadPrice($price);

        $this->validatePriceForCreation($price);
        $this->validatePriceMode($price, $mode);

        if (
            !$price->plan->matchesStripeMode($mode)
            || $price->plan->stripe_product_id !== $product->id
        ) {
            throw new RuntimeException(
                'Stripe product association has changed.'
            );
        }

        if ($price->hasStripePrice()) {
            return $this->retrievePrice($price);
        }

        $amount = $this->amounts->toStripeAmount(
            $price->amount,
            $price->currency
        );

        $currency = strtolower(
            $price->currency->iso_code
        );

        $interval = $this->getStripeInterval($price);

        $parameters = [
            'product' => $product->id,
            'currency' => $currency,
            'unit_amount' => $amount,
            'active' => true,

            'recurring' => [
                'interval' => $interval,
                'interval_count' => 1,
                'usage_type' => 'licensed',
            ],

            'metadata' => [
                'tpx_plan_id' =>
                    (string) $price->subscription_plan_id,

                'tpx_price_id' =>
                    (string) $price->id,

                'tpx_environment' =>
                    app()->environment(),

                'tpx_stripe_mode' => $mode,
            ],
        ];

        $stripePrice = $this->stripe
            ->getClient()
            ->prices
            ->create(
                $parameters,
                [
                    'idempotency_key' =>
                        $this->priceIdempotencyKey(
                            $price,
                            $mode
                        ),
                ]
            );

        $this->validateStripePrice(
            $stripePrice,
            $price,
            $mode
        );

        DB::transaction(function () use (
            $price,
            $stripePrice,
            $mode,
            $administrator
        ) {
            $this->authorise($administrator);

            $lockedPlan = $price->plan()
                ->lockForUpdate()
                ->firstOrFail();

            $lockedPrice = SubscriptionPlanPrice::query()
                ->lockForUpdate()
                ->findOrFail($price->id);

            $lockedPrice->load('currency');

            if (
                (int) $lockedPrice->subscription_plan_id
                    !== (int) $lockedPlan->id
            ) {
                throw new RuntimeException(
                    'Subscription plan association has changed.'
                );
            }

            $lockedPrice->setRelation(
                'plan',
                $lockedPlan
            );

            $this->validatePriceMode(
                $lockedPrice,
                $mode
            );

            $this->validatePriceForCreation(
                $lockedPrice
            );

            $this->validateStripePrice(
                $stripePrice,
                $lockedPrice,
                $mode
            );

            if (
                $lockedPrice->stripe_price_id !== null
                && $lockedPrice->stripe_price_id
                    !== $stripePrice->id
            ) {
                throw new RuntimeException(
                    'A different Stripe price is already '
                    . 'associated with this price record.'
                );
            }

            if (
                $lockedPrice->stripe_price_id
                    === $stripePrice->id
                && $lockedPrice->matchesStripeMode($mode)
            ) {
                return;
            }

            $lockedPrice->update([
                'stripe_price_id' => $stripePrice->id,
                'stripe_mode' => $mode,
                'updated_by' => $administrator->id,
            ]);

            $this->events->record(
                eventType: 'stripe_price_created',
                eventCategory: 'billing',
                source: 'admin',
                user: $administrator,
                description: 'Stripe subscription price created.',
                metadata: [
                    'subscription_plan_id' =>
                        $lockedPrice->subscription_plan_id,

                    'subscription_plan_price_id' =>
                        $lockedPrice->id,

                    'stripe_price_id' =>
                        $stripePrice->id,

                    'stripe_product_id' =>
                        $lockedPlan->stripe_product_id,

                    'stripe_mode' => $mode,

                    'billing_interval' =>
                        $lockedPrice->billing_interval,
                ],
                amount: $lockedPrice->amount,
                currency: $lockedPrice->currency->iso_code
            );
        });

        return $stripePrice;
    }

    public function getPrice(
        SubscriptionPlanPrice $price,
        User $administrator
    ): ?Price {
        $this->authorise($administrator);

        $price = $this->loadPrice($price);

        if ($price->stripe_price_id === null) {
            return null;
        }

        return $this->retrievePrice($price);
    }

    public function synchronisePrice(
        SubscriptionPlanPrice $price,
        User $administrator
    ): Price {
        $this->authorise($administrator);

        $price = $this->loadPrice($price);

        $stripePrice = $this->retrievePrice($price);

        $active = $price->is_active
            && $price->plan->is_active
            && $price->currency->is_active
            && $price->currency->billing_enabled
            && $price->currency->stripe_supported
            && (
                $price->effective_until === null
                || $price->effective_until->isFuture()
            );

        $stripePrice = $this->stripe
            ->getReconciliationClient()
            ->prices
            ->update(
                $stripePrice->id,
                [
                    'active' => $active,
                ]
            );

        $this->validateStripePrice(
            $stripePrice,
            $price,
            $this->stripe->getMode()
        );

        $this->events->record(
            eventType: 'stripe_price_updated',
            eventCategory: 'billing',
            source: 'admin',
            user: $administrator,
            description: 'Stripe price availability updated.',
            metadata: [
                'subscription_plan_price_id' =>
                    $price->id,

                'stripe_price_id' =>
                    $stripePrice->id,

                'stripe_mode' =>
                    $price->stripe_mode,

                'active' =>
                    (bool) $stripePrice->active,
            ]
        );

        return $stripePrice;
    }

    public function archivePrice(
        SubscriptionPlanPrice $price,
        User $administrator
    ): Price {
        $this->authorise($administrator);

        $price = $this->loadPrice($price);

        if ($price->is_active) {
            throw new RuntimeException(
                'Deactivate the TPX price record '
                . 'before archiving its Stripe price.'
            );
        }

        return $this->synchronisePrice(
            $price,
            $administrator
        );
    }

    public function findPriceByStripeId(
        string $stripePriceId
    ): ?SubscriptionPlanPrice {
        if (
            !str_starts_with($stripePriceId, 'price_')
            || strlen($stripePriceId) <= 6
        ) {
            throw new InvalidArgumentException(
                'Invalid Stripe price identifier.'
            );
        }

        $prices = SubscriptionPlanPrice::query()
            ->with(['plan', 'currency'])
            ->stripeMode($this->stripe->getMode())
            ->where('stripe_price_id', $stripePriceId)
            ->limit(2)
            ->get();

        if ($prices->count() > 1) {
            throw new RuntimeException(
                'Duplicate Stripe price associations detected.'
            );
        }

        return $prices->first();
    }

    private function retrievePrice(
        SubscriptionPlanPrice $price
    ): Price {
        $mode = $this->stripe->getMode();

        $this->validatePriceMode(
            $price,
            $mode
        );

        if (!$price->hasMatchingStripeProduct()) {
            throw new RuntimeException(
                'The Stripe price and product associations '
                . 'are missing or incompatible.'
            );
        }

        $stripePrice = $this->stripe
            ->getReconciliationClient()
            ->prices
            ->retrieve($price->stripe_price_id);

        $this->validateStripePrice(
            $stripePrice,
            $price,
            $mode
        );

        return $stripePrice;
    }

    private function validatePriceForCreation(
        SubscriptionPlanPrice $price
    ): void {
        if (!$price->is_active) {
            throw new RuntimeException(
                'Only active TPX prices can be '
                . 'registered with Stripe.'
            );
        }

        if (
            $price->plan === null
            || !$price->plan->is_active
        ) {
            throw new RuntimeException(
                'An active subscription plan is required.'
            );
        }

        if (
            $price->currency === null
            || !$price->currency->is_active
            || !$price->currency->billing_enabled
            || !$price->currency->stripe_supported
        ) {
            throw new RuntimeException(
                'The selected currency is not '
                . 'enabled for Stripe billing.'
            );
        }

        if ($price->isFree()) {
            throw new RuntimeException(
                'Free subscription prices do not '
                . 'require Stripe registration.'
            );
        }

        if (
            $price->effective_until !== null
            && !$price->effective_until->isFuture()
        ) {
            throw new RuntimeException(
                'An expired price cannot be registered.'
            );
        }

        $this->getStripeInterval($price);
    }

    private function validateStripePrice(
        Price $stripePrice,
        SubscriptionPlanPrice $price,
        string $mode
    ): void {
        if (
            !is_string($stripePrice->id)
            || !str_starts_with(
                $stripePrice->id,
                'price_'
            )
            || strlen($stripePrice->id) <= 6
        ) {
            throw new RuntimeException(
                'Stripe returned an invalid price.'
            );
        }

        if (
            $price->stripe_price_id !== null
            && $price->stripe_price_id !== $stripePrice->id
        ) {
            throw new RuntimeException(
                'Stripe price identifier mismatch.'
            );
        }

        if ($stripePrice->livemode !== ($mode === 'live')) {
            throw new RuntimeException(
                'Stripe price environment mismatch.'
            );
        }

        if (
            $price->plan === null
            || !$price->plan->hasStripeProduct()
            || !$price->plan->matchesStripeMode($mode)
        ) {
            throw new RuntimeException(
                'Invalid local Stripe product association.'
            );
        }

        $productId = is_string($stripePrice->product)
            ? $stripePrice->product
            : ($stripePrice->product->id ?? null);

        if (
            $productId
                !== $price->plan->stripe_product_id
        ) {
            throw new RuntimeException(
                'Stripe price product mismatch.'
            );
        }

        if ($price->currency === null) {
            throw new RuntimeException(
                'The TPX price has no billing currency.'
            );
        }

        if (
            strtolower((string) $stripePrice->currency)
                !== strtolower($price->currency->iso_code)
        ) {
            throw new RuntimeException(
                'Stripe price currency mismatch.'
            );
        }

        if (!is_int($stripePrice->unit_amount)) {
            throw new RuntimeException(
                'Unsupported Stripe unit amount.'
            );
        }

        $stripeAmount = $this->amounts->fromStripeAmount(
            $stripePrice->unit_amount,
            $price->currency
        );

        if ($stripeAmount !== (string) $price->amount) {
            throw new RuntimeException(
                'Stripe price amount mismatch. '
                . 'Create a new TPX price version '
                . 'when changing subscription amounts.'
            );
        }

        if (
            $stripePrice->type !== 'recurring'
            || $stripePrice->billing_scheme !== 'per_unit'
            || $stripePrice->recurring === null
            || $stripePrice->recurring->interval
                !== $this->getStripeInterval($price)
            || $stripePrice->recurring->interval_count !== 1
            || $stripePrice->recurring->usage_type
                !== 'licensed'
        ) {
            throw new RuntimeException(
                'Stripe recurring billing configuration mismatch.'
            );
        }

        if (
            (string) (
                $stripePrice->metadata->tpx_price_id ?? ''
            ) !== (string) $price->id
        ) {
            throw new RuntimeException(
                'Stripe price ownership mismatch.'
            );
        }

        if (
            (string) (
                $stripePrice->metadata->tpx_plan_id ?? ''
            ) !== (string) $price->subscription_plan_id
        ) {
            throw new RuntimeException(
                'Stripe price subscription plan mismatch.'
            );
        }

        if (
            (string) (
                $stripePrice->metadata->tpx_environment ?? ''
            ) !== app()->environment()
        ) {
            throw new RuntimeException(
                'Stripe price application environment mismatch.'
            );
        }

        if (
            (string) (
                $stripePrice->metadata->tpx_stripe_mode ?? ''
            ) !== $mode
        ) {
            throw new RuntimeException(
                'Stripe price metadata mode mismatch.'
            );
        }
    }

    private function validatePriceMode(
        SubscriptionPlanPrice $price,
        string $mode
    ): void {
        if (!$price->canAssignStripeMode($mode)) {
            throw new RuntimeException(
                'Subscription price Stripe environment mismatch. '
                . 'Automatic reassignment is not permitted.'
            );
        }
    }

    private function getStripeInterval(
        SubscriptionPlanPrice $price
    ): string {
        return match ($price->billing_interval) {
            'monthly' => 'month',
            'annual' => 'year',

            default => throw new InvalidArgumentException(
                'Unsupported subscription billing interval.'
            ),
        };
    }

    private function loadPrice(
        SubscriptionPlanPrice $price
    ): SubscriptionPlanPrice {
        return SubscriptionPlanPrice::query()
            ->with(['plan', 'currency'])
            ->findOrFail($price->id);
    }

    private function priceIdempotencyKey(
        SubscriptionPlanPrice $price,
        string $mode
    ): string {
        return 'tpx_price_' . hash(
            'sha256',
            implode('|', [
                app()->environment(),
                config('app.url'),
                $mode,
                $price->id,
            ])
        );
    }

    private function authorise(
        User $administrator
    ): void {
        $administrator = User::query()
            ->findOrFail($administrator->id);

        if (
            !$administrator->isActive()
            || !$administrator->isPlatformAdmin()
        ) {
            throw new InvalidArgumentException(
                'An active platform administrator '
                . 'is required to manage Stripe prices.'
            );
        }
    }
}
