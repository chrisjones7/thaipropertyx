<?php

namespace App\Services\Saas;

use App\Models\Agency;
use App\Models\Country;
use App\Models\SubscriptionPlan;
use App\Models\SubscriptionPlanPrice;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use InvalidArgumentException;
use RuntimeException;

class AgencyOnboardingService
{
    public function __construct(
        private readonly SaasSettingsService $settings,
        private readonly AgencySubscriptionService $subscriptions,
        private readonly AgencyResourceUsageService $usage,
        private readonly SubscriptionEventService $events
    ) {
    }

    public function registerManual(
        User $administrator,
        array $agencyData,
        array $userData,
        ?SubscriptionPlan $plan = null,
        string $subscriptionType = 'trial',
        ?int $trialDays = null,
        bool $unlimited = true,
        bool $activate = true
    ): Agency {
        return DB::transaction(function () use (
            $administrator,
            $agencyData,
            $userData,
            $plan,
            $subscriptionType,
            $trialDays,
            $unlimited,
            $activate
        ) {
            $administrator = User::query()
                ->findOrFail($administrator->id);

            if (
                !$administrator->isPlatformAdmin()
                || !$administrator->isActive()
            ) {
                throw new InvalidArgumentException(
                    'An active platform administrator '
                    . 'is required.'
                );
            }

            if (!$unlimited && $plan === null) {
                throw new InvalidArgumentException(
                    'A subscription plan is required '
                    . 'when unlimited access is disabled.'
                );
            }

            $agencyData = $this->validateAgencyData(
                $agencyData,
                false
            );

            $userData = $this->validateUserData(
                $userData
            );

            if ($plan !== null) {
                $plan = SubscriptionPlan::query()
                    ->findOrFail($plan->id);
            }

            $agency = $this->createAgency(
                $agencyData,
                $activate ? 'active' : 'pending'
            );

            $user = $this->createAgencyAdministrator(
                $agency,
                $userData
            );

            $subscription = $this->subscriptions
                ->createManualSubscription(
                    agency: $agency,
                    plan: $plan,
                    subscriptionType: $subscriptionType,
                    trialDays: $trialDays
                );

            $subscription->update([
                'created_by' => $administrator->id,
                'updated_by' => $administrator->id,
            ]);

            if ($unlimited) {
                $this->createUnlimitedEntitlements(
                    $agency,
                    $administrator
                );
            }

            $this->usage->recalculate($agency);

            $this->events->recordAdminAction(
                user: $administrator,
                eventType: 'manual_agency_registered',
                eventCategory: 'onboarding',
                agency: $agency,
                subscription: $subscription,
                description: 'Agency manually registered.',
                metadata: [
                    'agency_admin_id' => $user->id,
                    'subscription_type' => $subscriptionType,
                    'unlimited' => $unlimited,
                    'trial_days' => $trialDays,
                    'activated' => $activate,
                    'plan_id' => $plan?->id,
                ]
            );

            return $agency->refresh()->load([
                'subscription',
                'entitlement',
                'resourceUsage',
                'users',
            ]);
        });
    }

    public function registerSelfService(
        array $agencyData,
        array $userData,
        SubscriptionPlanPrice $price
    ): Agency {
        if (!$this->settings->isSelfServiceEnabled()) {
            throw new RuntimeException(
                'Self-service registration is disabled.'
            );
        }

        return DB::transaction(function () use (
            $agencyData,
            $userData,
            $price
        ) {
            $agencyData = $this->validateAgencyData(
                $agencyData,
                true
            );

            $userData = $this->validateUserData(
                $userData
            );

            $price = SubscriptionPlanPrice::query()
                ->publiclyAvailable()
                ->with(['plan', 'currency'])
                ->findOrFail($price->id);

            $maxUsers = $price->plan->max_agency_users;

            if ($maxUsers !== null && $maxUsers < 1) {
                throw new RuntimeException(
                    'The selected plan does not permit '
                    . 'an agency administrator account.'
                );
            }

            $agency = $this->createAgency(
                $agencyData,
                'pending'
            );

            $user = $this->createAgencyAdministrator(
                $agency,
                $userData
            );

            $subscription = $this->subscriptions
                ->createSelfServiceSubscription(
                    agency: $agency,
                    price: $price
                );

            $this->usage->recalculate($agency);

            $this->events->record(
                eventType: 'self_service_agency_registered',
                eventCategory: 'onboarding',
                source: 'self_service',
                agency: $agency,
                subscription: $subscription,
                user: $user,
                description: 'Self-service agency registered.',
                metadata: [
                    'plan_id' => $price->subscription_plan_id,
                    'price_id' => $price->id,
                    'currency' => $price->currency->iso_code,
                    'requires_activation' => true,
                ]
            );

            return $agency->refresh()->load([
                'subscription',
                'resourceUsage',
                'users',
            ]);
        });
    }

