<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agency_market_preferences', function (Blueprint $table) {
            $table->id();

            // Agency relationship
            $table->foreignId('agency_id')
                ->constrained('agencies')
                ->cascadeOnDelete();

            // Geographical selection level
            $table->enum('scope', [
                'worldwide',
                'country',
                'region',
                'locality',
            ]);

            // Geographical relationships
            $table->foreignId('country_id')
                ->nullable()
                ->constrained('countries')
                ->restrictOnDelete();

            $table->foreignId('country_region_id')
                ->nullable()
                ->constrained('country_regions')
                ->restrictOnDelete();

            $table->foreignId('country_locality_id')
                ->nullable()
                ->constrained('country_localities')
                ->restrictOnDelete();

            // Unique geographical selection identifier
            $table->string('selection_key', 100);

            // Preference availability
            $table->boolean('is_active')->default(true);

            // Audit information
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('updated_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();

            // Prevent duplicate geographical selections
            $table->unique(
                ['agency_id', 'selection_key'],
                'agency_market_preferences_unique'
            );

            // Search and filtering indexes
            $table->index(['agency_id', 'is_active']);
            $table->index(['agency_id', 'scope']);
            $table->index(['agency_id', 'country_id']);
            $table->index(['agency_id', 'country_region_id']);
            $table->index(['agency_id', 'country_locality_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_market_preferences');
    }
};
