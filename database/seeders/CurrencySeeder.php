<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Intl\Currencies;
use Symfony\Component\Intl\Exception\MissingResourceException;

class CurrencySeeder extends Seeder
{
    public function run(): void
    {
        $currencies = Currencies::getNames('en');
        $now = now();
        $records = [];
        $skipped = 0;

        $priorityCurrencies = [
            'THB' => 1,
            'USD' => 2,
            'GBP' => 3,
            'EUR' => 4,
            'JPY' => 5,
            'AUD' => 6,
            'CAD' => 7,
            'SGD' => 8,
            'HKD' => 9,
            'CHF' => 10,
            'CNY' => 11,
            'INR' => 12,
            'NZD' => 13,
            'AED' => 14,
        ];

        foreach ($currencies as $code => $name) {
            if (!preg_match('/^[A-Z]{3}$/', $code)) {
                $skipped++;
                continue;
            }

            try {
                $numericCode = Currencies::getNumericCode($code);
                $decimalPlaces = Currencies::getFractionDigits($code);
            } catch (MissingResourceException $exception) {
                $skipped++;
                continue;
            }

            if ($numericCode === null) {
                $skipped++;
                continue;
            }

            try {
                $symbol = Currencies::getSymbol($code, 'en');
            } catch (MissingResourceException $exception) {
                $symbol = $code;
            }

            $records[] = [
                'iso_code' => $code,
                'iso_numeric' => str_pad(
                    (string) $numericCode,
                    3,
                    '0',
                    STR_PAD_LEFT
                ),
                'name' => $name,
                'symbol' => $symbol,
                'decimal_places' => $decimalPlaces,
                'is_active' => true,
                'billing_enabled' => false,
                'property_enabled' => false,
                'stripe_supported' => false,
                'sort_order' => $priorityCurrencies[$code] ?? 100,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        DB::transaction(function () use ($records) {
            foreach (array_chunk($records, 100) as $chunk) {
                DB::table('currencies')->upsert(
                    $chunk,
                    ['iso_code'],
                    [
                        'iso_numeric',
                        'name',
                        'symbol',
                        'decimal_places',
                        'updated_at',
                    ]
                );
            }
        });

        $this->command?->info(
            count($records).' international currencies seeded successfully.'
        );

        $this->command?->info(
            $skipped.' currency entries with incomplete metadata skipped.'
        );
    }
}



