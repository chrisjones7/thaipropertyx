<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agency_storage_reservations', function (Blueprint $table) {
            $table->id();

            // Agency ownership
            $table->foreignId('agency_id')
                ->constrained('agencies')
                ->cascadeOnDelete();

            // Optional property association
            $table->foreignId('property_id')
                ->nullable()
                ->constrained('properties')
                ->nullOnDelete();

            // Optional media association
            $table->foreignId('property_media_id')
                ->nullable()
                ->constrained('property_media')
                ->nullOnDelete();

            // Unique reservation identifier
            $table->uuid('reservation_token')->unique();

            // Reservation origin
            $table->enum('source', [
                'manual_upload',
                'api_upload',
                'remote_import',
            ]);

            // Storage allocation
            $table->unsignedBigInteger('reserved_bytes');
            $table->unsignedBigInteger('actual_bytes')->nullable();

            // Reservation lifecycle
            $table->enum('status', [
                'pending',
                'committed',
                'released',
                'expired',
                'failed',
            ])->default('pending');

            // Reservation timing
            $table->timestamp('expires_at');
            $table->timestamp('committed_at')->nullable();
            $table->timestamp('released_at')->nullable();

            // Optional failure information
            $table->text('failure_reason')->nullable();

            // Optional initiating user
            $table->foreignId('created_by')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->timestamps();

            // Reservation and reconciliation indexes
            $table->index(['agency_id', 'status']);
            $table->index(['status', 'expires_at']);
            $table->index(['agency_id', 'expires_at']);
            $table->index(['property_media_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_storage_reservations');
    }
};
