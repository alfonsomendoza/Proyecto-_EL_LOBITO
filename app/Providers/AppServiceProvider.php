<?php

namespace App\Providers;

use App\Services\Backup\CompositeDumper;
use App\Services\Backup\DatabaseDumper;
use App\Services\Backup\MysqldumpDumper;
use App\Services\Backup\PdoDumper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // El módulo de respaldo depende de un "dumper". Se inyecta un dumper
        // compuesto que usa mysqldump si está disponible y, si no, genera el
        // volcado con el mismo PHP (PdoDumper), sin depender de herramientas
        // externas. Las pruebas sustituyen este binding por simulados para
        // no tocar la base real.
        $this->app->bind(DatabaseDumper::class, function (): DatabaseDumper {
            return new CompositeDumper(
                new MysqldumpDumper(),
                new PdoDumper()
            );
        });
    }

    /**
     * Configura el origen de las URLs según el host de CADA petición.
     *
     * El dominio público configurado en APP_URL se fuerza a HTTPS solo cuando
     * la petición llega con ese mismo host (ngrok termina TLS y reenvía HTTP).
     * Los accesos locales conservan su propio host y esquema. No se leen
     * X-Forwarded-* : TrustProxies sigue siendo la única puerta de entrada
     * para esas cabeceras y está vacía por defecto.
     */
    public function boot(): void
    {
        // En el primer arranque la petición ya está enlazada por el kernel.
        if ($this->app->bound('request')) {
            $this->configurarOrigenUrls($this->app->make('request'));
        }

        // En pruebas o subpeticiones el misma proceso atiende varias peticiones:
        // el rebinding evita que quede el origen de la anterior.
        $this->app->rebinding('request', function ($app, Request $request): void {
            $this->configurarOrigenUrls($request);
        });
    }

    /**
     * Aplica el origen canónico solo al host público; limpia cualquier fuerza
     * previa para hosts locales y rechaza hosts no autorizados.
     */
    private function configurarOrigenUrls(Request $request): void
    {
        $configurado = $this->origenConfigurado();

        if ($configurado === null) {
            URL::forceRootUrl(null);
            URL::forceScheme(null);

            return;
        }

        $hostPeticion = strtolower($request->getHost());
        $hostCanonico = strtolower($configurado['host']);

        if ($hostPeticion === $hostCanonico) {
            URL::forceRootUrl($configurado['origen']);
            URL::forceScheme($configurado['esquema']);

            return;
        }

        if ($this->esHostLocalPermitido($hostPeticion)) {
            URL::forceRootUrl(null);
            URL::forceScheme(null);

            return;
        }

        // Host arbitrario: no generar enlaces hacia un dominio externo.
        abort(400, 'Host no autorizado.');
    }

    /**
     * Origen canónico derivado de APP_URL. Devuelve null si la configuración
     * no es usable, para no generar nunca URLs a partir de datos inválidos.
     *
     * @return array{esquema: string, host: string, origen: string}|null
     */
    private function origenConfigurado(): ?array
    {
        $url = config('app.url');

        if (! is_string($url) || $url === '') {
            return null;
        }

        $esquema = parse_url($url, PHP_URL_SCHEME);
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($esquema) || ! is_string($host) || $host === '') {
            return null;
        }

        $esquema = strtolower($esquema);

        if (! in_array($esquema, ['http', 'https'], true)) {
            return null;
        }

        $origen = $esquema.'://'.$host;
        $puerto = parse_url($url, PHP_URL_PORT);

        if (is_int($puerto)) {
            $origen .= ':'.$puerto;
        }

        return [
            'esquema' => $esquema,
            'host' => $host,
            'origen' => $origen,
        ];
    }

    /**
     * Hosts locales permitidos: nombres loopback y direcciones IP privadas,
     * de loopback o link-local definidas por RFC. No se inventa ninguna IP
     * concreta de la red: cualquier IP privada es válida mientras dure.
     */
    private function esHostLocalPermitido(string $host): bool
    {
        if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            return true;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        // Si NO es pública ni reservada, es privada/loopback/link-local.
        return filter_var(
            $host,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        ) === false;
    }
}
