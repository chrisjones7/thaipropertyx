<?php

namespace App\Services\Saas;

use App\Models\Agency;
use App\Models\AgencyConnectedWebsite;
use App\Models\ApiClient;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

class ConnectedWebsiteService
{
    private const INTEGRATION_TYPES = [
        'houzez',
        'real_estate_7',
        'wordpress_generic',
        'custom_api',
    ];

    private const REGISTRATION_METHODS = [
        'manual',
        'self_service',
        'legacy',
    ];

    public function __construct(
        private readonly AgencyEntitlementService $entitlements,
        private readonly AgencyResourceUsageService $usage,
        private readonly SubscriptionEventService $events
    ) {
    }

    public function getWebsites(
        Agency $agency
    ): Collection {
        return $agency->connectedWebsites()
            ->orderBy('name')
            ->get();
    }

    public function getActiveWebsites(
        Agency $agency
    ): Collection {
        return $agency->connectedWebsites()
            ->active()
            ->orderBy('name')
            ->get();
    }

    public function findByUuid(
        Agency $agency,
        string $uuid
    ): ?AgencyConnectedWebsite {
        return $agency->connectedWebsites()
            ->where('website_uuid', $uuid)
            ->first();
    }

    public function register(
        Agency $agency,
        string $name,
        string $websiteUrl,
        string $integrationType,
        User $user,
        string $registrationMethod = 'manual',
        ?ApiClient $apiClient = null,
        array $software = []
    ): AgencyConnectedWebsite {
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 255) {
            throw new InvalidArgumentException(
                'Invalid website name.'
            );
        }

        if (!in_array(
            $integrationType,
            self::INTEGRATION_TYPES,
            true
        )) {
            throw new InvalidArgumentException(
                'Unsupported website integration type.'
            );
        }

        if (!in_array(
            $registrationMethod,
            self::REGISTRATION_METHODS,
            true
        )) {
            throw new InvalidArgumentException(
                'Invalid website registration method.'
            );
        }

        $identity = $this->normaliseWebsiteUrl(
            $websiteUrl
        );

        $software = $this->normaliseSoftware($software);