    private function createAgency(
        array $data,
        string $status
    ): Agency {
        return Agency::query()->create([
            'name' => $data['name'],
            'slug' => $this->generateAgencySlug(
                $data['name']
            ),
            'legal_name' => $data['legal_name'] ?? null,
            'registration_number' =>
                $data['registration_number'] ?? null,
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'website' => $data['website'] ?? null,
            'description' => $data['description'] ?? null,
            'address_line_1' =>
                $data['address_line_1'] ?? null,
            'address_line_2' =>
                $data['address_line_2'] ?? null,
            'district' => $data['district'] ?? null,
            'province' => $data['province'] ?? null,
            'postcode' => $data['postcode'] ?? null,
            'country' => $data['country'],
            'status' => $status,
            'verified' => false,
            'sharing_enabled' => false,
        ]);
    }

    private function createAgencyAdministrator(
        Agency $agency,
        array $data
    ): User {
        return $agency->users()->create([
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'password' => $data['password'],
            'role' => 'agency_admin',
            'status' => 'active',
        ]);
    }

    private function createUnlimitedEntitlements(
        Agency $agency,
        User $administrator
    ): void {
        $agency->entitlement()->create([
            'uploaded_properties_mode' => 'unlimited',
            'max_uploaded_properties' => null,

            'received_properties_mode' => 'unlimited',
            'max_received_properties' => null,

            'storage_mode' => 'unlimited',
            'max_storage_bytes' => null,

            'images_per_property_mode' => 'unlimited',
            'max_images_per_property' => null,

            'connected_websites_mode' => 'unlimited',
            'max_connected_websites' => null,

            'agency_users_mode' => 'unlimited',
            'max_agency_users' => null,

            'reso_access_mode' => 'enabled',

            'expires_at' => null,

            'admin_notes' =>
                'Unlimited manually provisioned agency.',

            'created_by' => $administrator->id,
            'updated_by' => $administrator->id,
        ]);
    }

    private function validateAgencyData(
        array $data,
        bool $selfService
    ): array {
        if (isset($data['name']) && is_string($data['name'])) {
            $data['name'] = trim($data['name']);
        }

        if (isset($data['email']) && is_string($data['email'])) {
            $data['email'] = strtolower(
                trim($data['email'])
            );
        }

        $validated = Validator::make($data, [
            'name' => ['required', 'string', 'max:255'],
            'legal_name' => ['nullable', 'string', 'max:255'],
            'registration_number' => [
                'nullable', 'string', 'max:255',
            ],
            'email' => ['required', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'website' => [
                'nullable', 'url:http,https', 'max:255',
            ],
            'description' => ['nullable', 'string'],
            'address_line_1' => [
                'nullable', 'string', 'max:255',
            ],
            'address_line_2' => [
                'nullable', 'string', 'max:255',
            ],
            'district' => ['nullable', 'string', 'max:255'],
            'province' => ['nullable', 'string', 'max:255'],
            'postcode' => ['nullable', 'string', 'max:20'],
            'country_id' => ['required', 'integer', 'min:1'],
        ])->validate();

        $query = Country::query()->active();

        if ($selfService) {
            $query->registrationEnabled();
        }

        $country = $query->findOrFail(
            $validated['country_id']
        );

        // Preserve compatibility with existing agency records.
        $validated['country'] = $country->name;

        unset($validated['country_id']);

        return $validated;
    }

    private function validateUserData(
        array $data
    ): array {
        if (isset($data['name']) && is_string($data['name'])) {
            $data['name'] = trim($data['name']);
        }

        if (isset($data['email']) && is_string($data['email'])) {
            $data['email'] = strtolower(
                trim($data['email'])
            );
        }

        return Validator::make($data, [
            'name' => ['required', 'string', 'max:255'],

            'email' => [
                'required',
                'email',
                'max:255',
                'unique:users,email',
            ],

            'phone' => ['nullable', 'string', 'max:50'],

            'password' => [
                'required',
                'string',
                'max:72',
                Password::min(12),
            ],
        ])->validate();
    }

    private function generateAgencySlug(
        string $name
    ): string {
        $base = Str::slug($name);

        if ($base === '') {
            $base = 'agency';
        }

        $base = Str::limit($base, 180, '');

        return $base . '-' . Str::lower(
            (string) Str::ulid()
        );
    }
}
