<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create(
            'payment_transactions',
            function (Blueprint $table) {
                $table->id();

                /*
                 * TPX ownership and transaction identification.
                 */

                $table->uuid('transaction_uuid')->unique();

                $table->foreignId('agency_id')
                    ->constrained('agencies')
                    ->restrictOnDelete();

                $table->foreignId('agency_subscription_id')
                    ->nullable()
                    ->constrained('agency_subscriptions')
                    ->restrictOnDelete();

                $table->foreignId('subscription_plan_price_id')
                    ->nullable()
                    ->constrained('subscription_plan_prices')
                    ->restrictOnDelete();

                $table->foreignId('stripe_checkout_attempt_id')
                    ->nullable()
                    ->constrained('stripe_checkout_attempts')
                    ->nullOnDelete();

                $table->foreignId('stripe_webhook_event_id')
                    ->nullable()
                    ->constrained('stripe_webhook_events')
                    ->nullOnDelete();

                /*
                 * Original transaction association.
                 *
                 * Refunds and reversals are recorded separately
                 * from the original payment.
                 */

                $table->foreignId('parent_transaction_id')
                    ->nullable()
                    ->constrained('payment_transactions')
                    ->restrictOnDelete();

                /*
                 * Transaction classification.
                 */

                $table->enum('transaction_type', [
                    'payment',
                    'refund',
                    'chargeback',
                    'chargeback_reversal',
                    'adjustment',
                ]);

                $table->enum('payment_method', [
                    'stripe',
                    'bank_transfer',
                    'cash',
                    'cheque',
                    'other',
                ]);

                $table->enum('source', [
                    'stripe',
                    'admin',
                    'system',
                ]);

                $table->enum('status', [
                    'pending',
                    'processing',
                    'succeeded',
                    'failed',
                    'cancelled',
                ])->default('pending');

                $table->enum('billing_interval', [
                    'none',
                    'monthly',
                    'annual',
                ])->default('none');

                /*
                 * Financial amounts.
                 *
                 * Store positive decimal amounts. Transaction
                 * type determines the financial direction.
                 */

                $table->char('currency', 3);

                $table->decimal('amount', 16, 4);

                $table->decimal('fee_amount', 16, 4)
                    ->nullable();

                $table->decimal('net_amount', 16, 4)
                    ->nullable();

                $table->char('settlement_currency', 3)
                    ->nullable();

                $table->decimal('settlement_amount', 16, 4)
                    ->nullable();

                $table->decimal('exchange_rate', 24, 12)
                    ->nullable();

                /*
                 * Billing period.
                 */

                $table->timestamp('billing_period_starts_at')
                    ->nullable();

                $table->timestamp('billing_period_ends_at')
                    ->nullable();

                $table->timestamp('due_at')
                    ->nullable();

                /*
                 * Stripe environment and identifiers.
                 */

                $table->enum('stripe_mode', [
                    'test',
                    'live',
                ])->nullable();

                $table->string('stripe_customer_id')
                    ->nullable();

                $table->string('stripe_subscription_id')
                    ->nullable();

                $table->string('stripe_invoice_id')
                    ->nullable();

                $table->string('stripe_payment_intent_id')
                    ->nullable();

                $table->string('stripe_charge_id')
                    ->nullable();

                $table->string('stripe_refund_id')
                    ->nullable();

                $table->string('stripe_dispute_id')
                    ->nullable();

                $table->string('stripe_balance_transaction_id')
                    ->nullable();

                /*
                 * Transaction-level duplicate prevention.
                 */

                $table->string('idempotency_key')
                    ->unique();

                /*
                 * Manual payment references.
                 */

                $table->string('payment_reference')
                    ->nullable();

                $table->string('external_reference')
                    ->nullable();

                $table->string('description', 500)
                    ->nullable();

                /*
                 * Customer-visible and administrator-only notes.
                 */

                $table->text('customer_notes')
                    ->nullable();

                $table->text('admin_notes')
                    ->nullable();

                /*
                 * Failure diagnostics.
                 */

                $table->string('failure_code', 100)
                    ->nullable();

                $table->text('failure_reason')
                    ->nullable();

                /*
                 * Transaction lifecycle timestamps.
                 */

                $table->timestamp('initiated_at')
                    ->nullable();

                $table->timestamp('processed_at')
                    ->nullable();

                $table->timestamp('succeeded_at')
                    ->nullable();

                $table->timestamp('failed_at')
                    ->nullable();

                $table->timestamp('cancelled_at')
                    ->nullable();

                $table->timestamp('reconciled_at')
                    ->nullable();

                /*
                 * Administrative accountability.
                 */

                $table->foreignId('created_by')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->foreignId('updated_by')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->foreignId('confirmed_by')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();

                $table->timestamp('confirmed_at')
                    ->nullable();

                $table->json('metadata')
                    ->nullable();

                $table->timestamps();

                /*
                 * Stripe object uniqueness.
                 *
                 * A payment intent or charge can be associated
                 * with several related financial transactions.
                 * These identifiers are indexed rather than
                 * globally unique.
                 */

                $table->unique(
                    ['stripe_mode', 'stripe_refund_id'],
                    'payment_transactions_stripe_refund_unique'
                );

                $table->unique(
                    [
                        'stripe_mode',
                        'stripe_balance_transaction_id',
                    ],
                    'payment_transactions_stripe_balance_unique'
                );

                /*
                 * Payment history and reconciliation indexes.
                 */

                $table->index(
                    ['agency_id', 'created_at'],
                    'payment_transactions_agency_created_idx'
                );

                $table->index(
                    ['agency_id', 'status'],
                    'payment_transactions_agency_status_idx'
                );

                $table->index(
                    ['agency_subscription_id', 'status'],
                    'payment_transactions_subscription_status_idx'
                );

                $table->index(
                    ['agency_id', 'currency', 'status'],
                    'payment_transactions_agency_currency_idx'
                );

                $table->index(
                    ['transaction_type', 'status'],
                    'payment_transactions_type_status_idx'
                );

                $table->index(
                    ['payment_method', 'status'],
                    'payment_transactions_method_status_idx'
                );

                $table->index(
                    ['status', 'due_at'],
                    'payment_transactions_status_due_idx'
                );

                $table->index(
                    ['status', 'succeeded_at'],
                    'payment_transactions_status_success_idx'
                );

                $table->index(
                    ['stripe_mode', 'stripe_customer_id'],
                    'payment_transactions_stripe_customer_idx'
                );

                $table->index(
                    ['stripe_mode', 'stripe_subscription_id'],
                    'payment_transactions_stripe_subscription_idx'
                );

                $table->index(
                    ['stripe_mode', 'stripe_invoice_id'],
                    'payment_transactions_stripe_invoice_idx'
                );

                $table->index(
                    ['stripe_mode', 'stripe_payment_intent_id'],
                    'payment_transactions_stripe_intent_idx'
                );

                $table->index(
                    ['stripe_mode', 'stripe_charge_id'],
                    'payment_transactions_stripe_charge_idx'
                );

                $table->index(
                    ['stripe_mode', 'stripe_dispute_id'],
                    'payment_transactions_stripe_dispute_idx'
                );

                $table->index(
                    ['agency_id', 'payment_reference'],
                    'payment_transactions_reference_idx'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_transactions');
    }
};

