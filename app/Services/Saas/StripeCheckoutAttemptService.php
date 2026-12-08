<?php

namespace App\Services\Saas;

use App\Models\Agency;
use App\Models\AgencySubscription;
use App\Models\StripeCheckoutAttempt;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Stripe\Checkout\Session;
use Throwable;

class StripeCheckoutAttemptService
{
    public function __construct(
        private readonly StripeClientService $stripe,
        private readonly StripeCheckoutService $checkout,
        private readonly StripeCustomerService $customers,
        private readonly SubscriptionEventService $events
    ) {
    }

    /**
     * Create a persistent attempt and initiate Stripe checkout.
     */
    public function createCheckoutSession(
        Agency $agency,
        User $user
    ): Session {
        $this->stripe->assertReady();

        $agency = Agency::query()->findOrFail($agency->id);
        $user = User::query()->findOrFail($user->id);

        $this->authorise($agency, $user);

        $mode = $this->stripe->getMode();

        $attempt = DB::transaction(function () use (
            $agency,
            $user,
            $mode
        ) {
            $subscription = AgencySubscription::query()
                ->where('agency_id', $agency->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                !$subscription->isSelfService()
                || !$subscription->isPaid()
                || $subscription->status !== 'pending'
                || $subscription->stripe_subscription_id !== null
            ) {
                throw new RuntimeException(
                    'The subscription is not eligible for checkout.'
                );
            }

            $existing = StripeCheckoutAttempt::query()
                ->forSubscription($subscription->id)
                ->outstanding()
                ->lockForUpdate()
                ->first();

            if ($existing !== null) {
                if ($existing->stripe_mode !== $mode) {
                    throw new RuntimeException(
                        'An outstanding checkout exists in another '
                        . 'Stripe environment.'
                    );
                }

                if ($existing->isOpen()) {
                    return $existing;
                }

                throw new RuntimeException(
                    'An existing checkout attempt requires '
                    . 'reconciliation before another attempt '
                    . 'can be created.'
                );
            }

            $price = SubscriptionPlanPrice::query()
                ->with(['plan', 'currency'])
                ->publiclyAvailable()
                ->findOrFail(
                    $subscription->subscription_plan_price_id
                );

            if (
                !$price->matchesStripeMode($mode)
                || !$price->hasMatchingStripeProduct()
                || !$price->currency->stripe_supported
                || $price->isFree()
            ) {
                throw new RuntimeException(
                    'The selected subscription price is not '
                    . 'available in the current Stripe environment.'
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
                    'Subscription and price configuration mismatch.'
                );
            }

            $attemptUuid = (string) Str::uuid();

            $idempotencyKey = 'tpx_checkout_' . hash(
                'sha256',
                implode('|', [
                    app()->environment(),
                    config('app.url'),
                    $mode,
                    $subscription->id,
                    $price->id,
                    $attemptUuid,
                ])
            );

            return StripeCheckoutAttempt::query()->create([
                'agency_id' => $agency->id,
                'agency_subscription_id' => $subscription->id,
                'subscription_plan_price_id' => $price->id,
                'user_id' => $user->id,
                'attempt_uuid' => $attemptUuid,
                'stripe_mode' => $mode,
                'stripe_price_id' => $price->stripe_price_id,
                'amount' => $price->amount,
                'currency' => $price->currency->iso_code,
                'billing_interval' => $price->billing_interval,
                'status' => 'creating',
                'active_subscription_key' => $subscription->id,
                'payment_status' => 'unpaid',
                'idempotency_key' => $idempotencyKey,
                'creation_attempts' => 1,
                'creation_started_at' => now(),
                'last_attempted_at' => now(),
            ]);
        });

        if ($attempt->isOpen()) {
            return $this->retrieveExistingSession($attempt);
        }

        return $this->createStripeSession(
            $attempt,
            $agency,
            $user
        );
    }

