<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agency_connected_websites', function (Blueprint $table) {
            $table->id();

            // Agency ownership
            $table->foreignId('agency_id')
                ->constrained('agencies')
                ->cascadeOnDelete();

            // Optional API client association
            $table->foreignId('api_client_id')
                ->nullable()
                ->constrained('api_clients')
                ->nullOnDelete();

            // Permanent website identity
            $table->uuid('website_uuid')->unique();

            // Website information
            $table->string('name');
            $table->string('website_url', 2048);
            $table->string('website_host');
            $table->string('website_key', 64);

            // Integration platform
            $table->string('platform', 100)
                ->default('wordpress');

            $table->string('integration_type', 100);

            // Installed software versions
            $table->string('platform_version', 50)->nullable();
            $table->string('theme_name', 100)->nullable();
            $table->string('theme_version', 50)->nullable();
            $table->string('plugin_version', 50)->nullable();

            // Registration method
            $table->enum('registration_method', [
                'manual',
                'self_service',
                'legacy',
            ])->default('manual');

            // Connection lifecycle
            $table->enum('status', [
                'pending',
                'active',
                'suspended',
                'disconnected',
            ])->default('pending');

            // Synchronisation capabilities
            $table->boolean('upload_enabled')->default(true);
            $table->boolean('download_enabled')->default(true);

            // Connection activity
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_upload_at')->nullable();
            $table->timestamp('last_download_at')->nullable();
            $table->timestamp('disconnected_at')->nullable();

            // Administrative information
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

            // Prevent duplicate website registrations
            $table->unique(
                ['agency_id', 'website_key'],
                'agency_connected_websites_unique'
            );

            // Connection and reporting indexes
            $table->index(['agency_id', 'status']);
            $table->index(['agency_id', 'integration_type']);
            $table->index(['website_host', 'status']);
            $table->index(['status', 'last_seen_at']);
            $table->index('api_client_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_connected_websites');
    }
};
