<?php

namespace App\Http\Controllers\Api\Mesas;

use App\Http\Controllers\Controller;
use App\Support\PaginacionApi;
use App\Support\RespuestaApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Consulta de mesas para la API v1.
 *
 * Solo lectura: no abre, ocupa, libera, cobra ni cambia el estado de una mesa.
 * Las rutas están protegidas por `auth:sanctum` + `api.autenticado`
 * (solo ADMIN y GERENTE).
 *
 * Se usa el Query Builder (`DB::table('mesas')`) porque el proyecto no tiene
 * modelo Eloquent para mesas: es el mismo patrón que usan MesaController,
 * VentaController y el resto del POS.
 */
class MesasController extends Controller
{
    /** Tope de elementos por página exigido por el contrato de la API. */
    private const MAX_POR_PAGINA = 100;

    /** Estados reales de la tabla `mesas` (enum de MySQL). */
    private const ESTADOS = ['LIBRE', 'OCUPADA', 'COBRANDO'];

    /**
     * Columnas reales de `mesas` que se devuelven al cliente Flutter.
     *
     * @var array<int, string>
     */
    private const COLUMNAS = ['id', 'numero', 'capacidad', 'estado'];

    /**
     * GET /api/v1/mesas
     *
     * Listado de mesas con paginación y filtro opcional por estado.
     */
    public function index(Request $request): JsonResponse
    {
        // Valores no numéricos caen al valor por defecto; nunca dejan una
        // página en cero registros ni disparan excepciones de paginación.
        $paginaPedida = $request->query('page', 1);
        $pagina = max(1, is_numeric($paginaPedida) ? (int) $paginaPedida : 1);

        $porPaginaPedido = $request->query('per_page', 20);
        $porPagina = is_numeric($porPaginaPedido) ? (int) $porPaginaPedido : 20;
        $porPagina = max(1, min($porPagina, self::MAX_POR_PAGINA));

        $estado = $request->query('estado');
        $estado = is_string($estado) ? $estado : '';

        $consulta = DB::table('mesas');

        // Solo se aplica el filtro si el estado es uno de los reales. Un valor
        // desconocido se ignora: no se inventan estados ni se rompe el listado.
        if (in_array($estado, self::ESTADOS, true)) {
            $consulta->where('estado', $estado);
        }

        $mesas = $consulta->orderBy('numero')
            ->paginate($porPagina, self::COLUMNAS, 'page', $pagina);

        return RespuestaApi::ok(
            'mesas_obtenidas',
            'Mesas consultadas correctamente.',
            ['mesas' => $mesas->items()],
            PaginacionApi::meta($mesas)
        );
    }

    /**
     * GET /api/v1/mesas/{id}
     *
     * Obtener datos de una mesa específica.
     */
    public function show($id): JsonResponse
    {
        $mesa = DB::table('mesas')
            ->select(self::COLUMNAS)
            ->where('id', $id)
            ->first();

        if ($mesa === null) {
            return RespuestaApi::error(
                'mesa_no_encontrada',
                'La mesa con el identificador especificado no existe.',
                404
            );
        }

        return RespuestaApi::ok(
            'mesa_obtenida',
            'Mesa consultada correctamente.',
            ['mesa' => $mesa]
        );
    }
}
