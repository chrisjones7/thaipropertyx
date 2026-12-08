<?php

namespace App\Services\Saas;

use App\Models\Agency;
use App\Models\AgencySubscription;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;
use Stripe\Customer;

class StripeCustomerService
{
    public function __construct(
        private readonly StripeClientService $stripe,
        private readonly SubscriptionEventService $events
    ) {
    }

    public function getOrCreateCustomer(
        Agency $agency,
        User $user
    ): Customer {
        $this->stripe->assertReady();

        $mode = $this->stripe->getMode();

        return DB::transaction(function () use (
            $agency,
            $user,
            $mode
        ) {
            $agency = Agency::query()
                ->lockForUpdate()
                ->findOrFail($agency->id);

            $user = User::query()->findOrFail($user->id);

            $this->authorise($agency, $user);

            $subscription = $this->getLockedSubscription(
                $agency
            );

            $this->validateSubscriptionMode(
                $subscription,
                $mode
            );

            if ($subscription->hasStripeCustomer()) {
                return $this->retrieveCustomer(
                    $agency,
                    $subscription
                );
            }

            if ($subscription->stripe_customer_id !== null) {
                throw new RuntimeException(
                    'Invalid existing Stripe customer identifier.'
                );
            }

            if (!$subscription->isPaid()) {
                throw new RuntimeException(
                    'A paid subscription is required '
                    . 'to create a Stripe customer.'
                );
            }

            $email = trim((string) $agency->email);

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException(
                    'A valid agency billing email is required.'
                );
            }

            $client = $this->stripe->getClient();

            $customer = $client->customers->create(
                [
                    'name' => $agency->name,
                    'email' => $email,

                    'metadata' => [
                        'tpx_agency_id' =>
                            (string) $agency->id,

                        'tpx_subscription_id' =>
                            (string) $subscription->id,

                        'tpx_environment' =>
                            app()->environment(),

                        'tpx_stripe_mode' => $mode,
                    ],
                ],
                [
                    'idempotency_key' =>
                        $this->customerIdempotencyKey(
                            $agency,
                            $subscription,
                            $mode
                        ),
                ]
            );

            $this->validateCustomer(
                $customer,
                $agency,
                $mode
            );

            $subscription->update([
                'stripe_customer_id' => $customer->id,
                'stripe_mode' => $mode,
                'updated_by' => $user->id,
            ]);

            $this->events->record(
                eventType: 'stripe_customer_created',
                eventCategory: 'billing',
                source: 'system',
                agency: $agency,
                subscription: $subscription,
                user: $user,
                description: 'Stripe customer created.',
                metadata: [
                    'stripe_customer_id' => $customer->id,
                    'stripe_mode' => $mode,
                ]
            );

            return $customer;
        });
    }

    public function getCustomer(
        Agency $agency,
        User $user
    ): ?Customer {
        $agency = Agency::query()
            ->findOrFail($agency->id);

        $user = User::query()->findOrFail($user->id);

        $this->authorise($agency, $user);

        $subscription = $agency->subscription()->first();

        if (
            $subscription === null
            || $subscription->stripe_customer_id === null
        ) {
            return null;
        }

        return $this->retrieveCustomer(
            $agency,
            $subscription
        );
    }

    public function synchroniseCustomer(
        Agency $agency,
        User $user
    ): Customer {
        return DB::transaction(function () use (
            $agency,
            $user
        ) {
            $agency = Agency::query()
                ->lockForUpdate()
                ->findOrFail($agency->id);

            $user = User::query()->findOrFail($user->id);

            $this->authorise($agency, $user);

            $subscription = $this->getLockedSubscription(
                $agency
            );

            $customer = $this->retrieveCustomer(
                $agency,
                $subscription
            );

            $email = trim((string) $agency->email);

            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new InvalidArgumentException(
                    'A valid agency billing email is required.'
                );
            }

            $client = $this->stripe
                ->getReconciliationClient();

            $customer = $client->customers->update(
                $customer->id,
                [
                    'name' => $agency->name,
                    'email' => $email,
                ]
            );

            $this->validateCustomer(
                $customer,
                $agency,
                $this->stripe->getMode()
            );

            $this->events->record(
                eventType: 'stripe_customer_updated',
                eventCategory: 'billing',
                source: 'system',
                agency: $agency,
                subscription: $subscription,
                user: $user,
                description: 'Stripe customer details updated.',
                metadata: [
                    'stripe_customer_id' => $customer->id,
                    'stripe_mode' => $subscription->stripe_mode,
                ]
            );

            return $customer;
        });
    }

    public function findSubscriptionByCustomerId(
        string $customerId
    ): ?AgencySubscription {
        if (
            !str_starts_with($customerId, 'cus_')
            || strlen($customerId) <= 4
        ) {
            throw new InvalidArgumentException(
                'Invalid Stripe customer identifier.'
            );
        }

        $subscriptions = AgencySubscription::query()
            ->stripeMode($this->stripe->getMode())
            ->where('stripe_customer_id', $customerId)
            ->limit(2)
            ->get();

        if ($subscriptions->count() > 1) {
            throw new RuntimeException(
                'Duplicate Stripe customer associations detected.'
            );
        }

        return $subscriptions->first();
    }

    private function retrieveCustomer(
        Agency $agency,
        AgencySubscription $subscription
    ): Customer {
        $mode = $this->stripe->getMode();

        $this->validateSubscriptionMode(
            $subscription,
            $mode
        );

        if (!$subscription->hasStripeCustomer()) {
            throw new RuntimeException(
                'No valid Stripe customer is associated '
                . 'with this agency.'
            );
        }

        $customer = $this->stripe
            ->getReconciliationClient()
            ->customers
            ->retrieve($subscription->stripe_customer_id);

        $this->validateCustomer(
            $customer,
            $agency,
            $mode
        );

        return $customer;
    }

    private function validateCustomer(
        Customer $customer,
        Agency $agency,
        string $mode
    ): void {
        if (($customer->deleted ?? false) === true) {
            throw new RuntimeException(
                'The associated Stripe customer '
                . 'has been deleted.'
            );
        }

        if (
            !is_string($customer->id)
            || !str_starts_with($customer->id, 'cus_')
        ) {
            throw new RuntimeException(
                'Stripe returned an invalid customer.'
            );
        }

        if ($customer->livemode !== ($mode === 'live')) {
            throw new RuntimeException(
                'Stripe customer environment mismatch.'
            );
        }

        if (
            (string) ($customer->metadata->tpx_agency_id ?? '')
                !== (string) $agency->id
        ) {
            throw new RuntimeException(
                'Stripe customer agency ownership mismatch.'
            );
        }

        if (
            (string) ($customer->metadata->tpx_environment ?? '')
                !== app()->environment()
        ) {
            throw new RuntimeException(
                'Stripe customer application environment mismatch.'
            );
        }

        if (
            (string) ($customer->metadata->tpx_stripe_mode ?? '')
                !== $mode
        ) {
            throw new RuntimeException(
                'Stripe customer metadata mode mismatch.'
            );
        }
    }

    private function validateSubscriptionMode(
        AgencySubscription $subscription,
        string $mode
    ): void {
        if (!$subscription->canAssignStripeMode($mode)) {
            throw new RuntimeException(
                'Subscription Stripe environment mismatch. '
                . 'Automatic reassignment is not permitted.'
            );
        }
    }

    private function getLockedSubscription(
        Agency $agency
    ): AgencySubscription {
        return $agency->subscription()
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function customerIdempotencyKey(
        Agency $agency,
        AgencySubscription $subscription,
        string $mode
    ): string {
        return 'tpx_customer_' . hash(
            'sha256',
            implode('|', [
                app()->environment(),
                config('app.url'),
                $mode,
                $agency->id,
                $subscription->id,
            ])
        );
    }

    private function authorise(
        Agency $agency,
        User $user
    ): void {
        if (!$user->isActive()) {
            throw new InvalidArgumentException(
                'An active user account is required.'
            );
        }

        if ($user->isPlatformAdmin()) {
            return;
        }

        if (
            !$user->isAgencyAdmin()
            || (int) $user->agency_id !== (int) $agency->id
            || !in_array(
                $agency->status,
                ['active', 'pending'],
                true
            )
        ) {
            throw new InvalidArgumentException(
                'You are not authorised to manage '
                . 'this agency billing account.'
            );
        }
    }
}
