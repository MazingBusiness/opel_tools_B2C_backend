<?php

namespace App\Modules\Catalog\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CacheCatalogResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        // Product detail marks signed-in responses no-store: conditional_offers depends on the viewer.
        if (! $response->headers->hasCacheControlDirective('no-store')) {
            $response->headers->set('Cache-Control', 'public, max-age=60');
        }

        return $response;
    }
}
