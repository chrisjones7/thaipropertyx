<?php

namespace App\Services\Saas;

use App\Models\Currency;
use InvalidArgumentException;
use RuntimeException;

class StripeAmountService
{
    private const ZERO_DECIMAL_CURRENCIES = [
        'BIF',
        'CLP',
        'DJF',
        'GNF',
        'JPY',
        'KMF',
        'KRW',
        'MGA',
        'PYG',
        'RWF',
        'UGX',
        'VND',
        'VUV',
        'XAF',
        'XOF',
        'XPF',
    ];

    private const SPECIAL_TWO_DECIMAL_CURRENCIES = [
        'ISK',
        'UGX',
    ];

    public function toStripeAmount(
        string|int $amount,
        Currency $currency
    ): int {
        $this->validateCurrency($currency);

        $amount = $this->normaliseAmount($amount);

        $decimalPlaces = $this->getStripeDecimalPlaces(
            $currency
        );

        [$whole, $fraction] = explode('.', $amount);

        $fraction = str_pad(
            $fraction,
            4,
            '0'
        );

        if (
            trim(
                substr($fraction, $decimalPlaces),
                '0'
            ) !== ''
        ) {
            throw new InvalidArgumentException(
                'Amount exceeds the permitted '
                . 'Stripe currency precision.'
            );
        }

        if (
            in_array(
                strtoupper($currency->iso_code),
                self::SPECIAL_TWO_DECIMAL_CURRENCIES,
                true
            )
            && trim($fraction, '0') !== ''
        ) {
            throw new InvalidArgumentException(
                'This currency requires a whole-number amount.'
            );
        }

        $minorUnits = ltrim(
            $whole . substr(
                $fraction,
                0,
                $decimalPlaces
            ),
            '0'
        );

        if ($minorUnits === '') {
            return 0;
        }

        $maximum = (string) PHP_INT_MAX;

        if (
            strlen($minorUnits) > strlen($maximum)
            || (
                strlen($minorUnits) === strlen($maximum)
                && strcmp($minorUnits, $maximum) > 0
            )
        ) {
            throw new RuntimeException(
                'Stripe payment amount exceeds '
                . 'the supported integer range.'
            );
        }

        return (int) $minorUnits;
    }

    public function fromStripeAmount(
        int $amount,
        Currency $currency
    ): string {
        if ($amount < 0) {
            throw new InvalidArgumentException(
                'Stripe amount cannot be negative.'
            );
        }

        $decimalPlaces = $this->getStripeDecimalPlaces(
            $currency
        );

        if ($decimalPlaces === 0) {
            return (string) $amount . '.0000';
        }

        $digits = str_pad(
            (string) $amount,
            $decimalPlaces + 1,
            '0',
            STR_PAD_LEFT
        );

        $whole = substr(
            $digits,
            0,
            -$decimalPlaces
        );

        $fraction = substr(
            $digits,
            -$decimalPlaces
        );

        return $whole . '.' . str_pad(
            $fraction,
            4,
            '0'
        );
    }

    public function getStripeDecimalPlaces(
        Currency $currency
    ): int {
        $code = strtoupper($currency->iso_code);

        if (in_array(
            $code,
            self::SPECIAL_TWO_DECIMAL_CURRENCIES,
            true
        )) {
            return 2;
        }

        if (in_array(
            $code,
            self::ZERO_DECIMAL_CURRENCIES,
            true
        )) {
            return 0;
        }

        if ((int) $currency->decimal_places === 0) {
            throw new InvalidArgumentException(
                'Unrecognised zero-decimal Stripe currency.'
            );
        }

        if ((int) $currency->decimal_places > 3) {
            throw new InvalidArgumentException(
                'Unsupported Stripe currency precision.'
            );
        }

        return (int) $currency->decimal_places;
    }

    public function getStripeCurrencyCode(
        Currency $currency
    ): string {
        $this->validateCurrency($currency);

        return strtolower($currency->iso_code);
    }

    public function isZeroDecimal(
        Currency $currency
    ): bool {
        return $this->getStripeDecimalPlaces(
            $currency
        ) === 0;
    }

    public function isFreeAmount(
        string|int $amount,
        Currency $currency
    ): bool {
        return $this->toStripeAmount(
            $amount,
            $currency
        ) === 0;
    }

    public function preparePriceAmount(
        string|int $amount,
        Currency $currency
    ): array {
        return [
            'currency' => $this->getStripeCurrencyCode(
                $currency
            ),

            'unit_amount' => $this->toStripeAmount(
                $amount,
                $currency
            ),
        ];
    }

    private function validateCurrency(
        Currency $currency
    ): void {
        if (!$currency->is_active) {
            throw new InvalidArgumentException(
                'Currency is inactive.'
            );
        }

        if (!$currency->billing_enabled) {
            throw new InvalidArgumentException(
                'Currency is not enabled for billing.'
            );
        }

        if (!$currency->stripe_supported) {
            throw new InvalidArgumentException(
                'Currency is not enabled for Stripe.'
            );
        }

        if (!preg_match(
            '/^[A-Z]{3}$/',
            strtoupper($currency->iso_code)
        )) {
            throw new InvalidArgumentException(
                'Invalid currency code.'
            );
        }
    }

    private function normaliseAmount(
        string|int $amount
    ): string {
        $amount = trim((string) $amount);

        if (!preg_match(
            '/^\d{1,12}(?:\.\d{1,4})?$/',
            $amount
        )) {
            throw new InvalidArgumentException(
                'Invalid subscription amount.'
            );
        }

        $parts = explode('.', $amount, 2);

        $whole = ltrim($parts[0], '0');

        if ($whole === '') {
            $whole = '0';
        }

        $fraction = str_pad(
            $parts[1] ?? '',
            4,
            '0'
        );

        return $whole . '.' . $fraction;
    }
}
