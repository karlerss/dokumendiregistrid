<?php

namespace App\Http\Middleware;

use App\Support\PortalAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class PortalAccessGate
{
    public function __construct(private readonly PortalAccess $access)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $open = $this->access->isOpen();
        $authorized = $request->hasSession() && $request->user()?->can('access-portal');
        if ($open || $authorized || $request->routeIs('login', 'login.submit', 'logout')) {
            $response = $next($request);
        } else {
            $home = $request->is('/') && in_array($request->method(), ['GET', 'HEAD'], true);
            $url = 'https://dokumendiregistrid.karlerss.com/';
            $response = $request->is('api', 'api/*')
                ? response()->json(['error' => 'Unavailable For Legal Reasons', 'notice' => $url], 451)
                : response()->view('closed', compact('home', 'url'), $home ? 200 : 451);
            if (!$home) {
                $response->headers->set('X-Robots-Tag', 'noindex');
            }
            $response->headers->set('Referrer-Policy', 'no-referrer');
            $response->headers->set('Content-Security-Policy', "default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'; base-uri 'none'");
        }

        $response->headers->set('Cache-Control', 'private, no-store');
        return $response;
    }
}
