<?php

namespace App\Services\Reso;

use Flat3\Lodata\Drivers\EloquentEntitySet;
use Flat3\Lodata\EntityType;
use Flat3\Lodata\Property;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

class MemberEntitySet extends EloquentEntitySet
{
    use RejectUnsupportedSearch;
    use RespectsClientPagination;

    protected array $fieldMappings = [
        // Member identification.
        'MemberKey' => 'id',
        'OfficeKey' => 'agency_id',
        'MemberFullName' => 'name',

        // Member contact information.
        'MemberEmail' => 'email',
        'MemberDirectPhone' => 'phone',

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
     * Apply agency authorization to a member query.
     */
    protected function applyAgencyScope(Builder $builder): Builder
    {
        $agency = request()->attributes->get('tpx_agency');

        // Deny access without an authorised agency.
        if (!$agency) {
            return $builder->whereRaw('1 = 0');
        }

        return $builder
            ->where('users.agency_id', $agency->id)
            ->where('users.status', 'active')
            ->where('users.role', 'agent');
    }

    /**
     * Restrict direct member resource access.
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