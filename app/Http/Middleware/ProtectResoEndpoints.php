<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ProtectResoEndpoints
{
    public function handle(
        Request $request,
        Closure $next
    ): Response {
        $prefix = trim(
            (string) config('lodata.prefix', 'api/reso'),
            '/'
        );

        $path = trim(
            rawurldecode($request->path()),
            '/'
        );

        if (! str_starts_with($path, $prefix)) {
            return $next($request);
        }

        $relativePath = substr($path, strlen($prefix));

        if (
            $relativePath !== ''
            && ! str_starts_with($relativePath, '/')
        ) {
            abort(404);
        }

        $segments = explode(
            '/',
            strtolower(trim($relativePath, '/'))
        );

        if (
            in_array('_lodata', $segments, true)
            || in_array('$batch', $segments, true)
        ) {
            abort(404);
        }

        if (! in_array($request->method(), ['GET', 'HEAD'], true)) {
            return response()->json([
                'error' => 'method_not_allowed',
                'message' => 'The RESO API is read-only.',
            ], 405, [
                'Allow' => 'GET, HEAD',
            ]);
        }

        if (
            stripos(
                implode(',', $request->headers->all('prefer')),
                'respond-async'
            ) !== false
        ) {
            return response()->json([
                'error' => 'not_supported',
                'message' => 'Asynchronous requests are not supported.',
            ], 400);
        }

        return $next($request);
    }
}
