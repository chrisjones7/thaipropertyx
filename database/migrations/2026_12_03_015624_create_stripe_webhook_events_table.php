<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'stripe_webhook_events',
            function (Blueprint $table) {
                $table->id();

                /*
                 * Stripe event identification.
                 */

                $table->string('stripe_event_id');

                $table->enum('stripe_mode', [
                    'test',
                    'live',
                ]);

                $table->string('event_type', 150);

                $table->string('api_version', 50)
                    ->nullable();

                $table->string('stripe_object_id')
                    ->nullable();

                $table->string('stripe_object_type', 100)
                    ->nullable();

                $table->string('stripe_customer_id')
                    ->nullable();

                $table->string('stripe_subscription_id')
                    ->nullable();

                $table->string('stripe_invoice_id')
                    ->nullable();

                /*
                 * TPX ownership associations.
                 */

                $table->foreignId('agency_id')
                    ->nullable()
                    ->constrained('agencies')
                    ->nullOnDelete();

                $table->foreignId('agency_subscription_id')
                    ->nullable()
                    ->constrained('agency_subscriptions')
                    ->nullOnDelete();

                $table->foreignId('stripe_checkout_attempt_id')
                    ->nullable()
                    ->constrained('stripe_checkout_attempts')
                    ->nullOnDelete();

                /*
                 * Event processing lifecycle.
                 */

                $table->enum('status', [
                    'pending',
                    'processing',
                    'processed',
                    'failed',
                    'ignored',
                ])->default('pending');

                $table->unsignedInteger('processing_attempts')
                    ->default(0);

                $table->unsignedInteger('delivery_count')
                    ->default(1);

                $table->uuid('processing_token')
                    ->nullable();

                /*
                 * Verified event data.
                 */

                $table->longText('payload')
                    ->nullable();

                $table->char('payload_hash', 64);

                $table->timestamp('signature_verified_at');

                /*
                 * Event timing and retry management.
                 */

                $table->timestamp('stripe_created_at');

                $table->timestamp('received_at');

                $table->timestamp('last_received_at');

                $table->timestamp('processing_started_at')
                    ->nullable();

                $table->timestamp('processing_expires_at')
                    ->nullable();

                $table->timestamp('last_attempted_at')
                    ->nullable();

                $table->timestamp('next_retry_at')
                    ->nullable();

                $table->timestamp('processed_at')
                    ->nullable();

                $table->timestamp('failed_at')
                    ->nullable();

                $table->timestamp('ignored_at')
                    ->nullable();

                $table->timestamp('payload_purged_at')
                    ->nullable();

                /*
                 * Processing results and diagnostics.
                 */

                $table->string('failure_code', 100)
                    ->nullable();

                $table->text('failure_reason')
                    ->nullable();

                $table->text('ignored_reason')
                    ->nullable();

                $table->json('processing_result')
                    ->nullable();

                $table->timestamps();

                /*
                 * Duplicate event prevention.
                 */

                $table->unique(
                    ['stripe_mode', 'stripe_event_id'],
                    'stripe_webhook_mode_event_unique'
                );

                /*
                 * Processing and reconciliation indexes.
                 */

                $table->index(
                    ['status', 'next_retry_at'],
                    'stripe_webhook_retry_idx'
                );

                $table->index(
                    ['status', 'processing_expires_at'],
                    'stripe_webhook_processing_expiry_idx'
                );

                $table->index(
                    ['stripe_mode', 'event_type'],
                    'stripe_webhook_mode_type_idx'
                );

                $table->index(
                    ['stripe_mode', 'stripe_customer_id'],
                    'stripe_webhook_customer_idx'
                );

                $table->index(
                    ['stripe_mode', 'stripe_subscription_id'],
                    'stripe_webhook_subscription_idx'
                );

                $table->index(
                    ['stripe_mode', 'stripe_invoice_id'],
                    'stripe_webhook_invoice_idx'
                );

                $table->index(
                    ['agency_id', 'received_at'],
                    'stripe_webhook_agency_received_idx'
                );

                $table->index(
                    ['agency_subscription_id', 'status'],
                    'stripe_webhook_subscription_status_idx'
                );

                $table->index(
                    ['stripe_object_type', 'stripe_object_id'],
                    'stripe_webhook_object_idx'
                );

                $table->index(
                    ['status', 'received_at'],
                    'stripe_webhook_status_received_idx'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('stripe_webhook_events');
    }
};
