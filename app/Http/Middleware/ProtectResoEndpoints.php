<?php

namespace App\Http\Middleware;

use Closure;
use Flat3\Lodata\Expression\Lexer;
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

        try {
            $containsSearch = $this->containsSearchOption(
                $request->query()
            );
        } catch (\Exception $exception) {
            return response()->json([
                'error' => [
                    'code' => 'invalid_query',
                    'message' => 'Invalid OData query options.',
                ],
            ], 400);
        }

        if ($containsSearch) {
            return response()->json([
                'error' => [
                    'code' => 'not_supported',
                    'message' => 'The $search query option is not supported. Use $filter instead.',
                ],
            ], 400);
        }

        $this->normaliseFilterOptions($request);

        return $next($request);
    }

    protected function normaliseFilterOptions(
        Request $request
    ): void {
        foreach ($request->query() as $name => $value) {
            if (! in_array(
                strtolower((string) $name),
                ['$filter', 'filter'],
                true
            )) {
                continue;
            }

            if (! is_string($value)) {
                continue;
            }

            $normalised = $this->normaliseFilter($value);

            if ($normalised !== $value) {
                $request->query->set($name, $normalised);
            }
        }
    }

    protected function normaliseFilter(
        string $expression
    ): string {
        $normalised = preg_replace_callback(
            "~'(?:[^']|'')*'(*SKIP)(*F)|(?<![\p{L}\p{N}_@./])not(?=\()~iu",
            static function (array $matches): string {
                return $matches[0].' ';
            },
            $expression
        );

        return $normalised ?? $expression;
    }

    protected function containsSearchOption(
        array $options,
        int $depth = 0
    ): bool {
        if ($depth > 32) {
            throw new \InvalidArgumentException(
                'Maximum expansion depth exceeded.'
            );
        }

        foreach ($options as $name => $value) {
            $name = strtolower((string) $name);

            if (in_array($name, ['$search', 'search'], true)) {
                return true;
            }

            if (! in_array($name, ['$expand', 'expand'], true)) {
                continue;
            }

            if (! is_string($value)) {
                throw new \InvalidArgumentException(
                    'Invalid expansion option.'
                );
            }

            $lexer = new Lexer($value);

            while (! $lexer->finished()) {
                $lexer->identifier();

                $parameters = $lexer->with(
                    function (Lexer $lexer) {
                        return $lexer->matchingParenthesis();
                    }
                );

                if ($parameters) {
                    $nestedOptions = (new Lexer($parameters))
                        ->splitSemicolonSeparatedQueryString();

                    if ($this->containsSearchOption(
                        $nestedOptions,
                        $depth + 1
                    )) {
                        return true;
                    }
                }

                if (! $lexer->finished()) {
                    $lexer->char(',');
                }
            }
        }

        return false;
    }
}
