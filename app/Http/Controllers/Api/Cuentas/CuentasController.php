<?php

namespace App\Http\Controllers\Api\Cuentas;

use App\Http\Controllers\Controller;
use App\Support\PaginacionApi;
use App\Support\RespuestaApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Consulta de cuentas (subcuentas) para la API v1.
 *
 * Solo lectura: no crea cuentas, no divide, no traslada y no cobra.
 * Rutas protegidas por `auth:sanctum` + `api.autenticado` (ADMIN y GERENTE).
 *
 * Relaciones compuestas reales en `cuenta_detalles`:
 *   (cuenta_id, venta_id)        -> cuentas(id, venta_id)
 *   (venta_detalle_id, venta_id) -> venta_detalles(id, venta_id)
 *
 * El detalle SIEMPRE filtra por cuenta_id Y venta_id para no mezclar
 * productos de ventas diferentes.
 */
class CuentasController extends Controller
{
    private const MAX_POR_PAGINA = 100;

    /**
     * Estados reales observados en `cuentas.estado`.
     *
     * @var array<int, string>
     */
    private const ESTADOS = ['ABIERTA', 'PAGADA', 'CANCELADA', 'ANULADA'];

    /**
     * GET /api/v1/cuentas
     *
     * Filtros: estado, venta_id, cliente_id, buscar, page y per_page.
     */
    public function index(Request $request): JsonResponse
    {
        $validador = Validator::make($request->query(), [
            'estado' => ['nullable', 'in:'.implode(',', self::ESTADOS)],
            'venta_id' => ['nullable', 'integer', 'min:1'],
            'cliente_id' => ['nullable', 'integer', 'min:1'],
            'buscar' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_POR_PAGINA],
        ], [
            'estado.in' => 'El estado debe ser uno de: '.implode(', ', self::ESTADOS).'.',
            'per_page.max' => 'El máximo de elementos por página es '.self::MAX_POR_PAGINA.'.',
        ]);

        if ($validador->fails()) {
            return RespuestaApi::validacion($validador->errors()->toArray());
        }

        $datos = $validador->validated();

        $consulta = DB::table('cuentas as cu')
            ->leftJoin('ventas as v', 'v.id', '=', 'cu.venta_id')
            ->leftJoin('clientes as c', 'c.id', '=', 'cu.cliente_id')
            ->select([
                'cu.id',
                'cu.venta_id',
                'v.fecha as venta_fecha',
                'v.estado as venta_estado',
                'cu.cliente_id',
                'c.nombre as cliente_nombre',
                'cu.cuenta_origen_id',
                'cu.nombre',
                'cu.total',
                'cu.descuento',
                'cu.propina',
                'cu.estado',
                'cu.metodo_pago',
                'cu.created_at',
                'cu.updated_at',
            ]);

        if (! empty($datos['estado'])) {
            $consulta->where('cu.estado', $datos['estado']);
        }

        if (! empty($datos['venta_id'])) {
            $consulta->where('cu.venta_id', (int) $datos['venta_id']);
        }

        if (! empty($datos['cliente_id'])) {
            $consulta->where('cu.cliente_id', (int) $datos['cliente_id']);
        }

        if (! empty($datos['buscar'])) {
            $consulta->where('cu.nombre', 'like', '%'.trim((string) $datos['buscar']).'%');
        }

        $porPagina = (int) ($datos['per_page'] ?? 20);
        $pagina = (int) ($datos['page'] ?? 1);

        $cuentas = $consulta->orderByDesc('cu.id')
            ->paginate($porPagina, ['*'], 'page', $pagina);

        // `cuentas.total` es el consumo. El importe a cobrar aplica la fórmula
        // documentada del proyecto: consumo − descuento + propina.
        $items = collect($cuentas->items())
            ->map(fn ($cuenta) => $this->conTotalACobrar($cuenta))
            ->all();

