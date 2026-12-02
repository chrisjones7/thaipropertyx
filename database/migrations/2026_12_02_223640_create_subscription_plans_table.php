<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->id();

            // Plan identity
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();

            // Subscription pricing
            $table->char('currency', 3);
            $table->decimal('monthly_price', 12, 2)->nullable();
            $table->decimal('annual_price', 12, 2)->nullable();

            // Property allowances
            $table->unsignedInteger('max_uploaded_properties')->nullable();
            $table->unsignedInteger('max_received_properties')->nullable();

            // Storage allowances
            $table->unsignedBigInteger('max_storage_bytes')->nullable();
            $table->unsignedInteger('max_images_per_property')->nullable();

            // Account allowances
            $table->unsignedInteger('max_connected_websites')->nullable();
            $table->unsignedInteger('max_agency_users')->nullable();

            // Trial configuration
            $table->unsignedInteger('trial_days')->default(0);

            // Feature permissions
            $table->boolean('reso_access')->default(false);

            // Stripe integration
            $table->string('stripe_product_id')->nullable();
            $table->string('stripe_monthly_price_id')->nullable();
            $table->string('stripe_annual_price_id')->nullable();

            // Plan availability
            $table->boolean('is_active')->default(false);
            $table->boolean('is_public')->default(false);
            $table->boolean('is_default')->default(false);

            // Display ordering
            $table->unsignedInteger('sort_order')->default(0);

            $table->timestamps();

            $table->index(['is_active', 'is_public']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('subscription_plans');
    }
};
