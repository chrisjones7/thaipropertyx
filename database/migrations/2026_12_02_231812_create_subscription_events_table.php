<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_events', function (Blueprint $table) {
            $table->id();

            // Agency association
            $table->foreignId('agency_id')
                ->nullable()
                ->constrained('agencies')
                ->nullOnDelete();

            // Subscription association
            $table->foreignId('agency_subscription_id')
                ->nullable()
                ->constrained('agency_subscriptions')
                ->nullOnDelete();

            // Responsible user
            $table->foreignId('user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            // Event identification
            $table->uuid('event_uuid')->unique();

            $table->string('event_type', 100);
            $table->string('event_category', 50);

            // Event origin
            $table->enum('source', [
                'admin',
                'self_service',
                'stripe',
                'system',
                'api',
            ]);

            // External event identification
            $table->string('external_event_id')->nullable();

            // Event description
            $table->text('description')->nullable();

            // Previous and updated values
            $table->json('previous_values')->nullable();
            $table->json('new_values')->nullable();

            // Additional non-sensitive event information
            $table->json('metadata')->nullable();

            // Optional financial information
            $table->decimal('amount', 12, 2)->nullable();
            $table->char('currency', 3)->nullable();

            // Event timing
            $table->timestamp('occurred_at');
            $table->timestamp('created_at')->useCurrent();

            // External event duplicate prevention
            $table->unique(
                ['source', 'external_event_id'],
                'subscription_events_external_unique'
            );

            // Audit and reporting indexes
            $table->index(['agency_id', 'occurred_at']);
            $table->index(['agency_subscription_id', 'occurred_at']);
            $table->index(['event_type', 'occurred_at']);
            $table->index(['event_category', 'occurred_at']);
            $table->index(['source', 'occurred_at']);
            $table->index(['user_id', 'occurred_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_events');
    }
};
