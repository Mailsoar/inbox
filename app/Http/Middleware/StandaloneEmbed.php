<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * En-têtes de la version standalone, affichée en iframe sur mailsoar.com.
 *
 * nginx envoie « X-Frame-Options: SAMEORIGIN » à tout le site (fichier
 * partagé avec check.mailsoar.com, qu'on ne touche pas). Une directive CSP
 * frame-ancestors prend le pas sur X-Frame-Options dans les navigateurs :
 * l'iframe n'est donc autorisée que sur ces routes, et seulement depuis
 * les origines listées.
 */
class StandaloneEmbed
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $ancestors = trim((string) config('mailsoar.standalone.frame_ancestors'));

        $response->headers->set('Content-Security-Policy', trim("frame-ancestors 'self' {$ancestors}"));
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }
}
