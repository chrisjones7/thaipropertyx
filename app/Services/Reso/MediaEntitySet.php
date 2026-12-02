<?php

namespace App\Services\Reso;

use Flat3\Lodata\Drivers\EloquentEntitySet;
use Flat3\Lodata\EntityType;
use Flat3\Lodata\Property;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;

class MediaEntitySet extends EloquentEntitySet
{
    use RejectUnsupportedSearch;
    use RespectsClientPagination;

    protected array $fieldMappings = [
        'MediaKey' => 'id',
        'ResourceRecordKey' => 'property_id',
        'ResourceName' => 'reso_resource_name',
        'MediaCategory' => 'reso_media_category',
        'MediaURL' => 'url',
        'Order' => 'sort_order',
        'PreferredPhotoYN' => 'is_primary',
        'ShortDescription' => 'title',
        'LongDescription' => 'alt_text',
        'ImageWidth' => 'width',
        'ImageHeight' => 'height',
        'TPXThumbnailURL' => 'thumbnail_url',
        'TPXMediaType' => 'media_type',
        'TPXMimeType' => 'mime_type',
        'TPXFileSize' => 'file_size',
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
            ->selectRaw("'Property' AS reso_resource_name")
            ->selectRaw("
                CASE LOWER(TRIM(media_type))
                    WHEN 'image' THEN 'Photo'
                    ELSE NULL
                END AS reso_media_category
            ")
            ->where('property_media.media_type', 'image')
            ->whereNotNull('property_media.url')
            ->where('property_media.url', '<>', '');

        if (!$agency) {
            return $projection->whereRaw('1 = 0');
        }

        $projection->whereExists(function ($query) use ($agency) {
            $query
                ->selectRaw('1')
                ->from('properties')
                ->whereColumn(
                    'properties.id',
                    'property_media.property_id'
                )
                ->where('properties.agency_id', $agency->id)
                ->whereIn('properties.status', [
    'active',
    'paused',
    'sold',
    'rented',
    'withdrawn',
    'expired',
]);
        });

        return $projection;
    }

    public function getBuilder(): Builder
    {
        return parent::getBuilder()->fromSub(
            $this->authorisedProjection(),
            'property_media'
        );
    }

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

    /**
     * Preserve the authorised projection for navigation counts.
     * Do not apply pagination or ordering to the total count.
     */
    public function count(): int
    {
        if (!$this->navigationSource) {
            return parent::count();
        }

        $sourceEntity = $this->navigationSource->getParent();
        $relationship = $sourceEntity->getEntitySet()
            ->getPropertySourceName($this->navigationSource->getProperty());

        $builder = $sourceEntity->getSource()->$relationship();
        $builder->getQuery()->fromSub(
            $this->authorisedProjection(),
            'property_media'
        );

        $where = $this->generateWhere();

        if ($where->hasStatement()) {
            $builder->whereRaw($where->getStatement(), $where->getParameters());
        }

        return $builder->count();
    }
}
