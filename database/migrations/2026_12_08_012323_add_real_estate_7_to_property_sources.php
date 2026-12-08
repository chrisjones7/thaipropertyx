<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $this->updateSourceTypes(true);
    }

    public function down(): void
    {
        if (
            DB::table('property_sources')
                ->where('source_type', 'real_estate_7')
                ->exists()
        ) {
            throw new \RuntimeException(
                'Cannot roll back while Real Estate 7 property sources exist.'
            );
        }

        $this->updateSourceTypes(false);
    }

    private function updateSourceTypes(bool $includeRealEstate7): void
    {
        $types = [
            'manual',
            'api',
            'xml',
            'csv',
            'wordpress',
            'houzez',
        ];

        if ($includeRealEstate7) {
            $types[] = 'real_estate_7';
        }

        $allowed = implode(
            ', ',
            array_map(
                static fn (string $type): string => "'{$type}'",
                $types
            )
        );

        $driver = DB::connection()->getDriverName();

        if ($driver === 'mysql' || $driver === 'mariadb') {
            DB::statement(
                "ALTER TABLE property_sources
                 MODIFY COLUMN source_type
                 ENUM({$allowed})
                 NOT NULL DEFAULT 'manual'"
            );

            return;
        }

        if ($driver === 'pgsql') {
            DB::statement(
                'ALTER TABLE property_sources
                 DROP CONSTRAINT IF EXISTS
                 property_sources_source_type_check'
            );

            DB::statement(
                "ALTER TABLE property_sources
                 ADD CONSTRAINT property_sources_source_type_check
                 CHECK (source_type IN ({$allowed}))"
            );

            return;
        }

        if ($driver === 'sqlite') {
            Schema::table('property_sources', function (Blueprint $table) use ($types) {
                $table->enum('source_type', $types)
                    ->default('manual')
                    ->change();
            });

            return;
        }

        throw new \RuntimeException(
            "Unsupported database driver: {$driver}"
        );
    }
};