    /**
     * Create or retrieve the Stripe customer, persist the customer
     * association, and then create the checkout session.
     */
    private function createStripeSession(
        StripeCheckoutAttempt $attempt,
        Agency $agency,
        User $user
    ): Session {
        try {
            /*
             * Obtain the Stripe customer first.
             */
            $customer = $this->customers->getOrCreateCustomer(
                $agency,
                $user
            );

            if (
                !is_object($customer)
                || !isset($customer->id)
                || !is_string($customer->id)
                || !str_starts_with($customer->id, 'cus_')
            ) {
                throw new RuntimeException(
                    'Stripe customer service returned an invalid customer.'
                );
            }

            /*
             * Persist the Stripe customer ID before creating
             * or validating the checkout session.
             */
            DB::transaction(function () use (
                $attempt,
                $customer
            ) {
                $locked = StripeCheckoutAttempt::query()
                    ->lockForUpdate()
                    ->findOrFail($attempt->id);

                if (
                    !in_array(
                        $locked->status,
                        ['creating', 'reconciliation_required'],
                        true
                    )
                ) {
                    throw new RuntimeException(
                        'Checkout attempt is not available for processing.'
                    );
                }

                if (
                    $locked->stripe_customer_id !== null
                    && $locked->stripe_customer_id !== $customer->id
                ) {
                    throw new RuntimeException(
                        'Stripe customer association mismatch.'
                    );
                }

                $locked->update([
                    'stripe_customer_id' => $customer->id,
                    'last_attempted_at' => now(),
                ]);
            });

            /*
             * Refresh the model so subsequent validation uses
             * the persisted customer ID.
             */
            $attempt->refresh();

            /*
             * Create the Stripe checkout session.
             */
            $session = $this->checkout->createCheckoutSession(
                $agency,
                $user,
                $attempt->attempt_uuid
            );

            $subscription = $attempt->subscription()->firstOrFail();

            $this->validateSession(
                $session,
                $attempt,
                $subscription
            );

            /*
             * Persist the returned Stripe session.
             */
            DB::transaction(function () use (
                $attempt,
                $session,
                $subscription
            ) {
                $locked = StripeCheckoutAttempt::query()
                    ->lockForUpdate()
                    ->findOrFail($attempt->id);

                if (
                    $locked->status !== 'creating'
                    && !$locked->requiresReconciliation()
                ) {
                    throw new RuntimeException(
                        'Checkout attempt changed unexpectedly.'
                    );
                }

                if (
                    $locked->stripe_checkout_session_id !== null
                    && $locked->stripe_checkout_session_id
                        !== $session->id
                ) {
                    throw new RuntimeException(
                        'Checkout session identifier conflict.'
                    );
                }

                if (
                    $locked->stripe_customer_id !==
                    $attempt->stripe_customer_id
                ) {
                    throw new RuntimeException(
                        'Stripe customer association changed unexpectedly.'
                    );
                }

                $locked->update([
                    'stripe_checkout_session_id' => $session->id,
                    'stripe_customer_id' =>
                        $attempt->stripe_customer_id,
                    'status' => 'open',
                    'session_created_at' => now(),
                    'expires_at' => $session->expires_at !== null
                        ? now()->setTimestamp($session->expires_at)
                        : null,
                    'failure_code' => null,
                    'failure_reason' => null,
                    'last_attempted_at' => now(),
                ]);
            });

            return $session;

        } catch (Throwable $exception) {
            StripeCheckoutAttempt::query()
                ->whereKey($attempt->id)
                ->whereIn('status', [
                    'creating',
                    'reconciliation_required',
                ])
                ->update([
                    'status' => 'reconciliation_required',
                    'failure_code' => 'checkout_creation_uncertain',
                    'failure_reason' => mb_substr(
                        $exception->getMessage(),
                        0,
                        2000
                    ),
                    'last_attempted_at' => now(),
                    'updated_at' => now(),
                ]);

            throw $exception;
        }
    }

    /**
     * Retrieve an existing Stripe checkout session.
     */
    private function retrieveExistingSession(
        StripeCheckoutAttempt $attempt
    ): Session {
        if (!$attempt->hasStripeSession()) {
            throw new RuntimeException(
                'The existing checkout has no valid Stripe session.'
            );
        }

        $session = $this->stripe
            ->getReconciliationClient()
            ->checkout
            ->sessions
            ->retrieve($attempt->stripe_checkout_session_id);

        $subscription = $attempt->subscription()->firstOrFail();

        $this->validateSession(
            $session,
            $attempt,
            $subscription
        );

        if ($session->status !== 'open') {
            throw new RuntimeException(
                'The existing checkout is no longer open. '
                . 'Reconciliation is required.'
            );
        }

        return $session;
    }

    /**
     * Reconcile an existing attempt against Stripe.
     */
    public function reconcile(
        StripeCheckoutAttempt $attempt
    ): StripeCheckoutAttempt {
        $attempt = StripeCheckoutAttempt::query()
            ->with(['agency', 'subscription'])
            ->findOrFail($attempt->id);

        if ($attempt->stripe_mode !== $this->stripe->getMode()) {
            throw new RuntimeException(
                'Checkout reconciliation environment mismatch.'
            );
        }

        if (!$attempt->hasStripeSession()) {
            throw new RuntimeException(
                'No Stripe session is recorded. '
                . 'Automatic reconciliation is not possible '
                . 'without a session identifier.'
            );
        }

        $session = $this->stripe
            ->getReconciliationClient()
            ->checkout
            ->sessions
            ->retrieve($attempt->stripe_checkout_session_id);

        $this->validateSession(
            $session,
            $attempt,
            $attempt->subscription
        );

        return DB::transaction(function () use (
            $attempt,
            $session
        ) {
            $locked = StripeCheckoutAttempt::query()
                ->lockForUpdate()
                ->findOrFail($attempt->id);

            $updates = [
                'last_reconciled_at' => now(),
            ];

            if ($session->status === 'open') {
                $updates['status'] = 'open';
                $updates['failure_code'] = null;
                $updates['failure_reason'] = null;

            } elseif ($session->status === 'expired') {
                $updates['status'] = 'expired';
                $updates['active_subscription_key'] = null;
                $updates['cancelled_at'] = null;

            } elseif ($session->status === 'complete') {
                $updates['status'] = 'completed';
                $updates['completed_at'] = now();

                $updates['payment_status'] = match (
                    $session->payment_status
                ) {
                    'paid' => 'paid',
                    'no_payment_required' => 'no_payment_required',
                    default => 'unpaid',
                };

                if (
                    $session->payment_status === 'paid'
                    || $session->payment_status
                        === 'no_payment_required'
                ) {
                    $updates['payment_confirmed_at'] = now();
                }

                // Keep the active key until activation.

            } else {
                throw new RuntimeException(
                    'Unknown Stripe checkout session status.'
                );
            }

            $locked->update($updates);

            return $locked->fresh();
        });
    }