        return RespuestaApi::ok(
            'cuentas_obtenidas',
            'Cuentas consultadas correctamente.',
            ['cuentas' => $items],
            PaginacionApi::meta($cuentas)
        );
    }

    /**
     * GET /api/v1/cuentas/{id}
     *
     * Incluye la venta asociada, el cliente y los productos asignados.
     */
    public function show(int $id): JsonResponse
    {
        $cuenta = DB::table('cuentas as cu')
            ->leftJoin('ventas as v', 'v.id', '=', 'cu.venta_id')
            ->leftJoin('clientes as c', 'c.id', '=', 'cu.cliente_id')
            ->leftJoin('mesas as m', 'm.id', '=', 'v.mesa_id')
            ->select([
                'cu.id',
                'cu.venta_id',
                'cu.cliente_id',
                'c.nombre as cliente_nombre',
                'cu.cuenta_origen_id',
                'cu.nombre',
                'cu.total',
                'cu.descuento',
                'cu.descuento_motivo',
                'cu.propina',
                'cu.estado',
                'cu.apertura_id',
                'cu.metodo_pago',
                'cu.banco',
                'cu.monto_recibido',
                'cu.cambio',
                'cu.usuario_cobro',
                'cu.created_at',
                'cu.updated_at',
                'v.fecha as venta_fecha',
                'v.estado as venta_estado',
                'v.monto as venta_monto',
                'v.mesa_id',
                'm.numero as mesa_numero',
            ])
            ->where('cu.id', $id)
            ->first();

        if ($cuenta === null) {
            return RespuestaApi::error(
                'cuenta_no_encontrada',
                'La cuenta con el identificador especificado no existe.',
                404
            );
        }

        // Relación compuesta: se exige cuenta_id y venta_id en el detalle, y
        // se enlaza con venta_detalles por (id, venta_id), no solo por id.
        $detalles = DB::table('cuenta_detalles as cd')
            ->join('venta_detalles as vd', function ($union) {
                $union->on('vd.id', '=', 'cd.venta_detalle_id')
                    ->on('vd.venta_id', '=', 'cd.venta_id');
            })
            ->leftJoin('productos as p', 'p.id', '=', 'vd.producto_id')
            ->select([
                'cd.id',
                'cd.venta_id',
                'cd.cuenta_id',
                'cd.venta_detalle_id',
                'cd.cantidad',
                'cd.subtotal',
                'cd.eliminado',
                'cd.eliminado_en',
                'vd.producto_id',
                'p.nombre as producto_nombre',
                'vd.precio_unitario',
                'vd.cantidad as cantidad_venta',
                'vd.subtotal as subtotal_venta',
                'vd.estado as estado_detalle',
                'vd.estado_preparacion',
                'vd.notas',
            ])
            ->where('cd.cuenta_id', $cuenta->id)
            ->where('cd.venta_id', $cuenta->venta_id)
            ->orderBy('cd.id')
            ->get()
            ->map(function ($detalle) {
                // SQLite/MySQL devuelven 0/1; la API publica un booleano.
                $detalle->eliminado = (bool) $detalle->eliminado;

                return $detalle;
            });

        $totalACobrar = $this->calcularTotalACobrar($cuenta);

        return RespuestaApi::ok(
            'cuenta_obtenida',
            'Cuenta consultada correctamente.',
            [
                'cuenta' => [
                    'id' => (int) $cuenta->id,
                    'venta_id' => (int) $cuenta->venta_id,
                    'cliente_id' => $cuenta->cliente_id !== null ? (int) $cuenta->cliente_id : null,
                    'cliente_nombre' => $cuenta->cliente_nombre,
                    'cuenta_origen_id' => $cuenta->cuenta_origen_id !== null ? (int) $cuenta->cuenta_origen_id : null,
                    'nombre' => $cuenta->nombre,
                    'total' => (float) $cuenta->total,
                    'descuento' => (float) $cuenta->descuento,
                    'descuento_motivo' => $cuenta->descuento_motivo,
                    'propina' => (float) $cuenta->propina,
                    'total_a_cobrar' => $totalACobrar,
                    'estado' => $cuenta->estado,
                    'apertura_id' => $cuenta->apertura_id !== null ? (int) $cuenta->apertura_id : null,
                    'metodo_pago' => $cuenta->metodo_pago,
                    'banco' => $cuenta->banco,
                    'monto_recibido' => $cuenta->monto_recibido !== null ? (float) $cuenta->monto_recibido : null,
                    'cambio' => $cuenta->cambio !== null ? (float) $cuenta->cambio : null,
                    'usuario_cobro' => $cuenta->usuario_cobro !== null ? (int) $cuenta->usuario_cobro : null,
                    'created_at' => $cuenta->created_at,
                    'updated_at' => $cuenta->updated_at,
                    'venta' => [
                        'id' => (int) $cuenta->venta_id,
                        'fecha' => $cuenta->venta_fecha,
                        'estado' => $cuenta->venta_estado,
                        'monto' => $cuenta->venta_monto !== null ? (float) $cuenta->venta_monto : null,
                        'mesa_id' => $cuenta->mesa_id !== null ? (int) $cuenta->mesa_id : null,
                        'mesa_numero' => $cuenta->mesa_numero,
                    ],
                    'detalles' => $detalles,
                ],
            ]
        );
    }

    /**
     * Agrega `total_a_cobrar` a una fila del listado sin alterar la fila de
     * base de datos (es un stdClass en memoria).
     */
    private function conTotalACobrar(object $cuenta): object
    {
        $cuenta->total = (float) $cuenta->total;
        $cuenta->descuento = (float) $cuenta->descuento;
        $cuenta->propina = (float) $cuenta->propina;
        $cuenta->total_a_cobrar = $this->calcularTotalACobrar($cuenta);

        return $cuenta;
    }

    private function calcularTotalACobrar(object $cuenta): float
    {
        return round(
            (float) $cuenta->total - (float) $cuenta->descuento + (float) $cuenta->propina,
            2
        );
    }
}
