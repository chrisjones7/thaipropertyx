<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (
            DB::table('subscription_plans')->exists()
            || DB::table('agency_subscriptions')->exists()
            || DB::table('subscription_plan_prices')->exists()
        ) {
            throw new \RuntimeException(
                'Multi-currency migration requires empty subscription tables. '
                .'Existing subscription data must be migrated separately.'
            );
        }

        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->dropColumn([
                'currency',
                'monthly_price',
                'annual_price',
                'stripe_monthly_price_id',
                'stripe_annual_price_id',
            ]);
        });

        Schema::table('agency_subscriptions', function (Blueprint $table) {
            $table->foreignId('subscription_plan_price_id')
                ->nullable()
                ->constrained('subscription_plan_prices')
                ->restrictOnDelete();

            $table->decimal('subscription_price', 16, 4)
                ->nullable()
                ->change();
        });

        Schema::table('subscription_events', function (Blueprint $table) {
            $table->decimal('amount', 16, 4)
                ->nullable()
                ->change();
        });
    }

    public function down(): void
    {
        if (
            DB::table('subscription_plans')->exists()
            || DB::table('agency_subscriptions')->exists()
            || DB::table('subscription_plan_prices')->exists()
            || DB::table('subscription_events')->exists()
        ) {
            throw new \RuntimeException(
                'Cannot roll back multi-currency pricing while '
                .'subscription or billing records exist.'
            );
        }

        Schema::table('subscription_events', function (Blueprint $table) {
            $table->decimal('amount', 12, 2)
                ->nullable()
                ->change();
        });

        Schema::table('agency_subscriptions', function (Blueprint $table) {
            $table->dropConstrainedForeignId(
                'subscription_plan_price_id'
            );

            $table->decimal('subscription_price', 12, 2)
                ->nullable()
                ->change();
        });

        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->char('currency', 3);

            $table->decimal('monthly_price', 12, 2)
                ->nullable();

            $table->decimal('annual_price', 12, 2)
                ->nullable();

            $table->string('stripe_monthly_price_id')
                ->nullable();

            $table->string('stripe_annual_price_id')
                ->nullable();
        });
    }
};

