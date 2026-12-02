<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agency_subscriptions', function (Blueprint $table) {
            $table->id();

            // Agency and subscription plan
            $table->foreignId('agency_id')
                ->unique()
                ->constrained('agencies')
                ->cascadeOnDelete();

            $table->foreignId('subscription_plan_id')
                ->nullable()
                ->constrained('subscription_plans')
                ->restrictOnDelete();

            // Account provisioning
            $table->enum('onboarding_method', [
                'manual',
                'self_service',
            ]);

            // Subscription classification
            $table->enum('subscription_type', [
                'free',
                'trial',
                'paid',
                'complimentary',
            ]);

            // Subscription lifecycle
            $table->enum('status', [
                'pending',
                'trialling',
                'active',
                'past_due',
                'suspended',
                'expired',
                'cancelled',
            ])->default('pending');

            // Billing configuration
            $table->enum('billing_method', [
                'none',
                'manual',
                'stripe',
            ])->default('none');

            $table->enum('billing_interval', [
                'none',
                'monthly',
                'annual',
            ])->default('none');

            // Agreed subscription pricing
            $table->char('currency', 3)->nullable();
            $table->decimal('subscription_price', 12, 2)->nullable();

            // Subscription dates
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('expires_at')->nullable();

            // Billing periods
            $table->timestamp('current_period_starts_at')->nullable();
            $table->timestamp('current_period_ends_at')->nullable();
            $table->timestamp('next_billing_at')->nullable();

            // Renewal and cancellation
            $table->boolean('auto_renew')->default(false);
            $table->boolean('cancel_at_period_end')->default(false);
            $table->timestamp('cancelled_at')->nullable();

            // Stripe integration
            $table->string('stripe_customer_id')->nullable()->index();
            $table->string('stripe_subscription_id')->nullable()->unique();
            $table->string('stripe_price_id')->nullable();

            // Administrative management
            $table->text('admin_notes')->nullable();

            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('updated_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();

            $table->index(['status', 'expires_at']);
            $table->index(['onboarding_method', 'status']);
            $table->index(['billing_method', 'next_billing_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_subscriptions');
    }
};
