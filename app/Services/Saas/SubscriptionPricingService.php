<?php

namespace App\Services\Saas;

use App\Models\Currency;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPrice;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class SubscriptionPricingService
{
    public function __construct(
        private readonly SaasSettingsService $settings
    ) {
    }

    public function availableCurrencies(): Collection
    {
        return Currency::query()
            ->billingEnabled()
            ->ordered()
            ->get();
    }

    public function availablePlans(): Collection
    {
        return SubscriptionPlan::query()
            ->publiclyAvailable()
            ->ordered()
            ->get();
    }

    public function availablePrices(
        SubscriptionPlan $plan,
        ?string $currencyCode = null
    ): Collection {
        $query = SubscriptionPlanPrice::query()
            ->publiclyAvailable()
            ->where('subscription_plan_id', $plan->id)
            ->with(['currency', 'plan']);

        if ($currencyCode !== null) {
            $currencyCode = strtoupper(trim($currencyCode));

            $query->whereHas(
                'currency',
                function ($query) use ($currencyCode) {
                    $query->where('iso_code', $currencyCode);
                }
            );
        }

        return $query
            ->orderBy('currency_id')
            ->orderBy('billing_interval')
            ->get();
    }

    public function findPublicPrice(
        SubscriptionPlan $plan,
        string $currencyCode,
        string $billingInterval
    ): ?SubscriptionPlanPrice {
        $this->validateBillingInterval($billingInterval);

        $currencyCode = strtoupper(trim($currencyCode));

        return SubscriptionPlanPrice::query()
            ->publiclyAvailable()
            ->where('subscription_plan_id', $plan->id)
            ->where('billing_interval', $billingInterval)
            ->whereHas(
                'currency',
                function ($query) use ($currencyCode) {
                    $query->where('iso_code', $currencyCode);
                }
            )
            ->with(['currency', 'plan'])
            ->soleOrNull();
    }

    public function normaliseAmount(string $amount): string
    {
        $amount = trim($amount);

        if (!preg_match(
            '/^\d{1,12}(?:\.\d{1,4})?$/D',
            $amount
        )) {
            throw new InvalidArgumentException(
                'Invalid subscription price.'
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

    public function roundAmount(
        string $amount,
        ?string $mode = null
    ): string {
        $amount = $this->normaliseAmount($amount);

        $mode ??= $this->settings->getPriceRoundingMode();

        if (!in_array(
            $mode,
            ['none', 'up', 'down', 'nearest'],
            true
        )) {
            throw new InvalidArgumentException(
                'Invalid price rounding mode.'
            );
        }

        if ($mode === 'none') {
            return $amount;
        }

        [$whole, $fraction] = explode('.', $amount, 2);

        $increment = match ($mode) {
            'up' => $fraction !== '0000',
            'down' => false,
            'nearest' => (int) $fraction >= 5000,
        };

        if ($increment) {
            $whole = (string) ((int) $whole + 1);
        }

        return $this->normaliseAmount($whole);
    }

    public function validateCurrencyAmount(
        string $amount,
        Currency $currency
    ): string {
        $amount = $this->normaliseAmount($amount);

        $decimalPlaces = $currency->decimal_places;

        if ($decimalPlaces < 0 || $decimalPlaces > 4) {
            throw new InvalidArgumentException(
                'Unsupported currency precision.'
            );
        }

        [, $fraction] = explode('.', $amount, 2);

        $excessPrecision = substr(
            $fraction,
            $decimalPlaces
        );

        if (trim($excessPrecision, '0') !== '') {
            throw new InvalidArgumentException(
                "Invalid decimal precision for "
                . $currency->iso_code
                . '.'
            );
        }

        return $amount;
    }

    public function prepareAmount(
        string $amount,
        Currency $currency,
        ?string $roundingMode = null
    ): string {
        if (
            !$currency->is_active
            || !$currency->billing_enabled
        ) {
            throw new InvalidArgumentException(
                'This currency is not enabled for billing.'
            );
        }

        $amount = $this->roundAmount(
            $amount,
            $roundingMode
        );

        return $this->validateCurrencyAmount(
            $amount,
            $currency
        );
    }

    public function formatAmount(
        string $amount,
        Currency $currency,
        bool $hideTrailingDecimals = true
    ): string {
        $amount = $this->validateCurrencyAmount(
            $amount,
            $currency
        );

        [$whole, $fraction] = explode('.', $amount, 2);

        $whole = preg_replace(
            '/\B(?=(\d{3})+(?!\d))/',
            ',',
            $whole
        );

        $fraction = substr(
            $fraction,
            0,
            $currency->decimal_places
        );

        if ($hideTrailingDecimals) {
            $fraction = rtrim($fraction, '0');
        }

        $formatted = $whole;

        if ($fraction !== '') {
            $formatted .= '.' . $fraction;
        }

        return $currency->iso_code . ' ' . $formatted;
    }

    public function isFree(
        SubscriptionPlanPrice $price
    ): bool {
        return $this->normaliseAmount(
            (string) $price->amount
        ) === '0.0000';
    }

    public function validateBillingInterval(
        string $interval
    ): void {
        if (!in_array(
            $interval,
            ['monthly', 'annual'],
            true
        )) {
            throw new InvalidArgumentException(
                'Invalid subscription billing interval.'
            );
        }
    }
}
