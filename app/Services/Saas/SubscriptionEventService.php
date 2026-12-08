<?php

namespace App\Services\Saas;

use App\Models\Agency;
use App\Models\AgencySubscription;
use App\Models\SubscriptionEvent;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SubscriptionEventService
{
    private const ALLOWED_SOURCES = [
        'admin',
        'self_service',
        'stripe',
        'system',
        'api',
    ];

    private const SENSITIVE_KEYS = [
        'password',
        'password_confirmation',
        'secret',
        'secret_hash',
        'client_secret',
        'api_key',
        'private_key',
        'access_token',
        'refresh_token',
        'remember_token',
        'authorization',
        'card_number',
        'card_cvc',
        'cvv',
        'cvc',
        'stripe_secret',
        'webhook_secret',
    ];

    public function record(
        string $eventType,
        string $eventCategory,
        string $source = 'system',
        ?Agency $agency = null,
        ?AgencySubscription $subscription = null,
        ?User $user = null,
        ?string $description = null,
        ?array $previousValues = null,
        ?array $newValues = null,
        ?array $metadata = null,
        ?string $amount = null,
        ?string $currency = null,
        ?string $externalEventId = null
    ): SubscriptionEvent {
        if (!in_array(
            $source,
            self::ALLOWED_SOURCES,
            true
        )) {
            throw new InvalidArgumentException(
                'Invalid subscription event source.'
            );
        }

        if (
            trim($eventType) === ''
            || trim($eventCategory) === ''
            || strlen($eventType) > 100
            || strlen($eventCategory) > 50
        ) {
            throw new InvalidArgumentException(
                'Invalid subscription event type or category.'
            );
        }

        if (
            $subscription !== null
            && $agency !== null
            && (int) $subscription->agency_id
                !== (int) $agency->id
        ) {
            throw new InvalidArgumentException(
                'Subscription does not belong to the agency.'
            );
        }

        if ($amount !== null) {
            if (!preg_match(
                '/^-?\d{1,12}(?:\.\d{1,4})?$/D',
                $amount
            )) {
                throw new InvalidArgumentException(
                    'Invalid financial amount.'
                );
            }

            if ($currency === null) {
                throw new InvalidArgumentException(
                    'Currency is required for financial events.'
                );
            }
        }

        if ($currency !== null) {
            $currency = strtoupper(trim($currency));

            if (!preg_match('/^[A-Z]{3}$/D', $currency)) {
                throw new InvalidArgumentException(
                    'Invalid currency code.'
                );
            }
        }

        if ($externalEventId !== null) {
            $externalEventId = trim($externalEventId);

            if (
                $externalEventId === ''
                || strlen($externalEventId) > 255
            ) {
                throw new InvalidArgumentException(
                    'Invalid external event identifier.'
                );
            }
        }

        $attributes = [
            'agency_id' => $agency?->id
                ?? $subscription?->agency_id,

            'agency_subscription_id' => $subscription?->id,
            'user_id' => $user?->id,
            'event_type' => $eventType,
            'event_category' => $eventCategory,
            'source' => $source,
            'external_event_id' => $externalEventId,
            'description' => $description,
            'previous_values' => $this->sanitise($previousValues),
            'new_values' => $this->sanitise($newValues),
            'metadata' => $this->sanitise($metadata),
            'amount' => $amount,
            'currency' => $currency,
            'occurred_at' => now(),
        ];

        return DB::transaction(function () use (
            $attributes,
            $source,
            $externalEventId
        ) {
            if ($externalEventId !== null) {
                return SubscriptionEvent::query()
                    ->firstOrCreate(
                        [
                            'source' => $source,
                            'external_event_id' => $externalEventId,
                        ],
                        $attributes
                    );
            }

            return SubscriptionEvent::query()
                ->create($attributes);
        });
    }

    public function recordAdminAction(
        User $user,
        string $eventType,
        string $eventCategory,
        ?Agency $agency = null,
        ?AgencySubscription $subscription = null,
        ?string $description = null,
        ?array $previousValues = null,
        ?array $newValues = null,
        ?array $metadata = null
    ): SubscriptionEvent {
        if (
            !$user->isPlatformAdmin()
            || !$user->isActive()
        ) {
            throw new InvalidArgumentException(
                'An active platform administrator is required.'
            );
        }

        return $this->record(
            eventType: $eventType,
            eventCategory: $eventCategory,
            source: 'admin',
            agency: $agency,
            subscription: $subscription,
            user: $user,
            description: $description,
            previousValues: $previousValues,
            newValues: $newValues,
            metadata: $metadata
        );
    }

    public function recordSystemEvent(
        string $eventType,
        string $eventCategory,
        ?Agency $agency = null,
        ?AgencySubscription $subscription = null,
        ?string $description = null,
        ?array $metadata = null
    ): SubscriptionEvent {
        return $this->record(
            eventType: $eventType,
            eventCategory: $eventCategory,
            source: 'system',
            agency: $agency,
            subscription: $subscription,
            description: $description,
            metadata: $metadata
        );
    }

    public function externalEventExists(
        string $source,
        string $externalEventId
    ): bool {
        return SubscriptionEvent::query()
            ->where('source', $source)
            ->where('external_event_id', $externalEventId)
            ->exists();
    }

    private function sanitise(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        $sanitised = [];

        foreach ($values as $key => $value) {
            $normalisedKey = strtolower(
                preg_replace(
                    '/(?<!^)[A-Z]/',
                    '_$0',
                    (string) $key
                )
            );

            $normalisedKey = str_replace(
                ['-', ' '],
                '_',
                $normalisedKey
            );

            if (in_array(
                $normalisedKey,
                self::SENSITIVE_KEYS,
                true
            )) {
                $sanitised[$key] = '[REDACTED]';

                continue;
            }

            $sanitised[$key] = is_array($value)
                ? $this->sanitise($value)
                : $value;
        }

        return $sanitised;
    }
}
