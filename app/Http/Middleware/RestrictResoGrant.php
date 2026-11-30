<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RestrictResoGrant
{
    public function handle(
        Request $request,
        Closure $next
    ): Response {
        $grantType = $request->request->all()['grant_type'] ?? null;

        if ($grantType !== 'client_credentials') {
            return response()->json([
                'error' => 'unsupported_grant_type',
                'error_description' =>
                    'Only the client_credentials grant is supported.',
            ], 400);
        }

        $scope = $request->request->all()['scope'] ?? null;

        if ($scope !== 'reso:read') {
            return response()->json([
                'error' => 'invalid_scope',
                'error_description' =>
                    'The reso:read scope is required.',
            ], 400);
        }

        return $next($request);
    }
}