<?php

namespace App\Services\Reso;

use App\Models\ResoClient;
use Laravel\Passport\Bridge\ClientRepository;

class ResoClientRepository extends ClientRepository
{
    public function validateClient(
        string $clientIdentifier,
        ?string $clientSecret,
        ?string $grantType
    ): bool {
        if ($grantType !== 'client_credentials') {
            return false;
        }

        if (! parent::validateClient(
            $clientIdentifier,
            $clientSecret,
            $grantType
        )) {
            return false;
        }

        $resoClient = ResoClient::query()
            ->with(['agency', 'oauthClient'])
            ->where('oauth_client_id', $clientIdentifier)
            ->first();

        return $resoClient !== null
            && $resoClient->isActive()
            && $resoClient->oauthClient
                ->hasGrantType('client_credentials');
    }
}
