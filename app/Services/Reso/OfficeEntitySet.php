<?php

namespace App\Services\Reso;

use Flat3\Lodata\Drivers\EloquentEntitySet;
use Flat3\Lodata\EntityType;
use Flat3\Lodata\Property;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

class OfficeEntitySet extends EloquentEntitySet
{
    use RejectUnsupportedSearch;
    use RespectsClientPagination;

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
     * Apply agency authorization to an office query.
     */
    protected function applyAgencyScope(Builder $builder): Builder
    {
        $agency = request()->attributes->get('tpx_agency');

        if (!$agency) {
            return $builder->whereRaw('1 = 0');
        }

        return $builder
            ->where('agencies.id', $agency->id)
            ->where('agencies.status', 'active');
    }

    /**
     * Restrict direct office resource access.
     */
    public function getBuilder(): Builder
    {
        return $this->applyAgencyScope(
            parent::getBuilder()
        );
    }

    /**
     * Apply the same authorization restrictions
     * to relationship navigation and expansion.
     */
    protected function configureBuilder($builder)
    {
        if ($builder instanceof Relation) {
            $this->applyAgencyScope(
                $builder->getQuery()
            );
        }

        parent::configureBuilder($builder);
    }
}