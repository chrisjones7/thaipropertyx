<?php

namespace App\Services\Reso;

use Flat3\Lodata\Drivers\EloquentEntitySet;
use Flat3\Lodata\EntityType;
use Flat3\Lodata\Property;
use Illuminate\Database\Eloquent\Builder;

class MemberEntitySet extends EloquentEntitySet
{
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
     * Restrict member access to active agents
     * belonging to the authenticated agency.
     */
    public function getBuilder(): Builder
    {
        $builder = parent::getBuilder();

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
}