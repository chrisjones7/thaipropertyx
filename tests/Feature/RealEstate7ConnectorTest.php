<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\ApiClient;
use App\Models\Property;
use App\Models\PropertySource;
use App\Models\TaxonomyMapping;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class RealEstate7ConnectorTest extends TestCase
{
    use RefreshDatabase;

    private function createAgency(string $slug): Agency
    {
        return Agency::create([
            'name' => ucwords(str_replace('-', ' ', $slug)),
            'slug' => $slug,
            'status' => 'active',
            'verified' => false,
        ]);
    }

    private function createClient(
        Agency $agency,
        string $clientId,
        string $connectorType = 'real_estate_7'
    ): ApiClient {
        return ApiClient::create([
            'agency_id' => $agency->id,
            'name' => $clientId,
            'client_id' => $clientId,
            'secret_hash' => Hash::make('test-secret'),
            'status' => 'active',
            'connector_type' => $connectorType,
        ]);
    }

    private function headers(ApiClient $client): array
    {
        return [
            'X-TPX-Client-ID' => $client->client_id,
            'X-TPX-Secret' => 'test-secret',
            'Accept' => 'application/json',
        ];
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'external_id' => '1001',
            'external_url' => 'https://example.com/listings/1001',
            'title' => 'RE7 Test Villa',
            'description' => 'Test property for RE7 integration.',
            'property_type' => 'villa',
            'for_sale' => true,
            'for_rent' => false,
            'sale_price' => 5000000,
            'currency' => 'THB',
            'bedrooms' => 3,
            'bathrooms' => 2,
            'province' => 'Prachuap Khiri Khan',
            'district' => 'Hua Hin',
            'country' => 'Thailand',
            'status' => 'active',
            'exchange_available' => true,
        ], $overrides);
    }

    private function syncProperty(
        ApiClient $client,
        array $overrides = []
    ) {
        return $this->postJson(
            route('api.v1.properties.sync'),
            $this->payload($overrides),
            $this->headers($client)
        );
    }

    public function test_re7_can_create_property(): void
    {
        $agency = $this->createAgency('re7-agency');
        $client = $this->createClient($agency, 're7-client');

        $response = $this->syncProperty($client);

        $response->assertCreated()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('action', 'created');

        $this->assertDatabaseHas('properties', [
            'agency_id' => $agency->id,
            'title' => 'RE7 Test Villa',
        ]);

        $this->assertDatabaseHas('property_sources', [
            'agency_id' => $agency->id,
            'source_type' => 'real_estate_7',
            'external_id' => $client->id . ':' . hash('sha256', '1001'),
            'feed_name' => 'TPX Real Estate 7 Connector',
        ]);
    }

    public function test_re7_updates_existing_property_without_duplication(): void
    {
        $agency = $this->createAgency('re7-agency');
        $client = $this->createClient($agency, 're7-client');

        $this->syncProperty($client)->assertCreated();

        $originalSource = PropertySource::query()
            ->where('agency_id', $agency->id)
            ->firstOrFail();

        $this->syncProperty($client, [
            'title' => 'Updated RE7 Villa',
            'sale_price' => 5500000,
        ])->assertOk()
            ->assertJsonPath('action', 'updated');

        $this->assertSame(
            1,
            Property::query()
                ->where('agency_id', $agency->id)
                ->count()
        );

        $this->assertSame(
            1,
            PropertySource::query()
                ->where('agency_id', $agency->id)
                ->count()
        );

        $this->assertDatabaseHas('properties', [
            'id' => $originalSource->property_id,
            'title' => 'Updated RE7 Villa',
            'sale_price' => 5500000,
        ]);
    }

    public function test_re7_external_ids_are_isolated_between_websites(): void
    {
        $agency = $this->createAgency('multi-site-agency');

        $firstClient = $this->createClient(
            $agency,
            're7-website-one'
        );

        $secondClient = $this->createClient(
            $agency,
            're7-website-two'
        );

        $this->syncProperty($firstClient, [
            'title' => 'Website One Property',
        ])->assertCreated();

        $this->syncProperty($secondClient, [
            'title' => 'Website Two Property',
        ])->assertCreated();

        $this->assertSame(
            2,
            Property::query()
                ->where('agency_id', $agency->id)
                ->count()
        );

        $firstSource = PropertySource::query()
            ->where('agency_id', $agency->id)
            ->where(
                'external_id',
                $firstClient->id . ':' . hash('sha256', '1001')
            )
            ->firstOrFail();

        $secondSource = PropertySource::query()
            ->where('agency_id', $agency->id)
            ->where(
                'external_id',
                $secondClient->id . ':' . hash('sha256', '1001')
            )
            ->firstOrFail();

        $this->assertNotSame(
            $firstSource->property_id,
            $secondSource->property_id
        );
    }

    public function test_re7_uses_connector_specific_taxonomy_mapping(): void
    {
        $agency = $this->createAgency('mapping-agency');
        $client = $this->createClient($agency, 're7-client');

        TaxonomyMapping::create([
            'agency_id' => $agency->id,
            'source_type' => 'real_estate_7',
            'source_taxonomy' => 'property_type',
            'source_slug' => 'single-family',
            'target_taxonomy' => 'property_type',
            'target_id' => null,
            'target_value' => 'house',
            'active' => true,
        ]);

        $this->syncProperty($client, [
            'property_type' => 'single-family',
        ])->assertCreated();

        $this->assertDatabaseHas('properties', [
            'agency_id' => $agency->id,
            'property_type' => 'house',
        ]);
    }

    public function test_houzez_retains_original_external_id(): void
    {
        $agency = $this->createAgency('houzez-agency');

        $client = $this->createClient(
            $agency,
            'houzez-client',
            'houzez'
        );

        $this->syncProperty($client)->assertCreated();

        $this->assertDatabaseHas('property_sources', [
            'agency_id' => $agency->id,
            'source_type' => 'houzez',
            'external_id' => '1001',
            'feed_name' => 'TPX Houzez Connector',
        ]);

        $this->syncProperty($client, [
            'title' => 'Updated Houzez Property',
        ])->assertOk();

        $this->assertSame(
            1,
            Property::query()
                ->where('agency_id', $agency->id)
                ->count()
        );
    }

    public function test_houzez_and_re7_can_use_same_external_id(): void
    {
        $agency = $this->createAgency('mixed-connector-agency');

        $houzezClient = $this->createClient(
            $agency,
            'houzez-client',
            'houzez'
        );

        $re7Client = $this->createClient(
            $agency,
            're7-client'
        );

        $this->syncProperty($houzezClient, [
            'title' => 'Houzez Property',
        ])->assertCreated();

        $this->syncProperty($re7Client, [
            'title' => 'RE7 Property',
        ])->assertCreated();

        $this->assertSame(
            2,
            Property::query()
                ->where('agency_id', $agency->id)
                ->count()
        );

        $this->assertDatabaseHas('property_sources', [
            'agency_id' => $agency->id,
            'source_type' => 'houzez',
            'external_id' => '1001',
        ]);

        $this->assertDatabaseHas('property_sources', [
            'agency_id' => $agency->id,
            'source_type' => 'real_estate_7',
            'external_id' => $re7Client->id . ':' . hash('sha256', '1001'),
        ]);
    }

    public function test_re7_receives_connector_specific_syndication_fields(): void
    {
        $ownerAgency = $this->createAgency('owner-agency');
        $targetAgency = $this->createAgency('receiving-agency');

        $ownerClient = $this->createClient(
            $ownerAgency,
            'owner-client',
            'houzez'
        );

        $targetClient = $this->createClient(
            $targetAgency,
            'receiving-re7-client'
        );

        $this->syncProperty($ownerClient)->assertCreated();

        $property = Property::query()
            ->where('agency_id', $ownerAgency->id)
            ->firstOrFail();

        TaxonomyMapping::create([
            'agency_id' => $targetAgency->id,
            'source_type' => 'tpx',
            'source_taxonomy' => 'property_type',
            'source_slug' => 'villa',
            'target_taxonomy' => 'real_estate_7_property_type',
            'target_id' => null,
            'target_value' => 'single-family',
            'active' => true,
        ]);

        $this->postJson(
            route('api.v1.exchange.properties.syndicate', [
                'property' => $property,
            ]),
            [],
            $this->headers($targetClient)
        )->assertCreated();

        $response = $this->getJson(
            route('api.v1.syndications.index'),
            $this->headers($targetClient)
        );

        $response->assertOk()
            ->assertJsonPath(
                'data.data.0.property.real_estate_7_property_type',
                'single-family'
            )
            ->assertJsonPath(
                'data.data.0.property.real_estate_7_property_features',
                []
            );

        $this->assertArrayNotHasKey(
            'houzez_property_type',
            $response->json('data.data.0.property')
        );
    }

    public function test_houzez_receives_legacy_syndication_fields(): void
    {
        $ownerAgency = $this->createAgency('owner-agency');
        $targetAgency = $this->createAgency('houzez-receiver');

        $ownerClient = $this->createClient(
            $ownerAgency,
            'owner-client'
        );

        $targetClient = $this->createClient(
            $targetAgency,
            'houzez-receiver-client',
            'houzez'
        );

        $this->syncProperty($ownerClient)->assertCreated();

        $property = Property::query()
            ->where('agency_id', $ownerAgency->id)
            ->firstOrFail();

        $this->postJson(
            route('api.v1.exchange.properties.syndicate', [
                'property' => $property,
            ]),
            [],
            $this->headers($targetClient)
        )->assertCreated();

        $response = $this->getJson(
            route('api.v1.syndications.index'),
            $this->headers($targetClient)
        );

        $response->assertOk()
            ->assertJsonPath(
                'data.data.0.property.houzez_property_type',
                'villa'
            )
            ->assertJsonPath(
                'data.data.0.property.houzez_property_features',
                []
            );

        $this->assertArrayNotHasKey(
            'real_estate_7_property_type',
            $response->json('data.data.0.property')
        );
    }

    public function test_unsupported_connector_cannot_sync_properties(): void
    {
        $agency = $this->createAgency('unsupported-agency');

        $client = $this->createClient(
            $agency,
            'unsupported-client',
            'unsupported'
        );

        $this->syncProperty($client)->assertForbidden();

        $this->assertDatabaseMissing('properties', [
            'agency_id' => $agency->id,
        ]);
    }

    public function test_unsupported_connector_cannot_access_syndication_feed(): void
    {
        $agency = $this->createAgency('unsupported-agency');

        $client = $this->createClient(
            $agency,
            'unsupported-client',
            'unsupported'
        );

        $this->getJson(
            route('api.v1.syndications.index'),
            $this->headers($client)
        )->assertForbidden();
    }

    public function test_unauthenticated_connector_cannot_sync_properties(): void
    {
        $this->postJson(
            route('api.v1.properties.sync'),
            $this->payload()
        )->assertUnauthorized();
    }
}