<?php

namespace App\Services\Saas;

use App\Models\Agency;
use App\Models\AgencySubscription;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use InvalidArgumentException;
use RuntimeException;
use Stripe\Checkout\Session;

class StripeCheckoutService
{
    public function __construct(
        private readonly StripeClientService $stripe,
        private readonly StripeCustomerService $customers,
        private readonly StripeAmountService $amounts,
        private readonly SaasSettingsService $settings,
        private readonly SubscriptionEventService $events
    ) {
    }

    public function createCheckoutSession(
        Agency $agency,
        User $user,
        string $attemptId
    ): Session {
        $this->stripe->assertReady();

        if (!$this->settings->isSelfServiceEnabled()) {
            throw new RuntimeException(
                'Self-service subscriptions are currently disabled.'
            );
        }

        $this->validateAttemptId($attemptId);

        $agency = Agency::query()
            ->findOrFail($agency->id);

        $user = User::query()
            ->findOrFail($user->id);

        $this->authorise($agency, $user);

        $subscription = $this->getSubscription($agency);

        $price = $this->getEligiblePrice($subscription);

        $mode = $this->stripe->getMode();

        $this->validateSubscription(
            $subscription,
            $price,
            $mode
        );

        $successUrl = $this->getSuccessUrl();
        $cancelUrl = $this->getCancelUrl();

        $stripePrice = $this->stripe
            ->getClient()
            ->prices
            ->retrieve($price->stripe_price_id);

        $productId = is_string($stripePrice->product)
            ? $stripePrice->product
            : ($stripePrice->product->id ?? null);

        if (
            $stripePrice->id !== $price->stripe_price_id
            || !$stripePrice->active
            || $stripePrice->livemode !== ($mode === 'live')
            || $productId !== $price->plan->stripe_product_id
            || $stripePrice->currency
                !== strtolower($price->currency->iso_code)
            || $stripePrice->unit_amount
                !== $this->amounts->toStripeAmount(
                    $price->amount,
                    $price->currency
                )
            || $stripePrice->type !== 'recurring'
            || $stripePrice->billing_scheme !== 'per_unit'
            || $stripePrice->recurring === null
            || $stripePrice->recurring->interval
                !== ($price->isMonthly() ? 'month' : 'year')
            || $stripePrice->recurring->interval_count !== 1
            || $stripePrice->recurring->usage_type !== 'licensed'
        ) {
            throw new RuntimeException(
                'The Stripe price does not match '
                . 'the selected TPX subscription price.'
            );
        }

        if (
            (string) (
                $stripePrice->metadata->tpx_price_id ?? ''
            ) !== (string) $price->id
            || (string) (
                $stripePrice->metadata->tpx_plan_id ?? ''
            ) !== (string) $price->subscription_plan_id
            || (string) (
                $stripePrice->metadata->tpx_environment ?? ''
            ) !== app()->environment()
            || (string) (
                $stripePrice->metadata->tpx_stripe_mode ?? ''
            ) !== $mode
        ) {
            throw new RuntimeException(
                'Stripe price metadata mismatch.'
            );
        }

        $customer = $this->customers->getOrCreateCustomer(
            $agency,
            $user
        );

        $agency->refresh();
        $user->refresh();

        $this->authorise($agency, $user);

        $subscription = $this->getSubscription($agency);

        $currentPrice = $this->getEligiblePrice(
            $subscription
        );

        $this->validateSubscription(
            $subscription,
            $currentPrice,
            $mode
        );

        if (
            $currentPrice->id !== $price->id
            || $currentPrice->stripe_price_id
                !== $price->stripe_price_id
            || $currentPrice->amount !== $price->amount
            || $currentPrice->currency_id !== $price->currency_id
            || $currentPrice->billing_interval
                !== $price->billing_interval
            || $subscription->stripe_customer_id
                !== $customer->id
        ) {
            throw new RuntimeException(
                'The subscription configuration has changed. '
                . 'Please restart checkout.'
            );
        }

        $metadata = [
            'tpx_agency_id' => (string) $agency->id,

            'tpx_subscription_id' =>
                (string) $subscription->id,

            'tpx_plan_id' =>
                (string) $price->subscription_plan_id,

            'tpx_price_id' => (string) $price->id,

            'tpx_environment' => app()->environment(),

            'tpx_stripe_mode' => $mode,

            'tpx_checkout_attempt_id' => $attemptId,
        ];

        $session = $this->stripe
            ->getClient()
            ->checkout
            ->sessions
            ->create(
                [
                    'mode' => 'subscription',

                    'customer' => $customer->id,

                    'client_reference_id' =>
                        (string) $subscription->id,

                    'line_items' => [
                        [
                            'price' => $price->stripe_price_id,
                            'quantity' => 1,
                        ],
                    ],

                    'success_url' => $successUrl,

                    'cancel_url' => $cancelUrl,

                    'allow_promotion_codes' => (bool) config(
                        'stripe.checkout.allow_promotion_codes',
                        false
                    ),

                    'metadata' => $metadata,

                    'subscription_data' => [
                        'metadata' => $metadata,
                    ],
                ],
                [
                    'idempotency_key' =>
                        $this->checkoutIdempotencyKey(
                            $subscription,
                            $price,
                            $attemptId,
                            $mode
                        ),
                ]
            );

        $this->validateSession(
            $session,
            $subscription,
            $mode
        );

        if (
            $session->status !== 'open'
            || !is_string($session->url)
            || !str_starts_with(
                $session->url,
                'https://checkout.stripe.com/'
            )
        ) {
            throw new RuntimeException(
                'Stripe did not return an available '
                . 'hosted checkout session.'
            );
        }

        $this->events->record(
            eventType: 'stripe_checkout_created',
            eventCategory: 'billing',
            source: 'system',
            agency: $agency,
            subscription: $subscription,
            user: $user,
            description: 'Stripe checkout session created.',
            metadata: [
                'stripe_checkout_session_id' => $session->id,
                'stripe_customer_id' => $customer->id,
                'stripe_price_id' => $price->stripe_price_id,
                'stripe_mode' => $mode,
                'checkout_attempt_id' => $attemptId,
            ],
            amount: $price->amount,
            currency: $price->currency->iso_code,
            externalEventId: 'checkout_created_' . $session->id
        );

        return $session;
    }

