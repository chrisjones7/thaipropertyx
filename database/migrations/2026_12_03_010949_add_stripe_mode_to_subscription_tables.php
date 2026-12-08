<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table(
            'agency_subscriptions',
            function (Blueprint $table) {
                $table->enum('stripe_mode', [
                    'test',
                    'live',
                ])->nullable();

                $table->index(
                    ['stripe_mode', 'stripe_customer_id'],
                    'agency_subscriptions_stripe_customer_mode_idx'
                );

                $table->index(
                    ['stripe_mode', 'stripe_subscription_id'],
                    'agency_subscriptions_stripe_subscription_mode_idx'
                );
            }
        );

        Schema::table(
            'subscription_plans',
            function (Blueprint $table) {
                $table->enum('stripe_mode', [
                    'test',
                    'live',
                ])->nullable();

                $table->index(
                    ['stripe_mode', 'stripe_product_id'],
                    'subscription_plans_stripe_product_mode_idx'
                );
            }
        );

        Schema::table(
            'subscription_plan_prices',
            function (Blueprint $table) {
                $table->enum('stripe_mode', [
                    'test',
                    'live',
                ])->nullable();

                $table->index(
                    ['stripe_mode', 'stripe_price_id'],
                    'subscription_plan_prices_stripe_price_mode_idx'
                );
            }
        );
    }

    public function down(): void
    {
        Schema::table(
            'subscription_plan_prices',
            function (Blueprint $table) {
                $table->dropIndex(
                    'subscription_plan_prices_stripe_price_mode_idx'
                );

                $table->dropColumn('stripe_mode');
            }
        );

        Schema::table(
            'subscription_plans',
            function (Blueprint $table) {
                $table->dropIndex(
                    'subscription_plans_stripe_product_mode_idx'
                );

                $table->dropColumn('stripe_mode');
            }
        );

        Schema::table(
            'agency_subscriptions',
            function (Blueprint $table) {
                $table->dropIndex(
                    'agency_subscriptions_stripe_customer_mode_idx'
                );

                $table->dropIndex(
                    'agency_subscriptions_stripe_subscription_mode_idx'
                );

                $table->dropColumn('stripe_mode');
            }
        );
    }
};

