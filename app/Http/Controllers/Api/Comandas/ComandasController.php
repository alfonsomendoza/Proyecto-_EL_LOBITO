<?php

namespace App\Http\Controllers\Api\Comandas;

use App\Http\Controllers\Controller;
use App\Support\PaginacionApi;
use App\Support\RespuestaApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Consulta de comandas para la API v1.
 *
 * Solo lectura: no crea comandas, no imprime, no cambia estados y no modifica
 * datos. Las rutas están protegidas por `auth:sanctum` + `api.autenticado`
 * (ADMIN y GERENTE).
 *
 * DECISIÓN DE ARQUITECTURA
 * ------------------------
 * Los productos de una comanda se leen de `venta_detalles` a través de
 * `venta_detalles.comanda_id`, que es la fuente de verdad usada por el POS, la
 * cocina y las impresiones. `comanda_detalles` es una estructura heredada que
 * se conserva por compatibilidad y NO se usa aquí, para no duplicar líneas ni
 * mostrar cantidades desactualizadas.
 *
 * La comanda guarda la fecha de negocio en `creado_en` (no tiene created_at ni
 * updated_at).
 */
class ComandasController extends Controller
{
    /** Tope de elementos por página exigido por el contrato de la API. */
    private const MAX_POR_PAGINA = 100;

    /**
     * Valores reales del enum `comandas.estado` en MySQL.
     *
     * @var array<int, string>
     */
    private const ESTADOS = ['ABIERTA', 'COBRANDO', 'PAGADA', 'ANULADA', 'CANCELADA'];

    /**
     * Columnas de la comanda que se devuelven en el listado y el detalle.
     * Se incluyen nombres de mesa, cliente y usuario responsable.
     *
     * @var array<int, string>
     */
    private const COLUMNAS = [
        'co.id',
        'co.numero_ticket',
        'co.mesa_id',
        'm.numero as mesa_numero',
        'co.venta_id',
        'v.fecha as venta_fecha',
        'v.estado as venta_estado',
        'co.cliente_id',
        'cl.nombre as cliente_nombre',
        'co.usuario_id',
        'u.nombre as usuario_nombre',
        'co.descripcion',
        'co.estado',
        'co.total',
        'co.creado_en',
        'co.conteo_impresiones',
    ];

    /**
     * GET /api/v1/comandas
     *
     * Filtros: estado, mesa_id, venta_id, cliente_id, usuario_id,
     * fecha_desde, fecha_hasta, page y per_page.
     */
    public function index(Request $request): JsonResponse
    {
        $validador = Validator::make($request->query(), [
            'estado' => ['nullable', 'in:'.implode(',', self::ESTADOS)],
            'mesa_id' => ['nullable', 'integer', 'min:1'],
            'venta_id' => ['nullable', 'integer', 'min:1'],
            'cliente_id' => ['nullable', 'integer', 'min:1'],
            'usuario_id' => ['nullable', 'integer', 'min:1'],
            'fecha_desde' => ['nullable', 'date_format:Y-m-d'],
            'fecha_hasta' => ['nullable', 'date_format:Y-m-d'],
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

        // Rango coherente: se responde 422 con el contrato de la API.
        if (! empty($datos['fecha_desde']) && ! empty($datos['fecha_hasta'])
            && $datos['fecha_desde'] > $datos['fecha_hasta']) {
            return RespuestaApi::validacion([
                'fecha_hasta' => ['La fecha hasta no puede ser anterior a la fecha desde.'],
            ]);
        }

        $consulta = DB::table('comandas as co')
            ->leftJoin('mesas as m', 'm.id', '=', 'co.mesa_id')
            ->leftJoin('ventas as v', 'v.id', '=', 'co.venta_id')
            ->leftJoin('clientes as cl', 'cl.id', '=', 'co.cliente_id')
            ->leftJoin('usuarios as u', 'u.id', '=', 'co.usuario_id')
            ->select(self::COLUMNAS);

        if (! empty($datos['estado'])) {
            $consulta->where('co.estado', $datos['estado']);
        }

        if (! empty($datos['mesa_id'])) {
            $consulta->where('co.mesa_id', (int) $datos['mesa_id']);
        }

        if (! empty($datos['venta_id'])) {
            $consulta->where('co.venta_id', (int) $datos['venta_id']);
        }

        if (! empty($datos['cliente_id'])) {
            $consulta->where('co.cliente_id', (int) $datos['cliente_id']);
        }

        if (! empty($datos['usuario_id'])) {
            $consulta->where('co.usuario_id', (int) $datos['usuario_id']);
        }

        if (! empty($datos['fecha_desde'])) {
            $consulta->where('co.creado_en', '>=', $datos['fecha_desde'].' 00:00:00');
        }

        if (! empty($datos['fecha_hasta'])) {
            $consulta->where('co.creado_en', '<=', $datos['fecha_hasta'].' 23:59:59');
        }

        $porPagina = (int) ($datos['per_page'] ?? 20);
        $pagina = (int) ($datos['page'] ?? 1);

        $comandas = $consulta->orderByDesc('co.creado_en')
            ->orderByDesc('co.id')
            ->paginate($porPagina, ['*'], 'page', $pagina);

        return RespuestaApi::ok(
            'comandas_obtenidas',
            'Comandas consultadas correctamente.',
            ['comandas' => $comandas->items()],
            PaginacionApi::meta($comandas)
        );
    }

    /**
     * GET /api/v1/comandas/{id}
     *
     * Devuelve la comanda y sus productos reales de `venta_detalles`.
     */
    public function show(int $id): JsonResponse
    {
        $comanda = DB::table('comandas as co')
            ->leftJoin('mesas as m', 'm.id', '=', 'co.mesa_id')
            ->leftJoin('ventas as v', 'v.id', '=', 'co.venta_id')
            ->leftJoin('clientes as cl', 'cl.id', '=', 'co.cliente_id')
            ->leftJoin('usuarios as u', 'u.id', '=', 'co.usuario_id')
            ->select(self::COLUMNAS)
            ->where('co.id', $id)
            ->first();

        if ($comanda === null) {
            return RespuestaApi::error(
                'comanda_no_encontrada',
                'La comanda con el identificador especificado no existe.',
                404
            );
        }

        // Productos reales de la comanda: `venta_detalles` es la fuente de
        // verdad. Se excluyen las líneas anuladas y las que quedaron en 0 por
        // un traslado (su comida ya está en la mesa destino), tal como hacen
        // la cocina y las impresiones del POS.
        $detalles = DB::table('venta_detalles as vd')
            ->leftJoin('productos as p', 'p.id', '=', 'vd.producto_id')
            ->select([
                'vd.id',
                'vd.venta_id',
                'vd.comanda_id',
                'vd.producto_id',
                'p.nombre as producto_nombre',
                'vd.cantidad',
                'vd.precio_unitario',
                'vd.subtotal',
                'vd.notas',
                'vd.estado',
                'vd.estado_preparacion',
                'vd.created_at',
            ])
            ->where('vd.comanda_id', $id)
            ->where('vd.estado', 'ACTIVO')
            ->where('vd.cantidad', '>', 0)
            ->orderBy('vd.id')
            ->get();

        return RespuestaApi::ok(
            'comanda_obtenida',
            'Comanda consultada correctamente.',
            [
                'comanda' => $comanda,
                'detalles' => $detalles,
            ]
        );
    }
}