    public function getCheckoutSession(
        Agency $agency,
        User $user,
        string $sessionId
    ): Session {
        $agency = Agency::query()
            ->findOrFail($agency->id);

        $user = User::query()
            ->findOrFail($user->id);

        $this->authorise($agency, $user);

        if (
            preg_match(
                '/^cs_(test|live)_[A-Za-z0-9]+$/',
                $sessionId
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Invalid Stripe checkout session identifier.'
            );
        }

        $subscription = $this->getSubscription($agency);

        $session = $this->stripe
            ->getReconciliationClient()
            ->checkout
            ->sessions
            ->retrieve($sessionId);

        $this->validateSession(
            $session,
            $subscription,
            $this->stripe->getMode()
        );

        return $session;
    }

    private function getSubscription(
        Agency $agency
    ): AgencySubscription {
        return $agency->subscription()->firstOrFail();
    }

    private function getEligiblePrice(
        AgencySubscription $subscription
    ): SubscriptionPlanPrice {
        if ($subscription->subscription_plan_price_id === null) {
            throw new RuntimeException(
                'No subscription price has been selected.'
            );
        }

        $price = SubscriptionPlanPrice::query()
            ->with(['plan', 'currency'])
            ->publiclyAvailable()
            ->findOrFail(
                $subscription->subscription_plan_price_id
            );

        if (
            $price->isFree()
            || !$price->hasMatchingStripeProduct()
            || !$price->currency->stripe_supported
        ) {
            throw new RuntimeException(
                'The selected price is not available '
                . 'for Stripe checkout.'
            );
        }

        return $price;
    }

    private function validateSubscription(
        AgencySubscription $subscription,
        SubscriptionPlanPrice $price,
        string $mode
    ): void {
        if (
            !$subscription->isSelfService()
            || !$subscription->isPaid()
            || $subscription->status !== 'pending'
            || !in_array(
                $subscription->billing_method,
                ['none', 'stripe'],
                true
            )
        ) {
            throw new RuntimeException(
                'This subscription is not eligible '
                . 'for initial self-service checkout.'
            );
        }

        if ($subscription->stripe_subscription_id !== null) {
            throw new RuntimeException(
                'A Stripe subscription is already associated '
                . 'with this account.'
            );
        }

        if (
            !$subscription->canAssignStripeMode($mode)
            || !$price->matchesStripeMode($mode)
        ) {
            throw new RuntimeException(
                'Stripe environment mismatch.'
            );
        }

        if (
            (int) $subscription->subscription_plan_id
                !== (int) $price->subscription_plan_id
            || $subscription->currency
                !== $price->currency->iso_code
            || $subscription->billing_interval
                !== $price->billing_interval
            || (string) $subscription->subscription_price
                !== (string) $price->amount
        ) {
            throw new RuntimeException(
                'The subscription does not match '
                . 'the selected price.'
            );
        }

        if (
            $subscription->stripe_price_id !== null
            && $subscription->stripe_price_id
                !== $price->stripe_price_id
        ) {
            throw new RuntimeException(
                'Existing Stripe price association mismatch.'
            );
        }
    }

