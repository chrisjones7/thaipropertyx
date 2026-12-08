<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('currencies', function (Blueprint $table) {
            $table->id();

            $table->char('iso_code', 3)->unique();
            $table->char('iso_numeric', 3)->nullable()->unique();

            $table->string('name');
            $table->string('symbol', 20)->nullable();

            $table->unsignedTinyInteger('decimal_places')->default(2);

            $table->boolean('is_active')->default(true);
            $table->boolean('billing_enabled')->default(false);
            $table->boolean('property_enabled')->default(true);

            $table->boolean('stripe_supported')->default(false);

            $table->unsignedInteger('sort_order')->default(0);

            $table->timestamps();

            $table->index('name');
            $table->index(['is_active', 'billing_enabled']);
            $table->index(['is_active', 'property_enabled']);
            $table->index(['is_active', 'stripe_supported']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('currencies');
    }
};

