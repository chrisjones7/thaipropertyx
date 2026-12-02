<?php

namespace App\Services\Reso;

use Flat3\Lodata\Drivers\EloquentEntitySet;
use Flat3\Lodata\EntityType;
use Flat3\Lodata\Property;
use Illuminate\Database\Eloquent\Builder;

class PropertyEntitySet extends EloquentEntitySet
{
    use RejectUnsupportedSearch;
    use RespectsClientPagination;

    protected array $fieldMappings = [
        // Listing identification and status.
        'ListingKey' => 'id',
        'ListingId' => 'reference',
        'StandardStatus' => 'reso_standard_status',

        // Listing office and authorised agent.
        'ListOfficeKey' => 'agency_id',
        'ListAgentKey' => 'reso_list_agent_key',

        // Property classifications.
        'PropertyType' => 'reso_property_type',
        'PropertySubType' => 'reso_property_subtype',
        'TPXPropertyType' => 'property_type',

        // Standard RESO pricing.
        'ListPrice' => 'reso_list_price',
        'LeaseConsideredYN' => 'reso_lease_considered',

        // TPX pricing and transaction extensions.
        'TPXSalePrice' => 'sale_price',
        'TPXRentalPrice' => 'rental_price',
        'TPXRentalFrequency' => 'reso_rental_frequency',
        'TPXCurrency' => 'currency',
        'ForSale' => 'for_sale',
        'ForRent' => 'for_rent',

        // Property details.
        'BedroomsTotal' => 'reso_bedrooms',
        'BathroomsTotalInteger' => 'reso_bathrooms',
        'YearBuilt' => 'reso_year_built',
        'LivingArea' => 'building_size',
        'LotSizeArea' => 'land_size',
        'LivingAreaUnits' => 'reso_area_units',
        'LotSizeUnits' => 'reso_area_units',
        'ParkingTotal' => 'reso_parking_spaces',
        'Furnished' => 'reso_furnished',

        // Property address.
        'StreetAddress' => 'address',
        'UnparsedAddress' => 'address',
        'City' => 'district',
        'SubdivisionName' => 'subdistrict',
        'StateOrProvince' => 'province',
        'PostalCode' => 'postcode',
        'Country' => 'country',

        // Geographic coordinates.
        'Latitude' => 'latitude',
        'Longitude' => 'longitude',

        // Description and modification timestamp.
        'PublicRemarks' => 'description',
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
     * Preserve the internal foreign keys required
     * for Eloquent relationship expansion.
     */
    protected function configureBuilder($builder)
    {
        parent::configureBuilder($builder);

        if ($builder instanceof Builder) {
            $builder->addSelect('properties.agency_id');

            $builder->selectRaw(
                'properties.reso_list_agent_key AS assigned_user_id'
            );
        }
    }

    public function getBuilder(): Builder
    {
        $builder = parent::getBuilder();

        $agency = request()->attributes->get('tpx_agency');

        $projection = $builder->getModel()
            ->newQuery()
            ->select('properties.*')

            // Widen integer fields for RESO filter compatibility.
            // Prevent PostgreSQL SMALLINT parameter overflow
            // during RESO boundary-value compliance testing.
            ->selectRaw("
                CAST(properties.bedrooms AS BIGINT)
                    AS reso_bedrooms,
                CAST(properties.bathrooms AS BIGINT)
                    AS reso_bathrooms,
                CAST(properties.year_built AS BIGINT)
                    AS reso_year_built,
                CAST(properties.parking_spaces AS BIGINT)
                    AS reso_parking_spaces
            ")

            // Expose only eligible assigned agents.
            ->selectRaw("
                CASE
                    WHEN EXISTS (
                        SELECT 1
                        FROM users
                        WHERE users.id = properties.assigned_user_id
                            AND users.agency_id = properties.agency_id
                            AND users.status = 'active'
                            AND users.role = 'agent'
                    )
                    THEN properties.assigned_user_id
                    ELSE NULL
                END AS reso_list_agent_key
            ")

            // RESO listing status.
            ->selectRaw("
                CASE status
                    WHEN 'active' THEN 'Active'
                    WHEN 'paused' THEN 'Hold'
                    WHEN 'sold' THEN 'Closed'
                    WHEN 'rented' THEN 'Closed'
                    WHEN 'withdrawn' THEN 'Withdrawn'
                    WHEN 'expired' THEN 'Expired'
                    ELSE NULL
                END AS reso_standard_status
            ")

            // RESO primary property classification.
            ->selectRaw("
                CASE
                    WHEN LOWER(TRIM(property_type)) = 'land'
                        THEN 'Land'

                    WHEN LOWER(TRIM(property_type)) = 'commercial'
                        AND for_sale = TRUE
                        THEN 'Commercial Sale'

                    WHEN LOWER(TRIM(property_type)) = 'commercial'
                        AND for_rent = TRUE
                        THEN 'Commercial Lease'

                    WHEN LOWER(TRIM(property_type)) IN (
                        'villa',
                        'house',
                        'condo',
                        'condominium',
                        'townhouse',
                        'apartment'
                    )
                        AND for_sale = TRUE
                        THEN 'Residential'

                    WHEN LOWER(TRIM(property_type)) IN (
                        'villa',
                        'house',
                        'condo',
                        'condominium',
                        'townhouse',
                        'apartment'
                    )
                        AND for_rent = TRUE
                        THEN 'Residential Lease'

                    ELSE NULL
                END AS reso_property_type
            ")

            // RESO property subtype classification.
            ->selectRaw("
                CASE LOWER(TRIM(property_type))
                    WHEN 'villa' THEN 'Single Family Residence'
                    WHEN 'house' THEN 'Single Family Residence'
                    WHEN 'condo' THEN 'Condominium'
                    WHEN 'condominium' THEN 'Condominium'
                    WHEN 'townhouse' THEN 'Townhouse'
                    WHEN 'apartment' THEN 'Apartment'
                    ELSE NULL
                END AS reso_property_subtype
            ")

            // Advertised listing price.
            // Sale takes precedence for dual-purpose listings.
            ->selectRaw("
                CASE
                    WHEN for_sale = TRUE THEN sale_price
                    WHEN for_rent = TRUE THEN rental_price
                    ELSE NULL
                END AS reso_list_price
            ")

            // Whether a sale listing also considers leasing.
            ->selectRaw("
                CASE
                    WHEN for_sale = TRUE AND for_rent = TRUE
                        THEN TRUE
                    WHEN for_sale = TRUE
                        THEN FALSE
                    ELSE NULL
                END AS reso_lease_considered
            ")

            // TPX rental frequency.
            ->selectRaw("
                CASE
                    WHEN for_rent = TRUE THEN
                        CASE LOWER(TRIM(rental_period))
                            WHEN 'day' THEN 'Daily'
                            WHEN 'week' THEN 'Weekly'
                            WHEN 'month' THEN 'Monthly'
                            WHEN 'year' THEN 'Annually'
                            ELSE NULL
                        END
                    ELSE NULL
                END AS reso_rental_frequency
            ")

            // Property measurement units.
            ->selectRaw("
                CASE LOWER(TRIM(size_unit))
                    WHEN 'sqm' THEN 'Square Meters'
                    ELSE NULL
                END AS reso_area_units
            ")

            // Property furnishing.
            ->selectRaw("
                CASE LOWER(TRIM(furnishing))
                    WHEN 'fully_furnished' THEN 'Furnished'
                    WHEN 'partly_furnished' THEN 'Partially'
                    WHEN 'unfurnished' THEN 'Unfurnished'
                    ELSE NULL
                END AS reso_furnished
            ");

        // Preserve existing agency access restrictions.
        if (!$agency) {
            $projection->whereRaw('1 = 0');
        } else {
            $projection
                ->where('agency_id', $agency->id)
                ->whereIn('status', [
                    'active',
                    'paused',
                    'sold',
                    'rented',
                    'withdrawn',
                    'expired',
                ]);
        }

        return $builder->fromSub($projection, 'properties');
    }
}