    private function validateSession(
        Session $session,
        AgencySubscription $subscription,
        string $mode
    ): void {
        if (
            !is_string($session->id)
            || !str_starts_with(
                $session->id,
                'cs_' . $mode . '_'
            )
            || $session->livemode !== ($mode === 'live')
            || !$subscription->matchesStripeMode($mode)
            || $session->mode !== 'subscription'
        ) {
            throw new RuntimeException(
                'Invalid Stripe checkout session environment.'
            );
        }

        $customerId = is_string($session->customer)
            ? $session->customer
            : ($session->customer->id ?? null);

        if (
            !$subscription->hasStripeCustomer()
            || $customerId !== $subscription->stripe_customer_id
        ) {
            throw new RuntimeException(
                'Stripe checkout customer mismatch.'
            );
        }

        if (
            (string) ($session->client_reference_id ?? '')
                !== (string) $subscription->id
            || (string) (
                $session->metadata->tpx_agency_id ?? ''
            ) !== (string) $subscription->agency_id
            || (string) (
                $session->metadata->tpx_subscription_id ?? ''
            ) !== (string) $subscription->id
            || (string) (
                $session->metadata->tpx_environment ?? ''
            ) !== app()->environment()
            || (string) (
                $session->metadata->tpx_stripe_mode ?? ''
            ) !== $mode
        ) {
            throw new RuntimeException(
                'Stripe checkout session ownership mismatch.'
            );
        }
    }

    private function getSuccessUrl(): string
    {
        $url = $this->validateReturnUrl(
            config('stripe.checkout.success_url')
        );

        if (!str_contains($url, '{CHECKOUT_SESSION_ID}')) {
            throw new RuntimeException(
                'The checkout success URL must contain '
                . 'the Stripe checkout session placeholder.'
            );
        }

        return $url;
    }

    private function getCancelUrl(): string
    {
        return $this->validateReturnUrl(
            config('stripe.checkout.cancel_url')
        );
    }

    private function validateReturnUrl(
        mixed $value
    ): string {
        if (!is_string($value) || trim($value) === '') {
            throw new RuntimeException(
                'Stripe checkout return URLs are not configured.'
            );
        }

        $url = trim($value);

        $parts = parse_url(
            str_replace(
                '{CHECKOUT_SESSION_ID}',
                'session_placeholder',
                $url
            )
        );

        $app = parse_url(
            (string) config('app.url')
        );

        if (
            $parts === false
            || $app === false
            || empty($parts['host'])
            || empty($app['host'])
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
            || strtolower($parts['host'])
                !== strtolower($app['host'])
            || ($parts['scheme'] ?? null)
                !== ($app['scheme'] ?? null)
        ) {
            throw new RuntimeException(
                'Invalid Stripe checkout return URL.'
            );
        }

        $scheme = $parts['scheme'] ?? '';

        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new RuntimeException(
                'Unsupported checkout return URL scheme.'
            );
        }

        $defaultPort = $scheme === 'https' ? 443 : 80;

        if (
            ($parts['port'] ?? $defaultPort)
                !== ($app['port'] ?? $defaultPort)
        ) {
            throw new RuntimeException(
                'Checkout return URL port mismatch.'
            );
        }

        if (
            $scheme !== 'https'
            && (
                !app()->environment('local', 'testing')
                || $this->stripe->isLiveMode()
            )
        ) {
            throw new RuntimeException(
                'HTTPS is required for Stripe checkout.'
            );
        }

        return $url;
    }

    private function validateAttemptId(
        string $attemptId
    ): void {
        if (
            preg_match(
                '/^[a-f0-9]{8}-[a-f0-9]{4}-'
                . '[a-f0-9]{4}-[a-f0-9]{4}-'
                . '[a-f0-9]{12}$/i',
                $attemptId
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'A valid checkout attempt UUID is required.'
            );
        }
    }

    private function checkoutIdempotencyKey(
        AgencySubscription $subscription,
        SubscriptionPlanPrice $price,
        string $attemptId,
        string $mode
    ): string {
        return 'tpx_checkout_' . hash(
            'sha256',
            implode('|', [
                app()->environment(),
                config('app.url'),
                $mode,
                $subscription->id,
                $price->id,
                $attemptId,
            ])
        );
    }

    private function authorise(
        Agency $agency,
        User $user
    ): void {
        if (
            !$user->isActive()
            || !$user->isAgencyAdmin()
            || (int) $user->agency_id !== (int) $agency->id
            || !in_array(
                $agency->status,
                ['active', 'pending'],
                true
            )
        ) {
            throw new InvalidArgumentException(
                'You are not authorised to purchase '
                . 'a subscription for this agency.'
            );
        }
    }
}
