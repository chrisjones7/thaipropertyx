<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('countries', function (Blueprint $table) {
            $table->id();

            // International country identification
            $table->char('iso_alpha2', 2)->unique();
            $table->char('iso_alpha3', 3)->unique();
            $table->char('iso_numeric', 3)->unique();

            // Country names
            $table->string('name');
            $table->string('official_name')->nullable();

            // Administrative availability
            $table->boolean('is_active')->default(true);
            $table->boolean('registration_enabled')->default(true);
            $table->boolean('market_enabled')->default(true);

            $table->timestamps();

            $table->index('name');
            $table->index(['is_active', 'registration_enabled']);
            $table->index(['is_active', 'market_enabled']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('countries');
    }
};
