<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agency_resource_usage', function (Blueprint $table) {
            $table->id();

            $table->foreignId('agency_id')
                ->unique()
                ->constrained('agencies')
                ->cascadeOnDelete();

            // Property usage
            $table->unsignedBigInteger('uploaded_properties_count')
                ->default(0);

            $table->unsignedBigInteger('received_properties_count')
                ->default(0);

            // Original media storage usage
            $table->unsignedBigInteger('storage_bytes')
                ->default(0);

            // Storage reserved for pending uploads
            $table->unsignedBigInteger('reserved_storage_bytes')
                ->default(0);

            // Managed media statistics
            $table->unsignedBigInteger('managed_media_count')
                ->default(0);

            // Account usage
            $table->unsignedBigInteger('connected_websites_count')
                ->default(0);

            $table->unsignedBigInteger('agency_users_count')
                ->default(0);

            // Resource accounting timestamps
            $table->timestamp('last_calculated_at')->nullable();
            $table->timestamp('last_reconciled_at')->nullable();

            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agency_resource_usage');
    }
};
