<?php

namespace App\Services\Saas;

use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Stripe\Product;

class StripeProductService
{
    public function __construct(
        private readonly StripeClientService $stripe,
        private readonly SubscriptionEventService $events
    ) {
    }

    public function getOrCreateProduct(
        SubscriptionPlan $plan,
        User $administrator
    ): Product {
        $this->stripe->assertReady();

        $this->authorise($administrator);

        $plan = SubscriptionPlan::query()
            ->findOrFail($plan->id);

        $mode = $this->stripe->getMode();

        $this->validatePlanMode($plan, $mode);

        if ($plan->hasStripeProduct()) {
            return $this->retrieveProduct($plan);
        }

        if ($plan->stripe_product_id !== null) {
            throw new RuntimeException(
                'Invalid existing Stripe product identifier.'
            );
        }

        if (!$plan->is_active) {
            throw new RuntimeException(
                'Only active subscription plans '
                . 'can be registered with Stripe.'
            );
        }

        $parameters = [
            'name' => $plan->name,
            'active' => true,

            'metadata' => [
                'tpx_plan_id' => (string) $plan->id,
                'tpx_plan_slug' => $plan->slug,
                'tpx_environment' => app()->environment(),
                'tpx_stripe_mode' => $mode,
            ],
        ];

        if (filled($plan->description)) {
            $parameters['description'] = $plan->description;
        }

        $product = $this->stripe
            ->getClient()
            ->products
            ->create(
                $parameters,
                [
                    'idempotency_key' =>
                        $this->productIdempotencyKey(
                            $plan,
                            $mode
                        ),
                ]
            );

        $this->validateProduct(
            $product,
            $plan,
            $mode
        );

        DB::transaction(function () use (
            $plan,
            $product,
            $mode,
            $administrator
        ) {
            $lockedPlan = SubscriptionPlan::query()
                ->lockForUpdate()
                ->findOrFail($plan->id);

            $this->authorise($administrator);

            $this->validatePlanMode(
                $lockedPlan,
                $mode
            );

            if (
                $lockedPlan->stripe_product_id !== null
                && $lockedPlan->stripe_product_id !== $product->id
            ) {
                throw new RuntimeException(
                    'A different Stripe product is already '
                    . 'associated with this subscription plan.'
                );
            }

            if (
                $lockedPlan->stripe_product_id === $product->id
                && $lockedPlan->matchesStripeMode($mode)
            ) {
                return;
            }

            $lockedPlan->update([
                'stripe_product_id' => $product->id,
                'stripe_mode' => $mode,
            ]);

            $this->events->record(
                eventType: 'stripe_product_created',
                eventCategory: 'billing',
                source: 'admin',
                user: $administrator,
                description: 'Stripe subscription product created.',
                metadata: [
                    'subscription_plan_id' => $lockedPlan->id,
                    'stripe_product_id' => $product->id,
                    'stripe_mode' => $mode,
                ]
            );
        });

        return $product;
    }

    public function getProduct(
        SubscriptionPlan $plan,
        User $administrator
    ): ?Product {
        $this->authorise($administrator);

        $plan = SubscriptionPlan::query()
            ->findOrFail($plan->id);

        if ($plan->stripe_product_id === null) {
            return null;
        }

        return $this->retrieveProduct($plan);
    }

    public function synchroniseProduct(
        SubscriptionPlan $plan,
        User $administrator
    ): Product {
        $this->authorise($administrator);

        $plan = SubscriptionPlan::query()
            ->findOrFail($plan->id);

        $product = $this->retrieveProduct($plan);

        $parameters = [
            'name' => $plan->name,
            'description' => $plan->description ?? '',
            'active' => (bool) $plan->is_active,

            'metadata' => [
                'tpx_plan_id' => (string) $plan->id,
                'tpx_plan_slug' => $plan->slug,
                'tpx_environment' => app()->environment(),
                'tpx_stripe_mode' => $this->stripe->getMode(),
            ],
        ];

        $product = $this->stripe
            ->getReconciliationClient()
            ->products
            ->update(
                $product->id,
                $parameters
            );

        $this->validateProduct(
            $product,
            $plan,
            $this->stripe->getMode()
        );

        $this->events->record(
            eventType: 'stripe_product_updated',
            eventCategory: 'billing',
            source: 'admin',
            user: $administrator,
            description: 'Stripe subscription product updated.',
            metadata: [
                'subscription_plan_id' => $plan->id,
                'stripe_product_id' => $product->id,
                'stripe_mode' => $plan->stripe_mode,
                'active' => (bool) $product->active,
            ]
        );

        return $product;
    }

