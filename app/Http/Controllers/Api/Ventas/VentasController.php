<?php

namespace App\Http\Controllers\Api\Ventas;

use App\Http\Controllers\Controller;
use App\Support\PaginacionApi;
use App\Support\RespuestaApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Consulta de ventas para la API v1.
 *
 * Solo lectura: no crea ventas, no cobra, no anula y no modifica datos.
 * Rutas protegidas por `auth:sanctum` + `api.autenticado` (ADMIN y GERENTE).
 *
 * La tabla real `ventas` usa `monto` (no `total`) y no tiene created_at ni
 * updated_at. La fecha de negocio es `fecha`.
 */
class VentasController extends Controller
{
    private const MAX_POR_PAGINA = 100;

    /**
     * Estados reales observados en `ventas.estado`.
     *
     * @var array<int, string>
     */
    private const ESTADOS = ['ACTIVA', 'PAGADA', 'CANCELADA', 'ANULADA'];

    /**
     * Columnas de la venta que se devuelven en el listado.
     *
     * @var array<int, string>
     */
    private const COLUMNAS_LISTADO = [
        'v.id',
        'v.mesa_id',
        'm.numero as mesa_numero',
        'v.cliente_id',
        'c.nombre as cliente_nombre',
        'v.apertura_id',
        'v.descripcion',
        'v.monto',
        'v.metodo_pago',
        'v.banco',
        'v.monto_recibido',
        'v.tasa_cambio',
        'v.cambio',
        'v.fecha',
        'v.estado',
        'v.usuario_id',
        'u.nombre as usuario_nombre',
        'v.mesero_responsable_id',
        'mr.nombre as mesero_nombre',
        'v.descuento_porcentaje',
    ];

    /**
     * Columnas del detalle, con el nombre del producto.
     *
     * @var array<int, string>
     */
    private const COLUMNAS_DETALLE = [
        'vd.id',
        'vd.venta_id',
        'vd.producto_id',
        'p.nombre as producto_nombre',
        'vd.cantidad',
        'vd.precio_unitario',
        'vd.subtotal',
        'vd.cuenta_id',
        'vd.comanda_id',
        'vd.estado',
        'vd.estado_preparacion',
        'vd.notas',
    ];

    /**
     * GET /api/v1/ventas
     *
     * Filtros: estado, fecha_desde, fecha_hasta, mesa_id, cliente_id,
     * usuario_id, mesero_responsable_id, page y per_page.
     */
    public function index(Request $request): JsonResponse
    {
        $validador = Validator::make($request->query(), [
            'estado' => ['nullable', 'in:'.implode(',', self::ESTADOS)],
            'fecha_desde' => ['nullable', 'date_format:Y-m-d'],
            'fecha_hasta' => ['nullable', 'date_format:Y-m-d'],
            'mesa_id' => ['nullable', 'integer', 'min:1'],
            'cliente_id' => ['nullable', 'integer', 'min:1'],
            'usuario_id' => ['nullable', 'integer', 'min:1'],
            'mesero_responsable_id' => ['nullable', 'integer', 'min:1'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_POR_PAGINA],
        ], [
            'estado.in' => 'El estado debe ser uno de: '.implode(', ', self::ESTADOS).'.',
            'fecha_desde.date_format' => 'La fecha desde debe tener el formato YYYY-MM-DD.',
            'fecha_hasta.date_format' => 'La fecha hasta debe tener el formato YYYY-MM-DD.',
            'per_page.max' => 'El máximo de elementos por página es '.self::MAX_POR_PAGINA.'.',
        ]);

        if ($validador->fails()) {
            return RespuestaApi::validacion($validador->errors()->toArray());
        }

        $datos = $validador->validated();

        // Rango de fechas coherente. Se comprueba aquí para devolver 422 con el
        // contrato JSON de la API en lugar de una comparación ambigua.
        if (! empty($datos['fecha_desde']) && ! empty($datos['fecha_hasta'])
            && $datos['fecha_desde'] > $datos['fecha_hasta']) {
            return RespuestaApi::validacion([
                'fecha_hasta' => ['La fecha hasta no puede ser anterior a la fecha desde.'],
            ]);
        }

        $consulta = DB::table('ventas as v')
            ->leftJoin('mesas as m', 'm.id', '=', 'v.mesa_id')
            ->leftJoin('clientes as c', 'c.id', '=', 'v.cliente_id')
            ->leftJoin('usuarios as u', 'u.id', '=', 'v.usuario_id')
            ->leftJoin('usuarios as mr', 'mr.id', '=', 'v.mesero_responsable_id')
            ->select(self::COLUMNAS_LISTADO);

        if (! empty($datos['estado'])) {
            $consulta->where('v.estado', $datos['estado']);
        }

        if (! empty($datos['fecha_desde'])) {
            $consulta->where('v.fecha', '>=', $datos['fecha_desde'].' 00:00:00');
        }

        if (! empty($datos['fecha_hasta'])) {
            $consulta->where('v.fecha', '<=', $datos['fecha_hasta'].' 23:59:59');
        }

        if (! empty($datos['mesa_id'])) {
            $consulta->where('v.mesa_id', (int) $datos['mesa_id']);
        }

        if (! empty($datos['cliente_id'])) {
            $consulta->where('v.cliente_id', (int) $datos['cliente_id']);
        }

        if (! empty($datos['usuario_id'])) {
            $consulta->where('v.usuario_id', (int) $datos['usuario_id']);
        }

        if (! empty($datos['mesero_responsable_id'])) {
            $consulta->where('v.mesero_responsable_id', (int) $datos['mesero_responsable_id']);
        }

        $porPagina = (int) ($datos['per_page'] ?? 20);
        $pagina = (int) ($datos['page'] ?? 1);

        $ventas = $consulta->orderByDesc('v.fecha')
            ->orderByDesc('v.id')
            ->paginate($porPagina, ['*'], 'page', $pagina);

        return RespuestaApi::ok(
            'ventas_obtenidas',
            'Ventas consultadas correctamente.',
            ['ventas' => $ventas->items()],
            PaginacionApi::meta($ventas)
        );
    }

    /**
     * GET /api/v1/ventas/{id}
     *
     * Incluye la venta y sus productos reales de `venta_detalles`.
     */
    public function show(int $id): JsonResponse
    {
        $venta = DB::table('ventas as v')
            ->leftJoin('mesas as m', 'm.id', '=', 'v.mesa_id')
            ->leftJoin('clientes as c', 'c.id', '=', 'v.cliente_id')
            ->leftJoin('usuarios as u', 'u.id', '=', 'v.usuario_id')
            ->leftJoin('usuarios as mr', 'mr.id', '=', 'v.mesero_responsable_id')
            ->select(self::COLUMNAS_LISTADO)
            ->where('v.id', $id)
            ->first();

        if ($venta === null) {
            return RespuestaApi::error(
                'venta_no_encontrada',
                'La venta con el identificador especificado no existe.',
                404
            );
        }

        $detalles = DB::table('venta_detalles as vd')
            ->leftJoin('productos as p', 'p.id', '=', 'vd.producto_id')
            ->select(self::COLUMNAS_DETALLE)
            ->where('vd.venta_id', $id)
            ->orderBy('vd.id')
            ->get();

        return RespuestaApi::ok(
            'venta_obtenida',
            'Venta consultada correctamente.',
            [
                'venta' => $venta,
                'detalles' => $detalles,
            ]
        );
    }
}