    /**
     * Validate Stripe ownership and environment.
     */
    private function validateSession(
        Session $session,
        StripeCheckoutAttempt $attempt,
        AgencySubscription $subscription
    ): void {
        $mode = $attempt->stripe_mode;

        $customerId = is_string($session->customer)
            ? $session->customer
            : ($session->customer->id ?? null);

        if (
            $session->livemode !== ($mode === 'live')
            || $session->mode !== 'subscription'
            || $customerId !== $attempt->stripe_customer_id
            || (string) $session->client_reference_id
                !== (string) $subscription->id
            || (string) (
                $session->metadata->tpx_checkout_attempt_id ?? ''
            ) !== $attempt->attempt_uuid
            || (string) (
                $session->metadata->tpx_agency_id ?? ''
            ) !== (string) $attempt->agency_id
            || (string) (
                $session->metadata->tpx_subscription_id ?? ''
            ) !== (string) $subscription->id
            || (string) (
                $session->metadata->tpx_price_id ?? ''
            ) !== (string) $attempt->subscription_plan_price_id
            || (string) (
                $session->metadata->tpx_environment ?? ''
            ) !== app()->environment()
            || (string) (
                $session->metadata->tpx_stripe_mode ?? ''
            ) !== $mode
        ) {
            throw new RuntimeException(
                'Stripe checkout session ownership validation failed.'
            );
        }

        if (
            $attempt->stripe_checkout_session_id !== null
            && $attempt->stripe_checkout_session_id !== $session->id
        ) {
            throw new RuntimeException(
                'Stripe checkout session identifier mismatch.'
            );
        }
    }

    /**
     * Release an expired session only after Stripe confirms expiry.
     */
    public function expire(
        StripeCheckoutAttempt $attempt
    ): StripeCheckoutAttempt {
        if (!$attempt->hasStripeSession()) {
            throw new RuntimeException(
                'Cannot expire an attempt without a Stripe session.'
            );
        }

        $session = $this->stripe
            ->getReconciliationClient()
            ->checkout
            ->sessions
            ->retrieve($attempt->stripe_checkout_session_id);

        $this->validateSession(
            $session,
            $attempt,
            $attempt->subscription
        );

        if ($session->status === 'open') {
            $this->stripe
                ->getReconciliationClient()
                ->checkout
                ->sessions
                ->expire($session->id);
        }

        return $this->reconcile($attempt);
    }

    /**
     * Retrieve an attempt using its UUID.
     */
    public function findByUuid(
        string $attemptUuid,
        int $agencyId
    ): ?StripeCheckoutAttempt {
        if (!Str::isUuid($attemptUuid)) {
            throw new InvalidArgumentException(
                'Invalid checkout attempt UUID.'
            );
        }

        return StripeCheckoutAttempt::query()
            ->forAgency($agencyId)
            ->where('attempt_uuid', $attemptUuid)
            ->first();
    }

    /**
     * Record an administrator-visible checkout event.
     */
    public function recordAttemptEvent(
        StripeCheckoutAttempt $attempt,
        string $eventType,
        string $description
    ): void {
        $this->events->record(
            eventType: $eventType,
            eventCategory: 'billing',
            source: 'system',
            agency: $attempt->agency,
            subscription: $attempt->subscription,
            user: $attempt->user,
            description: $description,
            metadata: [
                'checkout_attempt_uuid' => $attempt->attempt_uuid,
                'stripe_checkout_session_id' =>
                    $attempt->stripe_checkout_session_id,
                'stripe_mode' => $attempt->stripe_mode,
            ],
            externalEventId: 'checkout_attempt_'
                . $attempt->id . '_' . $eventType
        );
    }

    /**
     * Verify the initiating user's authority.
     */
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
                'You are not authorised to manage '
                . 'this agency checkout.'
            );
        }
    }
}
