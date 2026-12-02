<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('country_localities', function (Blueprint $table) {
            $table->id();

            // Country relationship
            $table->foreignId('country_id')
                ->constrained('countries')
                ->restrictOnDelete();

            // Optional administrative region
            $table->foreignId('country_region_id')
                ->nullable()
                ->constrained('country_regions')
                ->restrictOnDelete();

            // Optional locality hierarchy
            $table->foreignId('parent_id')
                ->nullable()
                ->constrained('country_localities')
                ->restrictOnDelete();

            // Locality identification
            $table->string('name');
            $table->string('local_name')->nullable();
            $table->string('locality_type', 100)->nullable();

            // External geographical data source
            $table->string('source', 50)->nullable();
            $table->string('source_id', 100)->nullable();

            // Optional geographical coordinates
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();

            // Optional population data
            $table->unsignedBigInteger('population')->nullable();

            // Administrative availability
            $table->boolean('is_active')->default(true);
            $table->boolean('market_enabled')->default(true);

            $table->timestamps();

            // Uniqueness and search indexes
            $table->unique(['source', 'source_id']);

            $table->index(['country_id', 'name']);
            $table->index(['country_region_id', 'name']);
            $table->index(['country_id', 'parent_id']);

            $table->index([
                'country_id',
                'is_active',
                'market_enabled',
            ], 'country_localities_availability_index');

            $table->index([
                'country_region_id',
                'is_active',
                'market_enabled',
            ], 'country_localities_region_availability_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('country_localities');
    }
};
