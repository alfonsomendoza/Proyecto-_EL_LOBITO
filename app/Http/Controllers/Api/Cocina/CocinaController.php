<?php

namespace App\Http\Controllers\Api\Cocina;

use App\Http\Controllers\Controller;
use App\Support\PaginacionApi;
use App\Support\RespuestaApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Consulta de cocina para la API v1 (solo lectura).
 *
 * FUENTE DE VERDAD: `venta_detalles`.
 * La cocina y las impresiones actuales de El Lobito trabajan sobre la línea de
 * venta, no sobre `comanda_detalles` (estructura heredada). Se usa por tanto
 * `venta_detalles.estado_preparacion` y `productos.requiere_cocina`.
 *
 * Estados reales de preparación (ver CocinaController y VentaController):
 *   PENDIENTE, EN_PREPARACION, LISTO.  NULL = línea sin seguimiento de cocina.
 *
 * La comanda es opcional: hay líneas trasladadas que conservan su estado de
 * preparación sin comanda. Se excluyen únicamente las comandas ANULADA y
 * CANCELADA, igual que la regla de cobro del POS.
 *
 * No se exponen precios, subtotales ni datos de pago: la pantalla de cocina no
 * los necesita.
 *
 * Rutas protegidas por `auth:sanctum` + `api.autenticado` (ADMIN y GERENTE).
 * La incorporación del rol COCINERO queda pendiente de revisión antes de
 * integrar la app Flutter de cocina.
 */
class CocinaController extends Controller
{
    /** Tope de elementos por página exigido por el contrato de la API. */
    private const MAX_POR_PAGINA = 100;

    /**
     * Estados reales de preparación (sin NULL).
     *
     * @var array<int, string>
     */
    private const ESTADOS = ['PENDIENTE', 'EN_PREPARACION', 'LISTO'];

    /**
     * Estados que se consideran "pendientes de preparación" por defecto.
     *
     * @var array<int, string>
     */
    private const ESTADOS_PENDIENTES = ['PENDIENTE', 'EN_PREPARACION'];

    /**
     * GET /api/v1/cocina/pendientes
     *
     * Filtros: mesa_id, venta_id, comanda_id, estado, fecha_desde,
     * fecha_hasta, page y per_page.
     *
     * `estado` admite PENDIENTE, EN_PREPARACION, LISTO o `todos`. Si se omite,
     * se devuelven las líneas aún no terminadas (PENDIENTE + EN_PREPARACION).
     */
    public function pendientes(Request $request): JsonResponse
    {
        $validador = Validator::make($request->query(), [
            'mesa_id' => ['nullable', 'integer', 'min:1'],
            'venta_id' => ['nullable', 'integer', 'min:1'],
            'comanda_id' => ['nullable', 'integer', 'min:1'],
            'estado' => ['nullable', 'in:'.implode(',', self::ESTADOS).',todos'],
            'fecha_desde' => ['nullable', 'date_format:Y-m-d'],
            'fecha_hasta' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_POR_PAGINA],
        ], [
            'estado.in' => 'El estado debe ser uno de: '.implode(', ', self::ESTADOS).', todos.',
            'fecha_desde.date_format' => 'La fecha desde debe tener el formato YYYY-MM-DD.',
            'fecha_hasta.date_format' => 'La fecha hasta debe tener el formato YYYY-MM-DD.',
            'per_page.max' => 'El máximo de elementos por página es '.self::MAX_POR_PAGINA.'.',
        ]);

        if ($validador->fails()) {
            return RespuestaApi::validacion($validador->errors()->toArray());
        }

        $datos = $validador->validated();

        if (! empty($datos['fecha_desde']) && ! empty($datos['fecha_hasta'])
            && $datos['fecha_desde'] > $datos['fecha_hasta']) {
            return RespuestaApi::validacion([
                'fecha_hasta' => ['La fecha hasta no puede ser anterior a la fecha desde.'],
            ]);
        }

        $estado = $datos['estado'] ?? null;

        // Una sola consulta sobre la fuente de verdad. Los joins son 1:1
        // (producto, venta, mesa, comanda), por lo que no se duplican líneas.
        $consulta = DB::table('venta_detalles as vd')
            ->join('productos as p', 'p.id', '=', 'vd.producto_id')
            ->join('ventas as v', 'v.id', '=', 'vd.venta_id')
            ->leftJoin('mesas as m', 'm.id', '=', 'v.mesa_id')
            ->leftJoin('comandas as co', 'co.id', '=', 'vd.comanda_id')
            ->leftJoin('clientes as cl', 'cl.id', '=', 'co.cliente_id')
            ->select([
                'vd.id as venta_detalle_id',
                'vd.venta_id',
                'vd.comanda_id',
                'co.numero_ticket as comanda_numero_ticket',
                'v.mesa_id',
                'm.numero as mesa_numero',
                'co.cliente_id',
                'cl.nombre as cliente_nombre',
                'vd.producto_id',
                'p.nombre as producto_nombre',
                'vd.cantidad',
                'vd.notas',
                'vd.estado_preparacion',
                'vd.created_at',
            ])
            // Solo tareas de cocina vigentes.
            ->where('vd.estado', 'ACTIVO')
            ->where('vd.cantidad', '>', 0)
            ->where('p.requiere_cocina', 1)
            ->whereNotNull('vd.estado_preparacion')
            ->whereIn('v.estado', ['ACTIVA', 'ABIERTA'])
            // Comanda opcional: si existe, no debe estar anulada/cancelada.
            ->where(function ($sub) {
                $sub->whereNull('vd.comanda_id')
                    ->orWhereNotIn('co.estado', ['ANULADA', 'CANCELADA']);
            });

        if ($estado === null) {
            $consulta->whereIn('vd.estado_preparacion', self::ESTADOS_PENDIENTES);
        } elseif ($estado !== 'todos') {
            $consulta->where('vd.estado_preparacion', $estado);
        }

        if (! empty($datos['mesa_id'])) {
            $consulta->where('v.mesa_id', (int) $datos['mesa_id']);
        }

        if (! empty($datos['venta_id'])) {
            $consulta->where('vd.venta_id', (int) $datos['venta_id']);
        }

        if (! empty($datos['comanda_id'])) {
            $consulta->where('vd.comanda_id', (int) $datos['comanda_id']);
        }

        if (! empty($datos['fecha_desde'])) {
            $consulta->where('vd.created_at', '>=', $datos['fecha_desde'].' 00:00:00');
        }

        if (! empty($datos['fecha_hasta'])) {
            $consulta->where('vd.created_at', '<=', $datos['fecha_hasta'].' 23:59:59');
        }

        $porPagina = (int) ($datos['per_page'] ?? 20);
        $pagina = (int) ($datos['page'] ?? 1);

        // Orden de preparación: lo más antiguo primero.
        $lineas = $consulta->orderBy('vd.created_at')
            ->orderBy('vd.id')
            ->paginate($porPagina, ['*'], 'page', $pagina);

        return RespuestaApi::ok(
            'cocina_pendientes_obtenidos',
            'Productos de cocina consultados correctamente.',
            ['lineas' => $lineas->items()],
            PaginacionApi::meta($lineas)
        );
    }
}
