<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agency_entitlements', function (Blueprint $table) {
            $table->id();

            $table->foreignId('agency_id')
                ->unique()
                ->constrained('agencies')
                ->cascadeOnDelete();

            // Uploaded property allowance
            $table->enum('uploaded_properties_mode', [
                'inherit',
                'custom',
                'unlimited',
            ])->default('inherit');

            $table->unsignedInteger('max_uploaded_properties')
                ->nullable();

            // Received property allowance
            $table->enum('received_properties_mode', [
                'inherit',
                'custom',
                'unlimited',
            ])->default('inherit');

            $table->unsignedInteger('max_received_properties')
                ->nullable();

            // Storage allowance
            $table->enum('storage_mode', [
                'inherit',
                'custom',
                'unlimited',
            ])->default('inherit');

            $table->unsignedBigInteger('max_storage_bytes')
                ->nullable();

            // Images per property
            $table->enum('images_per_property_mode', [
                'inherit',
                'custom',
                'unlimited',
            ])->default('inherit');

            $table->unsignedInteger('max_images_per_property')
                ->nullable();

            // Connected website allowance
            $table->enum('connected_websites_mode', [
                'inherit',
                'custom',
                'unlimited',
            ])->default('inherit');

            $table->unsignedInteger('max_connected_websites')
                ->nullable();

            // Agency user allowance
            $table->enum('agency_users_mode', [
                'inherit',
                'custom',
                'unlimited',
            ])->default('inherit');

            $table->unsignedInteger('max_agency_users')
                ->nullable();

            // RESO access override
            $table->enum('reso_access_mode', [
                'inherit',
                'enabled',
                'disabled',
            ])->default('inherit');

            // Optional override expiry
            $table->timestamp('expires_at')->nullable();

            // Administrative records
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

            $table->index('expires_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_entitlements');
    }
};
