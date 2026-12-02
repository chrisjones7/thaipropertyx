<?php

namespace App\Services\Reso;

use App\Models\Agency;
use App\Models\Property;
use Flat3\Lodata\Drivers\EnumerableEntitySet;
use Flat3\Lodata\Entity;
use Flat3\Lodata\EntityType;
use Flat3\Lodata\Helper\PropertyValue;
use Generator;
use Illuminate\Support\Carbon;

class LookupEntitySet extends EnumerableEntitySet
{
    use RejectUnsupportedSearch;
    use RespectsClientPagination;

    private const LOOKUP_MODIFICATION_TIMESTAMP =
        '2026-12-01T03:20:00Z';

    public function __construct(
        string $identifier,
        ?EntityType $entityType = null
    ) {
        parent::__construct($identifier, $entityType);
    }

    public function query(): Generator
    {
        $this->refreshLookupRecords();

        yield from parent::query();
    }

    public function count(): int
    {
        $this->refreshLookupRecords();

        return parent::count();
    }

    public function read(PropertyValue $key): Entity
    {
        $this->refreshLookupRecords();

        return parent::read($key);
    }

    private function refreshLookupRecords(): void
    {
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

            'ResourceName' => [
                'Property',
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
                $this->addLookupRecord(
                    $records,
                    $name,
                    $value,
                    self::LOOKUP_MODIFICATION_TIMESTAMP
                );
            }
        }

        $agency = request()->attributes->get('tpx_agency');

        if ($agency instanceof Agency) {
            $this->addGeographicalLookups(
                $records,
                $agency
            );
        }

        $this->enumerable = collect($records);
    }

    private function addGeographicalLookups(
        array &$records,
        Agency $agency
    ): void {
        $propertyFields = [
            'City' => 'district',
            'StateOrProvince' => 'province',
            'Country' => 'country',
        ];

        foreach ($propertyFields as $name => $column) {
            $values = Property::query()
                ->where('agency_id', $agency->getKey())
->whereIn('status', [
    'active',
    'paused',
    'sold',
    'rented',
    'withdrawn',
    'expired',
])
                ->whereNotNull($column)
                ->where($column, '<>', '')
                ->select($column)
                ->selectRaw(
                    'MAX(updated_at) AS lookup_updated_at'
                )
                ->groupBy($column)
->groupByRaw(
    Property::query()->getConnection()->getDriverName() === 'mysql'
        ? "CAST(`{$column}` AS BINARY)"
        : $column
)
->orderBy($column)
->get();

            foreach ($values as $row) {
                $this->addLookupRecord(
                    $records,
                    $name,
                    $row->getAttribute($column),
                    $this->formatTimestamp(
                        $row->lookup_updated_at
                    )
                );
            }
        }

        $office = Agency::query()
            ->whereKey($agency->getKey())
            ->where('status', 'active')
            ->first();

        if ($office === null) {
            return;
        }

        $officeFields = [
            'StateOrProvince' => 'province',
            'Country' => 'country',
        ];

        foreach ($officeFields as $name => $column) {
            $this->addLookupRecord(
                $records,
                $name,
                $office->getAttribute($column),
                $this->formatTimestamp(
                    $office->updated_at
                )
            );
        }
    }

    private function addLookupRecord(
        array &$records,
        string $name,
        mixed $value,
        string $timestamp
    ): void {
        if (! is_string($value) || trim($value) === '') {
            return;
        }

        $key = $name . ':' . $value;

        if (
            isset($records[$key])
            && $records[$key]['ModificationTimestamp']
                >= $timestamp
        ) {
            return;
        }

        $records[$key] = [
            'LookupKey' => $key,
            'LookupName' => $name,
            'LookupValue' => $value,
            'ModificationTimestamp' => $timestamp,
        ];
    }

    private function formatTimestamp(
        mixed $timestamp
    ): string {
        if ($timestamp === null) {
            return self::LOOKUP_MODIFICATION_TIMESTAMP;
        }

        return Carbon::parse($timestamp)
            ->utc()
            ->format('Y-m-d\TH:i:s\Z');
    }
}