<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class HandleCors
{
    public function handle(Request $request, Closure $next): Response
    {
        $origin = $request->headers->get('Origin');
        $allowedOrigins = (array) config('cors.allowed_origins', []);
        $allowed = $origin !== null && in_array($origin, $allowedOrigins, true);

        $methods = (array) config('cors.allowed_methods', []);
        if ($methods === [] || in_array('*', $methods, true)) {
            $methods = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];
        }

        $headers = (array) config('cors.allowed_headers', []);
        if ($headers === [] || in_array('*', $headers, true)) {
            $headers = ['Content-Type', 'Authorization', 'X-Requested-With', 'X-CSRF-TOKEN'];
        }

        $responseHeaders = [
            'Access-Control-Allow-Methods' => implode(', ', $methods),
            'Access-Control-Allow-Headers' => implode(', ', $headers),
            'Access-Control-Max-Age' => (string) config('cors.max_age', 0),
            'Vary' => 'Origin',
        ];

        if ($allowed) {
            $responseHeaders['Access-Control-Allow-Origin'] = $origin;

            if (config('cors.supports_credentials')) {
                $responseHeaders['Access-Control-Allow-Credentials'] = 'true';
            }

            $exposed = (array) config('cors.exposed_headers', []);
            if ($exposed !== [] && ! in_array('*', $exposed, true)) {
                $responseHeaders['Access-Control-Expose-Headers'] = implode(', ', $exposed);
            }
        }

        if ($request->isMethod('OPTIONS')) {
            return response()->json(['method' => 'OPTIONS'], 200, $responseHeaders);
        }

        $response = $next($request);
        foreach ($responseHeaders as $key => $value) {
            // Vary is added to, not replaced: a controller may already say the answer varies by something else.
            if ($key === 'Vary') {
                $response->headers->set('Vary', implode(', ', array_unique(array_filter([...(array) $response->headers->all('Vary'), $value]))));

                continue;
            }
            // Works for file responses too, which have no header() helper.
            $response->headers->set($key, $value);
        }

        return $response;
    }
}