    public function archiveProduct(
        SubscriptionPlan $plan,
        User $administrator
    ): Product {
        $this->authorise($administrator);

        $plan = SubscriptionPlan::query()
            ->findOrFail($plan->id);

        if ($plan->is_active) {
            throw new RuntimeException(
                'Deactivate the TPX subscription plan '
                . 'before archiving its Stripe product.'
            );
        }

        return $this->synchroniseProduct(
            $plan,
            $administrator
        );
    }

    public function findPlanByProductId(
        string $productId
    ): ?SubscriptionPlan {
        if (
            !str_starts_with($productId, 'prod_')
            || strlen($productId) <= 5
        ) {
            throw new InvalidArgumentException(
                'Invalid Stripe product identifier.'
            );
        }

        $plans = SubscriptionPlan::query()
            ->stripeMode($this->stripe->getMode())
            ->where('stripe_product_id', $productId)
            ->limit(2)
            ->get();

        if ($plans->count() > 1) {
            throw new RuntimeException(
                'Duplicate Stripe product associations detected.'
            );
        }

        return $plans->first();
    }

    private function retrieveProduct(
        SubscriptionPlan $plan
    ): Product {
        $mode = $this->stripe->getMode();

        $this->validatePlanMode(
            $plan,
            $mode
        );

        if (!$plan->hasStripeProduct()) {
            throw new RuntimeException(
                'No valid Stripe product is associated '
                . 'with this subscription plan.'
            );
        }

        $product = $this->stripe
            ->getReconciliationClient()
            ->products
            ->retrieve($plan->stripe_product_id);

        $this->validateProduct(
            $product,
            $plan,
            $mode
        );

        return $product;
    }

    private function validateProduct(
        Product $product,
        SubscriptionPlan $plan,
        string $mode
    ): void {
        if (($product->deleted ?? false) === true) {
            throw new RuntimeException(
                'The associated Stripe product has been deleted.'
            );
        }

        if (
            !is_string($product->id)
            || !str_starts_with($product->id, 'prod_')
            || strlen($product->id) <= 5
        ) {
            throw new RuntimeException(
                'Stripe returned an invalid product.'
            );
        }

        if (
            $plan->stripe_product_id !== null
            && $plan->stripe_product_id !== $product->id
        ) {
            throw new RuntimeException(
                'Stripe product identifier mismatch.'
            );
        }

        if ($product->livemode !== ($mode === 'live')) {
            throw new RuntimeException(
                'Stripe product environment mismatch.'
            );
        }

        if (
            (string) ($product->metadata->tpx_plan_id ?? '')
                !== (string) $plan->id
        ) {
            throw new RuntimeException(
                'Stripe product subscription plan mismatch.'
            );
        }

        if (
            (string) ($product->metadata->tpx_environment ?? '')
                !== app()->environment()
        ) {
            throw new RuntimeException(
                'Stripe product application environment mismatch.'
            );
        }

        if (
            (string) ($product->metadata->tpx_stripe_mode ?? '')
                !== $mode
        ) {
            throw new RuntimeException(
                'Stripe product metadata mode mismatch.'
            );
        }
    }

    private function validatePlanMode(
        SubscriptionPlan $plan,
        string $mode
    ): void {
        if (!$plan->canAssignStripeMode($mode)) {
            throw new RuntimeException(
                'Subscription plan Stripe environment mismatch. '
                . 'Automatic reassignment is not permitted.'
            );
        }
    }

    private function productIdempotencyKey(
        SubscriptionPlan $plan,
        string $mode
    ): string {
        return 'tpx_product_' . hash(
            'sha256',
            implode('|', [
                app()->environment(),
                config('app.url'),
                $mode,
                $plan->id,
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
                . 'is required to manage Stripe products.'
            );
        }
    }
}
