<?php

namespace App\Services\Saas;

use App\Models\SaasSetting;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use RuntimeException;

class SaasSettingsService
{
    public function get(
        string $key,
        mixed $default = null
    ): mixed {
        $setting = SaasSetting::query()
            ->active()
            ->withKey($key)
            ->first();

        if ($setting === null) {
            return $default;
        }

        return $setting->effectiveValue();
    }

    public function has(string $key): bool
    {
        return SaasSetting::query()
            ->active()
            ->withKey($key)
            ->exists();
    }

    public function getBoolean(
        string $key,
        bool $default = false
    ): bool {
        $value = $this->get($key, $default);

        if (!is_bool($value)) {
            throw new RuntimeException(
                "SaaS setting [{$key}] must be a boolean."
            );
        }

        return $value;
    }

    public function getInteger(
        string $key,
        int $default = 0
    ): int {
        $value = $this->get($key, $default);

        if (!is_int($value)) {
            throw new RuntimeException(
                "SaaS setting [{$key}] must be an integer."
            );
        }

        return $value;
    }

    public function getDecimal(
        string $key,
        string $default = '0'
    ): string {
        $value = $this->get($key, $default);

        if (
            (!is_string($value) && !is_int($value))
            || !preg_match(
                '/^-?\d+(?:\.\d+)?$/D',
                (string) $value
            )
        ) {
            throw new RuntimeException(
                "SaaS setting [{$key}] must be a decimal."
            );
        }

        return (string) $value;
    }

    public function getString(
        string $key,
        string $default = ''
    ): string {
        $value = $this->get($key, $default);

        if (!is_string($value)) {
            throw new RuntimeException(
                "SaaS setting [{$key}] must be a string."
            );
        }

        return $value;
    }

    public function getArray(
        string $key,
        array $default = []
    ): array {
        $value = $this->get($key, $default);

        if (!is_array($value)) {
            throw new RuntimeException(
                "SaaS setting [{$key}] must be an array."
            );
        }

        return $value;
    }

    public function getGroup(string $group): Collection
    {
        return SaasSetting::query()
            ->active()
            ->inGroup($group)
            ->ordered()
            ->get()
            ->mapWithKeys(
                fn (SaasSetting $setting) => [
                    $setting->setting_key =>
                        $setting->effectiveValue(),
                ]
            );
    }

    public function getAll(): Collection
    {
        return SaasSetting::query()
            ->active()
            ->ordered()
            ->get()
            ->mapWithKeys(
                fn (SaasSetting $setting) => [
                    $setting->setting_key =>
                        $setting->effectiveValue(),
                ]
            );
    }

    public function getDefinitions(
        ?string $group = null
    ): Collection {
        $query = SaasSetting::query()->ordered();

        if ($group !== null) {
            $query->inGroup($group);
        }

        return $query->get();
    }

    public function isSelfServiceEnabled(): bool
    {
        return $this->getBoolean(
            'registration.self_service_enabled',
            false
        );
    }

    public function isStripeEnabled(): bool
    {
        return $this->getBoolean(
            'billing.stripe_enabled',
            false
        );
    }

    public function isManualBillingEnabled(): bool
    {
        return $this->getBoolean(
            'billing.manual_enabled',
            true
        );
    }

    public function getPriceRoundingMode(): string
    {
        $mode = $this->getString(
            'pricing.rounding_mode',
            'nearest'
        );

        if (!in_array(
            $mode,
            ['none', 'up', 'down', 'nearest'],
            true
        )) {
            throw new InvalidArgumentException(
                'Invalid subscription price rounding mode.'
            );
        }

        return $mode;
    }
}
