<?php

namespace App\Services\Saas;

use App\Models\Agency;
use App\Models\AgencySubscription;
use App\Models\StripeCheckoutAttempt;
use App\Models\StripeWebhookEvent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use Stripe\Event;

class StripeWebhookEventService
{
    public function __construct(
        private readonly StripeClientService $stripe,
        private readonly SaasSettingsService $settings
    ) {
    }

    /*
    |--------------------------------------------------------------------------
    | Configuration
    |--------------------------------------------------------------------------
    */

    public function getMaximumAttempts(): int
    {
        return max(
            1,
            min(
                100,
                $this->settings->getInteger(
                    'stripe.webhooks.maximum_attempts',
                    10
                )
            )
        );
    }

    public function getProcessingLeaseSeconds(): int
    {
        return max(
            60,
            min(
                3600,
                $this->settings->getInteger(
                    'stripe.webhooks.processing_lease_seconds',
                    300
                )
            )
        );
    }

    public function getInitialRetrySeconds(): int
    {
        return max(
            10,
            min(
                3600,
                $this->settings->getInteger(
                    'stripe.webhooks.initial_retry_seconds',
                    60
                )
            )
        );
    }

    public function getMaximumRetrySeconds(): int
    {
        return max(
            $this->getInitialRetrySeconds(),
            min(
                86400,
                $this->settings->getInteger(
                    'stripe.webhooks.maximum_retry_seconds',
                    21600
                )
            )
        );
    }

    public function getPayloadRetentionDays(): int
    {
        return max(
            1,
            min(
                365,
                $this->settings->getInteger(
                    'stripe.webhooks.payload_retention_days',
                    30
                )
            )
        );
    }

