<?php

use App\Http\Middleware\Api\AutenticarApi;
use App\Http\Middleware\CajaAbierta;
use App\Http\Middleware\CabecerasSeguridad;
use App\Http\Middleware\CookiesSeguraPorEsquema;
use App\Http\Middleware\EnsureTwoFactorVerified;
use App\Http\Middleware\PrevenirCachePaginasPrivadas;
use App\Http\Middleware\TrustProxies;
use App\Http\Middleware\VerificarDispositivo;
use App\Http\Middleware\VerificarRolActivo;
use App\Http\Middleware\VerificarSesionGlobalWeb;
use App\Http\Middleware\VerificarSesionUnica;
use App\Support\RespuestaApi;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        /*
         * Confianza de proxies. Laravel ya incluye TrustProxies en la pila
         * global; aquí solo se sustituye por la versión de la aplicación, que
         * lee una lista EXPLÍCITA de IP/redes desde la configuración. Si la
         * lista está vacía (valor por defecto), ningún encabezado
         * X-Forwarded-* es aceptado. No se confía en la IP del cliente ni en
         * comodines.
         */
        $middleware->replace(
            \Illuminate\Http\Middleware\TrustProxies::class,
            TrustProxies::class
        );

        /*
         * Destinos de las redirecciones de autenticación. Se declaran aquí
         * para no depender de la ruta que figure en `Referer` (que el cliente
         * puede manipular). Un invitado siempre vuelve al login; un usuario
         * ya autenticado que intenta abrir el login va al panel.
         */
        $middleware->redirectGuestsTo(fn (Request $request) => route('login'));
        $middleware->redirectUsersTo(fn (Request $request) => route('inicio'));

        // Punto ÚNICO de control del estado del rol: si el rol del usuario
        // autenticado está desactivado, se rechaza la petición (403) en toda
        // la aplicación, sin duplicar la comprobación en cada controlador.
        // No bloquea si `roles.activo` no existe todavía (migración pendiente).
        //
        // ORDEN:
        //  1. VerificarSesionUnica: sesión única por usuario, actividad,
        //     usuario desactivado y contraseña cambiada. Va PRIMERO para poder
        //     liberar en la base el registro de una sesión invalidada por
        //     cambio de contraseña (401/403 según corresponda).
        //  2. AuthenticateSession: refuerzo estándar de Laravel; invalida la
        //     sesión si el hash de contraseña no coincide.
        //  3. VerificarRolActivo: rol desactivado -> 403.
        //  4. VerificarDispositivo: control de dispositivo
        //  5. EnsureTwoFactorVerified: 2FA obligatorio
        //
        // Además, PrevenirCachePaginasPrivadas marca como no almacenables las
        // respuestas autenticadas: tras el logout, el botón «Atrás» no puede
        // mostrar una copia cacheada de una pantalla privada.
        $middleware->alias([
            'caja.abierta' => CajaAbierta::class,
            'api.autenticado' => AutenticarApi::class,
        ]);

        // El grupo `api` de Laravel solo aplica throttle si se le asigna un
        // limitador con nombre. Se define en AppServiceProvider.
        $middleware->throttleApi('api');

        $middleware->web(append: [
            CabecerasSeguridad::class,
            PrevenirCachePaginasPrivadas::class,
            VerificarSesionUnica::class,
            \Illuminate\Session\Middleware\AuthenticateSession::class,
            VerificarRolActivo::class,
            VerificarDispositivo::class,
            EnsureTwoFactorVerified::class,
            // Puente con la sesión global única (web + Flutter). Va al final:
            // solo se ejecuta cuando el segundo factor ya está resuelto.
            VerificarSesionGlobalWeb::class,
            // Ajusta la cookie Secure según el esquema real de cada host.
            CookiesSeguraPorEsquema::class,
        ]);

        // AuthenticateSession está en la lista de prioridad del kernel (por su
        // interfaz AuthenticatesSessions) y se reordena ANTES de los middleware
        // personalizados. Para que VerificarSesionUnica pueda liberar en la
        // base el registro de una sesión invalidada por cambio de contraseña
        // (antes de que AuthenticateSession lance la excepción), se declara
        // explícitamente ANTES de AuthenticateSession.
        $middleware->prependToPriorityList(
            \Illuminate\Contracts\Session\Middleware\AuthenticatesSessions::class,
            VerificarSesionUnica::class
        );
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        /*
         * La API v1 siempre responde con el mismo contrato JSON, incluso
         * cuando la excepción la lanza un middleware (token ausente o
         * expirado, validación, throttle). Nunca se devuelve una traza ni el
         * mensaje interno de una excepción.
         */
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*')) {
                return RespuestaApi::error('no_autenticado', 'Debes iniciar sesión.', 401);
            }
        });

        $exceptions->render(function (ValidationException $e, Request $request) {
            if ($request->is('api/*')) {
                return RespuestaApi::validacion($e->errors());
            }
        });

        $exceptions->render(function (ThrottleRequestsException $e, Request $request) {
            if ($request->is('api/*')) {
                $retry = $e->getHeaders()['Retry-After'] ?? null;

                return RespuestaApi::error(
                    'demasiadas_solicitudes',
                    'Demasiadas solicitudes. Inténtalo de nuevo en unos segundos.',
                    429,
                    [],
                    ['retry_after' => $retry]
                );
            }
        });
    })->create();
