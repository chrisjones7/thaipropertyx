<?php

namespace App\Services\Saas;

use App\Models\Agency;
use App\Models\AgencyMarketPreference;
use App\Models\Country;
use App\Models\CountryRegion;
use App\Models\CountryLocality;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AgencyMarketPreferenceService
{
    public function __construct(
        private readonly SubscriptionEventService $events
    ) {
    }

    public function availableCountries(): Collection
    {
        return Country::query()
            ->marketEnabled()
            ->ordered()
            ->get();
    }

    public function availableRegions(
        int $countryId,
        ?int $parentId = null
    ): Collection {
        $query = CountryRegion::query()
            ->marketEnabled()
            ->where('country_id', $countryId);

        if ($parentId !== null) {
            $query->where('parent_id', $parentId);
        }

        return $query->ordered()->get();
    }

    public function availableLocalities(
        int $countryId,
        ?int $regionId = null,
        ?string $search = null,
        int $limit = 100
    ): Collection {
        $query = CountryLocality::query()
            ->marketEnabled()
            ->where('country_id', $countryId);

        if ($regionId !== null) {
            $query->where(
                'country_region_id',
                $regionId
            );
        }

        if ($search !== null && trim($search) !== '') {
            $search = trim($search);

            $query->where(function ($query) use ($search) {
                $query
                    ->where('name', 'like', '%' . $search . '%')
                    ->orWhere(
                        'local_name',
                        'like',
                        '%' . $search . '%'
                    );
            });
        }

        return $query
            ->ordered()
            ->limit(max(1, min($limit, 500)))
            ->get();
    }

    public function getPreferences(
        Agency $agency
    ): Collection {
        return $agency->marketPreferences()
            ->active()
            ->with([
                'country',
                'region',
                'locality.country',
                'locality.region',
            ])
            ->orderBy('id')
            ->get();
    }

    public function hasPreferences(
        Agency $agency
    ): bool {
        return $agency->marketPreferences()
            ->active()
            ->exists();
    }

    public function hasWorldwideAccess(
        Agency $agency
    ): bool {
        $preferences = $this->getPreferences($agency);

        // Preserve existing agency discovery behaviour.
        if ($preferences->isEmpty()) {
            return true;
        }

        return $preferences->contains(
            fn (AgencyMarketPreference $preference) =>
                $preference->isWorldwide()
        );
    }

    public function replacePreferences(
        Agency $agency,
        array $selections,
        User $user
    ): Collection {
        return DB::transaction(function () use (
            $agency,
            $selections,
            $user
        ) {
            $agency = Agency::query()
                ->lockForUpdate()
                ->findOrFail($agency->id);

            $user = User::query()->findOrFail($user->id);

            $this->authorise($agency, $user);

            $normalised = [];

            foreach ($selections as $selection) {
                if (!is_array($selection)) {
                    throw new InvalidArgumentException(
                        'Invalid market selection.'
                    );
                }

                $attributes = $this->normaliseSelection(
                    $selection
                );

                $normalised[
                    $attributes['selection_key']
                ] = $attributes;
            }

            if ($normalised === []) {
                throw new InvalidArgumentException(
                    'Select at least one market or Worldwide.'
                );
            }

            if (
                isset($normalised['worldwide'])
                && count($normalised) > 1
            ) {
                throw new InvalidArgumentException(
                    'Worldwide cannot be combined '
                    . 'with individual market selections.'
                );
            }

            $previous = $this->getPreferences($agency)
                ->pluck('selection_key')
                ->all();

            $agency->marketPreferences()
                ->where('is_active', true)
                ->whereNotIn(
                    'selection_key',
                    array_keys($normalised)
                )
                ->update([
                    'is_active' => false,
                    'updated_by' => $user->id,
                    'updated_at' => now(),
                ]);

            foreach ($normalised as $attributes) {
                $preference = $agency->marketPreferences()
                    ->firstOrNew([
                        'selection_key' =>
                            $attributes['selection_key'],
                    ]);

                $preference->fill($attributes);

                $preference->is_active = true;
                $preference->updated_by = $user->id;

                if (!$preference->exists) {
                    $preference->created_by = $user->id;
                }

                $preference->save();
            }

            $current = $this->getPreferences($agency);

            $this->events->record(
                eventType: 'market_preferences_updated',
                eventCategory: 'market',
                source: $user->isPlatformAdmin()
                    ? 'admin'
                    : 'self_service',
                agency: $agency,
                user: $user,
                description: 'Agency market preferences updated.',
                previousValues: [
                    'selections' => $previous,
                ],
                newValues: [
                    'selections' => $current
                        ->pluck('selection_key')
                        ->all(),
                ]
            );

            return $current;
        });
    }

    public function selectWorldwide(
        Agency $agency,
        User $user
    ): Collection {
        return $this->replacePreferences(
            $agency,
            [
                ['scope' => 'worldwide'],
            ],
            $user
        );
    }

    public function getSummary(
        Agency $agency
    ): array {
        $preferences = $this->getPreferences($agency);

        return [
            'agency_id' => $agency->id,

            'configured' => $preferences->isNotEmpty(),

            'worldwide' => $preferences->isEmpty()
                || $preferences->contains(
                    fn (AgencyMarketPreference $preference) =>
                        $preference->isWorldwide()
                ),

            'countries' => $preferences
                ->filter(
                    fn (AgencyMarketPreference $preference) =>
                        $preference->isCountry()
                )
                ->count(),

            'regions' => $preferences
                ->filter(
                    fn (AgencyMarketPreference $preference) =>
                        $preference->isRegion()
                )
                ->count(),

            'localities' => $preferences
                ->filter(
                    fn (AgencyMarketPreference $preference) =>
                        $preference->isLocality()
                )
                ->count(),

            'selections' => $preferences
                ->map(
                    fn (AgencyMarketPreference $preference) => [
                        'scope' => $preference->scope,
                        'selection_key' =>
                            $preference->selection_key,
                        'country_id' =>
                            $preference->country_id,
                        'region_id' =>
                            $preference->country_region_id,
                        'locality_id' =>
                            $preference->country_locality_id,
                        'name' => $preference->displayName(),
                    ]
                )
                ->values()
                ->all(),
        ];
    }

    private function normaliseSelection(
        array $selection
    ): array {
        $scope = $selection['scope'] ?? null;

        return match ($scope) {
            'worldwide' => [
                'scope' => 'worldwide',
                'country_id' => null,
                'country_region_id' => null,
                'country_locality_id' => null,
                'selection_key' => 'worldwide',
            ],

            'country' => $this->normaliseCountry(
                $this->requireId($selection, 'country_id')
            ),

            'region' => $this->normaliseRegion(
                $this->requireId(
                    $selection,
                    'country_region_id'
                )
            ),

            'locality' => $this->normaliseLocality(
                $this->requireId(
                    $selection,
                    'country_locality_id'
                )
            ),

            default => throw new InvalidArgumentException(
                'Invalid geographical selection scope.'
            ),
        };
    }

    private function normaliseCountry(
        int $countryId
    ): array {
        $country = Country::query()
            ->marketEnabled()
            ->findOrFail($countryId);

        return [
            'scope' => 'country',
            'country_id' => $country->id,
            'country_region_id' => null,
            'country_locality_id' => null,
            'selection_key' => 'country:' . $country->id,
        ];
    }

    private function normaliseRegion(
        int $regionId
    ): array {
        $region = CountryRegion::query()
            ->marketEnabled()
            ->findOrFail($regionId);

        $this->validateRegionHierarchy($region);

        return [
            'scope' => 'region',
            'country_id' => $region->country_id,
            'country_region_id' => $region->id,
            'country_locality_id' => null,
            'selection_key' => 'region:' . $region->id,
        ];
    }

    private function normaliseLocality(
        int $localityId
    ): array {
        $locality = CountryLocality::query()
            ->marketEnabled()
            ->with('region')
            ->findOrFail($localityId);

        if ($locality->region !== null) {
            if (
                (int) $locality->region->country_id
                !== (int) $locality->country_id
            ) {
                throw new InvalidArgumentException(
                    'Locality has an invalid country relationship.'
                );
            }

            $this->validateRegionHierarchy(
                $locality->region
            );
        }

        $this->validateLocalityHierarchy($locality);

        return [
            'scope' => 'locality',
            'country_id' => $locality->country_id,
            'country_region_id' =>
                $locality->country_region_id,
            'country_locality_id' => $locality->id,
            'selection_key' => 'locality:' . $locality->id,
        ];
    }

    private function validateRegionHierarchy(
        CountryRegion $region
    ): void {
        $countryId = (int) $region->country_id;
        $visited = [];

        $current = $region;

        while ($current !== null) {
            if (isset($visited[$current->id])) {
                throw new InvalidArgumentException(
                    'Circular geographical region hierarchy.'
                );
            }

            $visited[$current->id] = true;

            if (
                (int) $current->country_id !== $countryId
                || !$current->is_active
                || !$current->market_enabled
            ) {
                throw new InvalidArgumentException(
                    'Invalid or unavailable region hierarchy.'
                );
            }

            $current = $current->parent_id === null
                ? null
                : CountryRegion::query()
                    ->findOrFail($current->parent_id);
        }
    }

    private function validateLocalityHierarchy(
        CountryLocality $locality
    ): void {
        $countryId = (int) $locality->country_id;
        $visited = [];

        $current = $locality;

        while ($current !== null) {
            if (isset($visited[$current->id])) {
                throw new InvalidArgumentException(
                    'Circular geographical locality hierarchy.'
                );
            }

            $visited[$current->id] = true;

            if (
                (int) $current->country_id !== $countryId
                || !$current->is_active
                || !$current->market_enabled
            ) {
                throw new InvalidArgumentException(
                    'Invalid or unavailable locality hierarchy.'
                );
            }

            if ($current->country_region_id !== null) {
                $region = CountryRegion::query()
                    ->findOrFail($current->country_region_id);

                if ((int) $region->country_id !== $countryId) {
                    throw new InvalidArgumentException(
                        'Invalid locality region relationship.'
                    );
                }

                $this->validateRegionHierarchy($region);
            }

            $current = $current->parent_id === null
                ? null
                : CountryLocality::query()
                    ->findOrFail($current->parent_id);
        }
    }

    private function requireId(
        array $selection,
        string $field
    ): int {
        $value = $selection[$field] ?? null;

        $id = filter_var(
            $value,
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]]
        );

        if ($id === false) {
            throw new InvalidArgumentException(
                "Invalid geographical identifier [{$field}]."
            );
        }

        return $id;
    }

    private function authorise(
        Agency $agency,
        User $user
    ): void {
        if (!$user->isActive()) {
            throw new InvalidArgumentException(
                'An active user account is required.'
            );
        }

        if ($user->isPlatformAdmin()) {
            return;
        }

        if (
            !$user->isAgencyAdmin()
            || (int) $user->agency_id !== (int) $agency->id
            || $agency->status !== 'active'
        ) {
            throw new InvalidArgumentException(
                'You are not authorised to manage '
                . 'this agency market configuration.'
            );
        }
    }
}
