<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class NoStoreSensitiveOutput
{
    /**
     * Prevent shared caches and browsers from storing authenticated sensitive outputs or downloads.
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $cacheControl = strtolower((string) $response->headers->get('Cache-Control', ''));

        if (! str_contains($cacheControl, 'no-store') || ! str_contains($cacheControl, 'private')) {
            $response->headers->set('Cache-Control', 'private, no-store');
        }

        return $response;
    }
}
