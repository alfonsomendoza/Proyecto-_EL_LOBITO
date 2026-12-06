<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\SesionGlobalService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Throwable;

/**
 * Panel temporal de estado de la API v1.
 *
 * SOLO LECTURA. No crea tokens, no inicia sesión de API, no ejecuta login y no
 * altera datos. El estado se deriva del registro real de rutas de Laravel y de
 * las tablas/configuración realmente presentes; no hay listas inventadas.
 *
 * La autorización se valida aquí en el servidor (ADMIN/GERENTE). Ocultar el
 * enlace en Blade no sustituye esta comprobación.
 */
class ApiEstadoController extends Controller
{
    /**
     * Categorías visibles y prefijo real de la URI que las alimenta.
     *
     * El orden es el que se muestra en pantalla. Si un módulo todavía no tiene
     * rutas registradas, se muestra como "No implementado" (gris).
     *
     * @var array<string, array{prefijos: array<int, string>, icono: string}>
     */
    private const MODULOS = [
        'Autenticación' => ['prefijos' => ['ping', 'auth'], 'icono' => 'fa-key'],
        'Mesas' => ['prefijos' => ['mesas'], 'icono' => 'fa-desktop'],
        'Productos' => ['prefijos' => ['productos'], 'icono' => 'fa-box-open'],
        'Categorías' => ['prefijos' => ['categorias'], 'icono' => 'fa-tags'],
        'Clientes' => ['prefijos' => ['clientes'], 'icono' => 'fa-address-book'],
        'Ventas' => ['prefijos' => ['ventas'], 'icono' => 'fa-shopping-cart'],
        'Cuentas' => ['prefijos' => ['cuentas'], 'icono' => 'fa-receipt'],
        'Comandas' => ['prefijos' => ['comandas'], 'icono' => 'fa-clipboard-list'],
        'Cocina' => ['prefijos' => ['cocina'], 'icono' => 'fa-fire'],
        'Facturación' => ['prefijos' => ['facturas'], 'icono' => 'fa-file-invoice'],
        'Pagos' => ['prefijos' => ['pagos'], 'icono' => 'fa-money-bill-wave'],
        'Caja' => ['prefijos' => ['caja'], 'icono' => 'fa-cash-register'],
    ];

    /**
     * Módulos cuyos endpoints ya fueron verificados con pruebas HTTP reales
     * (SQLite aislado) sobre el contrato JSON, filtros, paginación y 401/403/404/422.
     *
     * No basta con que la ruta esté registrada: esta lista solo se amplía
     * cuando `php artisan test` pasa. Si un módulo tiene rutas nuevas sin
     * probar, se mostrará como "en desarrollo".
     *
     * Referencia: tests/Feature/ApiClientesVentasCuentasTest.php
     *             tests/Feature/ApiComandasCocinaTest.php
     *
     * @var array<int, string>
     */
    private const MODULOS_PROBADOS = ['Mesas', 'Clientes', 'Ventas', 'Cuentas', 'Comandas', 'Cocina', 'Facturación'];

    public function index(SesionGlobalService $sesiones)
    {
        $usuario = auth()->user();
        $rol = strtoupper((string) ($usuario->rol->nombre ?? ''));

        if (! in_array($rol, ['ADMIN', 'GERENTE'], true)) {
            abort(403, 'No tienes permiso para ver el estado de la API.');
        }

        // ------------------------------------------------------------------
        // Comprobaciones verificables (sin exponer valores sensibles).
        // ------------------------------------------------------------------

        $baseDatosConectada = true;
        $errorBaseDatos = null;

        try {
            DB::select('select 1');
        } catch (Throwable $e) {
            $baseDatosConectada = false;
            // No se muestra el mensaje interno de MySQL (puede incluir rutas o
            // credenciales). Solo se informa que falló.
            $errorBaseDatos = 'La conexión configurada no respondió.';
        }

        $sesionesGlobalesDisponibles = $sesiones->tablaDisponible();
        $tokensDisponibles = $sesiones->tokensDisponibles();
        $apiDisponible = $sesiones->apiDisponible();

        // Sanctum está configurado si existe su configuración y la tabla de
        // tokens personales. No se lee ni se muestra ningún token.
        $sanctumConfigurado = class_exists(Sanctum::class)
            && config('sanctum.guard') !== null
            && Schema::hasTable('personal_access_tokens');

        // ------------------------------------------------------------------
        // Rutas REALES registradas bajo /api/v1.
        // ------------------------------------------------------------------

        $rutas = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($ruta) => str_starts_with($ruta->uri(), 'api/v1'))
            ->flatMap(function ($ruta) {
                $metodos = array_values(array_filter(
                    $ruta->methods(),
                    fn ($metodo) => $metodo !== 'HEAD'
                ));

                $accion = $ruta->getActionName();
                [$controlador, $metodoControlador, $implementado] = $this->resolverAccion($accion);
                $modulo = $this->moduloDe($ruta->uri());

                $middleware = array_values(array_filter(
                    $ruta->gatherMiddleware(),
                    fn ($mw) => is_string($mw)
                ));
                $protegida = collect($middleware)->contains(
                    fn ($mw) => str_starts_with($mw, 'auth:sanctum')
                );

                return collect($metodos)->map(fn ($metodo) => [
                    'metodo' => $metodo,
                    'uri' => '/'.$ruta->uri(),
                    'nombre' => $ruta->getName() ?? '—',
                    'controlador' => $controlador,
                    'metodo_controlador' => $metodoControlador,
                    'middleware' => $middleware,
                    'protegida' => $protegida,
                    'implementado' => $implementado,
                    'probado' => $implementado
                        && $modulo !== 'Otros'
                        && in_array($modulo, self::MODULOS_PROBADOS, true),
                    'modulo' => $modulo,
                ]);
            })
            ->values();

