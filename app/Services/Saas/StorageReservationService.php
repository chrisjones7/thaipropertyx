<?php

namespace App\Services\Saas;

use App\Models\Agency;
use App\Models\AgencyStorageReservation;
use App\Models\Property;
use App\Models\PropertyMedia;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class StorageReservationService
{
    private const ALLOWED_SOURCES = [
        'manual_upload',
        'api_upload',
        'remote_import',
    ];

    public function __construct(
        private readonly AgencyEntitlementService $entitlements,
        private readonly AgencyResourceUsageService $usage
    ) {
    }

    public function reserve(
        Agency $agency,
        int $bytes,
        string $source,
        ?Property $property = null,
        ?PropertyMedia $media = null,
        ?User $user = null,
        int $ttlMinutes = 30
    ): AgencyStorageReservation {
        if ($bytes <= 0) {
            throw new InvalidArgumentException(
                'Reserved storage must be greater than zero.'
            );
        }

        if (!in_array(
            $source,
            self::ALLOWED_SOURCES,
            true
        )) {
            throw new InvalidArgumentException(
                'Invalid storage reservation source.'
            );
        }

        if ($ttlMinutes < 1 || $ttlMinutes > 1440) {
            throw new InvalidArgumentException(
                'Invalid storage reservation duration.'
            );
        }

        return DB::transaction(function () use (
            $agency,
            $bytes,
            $source,
            $property,
            $media,
            $user,
            $ttlMinutes
        ) {
            $agency = Agency::query()
                ->lockForUpdate()
                ->findOrFail($agency->id);

            if ($media !== null) {
                $media = PropertyMedia::query()
                    ->findOrFail($media->id);

                if (
                    $property !== null
                    && (int) $media->property_id
                        !== (int) $property->id
                ) {
                    throw new InvalidArgumentException(
                        'Media does not belong to the property.'
                    );
                }

                $property = $media->property;
            }

            if ($property !== null) {
                $property = Property::query()
                    ->findOrFail($property->id);

                if (
                    (int) $property->agency_id
                    !== (int) $agency->id
                ) {
                    throw new InvalidArgumentException(
                        'Property does not belong to the agency.'
                    );
                }
            }

            $this->expirePendingReservations($agency);

            if ($media !== null) {
                $existing = AgencyStorageReservation::query()
                    ->where('agency_id', $agency->id)
                    ->where('property_media_id', $media->id)
                    ->active()
                    ->exists();

                if ($existing) {
                    throw new RuntimeException(
                        'This media already has an active reservation.'
                    );
                }
            }

            $usage = $this->usage->recalculate($agency);

            $allocated = $usage->storage_bytes
                + $usage->reserved_storage_bytes;

            $limit = $this->entitlements->getLimit(
                $agency,
                'storage'
            );

            if (
                $limit !== null
                && $this->usage->getUnknownMediaSizeCount(
                    $agency
                ) > 0
            ) {
                throw new RuntimeException(
                    'Storage metadata must be reconciled '
                    . 'before allocating additional storage.'
                );
            }

            if (!$this->entitlements->canAllocate(
                $agency,
                'storage',
                $allocated,
                $bytes
            )) {
                throw new RuntimeException(
                    'Insufficient storage allowance '
                    . 'or inactive subscription.'
                );
            }

            $reservation = AgencyStorageReservation::query()
                ->create([
                    'agency_id' => $agency->id,
                    'property_id' => $property?->id,
                    'property_media_id' => $media?->id,
                    'reservation_token' => (string) Str::uuid(),
                    'source' => $source,
                    'reserved_bytes' => $bytes,
                    'status' => 'pending',
                    'expires_at' => now()->addMinutes(
                        $ttlMinutes
                    ),
                    'created_by' => $user?->id,
                ]);

            $this->usage->recalculate($agency);

            return $reservation;
        });
    }

    public function commit(
        Agency $agency,
        string $token,
        PropertyMedia $media,
        array $storageMetadata
    ): AgencyStorageReservation {
        return DB::transaction(function () use (
            $agency,
            $token,
            $media,
            $storageMetadata
        ) {
            $agency = Agency::query()
                ->lockForUpdate()
                ->findOrFail($agency->id);

            $reservation = $this->findLocked(
                $agency,
                $token
            );

            $media = PropertyMedia::query()
                ->lockForUpdate()
                ->findOrFail($media->id);

            if (
                (int) $media->property?->agency_id
                !== (int) $agency->id
            ) {
                throw new InvalidArgumentException(
                    'Media does not belong to the agency.'
                );
            }

            if (
                $reservation->property_id !== null
                && (int) $reservation->property_id
                    !== (int) $media->property_id
            ) {
                throw new InvalidArgumentException(
                    'Reservation belongs to another property.'
                );
            }

            if (
                $reservation->property_media_id !== null
                && (int) $reservation->property_media_id
                    !== (int) $media->id
            ) {
                throw new InvalidArgumentException(
                    'Reservation belongs to another media record.'
                );
            }

            if ($reservation->isCommitted()) {
                return $reservation;
            }

            if (!$reservation->isActive()) {
                throw new RuntimeException(
                    'Storage reservation is no longer active.'
                );
            }

            $actualBytes = $storageMetadata['file_size']
                ?? null;

            if (!is_int($actualBytes) || $actualBytes <= 0) {
                throw new InvalidArgumentException(
                    'Invalid actual storage size.'
                );
            }

            foreach ([
                'storage_disk',
                'storage_path',
                'url',
            ] as $field) {
                if (
                    !isset($storageMetadata[$field])
                    || !is_string($storageMetadata[$field])
                    || trim($storageMetadata[$field]) === ''
                ) {
                    throw new InvalidArgumentException(
                        "Missing storage metadata [{$field}]."
                    );
                }
            }

            if (!in_array(
                $storageMetadata['storage_disk'],
                ['s3', 'public'],
                true
            )) {
                throw new InvalidArgumentException(
                    'Invalid managed storage disk.'
                );
            }

            $expectedPrefix = 'properties/'
                . $media->property_id
                . '/';

            if (
                !str_starts_with(
                    $storageMetadata['storage_path'],
                    $expectedPrefix
                )
                || str_contains(
                    $storageMetadata['storage_path'],
                    '..'
                )
            ) {
                throw new InvalidArgumentException(
                    'Invalid managed storage path.'
                );
            }

            if (
                $media->storage_disk !== null
                || $media->storage_path !== null
            ) {
                throw new RuntimeException(
                    'Media already has managed storage.'
                );
            }

            $usage = $this->usage->recalculate($agency);

            $allocatedWithoutReservation =
                $usage->storage_bytes
                + max(
                    0,
                    $usage->reserved_storage_bytes
                        - $reservation->reserved_bytes
                );

            if (!$this->entitlements->canAllocate(
                $agency,
                'storage',
                $allocatedWithoutReservation,
                $actualBytes
            )) {
                throw new RuntimeException(
                    'Actual image size exceeds the '
                    . 'available storage allowance.'
                );
            }

            $allowedFields = [
                'url',
                'thumbnail_url',
                'storage_disk',
                'storage_path',
                'file_size',
                'mime_type',
                'width',
                'height',
            ];

            $media->fill(array_intersect_key(
                $storageMetadata,
                array_flip($allowedFields)
            ));

            $media->save();

            $reservation->update([
                'property_id' => $media->property_id,
                'property_media_id' => $media->id,
                'actual_bytes' => $actualBytes,
                'status' => 'committed',
                'committed_at' => now(),
            ]);

            $this->usage->recalculate($agency);

            return $reservation->refresh();
        });
    }

    public function release(
        Agency $agency,
        string $token
    ): AgencyStorageReservation {
        return $this->finalise(
            $agency,
            $token,
            'released'
        );
    }

    public function fail(
        Agency $agency,
        string $token,
        ?string $reason = null
    ): AgencyStorageReservation {
        return $this->finalise(
            $agency,
            $token,
            'failed',
            $reason
        );
    }

    public function expire(
        Agency $agency
    ): int {
        return DB::transaction(function () use ($agency) {
            $agency = Agency::query()
                ->lockForUpdate()
                ->findOrFail($agency->id);

            $expired = $this->expirePendingReservations(
                $agency
            );

            $this->usage->recalculate($agency);

            return $expired;
        });
    }

    private function finalise(
        Agency $agency,
        string $token,
        string $status,
        ?string $reason = null
    ): AgencyStorageReservation {
        return DB::transaction(function () use (
            $agency,
            $token,
            $status,
            $reason
        ) {
            $agency = Agency::query()
                ->lockForUpdate()
                ->findOrFail($agency->id);

            $reservation = $this->findLocked(
                $agency,
                $token
            );

            if (!$reservation->isPending()) {
                return $reservation;
            }

            $reservation->update([
                'status' => $reservation->isExpired()
                    ? 'expired'
                    : $status,
                'released_at' => now(),
                'failure_reason' => $reason,
            ]);

            $this->usage->recalculate($agency);

            return $reservation->refresh();
        });
    }

    private function findLocked(
        Agency $agency,
        string $token
    ): AgencyStorageReservation {
        return AgencyStorageReservation::query()
            ->where('agency_id', $agency->id)
            ->where('reservation_token', $token)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function expirePendingReservations(
        Agency $agency
    ): int {
        return AgencyStorageReservation::query()
            ->where('agency_id', $agency->id)
            ->where('status', 'pending')
            ->where('expires_at', '<=', now())
            ->update([
                'status' => 'expired',
                'released_at' => now(),
                'updated_at' => now(),
            ]);
    }
}
