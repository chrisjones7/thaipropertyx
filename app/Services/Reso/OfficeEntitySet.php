<?php

namespace App\Services\Reso;

use Flat3\Lodata\Drivers\EloquentEntitySet;
use Flat3\Lodata\EntityType;
use Flat3\Lodata\Property;
use Illuminate\Database\Eloquent\Builder;

class OfficeEntitySet extends EloquentEntitySet
{
    protected array $fieldMappings = [
        // Office identification.
        'OfficeKey' => 'id',
        'OfficeName' => 'name',

        // Office contact information.
        'OfficeEmail' => 'email',
        'OfficePhone' => 'phone',
        'OfficeURL' => 'website',

        // Office address.
        'OfficeAddress1' => 'address_line_1',
        'OfficeAddress2' => 'address_line_2',
        'OfficeCity' => 'district',
        'OfficeStateOrProvince' => 'province',
        'OfficePostalCode' => 'postcode',
        'OfficeCountry' => 'country',

        // Modification timestamp.
        'ModificationTimestamp' => 'updated_at',
    ];

    public function __construct(
        string $model,
        ?EntityType $entityType = null
    ) {
        parent::__construct($model, $entityType);
    }

    public function getPropertySourceName(Property $property): string
    {
        return $this->fieldMappings[$property->getName()]
            ?? parent::getPropertySourceName($property);
    }

    /**
     * Restrict office access to the authenticated agency.
     */
    public function getBuilder(): Builder
    {
        $builder = parent::getBuilder();

        $agency = request()->attributes->get('tpx_agency');

        if (!$agency) {
            return $builder->whereRaw('1 = 0');
        }

        return $builder
            ->where('agencies.id', $agency->id)
            ->where('agencies.status', 'active');
    }
}