        // Agrupar por módulo conservando el orden de self::MODULOS.
        $porModulo = [];

        foreach (array_keys(self::MODULOS) as $nombreModulo) {
            $rutasModulo = $rutas->where('modulo', $nombreModulo)->values();
            $pendientes = $rutasModulo->where('implementado', false)->count();

            if ($rutasModulo->isEmpty()) {
                $estado = 'no_implementado';
            } elseif ($pendientes > 0) {
                $estado = 'en_desarrollo';
            } elseif (in_array($nombreModulo, self::MODULOS_PROBADOS, true)) {
                $estado = 'probado';
            } else {
                $estado = 'implementado';
            }

            $porModulo[$nombreModulo] = [
                'nombre' => $nombreModulo,
                'icono' => self::MODULOS[$nombreModulo]['icono'],
                'rutas' => $rutasModulo->all(),
                'total' => $rutasModulo->count(),
                'pendientes' => $pendientes,
                'estado' => $estado,
            ];
        }

        // Cualquier ruta futura que no encaje en el mapa no se oculta.
        $otras = $rutas->where('modulo', 'Otros')->values();

        if ($otras->isNotEmpty()) {
            $porModulo['Otros'] = [
                'nombre' => 'Otros',
                'icono' => 'fa-code',
                'rutas' => $otras->all(),
                'total' => $otras->count(),
                'pendientes' => $otras->where('implementado', false)->count(),
                'estado' => $otras->where('implementado', false)->isEmpty()
                    ? 'implementado'
                    : 'en_desarrollo',
            ];
        }

        $modulosDisponibles = collect($porModulo)
            ->filter(fn ($modulo) => $modulo['total'] > 0)
            ->count();

        return view('admin.api.estado', [
            'rol' => $rol,
            'baseDatosConectada' => $baseDatosConectada,
            'errorBaseDatos' => $errorBaseDatos,
            'apiDisponible' => $apiDisponible,
            'sanctumConfigurado' => $sanctumConfigurado,
            'sesionesGlobalesDisponibles' => $sesionesGlobalesDisponibles,
            'tokensDisponibles' => $tokensDisponibles,
            'totalEndpoints' => $rutas->count(),
            'modulosDisponibles' => $modulosDisponibles,
            'modulos' => $porModulo,
            'totalModulosDefinidos' => count(self::MODULOS),
            'urlPing' => route('api.v1.ping'),
        ]);
    }

    /**
     * Determina si la acción de una ruta existe realmente en el código.
     *
     * @return array{0: string, 1: string, 2: bool}
     */
    private function resolverAccion(string $accion): array
    {
        if ($accion === 'Closure') {
            return ['Closure', '—', true];
        }

        if (! str_contains($accion, '@')) {
            // Controlador invocable (__invoke) o acción no resoluble.
            return [$accion, '__invoke', class_exists($accion) && method_exists($accion, '__invoke')];
        }

        [$controlador, $metodo] = explode('@', $accion, 2);

        return [
            $controlador,
            $metodo,
            class_exists($controlador) && method_exists($controlador, $metodo),
        ];
    }

    /**
     * Primer segmento después de /api/v1 (ping, auth, mesas, ...).
     */
    private function segmento(string $uri): string
    {
        $resto = substr($uri, strlen('api/v1'));
        $resto = ltrim($resto, '/');

        return explode('/', $resto)[0] ?? '';
    }

    private function moduloDe(string $uri): string
    {
        $segmento = $this->segmento($uri);

        foreach (self::MODULOS as $nombre => $definicion) {
            if (in_array($segmento, $definicion['prefijos'], true)) {
                return $nombre;
            }
        }

        return 'Otros';
    }
}
