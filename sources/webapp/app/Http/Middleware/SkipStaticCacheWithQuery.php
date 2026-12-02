<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Keeps requests with a query string out of the static cache.
 *
 * With the "full" strategy every distinct query string becomes its own file
 * in public/static. Bots probe URLs with random parameters, so the cache
 * directory would grow without limit. Must run inside Statamic's Cache
 * middleware (listed after it), which reads this header on the way out.
 */
class SkipStaticCacheWithQuery
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->query() !== []) {
            $response->headers->set('X-Statamic-Uncacheable', 'true');
        }

        return $response;
    }
}
