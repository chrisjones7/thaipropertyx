<?php

namespace App\Http\Middleware;

use App\Models\ResoClient;
use Closure;
use Illuminate\Http\Request;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\ResourceServer;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;

class AuthenticateResoClient
{
    public function __construct(
        protected ResourceServer $server,
    ) {}

    public function handle(
        Request $request,
        Closure $next
    ): Response {
        try {
            $psrRequest = (new PsrHttpFactory)
                ->createRequest($request);

            $psrRequest = $this->server
                ->validateAuthenticatedRequest($psrRequest);
        } catch (OAuthServerException $exception) {
            return response()->json([
                'error' => 'invalid_token',
                'message' => 'A valid access token is required.',
            ], 401, [
                'WWW-Authenticate' => 'Bearer',
            ]);
        }

        $clientId = $psrRequest->getAttribute('oauth_client_id');
        $userId = $psrRequest->getAttribute('oauth_user_id');
        $scopes = $psrRequest->getAttribute('oauth_scopes', []);

        if (
            ! is_string($clientId)
            || $clientId === ''
            || ($userId !== null && $userId !== $clientId)
        ) {
            return response()->json([
                'error' => 'invalid_token',
                'message' => 'A client credentials token is required.',
            ], 401);
        }

        if (! in_array('reso:read', $scopes, true)) {
            return response()->json([
                'error' => 'insufficient_scope',
                'message' => 'The reso:read scope is required.',
            ], 403);
        }

        $resoClient = ResoClient::query()
            ->with(['agency', 'oauthClient'])
            ->where('oauth_client_id', $clientId)
            ->first();

        if (
            ! $resoClient
            || ! $resoClient->isActive()
            || ! $resoClient->oauthClient
                ->hasGrantType('client_credentials')
        ) {
            return response()->json([
                'error' => 'access_denied',
                'message' => 'The RESO client is not authorized.',
            ], 403);
        }

        $request->attributes->set('reso_client', $resoClient);
        $request->attributes->set('tpx_agency', $resoClient->agency);

        return $next($request);
    }
}
