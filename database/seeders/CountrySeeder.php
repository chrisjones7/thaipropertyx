<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Intl\Countries;

class CountrySeeder extends Seeder
{
    public function run(): void
    {
        $countries = Countries::getNames('en');

        $records = [];
        $now = now();

        foreach ($countries as $alpha2 => $name) {
            $alpha3 = Countries::getAlpha3Code($alpha2);

            $numeric = str_pad(
                (string) Countries::getNumericCode($alpha2),
                3,
                '0',
                STR_PAD_LEFT
            );

            if (
                strlen($alpha2) !== 2 ||
                strlen($alpha3) !== 3 ||
                !preg_match('/^\d{3}$/', $numeric)
            ) {
                throw new RuntimeException(
                    'Invalid ISO country data for ' . $alpha2
                );
            }

            $records[] = [
                'iso_alpha2' => $alpha2,
                'iso_alpha3' => $alpha3,
                'iso_numeric' => $numeric,
                'name' => $name,
                'official_name' => null,
                'is_active' => true,
                'registration_enabled' => true,
                'market_enabled' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::transaction(function () use ($records): void {
            foreach (array_chunk($records, 100) as $chunk) {
                DB::table('countries')->upsert(
                    $chunk,
                    ['iso_alpha2'],
                    [
                        'iso_alpha3',
                        'iso_numeric',
                        'name',
                        'updated_at',
                    ]
                );
            }
        });

        $this->command?->info(
            count($records) . ' countries and territories seeded successfully.'
        );
    }
}
