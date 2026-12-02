<?php

namespace Tests\Feature;

use App\Http\Middleware\AuthenticateResoClient;
use App\Models\Agency;
use App\Models\Property;
use App\Models\PropertyMedia;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ResoSecurityTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as protected performDatabaseRefresh;
    }

    protected Agency $agencyA;
    protected Agency $agencyB;
    protected Property $propertyA;
    protected Property $propertyB;
    protected Property $inactiveProperty;
    protected PropertyMedia $mediaA;
    protected PropertyMedia $mediaB;
    protected User $memberA;
    protected User $memberB;

    public function refreshDatabase(): void
    {
        if (
            !app()->environment('testing') ||
            config('database.default') !== 'sqlite' ||
            config('database.connections.sqlite.database') !== ':memory:' ||
            DB::connection()->getDatabaseName() !== ':memory:'
        ) {
            throw new \RuntimeException(
                'RESO tests require an isolated SQLite in-memory database.'
            );
        }

        $this->performDatabaseRefresh();
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['lodata.streaming' => false]);

        $this->agencyA = Agency::create([
            'name' => 'RESO Test Agency A',
            'slug' => 'reso-test-agency-a',
            'status' => 'active',
        ]);

        $this->agencyB = Agency::create([
            'name' => 'RESO Test Agency B',
            'slug' => 'reso-test-agency-b',
            'status' => 'active',
        ]);

        $this->propertyA = $this->createProperty(
            $this->agencyA,
            'agency-a-property'
        );

        $this->propertyB = $this->createProperty(
            $this->agencyB,
            'agency-b-property'
        );

        $this->inactiveProperty = $this->createProperty(
            $this->agencyA,
            'inactive-property',
            'draft'
        );

        $this->mediaA = PropertyMedia::create([
            'property_id' => $this->propertyA->id,
            'media_type' => 'image',
            'url' => 'https://example.test/agency-a.jpg',
            'is_primary' => true,
        ]);

        $this->mediaB = PropertyMedia::create([
            'property_id' => $this->propertyB->id,
            'media_type' => 'image',
            'url' => 'https://example.test/agency-b.jpg',
            'is_primary' => true,
        ]);

        PropertyMedia::create([
            'property_id' => $this->inactiveProperty->id,
            'media_type' => 'image',
            'url' => 'https://example.test/inactive.jpg',
        ]);

        $this->memberA = $this->createMember(
            $this->agencyA,
            'member-a@example.test'
        );

        $this->memberB = $this->createMember(
            $this->agencyB,
            'member-b@example.test'
        );
    }

    protected function createProperty(
        Agency $agency,
        string $slug,
        string $status = 'active'
    ): Property {
        return Property::create([
            'agency_id' => $agency->id,
            'reference' => $slug,
            'title' => $slug,
            'slug' => $slug,
            'listing_type' => 'sale',
            'property_type' => 'villa',
            'price' => 5000000,
            'sale_price' => 5000000,
            'for_sale' => true,
            'for_rent' => false,
            'currency' => 'THB',
            'status' => $status,
            'country' => 'Thailand',
        ]);
    }

    protected function createMember(
        Agency $agency,
        string $email
    ): User {
        return User::create([
            'agency_id' => $agency->id,
            'name' => 'RESO Test Member',
            'email' => $email,
            'password' => 'test-only-password',
            'role' => 'agent',
            'status' => 'active',
        ]);
    }

    protected function authenticateAsAgency(Agency $agency): void
    {
        $this->app->instance(
            AuthenticateResoClient::class,
            new class($agency) {
                public function __construct(
                    protected Agency $agency
                ) {
                }

                public function handle($request, \Closure $next)
                {
                    $request->attributes->set(
                        'tpx_agency',
                        $this->agency
                    );

                    return $next($request);
                }
            }
        );
    }

    protected function entityUrl(
        string $resource,
        int|string $key
    ): string {
        return "/api/reso/{$resource}('{$key}')";
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $this->getJson('/api/reso/')->assertUnauthorized();

        $this->getJson('/api/reso/$metadata')
            ->assertUnauthorized();

        foreach (['Property', 'Media', 'Office', 'Member', 'Lookup'] as $resource) {
            $this->getJson('/api/reso/' . $resource)
                ->assertUnauthorized();
        }
    }

    public function test_invalid_bearer_token_is_rejected(): void
    {
        $this->withToken('invalid-test-token')
            ->getJson('/api/reso/Property')
            ->assertUnauthorized();
    }

    public function test_property_collection_is_agency_isolated(): void
    {
        $this->authenticateAsAgency($this->agencyA);

        $this->getJson('/api/reso/Property')
            ->assertOk()
            ->assertJsonCount(1, 'value')
            ->assertJsonPath(
                'value.0.ListingKey',
                (string) $this->propertyA->id
            );
    }

    public function test_second_agency_has_independent_access(): void
    {
        $this->authenticateAsAgency($this->agencyB);

        $this->getJson('/api/reso/Property')
            ->assertOk()
            ->assertJsonCount(1, 'value')
            ->assertJsonPath(
                'value.0.ListingKey',
                (string) $this->propertyB->id
            );
    }

    public function test_direct_property_access_is_agency_isolated(): void
    {
        $this->authenticateAsAgency($this->agencyA);

        $this->getJson(
            $this->entityUrl('Property', $this->propertyA->id)
        )->assertOk();

        $this->getJson(
            $this->entityUrl('Property', $this->propertyB->id)
        )->assertNotFound();
    }

    public function test_inactive_property_is_not_accessible(): void
    {
        $this->authenticateAsAgency($this->agencyA);

        $this->getJson(
            $this->entityUrl('Property', $this->inactiveProperty->id)
        )->assertNotFound();
    }

    public function test_property_filter_cannot_bypass_agency_scope(): void
    {
        $this->authenticateAsAgency($this->agencyA);

        $filter = rawurlencode(
            "ListingKey eq '{$this->propertyB->id}'"
        );

        $this->getJson('/api/reso/Property?$filter=' . $filter)
            ->assertOk()
            ->assertJsonCount(0, 'value');
    }

    public function test_property_count_is_agency_isolated(): void
    {
        $this->authenticateAsAgency($this->agencyA);

        $this->getJson('/api/reso/Property?$count=true')
            ->assertOk()
            ->assertJsonFragment(['@odata.count' => 1])
            ->assertJsonCount(1, 'value');

        $response = $this->get('/api/reso/Property/$count');

        $response->assertOk();

        $this->assertSame(
            '1',
            trim($response->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse ? $response->streamedContent() : $response->getContent())
        );
    }

    public function test_media_collection_is_agency_isolated(): void
    {
        $this->authenticateAsAgency($this->agencyA);

        $this->getJson('/api/reso/Media')
            ->assertOk()
            ->assertJsonCount(1, 'value')
            ->assertJsonPath(
                'value.0.MediaKey',
                (string) $this->mediaA->id
            );
    }

    public function test_direct_media_access_is_agency_isolated(): void
    {
        $this->authenticateAsAgency($this->agencyA);

        $this->getJson(
            $this->entityUrl('Media', $this->mediaA->id)
        )->assertOk();

        $this->getJson(
            $this->entityUrl('Media', $this->mediaB->id)
        )->assertNotFound();
    }

    public function test_media_navigation_is_agency_isolated(): void
    {
        $this->authenticateAsAgency($this->agencyA);

        $this->getJson(
            $this->entityUrl('Property', $this->propertyA->id)
            . '/Media'
        )
            ->assertOk()
            ->assertJsonCount(1, 'value')
            ->assertJsonPath(
                'value.0.MediaKey',
                (string) $this->mediaA->id
            );

        $this->getJson(
            $this->entityUrl('Property', $this->propertyB->id)
            . '/Media'
        )->assertNotFound();
    }

    public function test_media_expansion_is_agency_isolated(): void
    {
        $this->authenticateAsAgency($this->agencyA);

        $this->getJson('/api/reso/Property?$expand=Media')
            ->assertOk()
            ->assertJsonCount(1, 'value')
            ->assertJsonCount(1, 'value.0.Media')
            ->assertJsonPath(
                'value.0.Media.0.MediaKey',
                (string) $this->mediaA->id
            );
    }

    public function test_office_collection_is_agency_isolated(): void
    {
        $this->authenticateAsAgency($this->agencyA);

        $this->getJson('/api/reso/Office')
            ->assertOk()
            ->assertJsonCount(1, 'value')
            ->assertJsonPath(
                'value.0.OfficeKey',
                (string) $this->agencyA->id
            );

        $this->getJson(
            $this->entityUrl('Office', $this->agencyB->id)
        )->assertNotFound();
    }

    public function test_member_collection_is_agency_isolated(): void
    {
        $this->authenticateAsAgency($this->agencyA);

        $this->getJson('/api/reso/Member')
            ->assertOk()
            ->assertJsonCount(1, 'value')
            ->assertJsonPath(
                'value.0.MemberKey',
                (string) $this->memberA->id
            );

        $this->getJson(
            $this->entityUrl('Member', $this->memberB->id)
        )->assertNotFound();
    }

    public function test_lookup_resource_is_available(): void
    {
        $this->authenticateAsAgency($this->agencyA);

        $this->getJson('/api/reso/Lookup?$count=true')
            ->assertOk()
            ->assertJsonFragment(['@odata.count' => 34])
            ->assertJsonCount(34, 'value');
    }

    public function test_write_requests_are_rejected(): void
    {
        $this->authenticateAsAgency($this->agencyA);

        $url = $this->entityUrl(
            'Property',
            $this->propertyA->id
        );

        $this->postJson('/api/reso/Property', [])
            ->assertStatus(405);

        $this->patchJson($url, [
            'ListPrice' => 1,
        ])->assertStatus(405);

        $this->deleteJson($url)
            ->assertStatus(405);

        $this->assertDatabaseHas('properties', [
            'id' => $this->propertyA->id,
            'sale_price' => 5000000,
        ]);
    }

    public function test_batch_requests_are_blocked(): void
    {
        $this->authenticateAsAgency($this->agencyA);

        $this->postJson('/api/reso/$batch', [])
            ->assertNotFound();
    }

    public function test_async_requests_are_blocked(): void
    {
        $this->authenticateAsAgency($this->agencyA);

        $this->withHeader('Prefer', 'respond-async')
            ->getJson('/api/reso/Property')
            ->assertStatus(400);
    }

    public function test_listing_keys_match_authorised_resources(): void
    {
        $this->propertyA->update(['assigned_user_id' => $this->memberA->id]);
        $this->authenticateAsAgency($this->agencyA);

        $this->getJson($this->entityUrl('Property', $this->propertyA->id))
            ->assertOk()
            ->assertJsonPath('ListOfficeKey', (string) $this->agencyA->id)
            ->assertJsonPath('ListAgentKey', (string) $this->memberA->id);
    }

    public function test_office_and_member_navigation(): void
    {
        $this->propertyA->update(['assigned_user_id' => $this->memberA->id]);
        $this->authenticateAsAgency($this->agencyA);
        $url = $this->entityUrl('Property', $this->propertyA->id);

        $this->getJson($url . '/ListOffice')->assertOk()
            ->assertJsonPath('OfficeKey', (string) $this->agencyA->id);
        $this->getJson($url . '/ListAgent')->assertOk()
            ->assertJsonPath('MemberKey', (string) $this->memberA->id);

        foreach (['ListOffice', 'ListAgent'] as $navigation) {
            $this->getJson($this->entityUrl('Property', $this->propertyB->id) . '/' . $navigation)
                ->assertNotFound();
        }
    }

    public function test_office_and_member_expansion(): void
    {
        $this->propertyA->update(['assigned_user_id' => $this->memberA->id]);
        $this->authenticateAsAgency($this->agencyA);

        $response = $this->getJson('/api/reso/Property?$expand=ListOffice,ListAgent');

        $response->assertOk()
            ->assertJsonCount(1, 'value')
            ->assertJsonPath('value.0.ListOffice.OfficeKey', (string) $this->agencyA->id)
            ->assertJsonPath('value.0.ListAgent.MemberKey', (string) $this->memberA->id);
    }

    public function test_selected_property_fields_preserve_relationship_expansion(): void
    {
        $this->propertyA->update(['assigned_user_id' => $this->memberA->id]);
        $this->authenticateAsAgency($this->agencyA);

        $this->getJson('/api/reso/Property?$select=ListingKey&$expand=ListOffice,ListAgent,Media')
            ->assertOk()
            ->assertJsonCount(1, 'value')
            ->assertJsonPath('value.0.ListingKey', (string) $this->propertyA->id)
            ->assertJsonPath('value.0.ListOffice.OfficeKey', (string) $this->agencyA->id)
            ->assertJsonPath('value.0.ListAgent.MemberKey', (string) $this->memberA->id)
            ->assertJsonCount(1, 'value.0.Media')
            ->assertJsonPath('value.0.Media.0.MediaKey', (string) $this->mediaA->id)
            ->assertJsonMissingPath('value.0.assigned_user_id')
            ->assertJsonMissingPath('value.0.agency_id');
    }

    public function test_selected_property_fields_cannot_expose_cross_agency_agent(): void
    {
        $this->propertyA->update(['assigned_user_id' => $this->memberB->id]);
        $this->authenticateAsAgency($this->agencyA);

        $this->getJson('/api/reso/Property?$select=ListingKey,ListAgentKey&$expand=ListOffice,ListAgent')
            ->assertOk()
            ->assertJsonCount(1, 'value')
            ->assertJsonStructure(['value' => [['ListAgentKey', 'ListAgent']]])
            ->assertJsonPath('value.0.ListAgentKey', null)
            ->assertJsonPath('value.0.ListAgent', null)
            ->assertJsonPath('value.0.ListOffice.OfficeKey', (string) $this->agencyA->id)
            ->assertJsonMissingPath('value.0.assigned_user_id');
    }

    protected function assertAssignedAgentHidden(): void
    {
        $this->authenticateAsAgency($this->agencyA);
        $url = $this->entityUrl('Property', $this->propertyA->id);

        $this->getJson($url)->assertOk()
            ->assertJsonStructure(['ListAgentKey'])
            ->assertJsonPath('ListAgentKey', null);

        $this->getJson('/api/reso/Property?$expand=ListAgent')->assertOk()
            ->assertJsonStructure(['value' => [['ListAgent']]])
            ->assertJsonPath('value.0.ListAgent', null);

        $response = $this->getJson($url . '/ListAgent');
        $this->assertContains($response->getStatusCode(), [204, 404]);
    }

    public function test_cross_agency_assigned_agent_is_hidden(): void
    {
        $this->propertyA->update(['assigned_user_id' => $this->memberB->id]);
        $this->assertAssignedAgentHidden();
    }

    public function test_inactive_assigned_agent_is_hidden(): void
    {
        $this->memberA->update(['status' => 'suspended']);
        $this->propertyA->update(['assigned_user_id' => $this->memberA->id]);
        $this->assertAssignedAgentHidden();
    }

    public function test_admin_assigned_agent_is_hidden(): void
    {
        $this->memberA->update(['role' => 'agency_admin']);
        $this->propertyA->update(['assigned_user_id' => $this->memberA->id]);
        $this->assertAssignedAgentHidden();
    }

    public function test_unassigned_agent_is_null(): void
    {
        $this->propertyA->update(['assigned_user_id' => null]);
        $this->assertAssignedAgentHidden();
    }

    public function test_media_counts_exclude_empty_urls(): void
    {
        PropertyMedia::create([
            'property_id' => $this->propertyA->id,
            'media_type' => 'image',
            'url' => '',
        ]);

        $this->authenticateAsAgency($this->agencyA);
        $navigation = $this->entityUrl('Property', $this->propertyA->id) . '/Media';

        foreach (['/api/reso/Media', $navigation] as $url) {
            $this->getJson($url . '?$count=true')
                ->assertOk()
                ->assertJsonFragment(['@odata.count' => 1])
                ->assertJsonCount(1, 'value');

            $this->assertMediaCount($url . '/$count', '1');
        }
    }

    public function test_media_navigation_count_respects_filter_and_agency(): void
    {
        $this->authenticateAsAgency($this->agencyA);
        $url = $this->entityUrl('Property', $this->propertyA->id) . '/Media';
        $filter = rawurlencode("MediaCategory eq 'Photo'");
        $this->assertMediaCount($url . '/$count?$filter=' . $filter, '1');
        $filter = rawurlencode("MediaKey eq '{$this->mediaB->id}'");
        $this->assertMediaCount($url . '/$count?$filter=' . $filter, '0');

        foreach ([$this->propertyB, $this->inactiveProperty] as $property) {
            $this->get($this->entityUrl('Property', $property->id) . '/Media/$count')
                ->assertNotFound();
        }
    }

    protected function assertMediaCount(string $url, string $expected): void
    {
        $response = $this->get($url);
        $response->assertOk();
        $this->assertSame($expected, trim(
            $response->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse
                ? $response->streamedContent()
                : $response->getContent()
        ));
    }

    public function test_search_is_rejected_across_all_resources(): void
    {
        $this->authenticateAsAgency($this->agencyA);
        foreach (['Property', 'Media', 'Office', 'Member', 'Lookup'] as $resource) {
            $this->getJson('/api/reso/' . $resource . '?$search=villa')
                ->assertStatus(400)
                ->assertJsonPath('error.code', 'not_supported');
        }
    }

    public function test_search_shorthand_and_case_variants_are_rejected(): void
    {
        $this->authenticateAsAgency($this->agencyA);
        foreach (['search', '$SEARCH', '%24search'] as $option) {
            $this->getJson('/api/reso/Property?' . $option . '=villa')
                ->assertStatus(400)
                ->assertJsonPath('error.code', 'not_supported');
        }
    }

    public function test_nested_media_search_is_rejected(): void
    {
        $this->authenticateAsAgency($this->agencyA);
        $this->getJson('/api/reso/Property?$expand=' . rawurlencode('Media($search=photo)'))
            ->assertStatus(400);
    }

    public function test_filter_remains_available_without_search(): void
    {
        $this->authenticateAsAgency($this->agencyA);
        $filter = rawurlencode("ListingKey eq '{$this->propertyA->id}'");
        $this->getJson('/api/reso/Property?$filter=' . $filter)
            ->assertOk()
            ->assertJsonCount(1, 'value')
            ->assertJsonPath('value.0.ListingKey', (string) $this->propertyA->id);
    }

    public function test_metadata_disables_search_for_all_resources(): void
    {
        $this->authenticateAsAgency($this->agencyA);
        $response = $this->get('/api/reso/$metadata', ['Accept' => 'application/xml']);
        $response->assertOk();
        $content = $response->baseResponse instanceof \Symfony\Component\HttpFoundation\StreamedResponse
            ? $response->streamedContent()
            : $response->getContent();
        $xml = new \DOMDocument();
        $this->assertTrue($xml->loadXML($content));
        $xpath = new \DOMXPath($xml);
        $xpath->registerNamespace('edm', 'http://docs.oasis-open.org/odata/ns/edm');
        foreach (['Property', 'Media', 'Office', 'Member', 'Lookup'] as $resource) {
            $query = "//edm:EntitySet[@Name='{$resource}']/edm:Annotation[@Term='Org.OData.Capabilities.V1.SearchRestrictions']/edm:Record/edm:PropertyValue[@Property='Searchable']/@Bool";
            $this->assertSame('false', $xpath->evaluate('string(' . $query . ')'), $resource);
        }
    }

    public function test_pagination_respects_zero_top(): void
    {
        $this->authenticateAsAgency($this->agencyA);
        $response = $this->getJson('/api/reso/Lookup?$top=0')
            ->assertOk()->assertJsonCount(0, 'value');
        $this->assertArrayNotHasKey('@odata.nextLink', $response->json());
    }

    public function test_pagination_respects_single_top(): void
    {
        $this->authenticateAsAgency($this->agencyA);
        $response = $this->getJson('/api/reso/Lookup?$top=1')
            ->assertOk()->assertJsonCount(1, 'value');
        $this->assertArrayNotHasKey('@odata.nextLink', $response->json());
    }

    public function test_pagination_preserves_remaining_top(): void
    {
        $this->authenticateAsAgency($this->agencyA);
        config(['lodata.pagination.max' => 5, 'lodata.pagination.default' => 5]);
        $response = $this->getJson('/api/reso/Lookup?$top=8&$orderby=LookupKey')
            ->assertOk()->assertJsonCount(5, 'value');
        $payload = $response->json();
        $this->assertArrayHasKey('@odata.nextLink', $payload);
        $nextLink = $payload['@odata.nextLink'];
        parse_str(parse_url($nextLink, PHP_URL_QUERY), $parameters);
        $this->assertSame('3', (string) ($parameters['$top'] ?? $parameters['top'] ?? ''));
        $secondPage = $this->getJson($nextLink)->assertOk()->assertJsonCount(3, 'value');
        $this->assertArrayNotHasKey('@odata.nextLink', $secondPage->json());
        $keys = array_merge(array_column($payload['value'], 'LookupKey'), array_column($secondPage->json('value'), 'LookupKey'));
        $this->assertCount(8, array_unique($keys));
    }

    public function test_pagination_without_explicit_top(): void
    {
        $this->authenticateAsAgency($this->agencyA);
        config(['lodata.pagination.max' => 5, 'lodata.pagination.default' => 5]);
        $response = $this->getJson('/api/reso/Lookup?$orderby=LookupKey')
            ->assertOk()->assertJsonCount(5, 'value');
        $payload = $response->json();
        $this->assertArrayHasKey('@odata.nextLink', $payload);
        parse_str(parse_url($payload['@odata.nextLink'], PHP_URL_QUERY), $parameters);
        $this->assertArrayNotHasKey('$top', $parameters);
        $this->assertArrayNotHasKey('top', $parameters);
        $secondPage = $this->getJson($payload['@odata.nextLink'])->assertOk()->assertJsonCount(5, 'value');
        $this->assertCount(10, array_unique(array_merge(array_column($payload['value'], 'LookupKey'), array_column($secondPage->json('value'), 'LookupKey'))));
    }

    public function test_pagination_preserves_agency_isolation(): void
    {
        $this->authenticateAsAgency($this->agencyA);
        $property2 = $this->createProperty($this->agencyA, 'pagination-a-2');
        $property3 = $this->createProperty($this->agencyA, 'pagination-a-3');
        config(['lodata.pagination.max' => 2, 'lodata.pagination.default' => 2]);
        $response = $this->getJson('/api/reso/Property?$orderby=ListingKey')
            ->assertOk()->assertJsonCount(2, 'value');
        $payload = $response->json();
        $this->assertArrayHasKey('@odata.nextLink', $payload);
        $secondPage = $this->getJson($payload['@odata.nextLink'])->assertOk()->assertJsonCount(1, 'value');
        $keys = array_merge(array_column($payload['value'], 'ListingKey'), array_column($secondPage->json('value'), 'ListingKey'));
        $this->assertEqualsCanonicalizing([(string) $this->propertyA->id, (string) $property2->id, (string) $property3->id], $keys);
        $this->assertArrayNotHasKey('@odata.nextLink', $secondPage->json());
    }

    public function test_compact_negation_filter_is_supported(): void
    {
        $this->authenticateAsAgency($this->agencyA);
        $filter = rawurlencode("not(ListingKey eq '{$this->propertyB->id}')");
        $this->getJson('/api/reso/Property?$filter=' . $filter)
            ->assertOk()->assertJsonCount(1, 'value')
            ->assertJsonPath('value.0.ListingKey', (string) $this->propertyA->id);
    }

    public function test_standard_negation_filter_is_supported(): void
    {
        $this->authenticateAsAgency($this->agencyA);
        $filter = rawurlencode("not (ListingKey eq '{$this->propertyB->id}')");
        $this->getJson('/api/reso/Property?$filter=' . $filter)
            ->assertOk()->assertJsonCount(1, 'value')
            ->assertJsonPath('value.0.ListingKey', (string) $this->propertyA->id);
    }

    public function test_filter_normalisation_preserves_quoted_literals(): void
    {
        $this->propertyA->update(['reference' => 'literal-not(value)']);
        $this->authenticateAsAgency($this->agencyA);
        $filter = rawurlencode("ListingId eq 'literal-not(value)'");
        $this->getJson('/api/reso/Property?$filter=' . $filter)
            ->assertOk()->assertJsonCount(1, 'value')
            ->assertJsonPath('value.0.ListingKey', (string) $this->propertyA->id);
    }

    public function test_negation_filter_cannot_bypass_agency_scope(): void
    {
        $this->authenticateAsAgency($this->agencyA);
        $filter = rawurlencode("not(ListingKey eq '{$this->propertyA->id}')");
        $this->getJson('/api/reso/Property?$filter=' . $filter)
            ->assertOk()->assertJsonCount(0, 'value');
    }
    public function test_geographical_lookup_collection_is_agency_isolated(): void
    {
        $this->propertyA->update(['district' => 'Hua Hin', 'province' => 'Prachuap Khiri Khan']);
        $this->propertyB->update(['district' => 'Chiang Mai', 'province' => 'Chiang Mai']);
        $this->inactiveProperty->update(['district' => 'Inactive City']);
        $this->agencyA->update(['province' => 'Bangkok']);
        $this->agencyB->update(['province' => 'Phuket']);
        $this->authenticateAsAgency($this->agencyA);

        $response = $this->getJson('/api/reso/Lookup?$count=true')->assertOk();
        $keys = array_column($response->json('value'), 'LookupKey');
        foreach (['City:Hua Hin', 'StateOrProvince:Prachuap Khiri Khan', 'StateOrProvince:Bangkok', 'Country:Thailand'] as $key) {
            $this->assertContains($key, $keys);
        }
        foreach (['City:Chiang Mai', 'StateOrProvince:Chiang Mai', 'StateOrProvince:Phuket', 'City:Inactive City'] as $key) {
            $this->assertNotContains($key, $keys);
        }
        $response->assertJsonFragment(['@odata.count' => 37])->assertJsonCount(37, 'value');
    }

    public function test_geographical_lookup_direct_access_is_agency_isolated(): void
    {
        $this->propertyA->update(['district' => 'Hua Hin']);
        $this->propertyB->update(['district' => 'Chiang Mai']);
        $this->inactiveProperty->update(['district' => 'Inactive City']);
        $this->authenticateAsAgency($this->agencyA);
        $this->getJson($this->entityUrl('Lookup', 'City:Hua%20Hin'))
            ->assertOk()->assertJsonPath('LookupValue', 'Hua Hin');
        foreach (['City:Chiang%20Mai', 'City:Inactive%20City'] as $key) {
            $this->getJson($this->entityUrl('Lookup', $key))->assertNotFound();
        }
        $this->assertMediaCount('/api/reso/Lookup/$count?$filter=' . rawurlencode("LookupValue eq 'Chiang Mai'"), '0');
    }

    public function test_geographical_lookup_deduplicates_and_uses_latest_source_timestamp(): void
    {
        $this->propertyA->update(['district' => 'Hua Hin', 'updated_at' => '2026-11-01 00:00:00']);
        $duplicate = $this->createProperty($this->agencyA, 'duplicate-location');
        $duplicate->update(['district' => 'Hua Hin', 'updated_at' => '2026-11-02 00:00:00']);
        $this->authenticateAsAgency($this->agencyA);
        $filter = rawurlencode("LookupKey eq 'City:Hua Hin'");
        $response = $this->getJson('/api/reso/Lookup?$count=true&$filter=' . $filter)
            ->assertOk()->assertJsonCount(1, 'value')
            ->assertJsonFragment(['@odata.count' => 1]);
        $this->assertSame(
            $duplicate->fresh()->updated_at->getTimestamp(),
            strtotime($response->json('value.0.ModificationTimestamp'))
        );
    }

    public function test_second_agency_has_independent_geographical_lookups(): void
    {
        $this->propertyA->update(['district' => 'Hua Hin']);
        $this->propertyB->update(['district' => 'Chiang Mai']);
        $this->authenticateAsAgency($this->agencyB);
        $response = $this->getJson('/api/reso/Lookup?$filter=' . rawurlencode("LookupName eq 'City'"))
            ->assertOk()->assertJsonCount(1, 'value');
        $response->assertJsonPath('value.0.LookupValue', 'Chiang Mai');
    }

    public function test_property_lifecycle_statuses_are_mapped_and_isolated(): void
    {
        $this->authenticateAsAgency($this->agencyA);
        $expected = [(string) $this->propertyA->id => 'Active'];
        foreach (['paused' => 'Hold', 'sold' => 'Closed', 'rented' => 'Closed', 'withdrawn' => 'Withdrawn', 'expired' => 'Expired'] as $status => $mapped) {
            $property = $this->createProperty($this->agencyA, 'lifecycle-a-' . $status, $status);
            $expected[(string) $property->id] = $mapped;
            $foreign = $this->createProperty($this->agencyB, 'lifecycle-b-' . $status, $status);
            $this->getJson($this->entityUrl('Property', $foreign->id))->assertNotFound();
            $this->getJson($this->entityUrl('Property', $property->id))->assertOk()->assertJsonPath('StandardStatus', $mapped);
        }
        $response = $this->getJson('/api/reso/Property?$count=true')->assertOk()->assertJsonCount(6, 'value')->assertJsonFragment(['@odata.count' => 6]);
        $this->assertEquals($expected, array_column($response->json('value'), 'StandardStatus', 'ListingKey'));
    }

    public function test_property_status_transitions_remain_visible(): void
    {
        $this->authenticateAsAgency($this->agencyA);
        $url = $this->entityUrl('Property', $this->propertyA->id);
        $this->getJson($url)->assertOk()->assertJsonPath('StandardStatus', 'Active');
        foreach (['withdrawn' => 'Withdrawn', 'sold' => 'Closed'] as $status => $mapped) {
            $this->propertyA->update(['status' => $status]);
            $this->getJson($url)->assertOk()->assertJsonPath('StandardStatus', $mapped);
            $filter = rawurlencode("StandardStatus eq '{$mapped}'");
            $this->getJson('/api/reso/Property?$filter=' . $filter)->assertOk()->assertJsonCount(1, 'value')->assertJsonPath('value.0.ListingKey', (string) $this->propertyA->id);
        }
    }

    public function test_draft_and_pending_properties_and_media_are_excluded(): void
    {
        $this->authenticateAsAgency($this->agencyA);
        $pending = $this->createProperty($this->agencyA, 'pending-lifecycle', 'pending');
        foreach ([$this->inactiveProperty, $pending] as $property) {
            $media = PropertyMedia::create(['property_id' => $property->id, 'media_type' => 'image', 'url' => 'https://example.test/hidden-' . $property->id . '.jpg']);
            $this->getJson($this->entityUrl('Property', $property->id))->assertNotFound();
            $this->getJson($this->entityUrl('Media', $media->id))->assertNotFound();
            $this->getJson($this->entityUrl('Property', $property->id) . '/Media')->assertNotFound();
        }
        $this->getJson('/api/reso/Property')->assertOk()->assertJsonCount(1, 'value');
        $this->getJson('/api/reso/Media')->assertOk()->assertJsonCount(1, 'value');
    }

    public function test_historical_media_remains_visible_only_to_own_agency(): void
    {
        $this->authenticateAsAgency($this->agencyA);
        $this->propertyB->update(['status' => 'sold']);
        foreach (['paused', 'sold', 'rented', 'withdrawn', 'expired'] as $status) {
            $this->propertyA->update(['status' => $status]);
            $this->getJson('/api/reso/Media')->assertOk()->assertJsonCount(1, 'value')->assertJsonPath('value.0.MediaKey', (string) $this->mediaA->id);
            $this->getJson($this->entityUrl('Media', $this->mediaA->id))->assertOk();
            $this->getJson($this->entityUrl('Media', $this->mediaB->id))->assertNotFound();
            $this->getJson($this->entityUrl('Property', $this->propertyA->id) . '/Media')->assertOk()->assertJsonCount(1, 'value');
            $this->getJson('/api/reso/Property?$expand=Media')->assertOk()->assertJsonCount(1, 'value')->assertJsonPath('value.0.Media.0.MediaKey', (string) $this->mediaA->id);
            $this->assertMediaCount($this->entityUrl('Property', $this->propertyA->id) . '/Media/$count', '1');
        }
    }

    public function test_historical_geographical_lookups_respect_agency_and_status(): void
    {
        $this->authenticateAsAgency($this->agencyA);
        $this->propertyA->update(['district' => 'Historical City', 'province' => 'Historical Province']);
        $this->propertyB->update(['district' => 'Foreign City', 'status' => 'withdrawn']);
        $this->inactiveProperty->update(['district' => 'Draft City']);
        $pending = $this->createProperty($this->agencyA, 'pending-geography', 'pending');
        $pending->update(['district' => 'Pending City']);
        foreach (['paused', 'sold', 'rented', 'withdrawn', 'expired'] as $status) {
            $this->propertyA->update(['status' => $status]);
            $response = $this->getJson('/api/reso/Lookup')->assertOk();
            $keys = array_column($response->json('value'), 'LookupKey');
            $this->assertContains('City:Historical City', $keys);
            $this->assertContains('StateOrProvince:Historical Province', $keys);
            foreach (['City:Foreign City', 'City:Draft City', 'City:Pending City'] as $key) {
                $this->assertNotContains($key, $keys);
            }
            $this->getJson($this->entityUrl('Lookup', 'City:Historical%20City'))->assertOk()->assertJsonPath('LookupValue', 'Historical City');
        }
    }
}
