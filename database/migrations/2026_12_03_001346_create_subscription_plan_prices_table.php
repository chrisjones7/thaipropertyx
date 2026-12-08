<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_plan_prices', function (Blueprint $table) {
            $table->id();

            $table->foreignId('subscription_plan_id')
                ->constrained('subscription_plans')
                ->restrictOnDelete();

            $table->foreignId('currency_id')
                ->constrained('currencies')
                ->restrictOnDelete();

            $table->enum('billing_interval', [
                'monthly',
                'annual',
            ]);

            $table->decimal('amount', 16, 4);

            $table->string('stripe_price_id')
                ->nullable()
                ->unique();

            $table->boolean('is_active')->default(false);

            $table->boolean('is_public')->default(false);

            $table->timestamp('effective_from')->nullable();
            $table->timestamp('effective_until')->nullable();

            $table->foreignId('supersedes_price_id')
                ->nullable()
                ->constrained('subscription_plan_prices')
                ->restrictOnDelete();

            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('updated_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();

            $table->index(
                [
                    'subscription_plan_id',
                    'currency_id',
                    'billing_interval',
                    'is_active',
                ],
                'subscription_plan_prices_lookup_index'
            );

            $table->index(
                ['is_active', 'is_public'],
                'subscription_plan_prices_availability_index'
            );

            $table->index(
                ['effective_from', 'effective_until'],
                'subscription_plan_prices_effective_index'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_plan_prices');
    }
};

