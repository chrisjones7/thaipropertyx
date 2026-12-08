<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ImportPropertyImage;

use App\Models\ApiClient;
use App\Models\Property;
use App\Models\PropertyFeature;
use App\Models\PropertyLabel;
use App\Models\PropertyMedia;
use App\Models\PropertySource;
use App\Models\TaxonomyMapping;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use App\Models\User;
use App\Notifications\PropertyUpdatedNotification;
use App\Notifications\PropertyWithdrawnNotification;
use Illuminate\Support\Facades\Log;

class PropertySyncController extends Controller
{
    /**
     * Create or update an OWNER property sent from a supported connector website.
     *
     * The authenticated API client determines the agency.
     * We NEVER accept agency_id from the remote website.
     */
    public function sync(Request $request): JsonResponse
    {
        $agency = $request->attributes->get('tpx_agency');
        $apiClient = $request->attributes->get('tpx_api_client');

        if (!$agency || !$apiClient) {
            return response()->json([
                'message' => 'Authenticated TPX agency could not be resolved.',
            ], 401);
        }

        $connectorType = $apiClient->connector_type ?? ApiClient::CONNECTOR_HOUZEZ;

        if (!in_array($connectorType, [
            ApiClient::CONNECTOR_HOUZEZ,
            ApiClient::CONNECTOR_REAL_ESTATE_7,
        ], true)) {
            abort(403, 'Unsupported TPX connector type.');
        }

        $validated = $request->validate([
            /*
             * WordPress source identity.
             */
            'external_id' => ['required', 'string', 'max:255'],
            'external_url' => ['nullable', 'url', 'max:2048'],

            /*
             * Core property details.
             */
            'reference' => ['nullable', 'string', 'max:255'],
            'title' => ['required', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'development' => ['nullable', 'string', 'max:255'],

            /*
             * Sale / rental status.
             */
            'for_sale' => ['required', 'boolean'],
            'for_rent' => ['required', 'boolean'],

            'sale_price' => ['nullable', 'numeric', 'min:0'],
            'rental_price' => ['nullable', 'numeric', 'min:0'],
            'rental_period' => ['nullable', 'string', 'max:50'],

            'currency' => ['nullable', 'string', 'size:3'],

            /*
             * Property classification.
             */
            'property_type' => ['required', 'string', 'max:100'],

            /*
             * Specifications.
             */
            'bedrooms' => ['nullable', 'integer', 'min:0'],
            'bathrooms' => ['nullable', 'integer', 'min:0'],

            'land_size' => ['nullable', 'numeric', 'min:0'],
            'building_size' => ['nullable', 'numeric', 'min:0'],
            'size_unit' => ['nullable', 'string', 'max:20'],

            'furnishing' => ['nullable', 'string', 'max:100'],
            'year_built' => ['nullable', 'integer', 'min:1800', 'max:2200'],
            'parking_spaces' => ['nullable', 'integer', 'min:0'],

            /*
             * Ownership / fees.
             */
            'tenure' => ['nullable', 'string', 'max:100'],
            'lease_term_years' => ['nullable', 'integer', 'min:0'],
            'foreign_quota' => ['nullable', 'boolean'],

            'common_fee' => ['nullable', 'numeric', 'min:0'],
            'common_fee_period' => ['nullable', 'string', 'max:50'],

            /*
             * Location.
             */
            'address' => ['nullable', 'string', 'max:500'],
            'subdistrict' => ['nullable', 'string', 'max:255'],
            'district' => ['nullable', 'string', 'max:255'],
            'province' => ['nullable', 'string', 'max:255'],
            'postcode' => ['nullable', 'string', 'max:20'],
            'country' => ['nullable', 'string', 'max:100'],

            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],

            /*
             * TPX publication state.
             */
            'status' => [
                'nullable',
                'in:draft,pending,active,sold,rented,withdrawn,expired',
            ],

            'featured' => ['nullable', 'boolean'],

            /*
             * Make available to TPX Network.
             */
            'exchange_available' => ['required', 'boolean'],

            /*
             * Property media supplied by the owner's website.
             *
             * When the images field is supplied, TPX treats it as the
             * authoritative gallery for this property.
             */
            'features' => ['sometimes', 'array', 'max:100'],
            'features.*' => ['required', 'string', 'max:150'],

            'labels' => ['sometimes', 'array', 'max:50'],
            'labels.*' => ['required', 'string', 'max:150'],

            'images' => ['sometimes', 'array', 'max:100'],
            'images.*.url' => ['required', 'url', 'max:2048'],
            'images.*.thumbnail_url' => ['nullable', 'url', 'max:2048'],
            'images.*.title' => ['nullable', 'string', 'max:255'],
            'images.*.alt_text' => ['nullable', 'string', 'max:255'],
            'images.*.sort_order' => ['nullable', 'integer', 'min:0'],
            'images.*.is_primary' => ['nullable', 'boolean'],
        ]);

        /*
         * Active listings must have at least one commercial listing type.
         *
         * Sold and rented properties remain in TPX as historical listings,
         * so they no longer need to be actively offered for sale or rent.
         */
        $propertyStatus = $validated['status'] ?? 'active';

        if (
            !$validated['for_sale'] &&
            !$validated['for_rent'] &&
            !in_array($propertyStatus, ['sold', 'rented'], true)
        ) {
            throw ValidationException::withMessages([
                'for_sale' => [
                    'The property must be for sale, for rent, or both unless it has been sold or rented.',
                ],
            ]);
        }

        /*
         * If it is for sale, require a sale price.
         */
        if (
            $validated['for_sale'] &&
            !array_key_exists('sale_price', $validated)
        ) {
            throw ValidationException::withMessages([
                'sale_price' => [
                    'A sale price is required when the property is for sale.',
                ],
            ]);
        }

        /*
         * If it is for rent, require a rental price.
         */
        if (
            $validated['for_rent'] &&
            !array_key_exists('rental_price', $validated)
        ) {
            throw ValidationException::withMessages([
                'rental_price' => [
                    'A rental price is required when the property is for rent.',
                ],
            ]);
        }

        // Preserve legacy Houzez IDs; namespace RE7 IDs by stable client record.
        $externalId = $validated['external_id'];
        if ($connectorType === ApiClient::CONNECTOR_REAL_ESTATE_7) {
            $externalId = $apiClient->id . ':' . hash('sha256', $externalId);
        }

        $result = DB::transaction(function () use (
            $validated,
            $agency,
            $propertyStatus,
            $connectorType,
            $externalId
        ) {
            /*
             * Find the existing TPX property through its connector source.
             */
            $source = PropertySource::query()
                ->where('agency_id', $agency->id)
                ->where('source_type', $connectorType)
                ->where('external_id', $externalId)
                ->first();

            $property = $source?->property;

            $isNewProperty = !$property;

            if (!$property) {
                $property = new Property();
                $property->agency_id = $agency->id;
                $property->slug = $this->makeUniqueSlug(
                    $validated['title']
                );
            }

            /*
             * Prevent one agency from overwriting another agency's property.
             */
            if (
                !$isNewProperty &&
                (int) $property->agency_id !== (int) $agency->id
            ) {
                abort(403, 'This API client does not own this property.');
            }

           $wasExchangeAvailable =
    (bool) ($property->exchange_available ?? false);

$isExchangeAvailable =
    (bool) $validated['exchange_available']
    && $propertyStatus === 'active';

/*
 * Normalize the source connector property type into the
 * canonical TPX property type.
 *
 * Agency-specific mappings take priority over global mappings.
 */
$sourcePropertyType = Str::slug(
    $validated['property_type']
);

$propertyTypeMapping = TaxonomyMapping::query()
    ->where('source_type', $connectorType)
    ->where('source_taxonomy', 'property_type')
    ->where('source_slug', $sourcePropertyType)
    ->where('target_taxonomy', 'property_type')
    ->where('active', true)
    ->where('agency_id', $agency->id)
    ->first();

if (!$propertyTypeMapping) {
    $propertyTypeMapping = TaxonomyMapping::query()
        ->where('source_type', $connectorType)
        ->where('source_taxonomy', 'property_type')
        ->where('source_slug', $sourcePropertyType)
        ->where('target_taxonomy', 'property_type')
        ->where('active', true)
        ->whereNull('agency_id')
        ->first();
}

$canonicalPropertyType =
    $propertyTypeMapping?->target_value
    ?: $sourcePropertyType;

            /*
             * Keep legacy listing_type / price populated.
             *
             * For completed listings, preserve the original commercial
             * type and price. New sold/rented imports infer their original
             * type from the completed lifecycle state.
             */
            if ($validated['for_sale']) {
                $legacyListingType = 'sale';
                $legacyPrice = $validated['sale_price'] ?? 0;
            } elseif ($validated['for_rent']) {
                $legacyListingType = 'rent';
                $legacyPrice = $validated['rental_price'] ?? 0;
            } elseif (!$isNewProperty) {
                $legacyListingType = $property->listing_type;
                $legacyPrice = $property->price;
            } elseif ($propertyStatus === 'sold') {
                $legacyListingType = 'sale';
                $legacyPrice = $validated['sale_price'] ?? 0;
            } else {
                $legacyListingType = 'rent';
                $legacyPrice = $validated['rental_price'] ?? 0;
            }

            /*
             * Exchange timestamps.
             */
            $exchangeAvailableAt =
                $property->exchange_available_at;

            $exchangeWithdrawnAt =
                $property->exchange_withdrawn_at;

            if (
                $isExchangeAvailable &&
                !$wasExchangeAvailable
            ) {
                $exchangeAvailableAt = now();
                $exchangeWithdrawnAt = null;
            } elseif (
                !$isExchangeAvailable &&
                $wasExchangeAvailable
            ) {
                $exchangeWithdrawnAt = now();
            } elseif ($isExchangeAvailable) {
                $exchangeWithdrawnAt = null;
            }

            $property->fill([
                'reference' =>
                    $validated['reference'] ?? null,

                'title' =>
                    html_entity_decode($validated['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),

                'description' =>
                    $validated['description'] ?? null,

                'development' =>
                    $validated['development'] ?? null,

                /*
                 * Legacy compatibility.
                 */
                'listing_type' =>
                    $legacyListingType,

                'price' =>
                    $legacyPrice,

                /*
                 * Current TPX listing model.
                 */
                'for_sale' =>
                    $validated['for_sale'],

                'for_rent' =>
                    $validated['for_rent'],

                'sale_price' =>
                    $validated['for_sale'] || $propertyStatus === 'sold'
                        ? ($validated['sale_price'] ?? $property->sale_price)
                        : null,

                'rental_price' =>
                    $validated['for_rent'] || $propertyStatus === 'rented'
                        ? ($validated['rental_price'] ?? $property->rental_price)
                        : null,

                'rental_period' =>
                    $validated['rental_period'] ?? null,

                'currency' =>
                    strtoupper(
                        $validated['currency'] ?? 'THB'
                    ),

'property_type' =>
    $canonicalPropertyType,

                'bedrooms' =>
                    $validated['bedrooms'] ?? null,

                'bathrooms' =>
                    $validated['bathrooms'] ?? null,

                'land_size' =>
                    $validated['land_size'] ?? null,

                'building_size' =>
                    $validated['building_size'] ?? null,
                'size_unit' =>
                    match (preg_replace('/[^a-z0-9]/', '', strtolower(trim($validated['size_unit'] ?? 'sqm')))) {
                        'sqft', 'ft2' => 'sqft',
                        'sqm', 'sqm2', 'm2' => 'sqm',
                        default => 'sqm',
                    },

                'furnishing' =>
                    $validated['furnishing'] ?? null,

                'year_built' =>
                    $validated['year_built'] ?? null,

                'parking_spaces' =>
                    $validated['parking_spaces'] ?? null,

                'tenure' =>
                    $validated['tenure'] ?? null,

                'lease_term_years' =>
                    $validated['lease_term_years'] ?? null,

                'foreign_quota' =>
                    $validated['foreign_quota'] ?? null,

                'common_fee' =>
                    $validated['common_fee'] ?? null,

                'common_fee_period' =>
                    $validated['common_fee_period'] ?? null,

                'address' =>
                    $validated['address'] ?? null,

                'subdistrict' =>
                    $validated['subdistrict'] ?? null,

                'district' =>
                    $validated['district'] ?? null,

                'province' =>
                    $validated['province'] ?? null,

                'postcode' =>
                    $validated['postcode'] ?? null,

                'country' =>
                    $validated['country'] ?? 'Thailand',

                'latitude' =>
                    $validated['latitude'] ?? null,

                'longitude' =>
                    $validated['longitude'] ?? null,

                'status' =>
                    $validated['status'] ?? 'active',

                'featured' =>
                    $validated['featured'] ?? false,

                'exchange_available' =>
                    $isExchangeAvailable,

                'exchange_available_at' =>
                    $exchangeAvailableAt,

                'exchange_withdrawn_at' =>
                    $exchangeWithdrawnAt,
            ]);

            /*
             * Preserve/set publication time for active properties.
             */
            if (
                $property->status === 'active' &&
                !$property->published_at
            ) {
                $property->published_at = now();
            }
// Detect genuine changes to an existing property's core details.
$changedFields = [];

if (! $isNewProperty) {
    $changedFields = array_keys(
        $property->getDirty()
    );

    // Ignore internal timestamps and publication metadata.
    $changedFields = array_values(array_diff(
        $changedFields,
        [
    'updated_at',
    'published_at',
    'exchange_available_at',
    'exchange_withdrawn_at',
    'exchange_available',
    'featured',
    'listing_type',
    'price',
]
    ));
}
            $property->save();

            /*
             * Create/update the permanent connector -> TPX source relationship.
             */
            PropertySource::updateOrCreate(
                [
                    'agency_id' => $agency->id,
                    'source_type' => $connectorType,
                    'external_id' => $externalId,
                ],
                [
                    'property_id' => $property->id,
                    'external_url' =>
                        $validated['external_url'] ?? null,
                    'feed_name' => $connectorType === ApiClient::CONNECTOR_REAL_ESTATE_7
                        ? 'TPX Real Estate 7 Connector'
                        : 'TPX Houzez Connector',
                    'last_synced_at' => now(),
                ]
            );

            /*
             * Synchronize TPX property features and labels.
             */
            if (array_key_exists('features', $validated)) {

                $sourceFeatureSlugs = collect($validated['features'])
                    ->map(fn ($slug) => Str::slug($slug))
                    ->filter()
                    ->unique()
                    ->values();

                /*
                 * Explicit agency-specific connector -> TPX mappings take
                 * priority over global mappings. If no explicit mapping
                 * exists, an exact active canonical TPX feature slug is
                 * accepted automatically.
                 */
                $agencyFeatureMappings = TaxonomyMapping::query()
                    ->where('source_type', $connectorType)
                    ->where('source_taxonomy', 'property_feature')
                    ->where('target_taxonomy', 'property_feature')
                    ->where('active', true)
                    ->where('agency_id', $agency->id)
                    ->whereIn('source_slug', $sourceFeatureSlugs)
                    ->get()
                    ->keyBy('source_slug');

                $globalFeatureMappings = TaxonomyMapping::query()
                    ->where('source_type', $connectorType)
                    ->where('source_taxonomy', 'property_feature')
                    ->where('target_taxonomy', 'property_feature')
                    ->where('active', true)
                    ->whereNull('agency_id')
                    ->whereIn('source_slug', $sourceFeatureSlugs)
                    ->get()
                    ->keyBy('source_slug');

                $canonicalFeatures = PropertyFeature::query()
                    ->where('active', true)
                    ->whereIn('slug', $sourceFeatureSlugs)
                    ->get()
                    ->keyBy('slug');

                $featureIds = $sourceFeatureSlugs
                    ->map(function ($sourceSlug) use (
                        $agencyFeatureMappings,
                        $globalFeatureMappings,
                        $canonicalFeatures
                    ) {
                        $mapping = $agencyFeatureMappings->get($sourceSlug)
                            ?: $globalFeatureMappings->get($sourceSlug);

                        if ($mapping?->target_id) {
                            return (int) $mapping->target_id;
                        }

                        return $canonicalFeatures->get($sourceSlug)?->id;
                    })
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();

                $property->features()->sync($featureIds);
            }

            if (array_key_exists('labels', $validated)) {
                $labelIds = TaxonomyMapping::query()
                    ->where('source_type', $connectorType)
                    ->where('source_taxonomy', 'property_label')
                    ->where('active', true)
                    ->whereIn('source_slug', array_unique($validated['labels']))
                    ->pluck('target_id')
                    ->unique()
                    ->values()
                    ->all();

                $property->labels()->sync($labelIds);
            }

            /*
             * Synchronize the owner's image gallery.
             *
             * Important:
             * If "images" is omitted completely, the existing TPX gallery
             * is left unchanged.
             *
             * If "images" is supplied as an empty array, the existing
             * image gallery is removed.
             */
            if (array_key_exists('images', $validated)) {
                // Preserve imported TPX files by matching their original source URLs.
                $existingImages = $property->media()
                    ->where('media_type', 'image')
                    ->orderBy('id')
                    ->get();

                $matchedIds = [];
                $primaryAssigned = false;
                $firstImage = null;

                foreach ($validated['images'] as $index => $image) {
                    $sourceUrl = $image['url'];

                    $media = $existingImages->first(function ($existing) use (
                        $sourceUrl,
                        $matchedIds
                    ) {
                        if (in_array($existing->id, $matchedIds, true)) {
                            return false;
                        }

                        return ($existing->source_url ?: $existing->url) === $sourceUrl;
                    });

                    if (!$media) {
                        $media = new PropertyMedia([
                            'property_id' => $property->id,
                            'media_type' => 'image',
                            'url' => $sourceUrl,
                            'source_url' => $sourceUrl,
                            'thumbnail_url' => $image['thumbnail_url'] ?? null,
                        ]);
                    } else {
                        // Existing hosted URLs and storage metadata remain intact.
                        $media->source_url = $sourceUrl;
                    }

                    $requestedPrimary = (bool) ($image['is_primary'] ?? false);
                    $isPrimary = $requestedPrimary && !$primaryAssigned;

                    if ($isPrimary) {
                        $primaryAssigned = true;
                    }

                    $media->title = $image['title'] ?? null;
                    $media->alt_text = $image['alt_text'] ?? null;
                    $media->sort_order = $image['sort_order'] ?? $index;
                    $media->is_primary = $isPrimary;
                    $media->save();

                    $matchedIds[] = $media->id;

                    if ($firstImage === null) {
                        $firstImage = $media;
                    }

                    if (!$media->storage_disk || !$media->storage_path) {
                        ImportPropertyImage::dispatch(
                            (int) $media->id,
                            (int) $property->id,
                            $sourceUrl
                        )->afterCommit();
                    }
                }

                // Remove gallery records no longer present in the owner's feed.
                // Storage-file garbage collection will be implemented separately.
                foreach ($existingImages as $existingImage) {
                    if (!in_array($existingImage->id, $matchedIds, true)) {
                        $existingImage->delete();
                    }
                }

                if (!$primaryAssigned && $firstImage !== null) {
                    $firstImage->is_primary = true;
                    $firstImage->save();
                }
            }
            // Remember receiving agencies before their syndications are revoked.
$withdrawnTargetAgencyIds = [];

if ($wasExchangeAvailable && ! $isExchangeAvailable) {
    $withdrawnTargetAgencyIds = $property->syndications()
        ->where('status', 'active')
        ->pluck('target_agency_id')
        ->unique()
        ->values()
        ->all();
}
            /*
             * If the owner removes the property from the TPX Network,
             * centrally revoke every non-revoked syndication.
             */
            if (
                $wasExchangeAvailable &&
                !$isExchangeAvailable
            ) {
                $property->syndications()
                    ->where('status', '!=', 'revoked')
                    ->update([
                        'status' => 'revoked',
                        'revoked_at' => now(),
                    ]);
            }

            return [
    'property' => $property->fresh([
        'images',
    ]),
    'created' => $isNewProperty,
    'changed_fields' => $changedFields,
'withdrawn_target_agency_ids' => $withdrawnTargetAgencyIds,
];
        });

        $property = $result['property'];
// Notify receiving agencies after a property is withdrawn.
foreach ($result['withdrawn_target_agency_ids'] as $targetAgencyId) {
    $administrators = User::query()
        ->where('agency_id', $targetAgencyId)
        ->where('role', 'agency_admin')
        ->where('status', 'active')
        ->get();

    foreach ($administrators as $administrator) {
        try {
            $administrator->notify(
                new PropertyWithdrawnNotification($property)
            );
        } catch (\Throwable $exception) {
            Log::error('TPX property withdrawal notification failed', [
                'property_id' => $property->id,
                'administrator_id' => $administrator->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
// Notify receiving agencies when a shared property is updated.
if (
    ! $result['created'] &&
    ! empty($result['changed_fields']) &&
    $property->status === 'active' &&
    $property->exchange_available
) {
    $syndications = $property->syndications()
        ->where('status', 'active')
        ->get();

    foreach ($syndications as $syndication) {
        $administrators = User::query()
            ->where('agency_id', $syndication->target_agency_id)
            ->where('role', 'agency_admin')
            ->where('status', 'active')
            ->get();

        foreach ($administrators as $administrator) {
            try {
                $administrator->notify(
                    new PropertyUpdatedNotification(
                        $property,
                        $result['changed_fields']
                    )
                );
            } catch (\Throwable $exception) {
                Log::error('TPX property update notification failed', [
                    'property_id' => $property->id,
                    'administrator_id' => $administrator->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }
}


        return response()->json([
            'status' => 'ok',

            'action' =>
                $result['created']
                    ? 'created'
                    : 'updated',

            'property' => [
                'id' => $property->id,
                'reference' => $property->reference,
                'title' => $property->title,
                'slug' => $property->slug,

                'agency_id' => $property->agency_id,

                'status' => $property->status,

                'for_sale' => $property->for_sale,
                'for_rent' => $property->for_rent,

                'sale_price' => $property->sale_price,
                'rental_price' => $property->rental_price,

                'exchange_available' =>
                    $property->exchange_available,

                'exchange_available_at' =>
                    $property->exchange_available_at,

                'images' => $property->images,

                'last_synced_at' => now(),
            ],
        ], $result['created'] ? 201 : 200);
    }

    /**
     * Generate a unique TPX slug.
     */
    private function makeUniqueSlug(string $title): string
    {
        $baseSlug = Str::slug($title);

        if ($baseSlug === '') {
            $baseSlug = 'property';
        }

        $slug = $baseSlug;
        $counter = 2;

        while (
            Property::query()
                ->where('slug', $slug)
                ->exists()
        ) {
            $slug = $baseSlug . '-' . $counter;
            $counter++;
        }

        return $slug;
    }
}
