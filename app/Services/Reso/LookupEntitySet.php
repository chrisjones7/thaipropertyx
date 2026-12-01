<?php

namespace App\Services\Reso;

use Flat3\Lodata\Drivers\EnumerableEntitySet;
use Flat3\Lodata\EntityType;

class LookupEntitySet extends EnumerableEntitySet
{
    use RejectUnsupportedSearch;
    use RespectsClientPagination;

    public function __construct(
        string $identifier,
        ?EntityType $entityType = null
    ) {
        parent::__construct($identifier, $entityType);

        $lookups = [
            'StandardStatus' => [
                'Active',
                'Hold',
                'Closed',
                'Withdrawn',
                'Expired',
            ],

            'PropertyType' => [
                'Residential',
                'Residential Lease',
                'Commercial Sale',
                'Commercial Lease',
                'Land',
            ],

            'PropertySubType' => [
                'Single Family Residence',
                'Condominium',
                'Townhouse',
                'Apartment',
            ],

            'Furnished' => [
                'Furnished',
                'Partially',
                'Unfurnished',
            ],

            'LivingAreaUnits' => [
                'Square Meters',
            ],

            'LotSizeUnits' => [
                'Square Meters',
            ],

            'MediaCategory' => [
                'Photo',
            ],

            'TPXPropertyType' => [
                'villa',
                'house',
                'condo',
                'condominium',
                'townhouse',
                'apartment',
                'land',
                'commercial',
            ],

            'TPXRentalFrequency' => [
                'Daily',
                'Weekly',
                'Monthly',
                'Annually',
            ],
        ];

        $records = [];

        foreach ($lookups as $name => $values) {
            foreach ($values as $value) {
                $key = $name . ':' . $value;

                $records[$key] = [
                    'LookupKey' => $key,
                    'LookupName' => $name,
                    'LookupValue' => $value,
                ];
            }
        }

        $this->enumerable = collect($records);
    }
}