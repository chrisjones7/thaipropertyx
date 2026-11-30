<?php

namespace App\Services\Reso;

use Flat3\Lodata\Drivers\EloquentEntitySet;
use Flat3\Lodata\EntityType;
use Flat3\Lodata\Property;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

class MediaEntitySet extends EloquentEntitySet
{
    protected array $fieldMappings = [
        // Media identification.
        'MediaKey' => 'id',
        'ResourceRecordKey' => 'property_id',
        'ResourceName' => 'reso_resource_name',

        // Media classification and URL.
        'MediaCategory' => 'reso_media_category',
        'MediaURL' => 'url',

        // Display order and preferred photograph.
        'Order' => 'sort_order',
        'PreferredPhotoYN' => 'is_primary',

        // Media descriptions.
        'ShortDescription' => 'title',
        'LongDescription' => 'alt_text',

        // Image dimensions.
        'ImageWidth' => 'width',
        'ImageHeight' => 'height',

        // TPX media extensions.
        'TPXThumbnailURL' => 'thumbnail_url',
        'TPXMediaType' => 'media_type',
        'TPXMimeType' => 'mime_type',
        'TPXFileSize' => 'file_size',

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
     * Build the authorised RESO media projection.
     */
    protected function authorisedProjection(): Builder
    {
        $agency = request()->attributes->get('tpx_agency');

        $projection = $this->getModel()
            ->newQuery()
            ->select('property_media.*')

            // Associated RESO resource.
            ->selectRaw("
                'Property' AS reso_resource_name
            ")

            // RESO media classification.
            ->selectRaw("
                CASE LOWER(TRIM(media_type))
                    WHEN 'image' THEN 'Photo'
                    ELSE NULL
                END AS reso_media_category
            ")

            // Expose property photographs only.
            ->where('property_media.media_type', 'image')

            // Exclude media without a URL.
            ->whereNotNull('property_media.url')
            ->where('property_media.url', '<>', '');

        // Deny access without an authorised agency.
        if (!$agency) {
            return $projection->whereRaw('1 = 0');
        }

        // Restrict media to authorised active properties.
        $projection->whereExists(function ($query) use ($agency) {
            $query
                ->selectRaw('1')
                ->from('properties')
                ->whereColumn(
                    'properties.id',
                    'property_media.property_id'
                )
                ->where('properties.agency_id', $agency->id)
                ->where('properties.status', 'active');
        });

        return $projection;
    }

    /**
     * Build direct Media resource queries.
     */
    public function getBuilder(): Builder
    {
        return parent::getBuilder()->fromSub(
            $this->authorisedProjection(),
            'property_media'
        );
    }

    /**
     * Apply the authorised projection to relationship
     * queries without duplicating direct query bindings.
     */
    protected function configureBuilder($builder)
    {
        if ($builder instanceof Relation) {
            $builder->getQuery()->fromSub(
                $this->authorisedProjection(),
                'property_media'
            );
        }

        parent::configureBuilder($builder);
    }
}