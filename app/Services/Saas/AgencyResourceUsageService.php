<?php

namespace App\Services\Saas;

use App\Models\Agency;
use App\Models\AgencyResourceUsage;
use App\Models\AgencyStorageReservation;
use App\Models\PropertyMedia;
use Illuminate\Support\Facades\DB;

class AgencyResourceUsageService
{
    public function __construct(
        private readonly AgencyEntitlementService $entitlements
    ) {
    }

    public function getUsage(
        Agency $agency
    ): AgencyResourceUsage {
        return $agency->resourceUsage()->first()
            ?? $this->recalculate($agency);
    }

    public function recalculate(
        Agency $agency
    ): AgencyResourceUsage {
        return DB::transaction(function () use ($agency) {
            $agency = Agency::query()
                ->lockForUpdate()
                ->findOrFail($agency->id);

            $mediaQuery = PropertyMedia::query()
                ->whereHas(
                    'property',
                    fn ($query) => $query->where(
                        'agency_id',
                        $agency->id
                    )
                )
                ->whereNotNull('storage_disk')
                ->whereNotNull('storage_path');

            $storageBytes = (int) (clone $mediaQuery)
                ->sum('file_size');

            $managedMediaCount = (clone $mediaQuery)
                ->count();

            $reservedStorageBytes = (int)
                AgencyStorageReservation::query()
                    ->where('agency_id', $agency->id)
                    ->active()
                    ->sum('reserved_bytes');

            $now = now();

            return $agency->resourceUsage()->updateOrCreate(
                [
                    'agency_id' => $agency->id,
                ],
                [
                    'uploaded_properties_count' =>
                        $agency->properties()
                            ->where('status', 'active')
                            ->count(),

                    'received_properties_count' =>
                        $agency->incomingSyndications()
                            ->where('status', 'active')
                            ->count(),

                    'storage_bytes' => $storageBytes,

                    'reserved_storage_bytes' =>
                        $reservedStorageBytes,

                    'managed_media_count' =>
                        $managedMediaCount,

                    'connected_websites_count' =>
                        $agency->connectedWebsites()
                            ->where('status', 'active')
                            ->count(),

                    'agency_users_count' =>
                        $agency->users()
                            ->where('status', 'active')
                            ->count(),

                    'last_calculated_at' => $now,
                    'last_reconciled_at' => $now,
                ]
            );
        });
    }

    public function getStorageBytes(
        Agency $agency
    ): int {
        return $this->getUsage($agency)->storage_bytes;
    }

    public function getAllocatedStorageBytes(
        Agency $agency
    ): int {
        $usage = $this->getUsage($agency);

        return $usage->storage_bytes
            + $usage->reserved_storage_bytes;
    }

    public function getUnknownMediaSizeCount(
        Agency $agency
    ): int {
        return PropertyMedia::query()
            ->whereHas(
                'property',
                fn ($query) => $query->where(
                    'agency_id',
                    $agency->id
                )
            )
            ->whereNotNull('storage_disk')
            ->whereNotNull('storage_path')
            ->whereNull('file_size')
            ->count();
    }

    public function getSummary(
        Agency $agency,
        bool $refresh = false
    ): array {
        $usage = $refresh
            ? $this->recalculate($agency)
            : $this->getUsage($agency);

        $resolved = $this->entitlements->resolve($agency);

        $limits = $resolved['limits'];

        return [
            'agency_id' => $agency->id,

            'has_subscription_access' =>
                $resolved['has_subscription_access'],

            'uploaded_properties' =>
                $this->resourceSummary(
                    $usage->uploaded_properties_count,
                    $limits['uploaded_properties']
                ),

            'received_properties' =>
                $this->resourceSummary(
                    $usage->received_properties_count,
                    $limits['received_properties']
                ),

            'storage' => array_merge(
                $this->resourceSummary(
                    $usage->storage_bytes
                        + $usage->reserved_storage_bytes,
                    $limits['storage']
                ),
                [
                    'stored_bytes' => $usage->storage_bytes,

                    'reserved_bytes' =>
                        $usage->reserved_storage_bytes,

                    'managed_media_count' =>
                        $usage->managed_media_count,

                    'unknown_media_size_count' =>
                        $this->getUnknownMediaSizeCount(
                            $agency
                        ),

                    'stored_megabytes' => round(
                        $usage->storage_bytes / 1048576,
                        2
                    ),

                    'stored_gigabytes' => round(
                        $usage->storage_bytes / 1073741824,
                        2
                    ),
                ]
            ),

            'images_per_property' => [
                'limit' => $limits['images_per_property'],

                'unlimited' =>
                    $limits['images_per_property'] === null,
            ],

            'connected_websites' =>
                $this->resourceSummary(
                    $usage->connected_websites_count,
                    $limits['connected_websites']
                ),

            'agency_users' =>
                $this->resourceSummary(
                    $usage->agency_users_count,
                    $limits['agency_users']
                ),

            'last_calculated_at' =>
                $usage->last_calculated_at,

            'last_reconciled_at' =>
                $usage->last_reconciled_at,
        ];
    }

    private function resourceSummary(
        int $used,
        ?int $limit
    ): array {
        return [
            'used' => $used,

            'limit' => $limit,

            'unlimited' => $limit === null,

            'remaining' => $limit === null
                ? null
                : max(0, $limit - $used),

            'percentage' => match (true) {
                $limit === null => null,
                $limit === 0 => $used > 0 ? 100.0 : 0.0,
                default => round(
                    ($used / $limit) * 100,
                    2
                ),
            },

            'at_limit' => $limit !== null
                && $used >= $limit,

            'over_limit' => $limit !== null
                && $used > $limit,
        ];
    }
}
