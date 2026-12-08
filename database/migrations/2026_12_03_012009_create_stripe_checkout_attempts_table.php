<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'stripe_checkout_attempts',
            function (Blueprint $table) {
                $table->id();

                $table->foreignId('agency_id')
                    ->constrained('agencies')
                    ->restrictOnDelete();

                $table->foreignId('agency_subscription_id')
                    ->constrained('agency_subscriptions')
                    ->restrictOnDelete();

                $table->foreignId('subscription_plan_price_id')
                    ->constrained('subscription_plan_prices')
                    ->restrictOnDelete();

                $table->foreignId('user_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->uuid('attempt_uuid')->unique();

                $table->enum('stripe_mode', [
                    'test',
                    'live',
                ]);

                $table->string('stripe_checkout_session_id')
                    ->nullable()
                    ->unique();

                $table->string('stripe_customer_id')
                    ->nullable();

                $table->string('stripe_subscription_id')
                    ->nullable();

                $table->string('stripe_price_id');

                $table->decimal('amount', 16, 4);

                $table->char('currency', 3);

                $table->enum('billing_interval', [
                    'monthly',
                    'annual',
                ]);

                $table->enum('status', [
                    'pending',
                    'creating',
                    'open',
                    'completed',
                    'expired',
                    'cancelled',
                    'failed',
                    'reconciliation_required',
                ])->default('pending');

                $table->unsignedBigInteger(
                    'active_subscription_key'
                )->nullable()->unique(
                    'stripe_checkout_active_subscription_unique'
                );

                $table->enum('payment_status', [
                    'unpaid',
                    'paid',
                    'no_payment_required',
                ])->default('unpaid');

                $table->string('idempotency_key')
                    ->unique();

                $table->unsignedInteger('creation_attempts')
                    ->default(0);

                $table->timestamp('creation_started_at')
                    ->nullable();

                $table->timestamp('session_created_at')
                    ->nullable();

                $table->timestamp('expires_at')
                    ->nullable();

                $table->timestamp('completed_at')
                    ->nullable();

                $table->timestamp('cancelled_at')
                    ->nullable();

                $table->timestamp('failed_at')
                    ->nullable();

                $table->timestamp('payment_confirmed_at')
                    ->nullable();

                $table->timestamp('subscription_activated_at')
                    ->nullable();

                $table->timestamp('last_reconciled_at')
                    ->nullable();

                $table->timestamp('last_attempted_at')
                    ->nullable();

                $table->string('failure_code', 100)
                    ->nullable();

                $table->text('failure_reason')
                    ->nullable();

                $table->timestamps();

                $table->index(
                    ['agency_id', 'status'],
                    'stripe_checkout_agency_status_idx'
                );

                $table->index(
                    ['agency_subscription_id', 'status'],
                    'stripe_checkout_subscription_status_idx'
                );

                $table->index(
                    ['status', 'expires_at'],
                    'stripe_checkout_status_expiry_idx'
                );

                $table->index(
                    ['stripe_mode', 'stripe_customer_id'],
                    'stripe_checkout_customer_mode_idx'
                );

                $table->index(
                    ['stripe_mode', 'stripe_subscription_id'],
                    'stripe_checkout_subscription_mode_idx'
                );

                $table->index(
                    ['status', 'last_reconciled_at'],
                    'stripe_checkout_reconciliation_idx'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('stripe_checkout_attempts');
    }
};

