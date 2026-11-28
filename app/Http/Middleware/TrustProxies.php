<?php

namespace App\Http\Middleware;

use Illuminate\Http\Middleware\TrustProxies as LaravelTrustProxies;
use Illuminate\Http\Request;

/**
 * Confianza de proxy controlada por configuración explícita.
 *
 * Laravel ya registra su middleware TrustProxies en la pila global. Esta
 * clase lo sustituye para que las IP de confianza se lean de
 * `config/trustedproxy.php` en cada petición, sin depender del estado estático
 * del helper `trustProxies()` ni de valores por defecto peligrosos.
 *
 * Los encabezados que se aceptan SOLO desde esas IP son los necesarios para
 * interpretar correctamente el esquema, el host y la IP del cliente real:
 * X-Forwarded-Proto, X-Forwarded-Host, X-Forwarded-Port y X-Forwarded-For.
 * No se habilita X-Forwarded-AWS_ELB ni el encabezado `Forwarded`.
 */
class TrustProxies extends LaravelTrustProxies
{
    /**
     * IP o redes autorizadas para enviar encabezados X-Forwarded-*.
     *
     * @var array<int, string>|string|null
     */
    protected $proxies;

    /**
     * Cabeceras permitidas únicamente desde los proxies configurados.
     *
     * @var int
     */
    protected $headers = Request::HEADER_X_FORWARDED_FOR
        | Request::HEADER_X_FORWARDED_HOST
        | Request::HEADER_X_FORWARDED_PORT
        | Request::HEADER_X_FORWARDED_PROTO;

    public function __construct()
    {
        $this->proxies = $this->proxiesConfiguradas();
    }

    /**
     * Devuelve SOLO proxies explícitos y seguros.
     *
     * Se repite la validación aquí (además de config/trustedproxy.php) para que
     * una configuración inyectada en pruebas o en tiempo de ejecución tampoco
     * pueda activar un comodín ni el token REMOTE_ADDR, que equivaldría a
     * confiar en cualquier cliente que llegue directamente a PHP.
     *
     * @return array<int, string>
     */
    private function proxiesConfiguradas(): array
    {
        $configurados = config('trustedproxy.proxies', []);

        if (! is_array($configurados)) {
            return [];
        }

        return array_values(array_filter(
            $configurados,
            static function ($proxy): bool {
                if (! is_string($proxy)) {
                    return false;
                }

                $valor = strtolower(trim($proxy));

                return $valor !== ''
                    && ! in_array($valor, ['*', '**', '0.0.0.0/0', '::/0', 'remote_addr'], true);
            }
        ));
    }
}
