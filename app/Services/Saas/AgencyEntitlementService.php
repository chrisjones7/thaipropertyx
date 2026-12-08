<?php

namespace App\Services\Saas;

use App\Models\Agency;
use InvalidArgumentException;
use RuntimeException;

class AgencyEntitlementService
{
    private const RESOURCE_FIELDS = [
        'uploaded_properties' => 'max_uploaded_properties',
        'received_properties' => 'max_received_properties',
        'storage' => 'max_storage_bytes',
        'images_per_property' => 'max_images_per_property',
        'connected_websites' => 'max_connected_websites',
        'agency_users' => 'max_agency_users',
    ];

    public function __construct(
        private readonly AgencySubscriptionService $subscriptions
    ) {
    }

    public function resolve(Agency $agency): array
    {
        $subscription = $agency->subscription()
            ->with('plan')
            ->first();

        $entitlement = $agency->entitlement()->first();

        if (
            $entitlement !== null
            && !$entitlement->isEffective()
        ) {
            $entitlement = null;
        }

        $plan = $subscription?->plan;

        $legacy = $subscription === null;

        $unrestrictedManual = $subscription !== null
            && $subscription->isManual()
            && $subscription->subscription_plan_id === null;

        $limits = [];

        foreach (
            self::RESOURCE_FIELDS as $resource => $field
        ) {
            $modeField = $resource . '_mode';

            $mode = $entitlement?->{$modeField}
                ?? 'inherit';

            $limits[$resource] = match ($mode) {
                'unlimited' => null,

                'custom' => $this->validateCustomLimit(
                    $entitlement?->{$field},
                    $resource
                ),

                'inherit' => match (true) {
                    $plan !== null => $plan->{$field},
                    $legacy => null,
                    $unrestrictedManual => null,
                    default => 0,
                },

                default => throw new RuntimeException(
                    "Invalid entitlement mode for [{$resource}]."
                ),
            };
        }

        $resoMode = $entitlement?->reso_access_mode
            ?? 'inherit';

        $resoAccess = match ($resoMode) {
            'enabled' => true,
            'disabled' => false,

            'inherit' => match (true) {
                $plan !== null => (bool) $plan->reso_access,
                $legacy => true,
                $unrestrictedManual => true,
                default => false,
            },

            default => throw new RuntimeException(
                'Invalid RESO entitlement mode.'
            ),
        };

        return [
            'agency_id' => $agency->id,
            'subscription_id' => $subscription?->id,
            'plan_id' => $plan?->id,
            'plan_name' => $plan?->name,
            'legacy' => $legacy,
            'manual' => $subscription?->isManual() ?? false,
            'self_service' => $subscription?->isSelfService()
                ?? false,
            'has_subscription_access' =>
                $this->subscriptions
                    ->hasSubscriptionAccess($agency),
            'has_custom_entitlements' => $entitlement !== null,
            'limits' => $limits,
            'reso_access' => $resoAccess,
        ];
    }

    public function getLimit(
        Agency $agency,
        string $resource
    ): ?int {
        $this->validateResource($resource);

        return $this->resolve($agency)['limits'][$resource];
    }

    public function isUnlimited(
        Agency $agency,
        string $resource
    ): bool {
        return $this->getLimit(
            $agency,
            $resource
        ) === null;
    }

    public function remaining(
        Agency $agency,
        string $resource,
        int $currentUsage
    ): ?int {
        $this->validateUsage($currentUsage);

        $limit = $this->getLimit($agency, $resource);

        if ($limit === null) {
            return null;
        }

        return max(0, $limit - $currentUsage);
    }

    public function canAllocate(
        Agency $agency,
        string $resource,
        int $currentUsage,
        int $requested = 1
    ): bool {
        $this->validateResource($resource);
        $this->validateUsage($currentUsage);
        $this->validateUsage($requested);

        $resolved = $this->resolve($agency);

        if (!$resolved['has_subscription_access']) {
            return false;
        }

        $limit = $resolved['limits'][$resource];

        if ($limit === null) {
            return true;
        }

        if ($requested === 0) {
            return true;
        }

        if ($currentUsage >= $limit) {
            return false;
        }

        return $requested <= ($limit - $currentUsage);
    }

    public function isOverLimit(
        Agency $agency,
        string $resource,
        int $currentUsage
    ): bool {
        $this->validateUsage($currentUsage);

        $limit = $this->getLimit($agency, $resource);

        return $limit !== null
            && $currentUsage > $limit;
    }

    public function canAccessReso(Agency $agency): bool
    {
        $resolved = $this->resolve($agency);

        return $resolved['has_subscription_access']
            && $resolved['reso_access'];
    }

    public function hasUnlimitedResources(
        Agency $agency
    ): bool {
        $limits = $this->resolve($agency)['limits'];

        foreach ($limits as $limit) {
            if ($limit !== null) {
                return false;
            }
        }

        return true;
    }

    public function resourceNames(): array
    {
        return array_keys(self::RESOURCE_FIELDS);
    }

    private function validateResource(
        string $resource
    ): void {
        if (!array_key_exists(
            $resource,
            self::RESOURCE_FIELDS
        )) {
            throw new InvalidArgumentException(
                "Unknown SaaS resource [{$resource}]."
            );
        }
    }

    private function validateUsage(int $usage): void
    {
        if ($usage < 0) {
            throw new InvalidArgumentException(
                'Resource usage cannot be negative.'
            );
        }
    }

    private function validateCustomLimit(
        mixed $limit,
        string $resource
    ): int {
        if (!is_int($limit) || $limit < 0) {
            throw new RuntimeException(
                "Invalid custom limit for [{$resource}]."
            );
        }

        return $limit;
    }
}