        return DB::transaction(function () use (
            $agency,
            $name,
            $identity,
            $integrationType,
            $registrationMethod,
            $apiClient,
            $user,
            $software
        ) {
            $agency = Agency::query()
                ->lockForUpdate()
                ->findOrFail($agency->id);

            $user = User::query()->findOrFail($user->id);

            $this->authorise($agency, $user);

            if (
                $registrationMethod === 'legacy'
                && !$user->isPlatformAdmin()
            ) {
                throw new InvalidArgumentException(
                    'Legacy registration requires '
                    . 'a platform administrator.'
                );
            }

            if ($apiClient !== null) {
                $apiClient = $this->validateApiClient(
                    $agency,
                    $apiClient
                );
            }

            $existing = $agency->connectedWebsites()
                ->where(
                    'website_key',
                    $identity['website_key']
                )
                ->first();

            if ($existing !== null) {
                throw new RuntimeException(
                    'This website is already registered '
                    . 'with the agency.'
                );
            }

            $website = $agency->connectedWebsites()
                ->create(array_merge(
                    $software,
                    [
                        'api_client_id' => $apiClient?->id,

                        'website_uuid' =>
                            (string) Str::uuid(),

                        'name' => $name,

                        'website_url' =>
                            $identity['website_url'],

                        'website_host' =>
                            $identity['website_host'],

                        'website_key' =>
                            $identity['website_key'],

                        'platform' =>
                            $integrationType === 'custom_api'
                                ? 'custom'
                                : 'wordpress',

                        'integration_type' =>
                            $integrationType,

                        'registration_method' =>
                            $registrationMethod,

                        'status' => 'pending',

                        'upload_enabled' => true,
                        'download_enabled' => true,

                        'created_by' => $user->id,
                        'updated_by' => $user->id,
                    ]
                ));

            $this->events->record(
                eventType: 'website_registered',
                eventCategory: 'website',
                source: $user->isPlatformAdmin()
                    ? 'admin'
                    : 'self_service',
                agency: $agency,
                user: $user,
                description: 'Website registered.',
                metadata: [
                    'website_uuid' => $website->website_uuid,
                    'website_url' => $website->website_url,
                    'integration_type' => $integrationType,
                    'registration_method' =>
                        $registrationMethod,
                ]
            );

            return $website;
        });
    }

    public function verifyManually(
        Agency $agency,
        string $uuid,
        User $user
    ): AgencyConnectedWebsite {
        return DB::transaction(function () use (
            $agency,
            $uuid,
            $user
        ) {
            $agency = Agency::query()
                ->lockForUpdate()
                ->findOrFail($agency->id);

            $user = User::query()->findOrFail($user->id);

            if (
                !$user->isPlatformAdmin()
                || !$user->isActive()
            ) {
                throw new InvalidArgumentException(
                    'An active platform administrator '
                    . 'is required for manual verification.'
                );
            }

            $website = $this->findLocked(
                $agency,
                $uuid
            );

            if ($website->verified_at !== null) {
                return $website;
            }

            $website->update([
                'verified_at' => now(),
                'updated_by' => $user->id,
            ]);

            $this->events->recordAdminAction(
                user: $user,
                eventType: 'website_manually_verified',
                eventCategory: 'website',
                agency: $agency,
                description: 'Website manually verified.',
                metadata: [
                    'website_uuid' =>
                        $website->website_uuid,
                ]
            );

            return $website->refresh();
        });
    }

    public function activate(
        Agency $agency,
        string $uuid,
        User $user,
        ApiClient $apiClient
    ): AgencyConnectedWebsite {
        return DB::transaction(function () use (
            $agency,
            $uuid,
            $user,
            $apiClient
        ) {
            $agency = Agency::query()
                ->lockForUpdate()
                ->findOrFail($agency->id);

            $user = User::query()->findOrFail($user->id);

            $this->authorise($agency, $user);

            $website = $this->findLocked(
                $agency,
                $uuid
            );

            if (
                $website->status === 'suspended'
                && !$user->isPlatformAdmin()
            ) {
                throw new RuntimeException(
                    'A suspended website requires '
                    . 'administrator reactivation.'
                );
            }

            if ($website->verified_at === null) {
                throw new RuntimeException(
                    'Website verification is required.'
                );
            }

            $apiClient = $this->validateApiClient(
                $agency,
                $apiClient
            );

            $usage = $this->usage->recalculate($agency);

            $requested = $website->status === 'active'
                ? 0
                : 1;

            if (!$this->entitlements->canAllocate(
                $agency,
                'connected_websites',
                $usage->connected_websites_count,
                $requested
            )) {
                throw new RuntimeException(
                    'Website allowance exceeded '
                    . 'or subscription inactive.'
                );
            }

            $previousStatus = $website->status;

            $website->update([
                'api_client_id' => $apiClient->id,
                'status' => 'active',
                'connected_at' =>
                    $website->connected_at ?? now(),
                'disconnected_at' => null,
                'updated_by' => $user->id,
            ]);

            $this->usage->recalculate($agency);

            $this->events->record(
                eventType: 'website_activated',
                eventCategory: 'website',
                source: $user->isPlatformAdmin()
                    ? 'admin'
                    : 'self_service',
                agency: $agency,
                user: $user,
                previousValues: [
                    'status' => $previousStatus,
                ],
                newValues: [
                    'status' => 'active',
                ],
                metadata: [
                    'website_uuid' =>
                        $website->website_uuid,
                ]
            );

            return $website->refresh();
        });
    }

    public function suspend(
        Agency $agency,
        string $uuid,
        User $user
    ): AgencyConnectedWebsite {
        return $this->changeStatus(
            $agency,
            $uuid,
            $user,
            'suspended'
        );
    }

    public function disconnect(
        Agency $agency,
        string $uuid,
        User $user
    ): AgencyConnectedWebsite {
        return $this->changeStatus(
            $agency,
            $uuid,
            $user,
            'disconnected'
        );
    }

    public function updatePermissions(
        Agency $agency,
        string $uuid,
        User $user,
        bool $uploadEnabled,
        bool $downloadEnabled
    ): AgencyConnectedWebsite {
        return DB::transaction(function () use (
            $agency,
            $uuid,
            $user,
            $uploadEnabled,
            $downloadEnabled
        ) {
            $agency = Agency::query()
                ->lockForUpdate()
                ->findOrFail($agency->id);

            $user = User::query()->findOrFail($user->id);

            if (
                !$user->isPlatformAdmin()
                || !$user->isActive()
            ) {
                throw new InvalidArgumentException(
                    'Website permissions require '
                    . 'a platform administrator.'
                );
            }

            $website = $this->findLocked(
                $agency,
                $uuid
            );

            $previous = [
                'upload_enabled' =>
                    $website->upload_enabled,
                'download_enabled' =>
                    $website->download_enabled,
            ];

            $permissions = [
                'upload_enabled' => $uploadEnabled,
                'download_enabled' => $downloadEnabled,
            ];

            $website->update(array_merge(
                $permissions,
                ['updated_by' => $user->id]
            ));

            $this->events->record(
                eventType: 'website_permissions_updated',
                eventCategory: 'website',
                source: 'admin',
                agency: $agency,
                user: $user,
                previousValues: $previous,
                newValues: $permissions,
                metadata: [
                    'website_uuid' =>
                        $website->website_uuid,
                ]
            );

            return $website->refresh();
        });
    }

    public function canUpload(
        Agency $agency,
        AgencyConnectedWebsite $website,
        ApiClient $apiClient
    ): bool {
        return $this->canSynchronise(
            $agency,
            $website,
            $apiClient,
            'upload'
        );
    }

    public function canDownload(
        Agency $agency,
        AgencyConnectedWebsite $website,
        ApiClient $apiClient
    ): bool {
        return $this->canSynchronise(
            $agency,
            $website,
            $apiClient,
            'download'
        );
    }

    public function recordActivity(
        Agency $agency,
        AgencyConnectedWebsite $website,
        ApiClient $apiClient,
        string $activity = 'connection'
    ): void {
        if (!in_array(
            $activity,
            ['connection', 'upload', 'download'],
            true
        )) {
            throw new InvalidArgumentException(
                'Invalid website activity type.'
            );
        }

        DB::transaction(function () use (
            $agency,
            $website,
            $apiClient,
            $activity
        ) {
            $agency = Agency::query()
                ->lockForUpdate()
                ->findOrFail($agency->id);

            $website = $this->findLocked(
                $agency,
                $website->website_uuid
            );

            if (!$this->canSynchronise(
                $agency,
                $website,
                $apiClient,
                $activity
            )) {
                throw new RuntimeException(
                    'Website connection is not authorised.'
                );
            }

            $attributes = [
                'last_seen_at' => now(),
            ];

            if ($activity === 'upload') {
                $attributes['last_upload_at'] = now();
            }

            if ($activity === 'download') {
                $attributes['last_download_at'] = now();
            }

            $website->update($attributes);
        });
    }

    private function canSynchronise(
        Agency $agency,
        AgencyConnectedWebsite $website,
        ApiClient $apiClient,
        string $direction
    ): bool {
        $agency = Agency::query()->find($agency->id);

        if ($agency === null) {
            return false;
        }

        $website = $agency->connectedWebsites()
            ->whereKey($website->id)
            ->first();

        if ($website === null) {
            return false;
        }

        $apiClient = ApiClient::query()
            ->find($apiClient->id);

        if ($apiClient === null) {
            return false;
        }

        if (
            (int) $apiClient->agency_id !== (int) $agency->id
            || (int) $website->api_client_id
                !== (int) $apiClient->id
            || $apiClient->status !== 'active'
            || (
                $apiClient->expires_at !== null
                && $apiClient->expires_at->lte(now())
            )
            || $website->status !== 'active'
            || $website->verified_at === null
        ) {
            return false;
        }

        $resolved = $this->entitlements->resolve($agency);

        if (!$resolved['has_subscription_access']) {
            return false;
        }

        return match ($direction) {
            'upload' => $website->upload_enabled,
            'download' => $website->download_enabled,
            'connection' => true,
            default => false,
        };
    }

    private function changeStatus(
        Agency $agency,
        string $uuid,
        User $user,
        string $status
    ): AgencyConnectedWebsite {
        return DB::transaction(function () use (
            $agency,
            $uuid,
            $user,
            $status
        ) {
            $agency = Agency::query()
                ->lockForUpdate()
                ->findOrFail($agency->id);

            $user = User::query()->findOrFail($user->id);

            $this->authorise($agency, $user);

            if (
                $status === 'suspended'
                && !$user->isPlatformAdmin()
            ) {
                throw new InvalidArgumentException(
                    'Website suspension requires '
                    . 'a platform administrator.'
                );
            }

            $website = $this->findLocked(
                $agency,
                $uuid
            );

            if (
                $website->status === 'suspended'
                && !$user->isPlatformAdmin()
            ) {
                throw new RuntimeException(
                    'A suspended website requires '
                    . 'platform administrator intervention.'
                );
            }

            if ($website->status === $status) {
                return $website;
            }

            $previousStatus = $website->status;

            $website->update([
                'status' => $status,
                'disconnected_at' => $status === 'disconnected'
                    ? now()
                    : null,
                'updated_by' => $user->id,
            ]);

            $this->usage->recalculate($agency);

            $this->events->record(
                eventType: 'website_' . $status,
                eventCategory: 'website',
                source: $user->isPlatformAdmin()
                    ? 'admin'
                    : 'self_service',
                agency: $agency,
                user: $user,
                previousValues: [
                    'status' => $previousStatus,
                ],
                newValues: [
                    'status' => $status,
                ],
                metadata: [
                    'website_uuid' =>
                        $website->website_uuid,
                ]
            );

            return $website->refresh();
        });
    }

    private function findLocked(
        Agency $agency,
        string $uuid
    ): AgencyConnectedWebsite {
        return $agency->connectedWebsites()
            ->where('website_uuid', $uuid)
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function validateApiClient(
        Agency $agency,
        ApiClient $apiClient
    ): ApiClient {
        $apiClient = ApiClient::query()
            ->lockForUpdate()
            ->findOrFail($apiClient->id);

        if (
            (int) $apiClient->agency_id !== (int) $agency->id
            || $apiClient->status !== 'active'
            || (
                $apiClient->expires_at !== null
                && $apiClient->expires_at->lte(now())
            )
        ) {
            throw new InvalidArgumentException(
                'Invalid or inactive agency API client.'
            );
        }

        return $apiClient;
    }

    private function normaliseWebsiteUrl(
        string $url
    ): array {
        $url = trim($url);

        if (
            strlen($url) > 2048
            || !filter_var($url, FILTER_VALIDATE_URL)
        ) {
            throw new InvalidArgumentException(
                'Invalid website URL.'
            );
        }

        $parts = parse_url($url);

        if (
            $parts === false
            || empty($parts['host'])
            || !in_array(
                strtolower($parts['scheme'] ?? ''),
                ['http', 'https'],
                true
            )
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
        ) {
            throw new InvalidArgumentException(
                'Invalid website address.'
            );
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower(rtrim($parts['host'], '.'));
        $port = $parts['port'] ?? null;
        $path = rtrim($parts['path'] ?? '', '/');

        if (
            $host === ''
            || preg_match(
                '/[\x00-\x20\\\\]/',
                $path
            )
            || preg_match(
                '#(?:^|/)\.{1,2}(?:/|$)#',
                $path
            )
            || preg_match('/%(?:2e|2f|5c)/i', $path)
        ) {
            throw new InvalidArgumentException(
                'Invalid website path.'
            );
        }

        $portSuffix = '';

        if (
            $port !== null
            && !(
                ($scheme === 'https' && $port === 443)
                || ($scheme === 'http' && $port === 80)
            )
        ) {
            $portSuffix = ':' . $port;
        }

        $normalised = $scheme . '://'
            . $host . $portSuffix . $path;

        $identity = $host . $portSuffix . $path;

        return [
            'website_url' => $normalised,
            'website_host' => $host,
            'website_key' => hash('sha256', $identity),
        ];
    }

    private function normaliseSoftware(
        array $software
    ): array {
        $fields = [
            'platform_version' => 50,
            'theme_name' => 100,
            'theme_version' => 50,
            'plugin_version' => 50,
        ];

        $normalised = [];

        foreach ($fields as $field => $maximum) {
            $value = $software[$field] ?? null;

            if ($value === null) {
                continue;
            }

            if (
                !is_string($value)
                || mb_strlen($value) > $maximum
            ) {
                throw new InvalidArgumentException(
                    "Invalid software field [{$field}]."
                );
            }

            $normalised[$field] = trim($value);
        }

        return $normalised;
    }

    private function authorise(
        Agency $agency,
        User $user
    ): void {
        if (!$user->isActive()) {
            throw new InvalidArgumentException(
                'An active user account is required.'
            );
        }

        if ($user->isPlatformAdmin()) {
            return;
        }

        if (
            !$user->isAgencyAdmin()
            || (int) $user->agency_id !== (int) $agency->id
            || $agency->status !== 'active'
        ) {
            throw new InvalidArgumentException(
                'You are not authorised to manage '
                . 'this agency website connection.'
            );
        }
    }
}
