<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Marca la cookie de sesión como Secure SOLO cuando la petición entra por un
 * origen HTTPS conocido.
 *
 * No se fuerza `SESSION_SECURE_COOKIE=true` de forma global porque el mismo
 * servidor también atiende HTTP local (el-lobito.test:8000). Tampoco se fija
 * `SESSION_DOMAIN` al dominio de ngrok: la cookie sigue siendo del host que
 * atiende la petición.
 *
 * El criterio es determinista y no depende de X-Forwarded-*:
 *  - host igual al host de APP_URL y APP_URL es https -> Secure;
 *  - petición ya considerada segura por el servidor/proxy de confianza -> Secure;
 *  - HTTP local -> sin Secure (si no, el navegador no enviaría la cookie).
 */
class CookiesSeguraPorEsquema
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var Response $response */
        $response = $next($request);

        $debeSerSegura = $this->debeSerSegura($request);

        if (! $debeSerSegura) {
            return $response;
        }

        $nombreCookie = (string) config('session.cookie');

        if ($nombreCookie === '') {
            return $response;
        }

        foreach ($response->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $nombreCookie && ! $cookie->isSecure()) {
                $response->headers->setCookie($cookie->withSecure(true));
            }
        }

        return $response;
    }

    private function debeSerSegura(Request $request): bool
    {
        if ($request->isSecure()) {
            return true;
        }

        $url = (string) config('app.url');
        $hostCanonico = parse_url($url, PHP_URL_HOST);
        $esquema = parse_url($url, PHP_URL_SCHEME);

        return is_string($hostCanonico)
            && strtolower($hostCanonico) === strtolower($request->getHost())
            && is_string($esquema)
            && strtolower($esquema) === 'https';
    }
}
