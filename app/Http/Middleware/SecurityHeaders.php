<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Constants\SecurityHeaders as Headers;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds the site-wide security headers (App\Constants\SecurityHeaders) to every response,
 * pages, redirects and error pages alike, without replacing one a response already set,
 * and removes PHP's X-Powered-By header. Strict-Transport-Security is sent only over
 * HTTPS in production.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        foreach (Headers::defaults() as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        if ($request->isSecure() && app()->isProduction() && ! $response->headers->has(Headers::STRICT_TRANSPORT_SECURITY)) {
            $response->headers->set(Headers::STRICT_TRANSPORT_SECURITY, Headers::HSTS);
        }

        // PHP adds X-Powered-By itself (expose_php) when it sends the headers; the README's
        // deploy note also turns expose_php off.
        $response->headers->remove(Headers::POWERED_BY);

        if (! headers_sent()) {
            header_remove(Headers::POWERED_BY);
        }

        return $response;
    }
}