    public function getMaximumPayloadBytes(): int
    {
        return max(
            65536,
            min(
                10485760,
                $this->settings->getInteger(
                    'stripe.webhooks.maximum_payload_bytes',
                    2097152
                )
            )
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Verified webhook reception
    |--------------------------------------------------------------------------
    */

    public function receive(
        string $payload,
        string $signature
    ): StripeWebhookEvent {
        if (
            $payload === ''
            || strlen($payload) > $this->getMaximumPayloadBytes()
        ) {
            throw new InvalidArgumentException(
                'Invalid webhook payload size.'
            );
        }

        if (
            trim($signature) === ''
            || strlen($signature) > 8192
        ) {
            throw new InvalidArgumentException(
                'Invalid webhook signature header.'
            );
        }

        /*
         * Verify the original, unmodified request body.
         */

        $event = $this->stripe->verifyWebhook(
            $payload,
            $signature
        );

        $this->stripe->assertEventMode($event);

        $mode = $this->stripe->getMode();

        $this->validateEvent($event, $mode);

        $attributes = $this->extractEventAttributes(
            $event,
            $mode
        );

        $payloadHash = hash('sha256', $payload);

        $verifiedAt = now();

        return DB::transaction(function () use (
            $attributes,
            $payload,
            $payloadHash,
            $verifiedAt
        ) {
            /*
             * firstOrCreate handles competing inserts against
             * the unique Stripe mode/event identifier.
             */

            $record = StripeWebhookEvent::query()
                ->firstOrCreate(
                    [
                        'stripe_mode' =>
                            $attributes['stripe_mode'],

                        'stripe_event_id' =>
                            $attributes['stripe_event_id'],
                    ],
                    array_merge(
                        $attributes,
                        [
                            'status' => 'pending',
                            'processing_attempts' => 0,
                            'delivery_count' => 1,
                            'payload' => $payload,
                            'payload_hash' => $payloadHash,
                            'signature_verified_at' => $verifiedAt,
                            'received_at' => $verifiedAt,
                            'last_received_at' => $verifiedAt,
                        ]
                    )
                );

            $wasCreated = $record->wasRecentlyCreated;

            $record = StripeWebhookEvent::query()
                ->lockForUpdate()
                ->findOrFail($record->id);

            if (
                $record->event_type
                    !== $attributes['event_type']
            ) {
                throw new RuntimeException(
                    'Stripe webhook event identity conflict.'
                );
            }

            if (!$wasCreated) {
                /*
                 * Preserve the original verified payload.
                 * Duplicate deliveries must not reset the
                 * processing state or restore purged data.
                 */

                $record->update([
                    'delivery_count' =>
                        $record->delivery_count + 1,

                    'last_received_at' => now(),
                ]);
            }

            return $record->fresh();
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Event validation
    |--------------------------------------------------------------------------
    */

    private function validateEvent(
        Event $event,
        string $mode
    ): void {
        if (!in_array($mode, ['test', 'live'], true)) {
            throw new InvalidArgumentException(
                'Invalid Stripe environment.'
            );
        }

        if (
            !is_string($event->id)
            || preg_match(
                '/^evt_[A-Za-z0-9_]+$/',
                $event->id
            ) !== 1
            || strlen($event->id) > 255
        ) {
            throw new InvalidArgumentException(
                'Invalid Stripe event identifier.'
            );
        }

        if (
            !is_string($event->type)
            || trim($event->type) === ''
            || strlen($event->type) > 150
        ) {
            throw new InvalidArgumentException(
                'Invalid Stripe event type.'
            );
        }

        if (
            !is_bool($event->livemode)
            || $event->livemode !== ($mode === 'live')
        ) {
            throw new RuntimeException(
                'Stripe webhook environment mismatch.'
            );
        }

        if (
            !is_int($event->created)
            || $event->created < 1
        ) {
            throw new InvalidArgumentException(
                'Invalid Stripe event timestamp.'
            );
        }

        if (
            !isset($event->data)
            || !isset($event->data->object)
            || !is_object($event->data->object)
        ) {
            throw new InvalidArgumentException(
                'Stripe event object is missing.'
            );
        }

        /*
         * TPX currently supports a single Stripe merchant
         * account per operating mode, not Stripe Connect.
         */

        if (!empty($event->account)) {
            throw new RuntimeException(
                'Connected-account webhook events are not supported.'
            );
        }
    }

    private function extractEventAttributes(
        Event $event,
        string $mode
    ): array {
        $object = $event->data->object;

        $objectId = $this->normaliseIdentifier(
            $object->id ?? null
        );

        $objectType = $this->normaliseString(
            $object->object ?? null,
            100
        );

        $customerId = $this->normaliseIdentifier(
            $object->customer ?? null,
            'cus_'
        );

        $subscriptionId = $this->normaliseIdentifier(
            $object->subscription ?? null,
            'sub_'
        );

        $invoiceId = $this->normaliseIdentifier(
            $object->invoice ?? null,
            'in_'
        );

        if ($objectType === 'customer') {
            $customerId = $this->normaliseIdentifier(
                $objectId,
                'cus_'
            );
        }

        if ($objectType === 'subscription') {
            $subscriptionId = $this->normaliseIdentifier(
                $objectId,
                'sub_'
            );
        }

        if ($objectType === 'invoice') {
            $invoiceId = $this->normaliseIdentifier(
                $objectId,
                'in_'
            );

            /*
             * Support newer Stripe invoice structures.
             */

            if ($subscriptionId === null) {
                $subscriptionId =
                    $this->normaliseIdentifier(
                        $object->parent
                            ->subscription_details
                            ->subscription ?? null,
                        'sub_'
                    );
            }
        }

        return [
            'stripe_event_id' => $event->id,
            'stripe_mode' => $mode,
            'event_type' => $event->type,

            'api_version' => $this->normaliseString(
                $event->api_version ?? null,
                50
            ),

            'stripe_object_id' => $objectId,
            'stripe_object_type' => $objectType,
            'stripe_customer_id' => $customerId,
            'stripe_subscription_id' => $subscriptionId,
            'stripe_invoice_id' => $invoiceId,

            'stripe_created_at' =>
                now()->setTimestamp($event->created),
        ];
    }

    private function normaliseIdentifier(
        mixed $value,
        ?string $prefix = null
    ): ?string {
        if (is_object($value)) {
            $value = $value->id ?? null;
        }

        if (
            !is_string($value)
            || $value === ''
            || strlen($value) > 255
        ) {
            return null;
        }

        if (
            preg_match(
                '/^[A-Za-z0-9_]+$/',
                $value
            ) !== 1
        ) {
            return null;
        }

        if (
            $prefix !== null
            && (
                !str_starts_with($value, $prefix)
                || strlen($value) <= strlen($prefix)
            )
        ) {
            return null;
        }

        return $value;
    }

    private function normaliseString(
        mixed $value,
        int $maximumLength
    ): ?string {
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        return mb_substr(
            $value,
            0,
            $maximumLength
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Event retrieval
    |--------------------------------------------------------------------------
    */

    public function findByStripeEventId(
        string $eventId,
        ?string $mode = null
    ): ?StripeWebhookEvent {
        $mode ??= $this->stripe->getMode();

        return StripeWebhookEvent::query()
            ->stripeMode($mode)
            ->where('stripe_event_id', $eventId)
            ->first();
    }

    public function getReadyEvents(
        int $limit = 100
    ): Collection {
        $limit = max(1, min(1000, $limit));

        return StripeWebhookEvent::query()
            ->stripeMode($this->stripe->getMode())
            ->readyForProcessing()
            ->where(
                'processing_attempts',
                '<',
                $this->getMaximumAttempts()
            )
            ->oldestFirst()
            ->limit($limit)
            ->get();
    }

    /*
    |--------------------------------------------------------------------------
    | Atomic processing claims
    |--------------------------------------------------------------------------
    */

    public function claim(
        int $eventId
    ): ?StripeWebhookEvent {
        $maximumAttempts = $this->getMaximumAttempts();

        $leaseSeconds = $this->getProcessingLeaseSeconds();

        $mode = $this->stripe->getMode();

        return DB::transaction(function () use (
            $eventId,
            $maximumAttempts,
            $leaseSeconds,
            $mode
        ) {
            $event = StripeWebhookEvent::query()
                ->stripeMode($mode)
                ->lockForUpdate()
                ->findOrFail($eventId);

            if (!$event->canBeProcessed($maximumAttempts)) {
                return null;
            }

            if (!$event->verifyPayloadIntegrity()) {
                $event->update([
                    'status' => 'failed',
                    'failure_code' => 'payload_integrity_failed',
                    'failure_reason' =>
                        'Stored webhook payload failed integrity validation.',
                    'failed_at' => now(),
                    'next_retry_at' => null,
                    'processing_token' => null,
                    'processing_expires_at' => null,
                ]);

                return null;
            }

            $startedAt = now();

            $event->update([
                'status' => 'processing',

                'processing_token' =>
                    (string) Str::uuid(),

                'processing_attempts' =>
                    $event->processing_attempts + 1,

                'processing_started_at' => $startedAt,

                'processing_expires_at' =>
                    $startedAt->copy()->addSeconds(
                        $leaseSeconds
                    ),

                'last_attempted_at' => $startedAt,
                'next_retry_at' => null,
                'failure_code' => null,
                'failure_reason' => null,
            ]);

            return $event->fresh();
        });
    }

    public function renewLease(
        int $eventId,
        string $token
    ): StripeWebhookEvent {
        $leaseSeconds = $this->getProcessingLeaseSeconds();

        return DB::transaction(function () use (
            $eventId,
            $token,
            $leaseSeconds
        ) {
            $event = $this->getLockedOwnedEvent(
                $eventId,
                $token
            );

            $event->update([
                'processing_expires_at' =>
                    now()->addSeconds($leaseSeconds),
            ]);

            return $event->fresh();
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Ownership associations
    |--------------------------------------------------------------------------
    */

    public function associate(
        int $eventId,
        string $token,
        Agency $agency,
        ?AgencySubscription $subscription = null,
        ?StripeCheckoutAttempt $attempt = null
    ): StripeWebhookEvent {
        return DB::transaction(function () use (
            $eventId,
            $token,
            $agency,
            $subscription,
            $attempt
        ) {
            $event = $this->getLockedOwnedEvent(
                $eventId,
                $token
            );

            $agency = Agency::query()
                ->findOrFail($agency->id);

            if ($subscription !== null) {
                $subscription = AgencySubscription::query()
                    ->findOrFail($subscription->id);

                if (
                    (int) $subscription->agency_id
                        !== (int) $agency->id
                    || !$subscription->matchesStripeMode(
                        $event->stripe_mode
                    )
                ) {
                    throw new RuntimeException(
                        'Webhook subscription ownership mismatch.'
                    );
                }

                if (
                    $event->stripe_customer_id !== null
                    && $subscription->stripe_customer_id
                        !== $event->stripe_customer_id
                ) {
                    throw new RuntimeException(
                        'Webhook customer association mismatch.'
                    );
                }

                if (
                    $event->stripe_subscription_id !== null
                    && $subscription->stripe_subscription_id !== null
                    && $subscription->stripe_subscription_id
                        !== $event->stripe_subscription_id
                ) {
                    throw new RuntimeException(
                        'Webhook Stripe subscription mismatch.'
                    );
                }
            }

            if ($attempt !== null) {
                $attempt = StripeCheckoutAttempt::query()
                    ->findOrFail($attempt->id);

                if (
                    $subscription === null
                    || (int) $attempt->agency_id
                        !== (int) $agency->id
                    || (int) $attempt->agency_subscription_id
                        !== (int) $subscription->id
                    || !$attempt->matchesStripeMode(
                        $event->stripe_mode
                    )
                ) {
                    throw new RuntimeException(
                        'Webhook checkout attempt ownership mismatch.'
                    );
                }

                if (
                    $event->stripe_customer_id !== null
                    && $attempt->stripe_customer_id
                        !== $event->stripe_customer_id
                ) {
                    throw new RuntimeException(
                        'Webhook checkout customer mismatch.'
                    );
                }

                if (
                    $event->stripe_object_type === 'checkout.session'
                    && $attempt->stripe_checkout_session_id !== null
                    && $attempt->stripe_checkout_session_id
                        !== $event->stripe_object_id
                ) {
                    throw new RuntimeException(
                        'Webhook checkout session mismatch.'
                    );
                }
            }

            $associations = [
                'agency_id' => $agency->id,

                'agency_subscription_id' =>
                    $subscription?->id,

                'stripe_checkout_attempt_id' =>
                    $attempt?->id,
            ];

            foreach ($associations as $field => $value) {
                if (
                    $event->{$field} !== null
                    && $value !== null
                    && (int) $event->{$field} !== (int) $value
                ) {
                    throw new RuntimeException(
                        'Existing webhook ownership association conflict.'
                    );
                }
            }

            $event->update(
                array_filter(
                    $associations,
                    static fn ($value) => $value !== null
                )
            );

            return $event->fresh();
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Processing completion
    |--------------------------------------------------------------------------
    */

    public function markProcessed(
        int $eventId,
        string $token,
        array $result = []
    ): StripeWebhookEvent {
        return DB::transaction(function () use (
            $eventId,
            $token,
            $result
        ) {
            $event = $this->getLockedOwnedEvent(
                $eventId,
                $token
            );

            $event->update([
                'status' => 'processed',
                'processed_at' => now(),

                'processing_result' =>
                    $this->sanitiseResult($result),

                'processing_token' => null,
                'processing_expires_at' => null,
                'next_retry_at' => null,
                'failure_code' => null,
                'failure_reason' => null,
                'ignored_reason' => null,
            ]);

            return $event->fresh();
        });
    }

    public function markIgnored(
        int $eventId,
        string $token,
        string $reasonCode = 'unsupported_event'
    ): StripeWebhookEvent {
        $reasonCode = $this->validateDiagnosticCode(
            $reasonCode
        );

        return DB::transaction(function () use (
            $eventId,
            $token,
            $reasonCode
        ) {
            $event = $this->getLockedOwnedEvent(
                $eventId,
                $token
            );

            $event->update([
                'status' => 'ignored',
                'ignored_at' => now(),
                'ignored_reason' => $reasonCode,
                'processing_token' => null,
                'processing_expires_at' => null,
                'next_retry_at' => null,
                'failure_code' => null,
                'failure_reason' => null,
            ]);

            return $event->fresh();
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Processing failure and retry scheduling
    |--------------------------------------------------------------------------
    */

    public function markFailed(
        int $eventId,
        string $token,
        string $failureCode,
        bool $retryable = true
    ): StripeWebhookEvent {
        $failureCode = $this->validateDiagnosticCode(
            $failureCode
        );

        $maximumAttempts = $this->getMaximumAttempts();

        return DB::transaction(function () use (
            $eventId,
            $token,
            $failureCode,
            $retryable,
            $maximumAttempts
        ) {
            $event = $this->getLockedOwnedEvent(
                $eventId,
                $token
            );

            $canRetry = $retryable
                && !$event->hasReachedAttemptLimit(
                    $maximumAttempts
                )
                && $event->hasPayload();

            $nextRetryAt = $canRetry
                ? now()->addSeconds(
                    $this->calculateRetryDelay(
                        $event->processing_attempts
                    )
                )
                : null;

            $event->update([
                'status' => 'failed',
                'failed_at' => now(),
                'failure_code' => $failureCode,

                /*
                 * Do not persist raw exception messages,
                 * API credentials or customer payment data.
                 */

                'failure_reason' =>
                    'Webhook processing failed. Code: '
                    . $failureCode,

                'next_retry_at' => $nextRetryAt,
                'processing_token' => null,
                'processing_expires_at' => null,
            ]);

            return $event->fresh();
        });
    }

    public function calculateRetryDelay(
        int $attemptNumber
    ): int {
        $attemptNumber = max(1, $attemptNumber);

        $initialDelay = $this->getInitialRetrySeconds();

        $maximumDelay = $this->getMaximumRetrySeconds();

        $exponent = min(
            20,
            $attemptNumber - 1
        );

        $delay = $initialDelay * (2 ** $exponent);

        return (int) min(
            $maximumDelay,
            $delay
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Interrupted processing recovery
    |--------------------------------------------------------------------------
    */

    public function recoverExpiredProcessing(
        int $limit = 100
    ): int {
        $limit = max(1, min(1000, $limit));

        $maximumAttempts = $this->getMaximumAttempts();

        $eventIds = StripeWebhookEvent::query()
            ->stripeMode($this->stripe->getMode())
            ->processingExpired()
            ->oldestFirst()
            ->limit($limit)
            ->pluck('id');

        $recovered = 0;

        foreach ($eventIds as $eventId) {
            $changed = DB::transaction(function () use (
                $eventId,
                $maximumAttempts
            ) {
                $event = StripeWebhookEvent::query()
                    ->stripeMode($this->stripe->getMode())
                    ->lockForUpdate()
                    ->findOrFail($eventId);

                if (!$event->hasProcessingExpired()) {
                    return false;
                }

                $canRetry =
                    !$event->hasReachedAttemptLimit(
                        $maximumAttempts
                    )
                    && $event->hasPayload()
                    && $event->isSignatureVerified();

                $event->update([
                    'status' => 'failed',
                    'failed_at' => now(),

                    'failure_code' =>
                        'processing_lease_expired',

                    'failure_reason' =>
                        'The previous processing lease expired.',

                    'processing_token' => null,
                    'processing_expires_at' => null,

                    'next_retry_at' =>
                        $canRetry ? now() : null,
                ]);

                return true;
            });

            if ($changed) {
                $recovered++;
            }
        }

        return $recovered;
    }

    /*
    |--------------------------------------------------------------------------
    | Payload retention
    |--------------------------------------------------------------------------
    */

    public function purgeExpiredPayloads(
        int $limit = 100
    ): int {
        $limit = max(1, min(1000, $limit));

        $cutoff = now()->subDays(
            $this->getPayloadRetentionDays()
        );

        $eventIds = StripeWebhookEvent::query()
            ->stripeMode($this->stripe->getMode())
            ->finalised()
            ->withPayload()
            ->where(function ($query) use ($cutoff) {
                $query
                    ->where(function ($query) use ($cutoff) {
                        $query
                            ->where('status', 'processed')
                            ->where('processed_at', '<=', $cutoff);
                    })
                    ->orWhere(function ($query) use ($cutoff) {
                        $query
                            ->where('status', 'ignored')
                            ->where('ignored_at', '<=', $cutoff);
                    });
            })
            ->oldestFirst()
            ->limit($limit)
            ->pluck('id');

        $purged = 0;

        foreach ($eventIds as $eventId) {
            $changed = DB::transaction(function () use (
                $eventId,
                $cutoff
            ) {
                $event = StripeWebhookEvent::query()
                    ->stripeMode($this->stripe->getMode())
                    ->lockForUpdate()
                    ->findOrFail($eventId);

                if (!$event->canPurgePayload()) {
                    return false;
                }

                $finalisedAt = $event->isProcessed()
                    ? $event->processed_at
                    : $event->ignored_at;

                if (
                    $finalisedAt === null
                    || $finalisedAt->greaterThan($cutoff)
                ) {
                    return false;
                }

                $event->update([
                    'payload' => null,
                    'payload_purged_at' => now(),
                ]);

                return true;
            });

            if ($changed) {
                $purged++;
            }
        }

        return $purged;
    }

    /*
    |--------------------------------------------------------------------------
    | Administrative summary
    |--------------------------------------------------------------------------
    */

    public function getSummary(
        ?string $mode = null
    ): array {
        $mode ??= $this->stripe->getMode();

        $query = StripeWebhookEvent::query()
            ->stripeMode($mode);

        $counts = (clone $query)
            ->selectRaw('status, COUNT(*) AS total')
            ->groupBy('status')
            ->pluck('total', 'status');

        return [
            'stripe_mode' => $mode,

            'total' => (clone $query)->count(),

            'pending' =>
                (int) ($counts['pending'] ?? 0),

            'processing' =>
                (int) ($counts['processing'] ?? 0),

            'processed' =>
                (int) ($counts['processed'] ?? 0),

            'failed' =>
                (int) ($counts['failed'] ?? 0),

            'ignored' =>
                (int) ($counts['ignored'] ?? 0),

            'retry_due' => (clone $query)
                ->retryDue()
                ->where(
                    'processing_attempts',
                    '<',
                    $this->getMaximumAttempts()
                )
                ->count(),

            'processing_expired' => (clone $query)
                ->processingExpired()
                ->count(),

            'failed_without_retry' => (clone $query)
                ->failed()
                ->whereNull('next_retry_at')
                ->count(),

            'payloads_retained' => (clone $query)
                ->withPayload()
                ->count(),

            'payloads_purged' => (clone $query)
                ->whereNotNull('payload_purged_at')
                ->count(),
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Internal processing protection
    |--------------------------------------------------------------------------
    */

    private function getLockedOwnedEvent(
        int $eventId,
        string $token
    ): StripeWebhookEvent {
        if (!Str::isUuid($token)) {
            throw new InvalidArgumentException(
                'Invalid webhook processing token.'
            );
        }

        $event = StripeWebhookEvent::query()
            ->stripeMode($this->stripe->getMode())
            ->lockForUpdate()
            ->findOrFail($eventId);

        if (!$event->ownsProcessingLease($token)) {
            throw new RuntimeException(
                'Webhook processing lease is invalid or expired.'
            );
        }

        return $event;
    }

    private function validateDiagnosticCode(
        string $code
    ): string {
        $code = trim($code);

        if (
            preg_match(
                '/^[a-z][a-z0-9_]{0,99}$/',
                $code
            ) !== 1
        ) {
            throw new InvalidArgumentException(
                'Invalid webhook diagnostic code.'
            );
        }

        return $code;
    }

    private function sanitiseResult(
        array $result
    ): array {
        /*
         * Only explicitly approved processing metadata
         * may be persisted in the result column.
         */

        $allowed = [
            'action',
            'outcome',
            'agency_id',
            'agency_subscription_id',
            'stripe_checkout_attempt_id',
            'payment_transaction_id',
            'payment_invoice_id',
            'subscription_status',
            'payment_status',
            'duplicate',
            'activated',
            'updated',
            'ignored',
        ];

        $sanitised = [];

        foreach ($allowed as $key) {
            if (!array_key_exists($key, $result)) {
                continue;
            }

            $value = $result[$key];

            if (
                is_bool($value)
                || is_int($value)
                || $value === null
            ) {
                $sanitised[$key] = $value;

                continue;
            }

            if (
                is_string($value)
                && preg_match(
                    '/^[A-Za-z0-9_-]{1,100}$/',
                    $value
                ) === 1
            ) {
                $sanitised[$key] = $value;
            }
        }

        return $sanitised;
    }
}
