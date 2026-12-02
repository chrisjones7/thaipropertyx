<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('saas_settings', function (Blueprint $table) {
            $table->id();

            // Unique configuration identifier
            $table->string('setting_key', 150)->unique();

            // Administrative grouping
            $table->string('setting_group', 100);

            // Setting information
            $table->string('label');
            $table->text('description')->nullable();

            // Configuration value
            $table->json('value')->nullable();
            $table->json('default_value')->nullable();

            // Configuration data type
            $table->enum('value_type', [
                'boolean',
                'integer',
                'decimal',
                'string',
                'array',
                'object',
            ]);

            // Optional validation configuration
            $table->json('validation_rules')->nullable();

            // Administrative controls
            $table->boolean('is_editable')->default(true);
            $table->boolean('is_active')->default(true);

            // Display ordering
            $table->unsignedInteger('sort_order')->default(0);

            // Administrative audit information
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->foreignId('updated_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();

            // Configuration and administrative indexes
            $table->index([
                'setting_group',
                'is_active',
                'sort_order',
            ], 'saas_settings_group_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('saas_settings');
    }
};
