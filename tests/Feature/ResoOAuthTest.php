<?php

namespace Tests\Feature;

use App\Models\Agency;
use App\Models\ResoClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Client;
use Laravel\Passport\ClientRepository;
use Tests\TestCase;

class ResoOAuthTest extends TestCase
{
    use RefreshDatabase {
        refreshDatabase as protected performDatabaseRefresh;
    }

    protected Agency $agency;
    protected Client $oauthClient;
    protected ResoClient $resoClient;
    protected string $clientSecret;

    public function refreshDatabase(): void
    {
        if (
            !app()->environment('testing') ||
            config('database.default') !== 'sqlite' ||
            config('database.connections.sqlite.database') !== ':memory:' ||
            DB::connection()->getDatabaseName() !== ':memory:'
        ) {
            throw new \RuntimeException(
                'RESO OAuth tests require an isolated SQLite in-memory database.'
            );
        }

        $this->performDatabaseRefresh();
    }

    protected function setUp(): void
    {
        parent::setUp();

        config(['lodata.streaming' => false]);

        $this->agency = Agency::create([
            'name' => 'RESO OAuth Test Agency',
            'slug' => 'reso-oauth-test-agency',
            'status' => 'active',
        ]);

        $this->oauthClient = app(ClientRepository::class)
            ->createClientCredentialsGrantClient(
                'RESO Automated OAuth Test'
            );

        $this->clientSecret = $this->oauthClient->plainSecret;

        $this->resoClient = ResoClient::create([
            'agency_id' => $this->agency->id,
            'oauth_client_id' => $this->oauthClient->id,
            'status' => 'active',
        ]);
    }

    protected function requestToken(array $overrides = [])
    {
        return $this->postJson('/oauth/token', array_merge([
            'grant_type' => 'client_credentials',
            'client_id' => $this->oauthClient->id,
            'client_secret' => $this->clientSecret,
            'scope' => 'reso:read',
        ], $overrides));
    }

    protected function issueToken(): string
    {
        $response = $this->requestToken();

        $response->assertOk()
            ->assertJsonStructure([
                'token_type',
                'expires_in',
                'access_token',
            ]);

        $this->assertSame(
            'bearer',
            strtolower($response->json('token_type'))
        );

        $this->assertSame(
            3600,
            $response->json('expires_in')
        );

        return $response->json('access_token');
    }

    public function test_valid_credentials_issue_access_token(): void
    {
        $token = $this->issueToken();

        $this->assertNotEmpty($token);
    }

    public function test_valid_token_grants_resource_access(): void
    {
        $token = $this->issueToken();

        $this->withToken($token)
            ->getJson('/api/reso/Office')
            ->assertOk()
            ->assertJsonCount(1, 'value')
            ->assertJsonPath(
                'value.0.OfficeKey',
                (string) $this->agency->id
            );
    }

    public function test_invalid_client_secret_is_rejected(): void
    {
        $this->requestToken([
            'client_secret' => 'invalid-test-secret',
        ])->assertUnauthorized();
    }

    public function test_invalid_scope_is_rejected(): void
    {
        $this->requestToken([
            'scope' => 'invalid:scope',
        ])->assertStatus(400);
    }

    public function test_unsupported_grant_is_rejected(): void
    {
        $this->requestToken([
            'grant_type' => 'password',
        ])->assertStatus(400);
    }

    public function test_unregistered_oauth_client_is_rejected(): void
    {
        $client = app(ClientRepository::class)
            ->createClientCredentialsGrantClient(
                'Unregistered OAuth Test Client'
            );

        $this->requestToken([
            'client_id' => $client->id,
            'client_secret' => $client->plainSecret,
        ])->assertUnauthorized();
    }

    public function test_suspended_reso_client_cannot_issue_token(): void
    {
        $this->resoClient->update([
            'status' => 'suspended',
        ]);

        $this->requestToken()
            ->assertUnauthorized();
    }

    public function test_suspended_reso_client_loses_existing_access(): void
    {
        $token = $this->issueToken();

        $this->resoClient->update([
            'status' => 'suspended',
        ]);

        $this->withToken($token)
            ->getJson('/api/reso/Property')
            ->assertForbidden();
    }

    public function test_reactivated_client_regains_existing_access(): void
    {
        $token = $this->issueToken();

        $this->resoClient->update([
            'status' => 'suspended',
        ]);

        $this->withToken($token)
            ->getJson('/api/reso/Property')
            ->assertForbidden();

        $this->resoClient->update([
            'status' => 'active',
        ]);

        $this->withToken($token)
            ->getJson('/api/reso/Property')
            ->assertOk();
    }

    public function test_suspended_agency_cannot_issue_token(): void
    {
        $this->agency->update([
            'status' => 'suspended',
        ]);

        $this->requestToken()
            ->assertUnauthorized();
    }

    public function test_suspended_agency_loses_existing_access(): void
    {
        $token = $this->issueToken();

        $this->agency->update([
            'status' => 'suspended',
        ]);

        $this->withToken($token)
            ->getJson('/api/reso/Office')
            ->assertForbidden();
    }

    public function test_expired_client_cannot_issue_token(): void
    {
        $this->resoClient->update([
            'expires_at' => now()->subMinute(),
        ]);

        $this->requestToken()
            ->assertUnauthorized();
    }

    public function test_expired_client_loses_existing_access(): void
    {
        $token = $this->issueToken();

        $this->resoClient->update([
            'expires_at' => now()->subMinute(),
        ]);

        $this->withToken($token)
            ->getJson('/api/reso/Property')
            ->assertForbidden();
    }

    public function test_revoked_oauth_client_cannot_issue_token(): void
    {
        $this->oauthClient->forceFill([
            'revoked' => true,
        ])->save();

        $this->requestToken()
            ->assertUnauthorized();
    }

    public function test_revoked_oauth_client_loses_existing_access(): void
    {
        $token = $this->issueToken();

        $this->oauthClient->forceFill([
            'revoked' => true,
        ])->save();

        $this->withToken($token)
            ->getJson('/api/reso/Property')
            ->assertForbidden();
    }

    public function test_revoked_access_token_is_rejected(): void
    {
        $token = $this->issueToken();

        DB::table('oauth_access_tokens')
            ->where('client_id', $this->oauthClient->id)
            ->update([
                'revoked' => true,
            ]);

        $this->withToken($token)
            ->getJson('/api/reso/Property')
            ->assertUnauthorized();
    }

    public function test_revoked_reso_client_loses_existing_access(): void
    {
        $token = $this->issueToken();

        $this->resoClient->update([
            'status' => 'revoked',
        ]);

        $this->withToken($token)
            ->getJson('/api/reso/Property')
            ->assertForbidden();
    }
}