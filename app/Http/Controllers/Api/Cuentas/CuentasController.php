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
                'cu.descuento_motivo',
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

    /**
     * POST /api/v1/cuentas
     *
     * Abrir una nueva cuenta.
     * Permisos: ADMIN, GERENTE, CAJERO y MESERO.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function store(Request $request): JsonResponse
    {
        $validador = Validator::make($request->all(), [
            'venta_id' => ['sometimes', 'integer', 'min:1'],
            'cliente_id' => ['sometimes', 'integer', 'min:1'],
            'mesa_id' => ['sometimes', 'integer', 'min:1'],
            'nombre' => ['sometimes', 'string', 'max:100'],
            'metodo_pago' => ['sometimes', 'string', 'max:50'],
            'banco' => ['sometimes', 'string', 'max:50'],
        ], [
            'venta_id.integer' => 'El ID de venta debe ser un número entero.',
            'venta_id.min' => 'El ID de venta debe ser mayor a 0.',
            'mesa_id.integer' => 'El ID de mesa debe ser un número entero.',
            'mesa_id.min' => 'El ID de mesa debe ser mayor a 0.',
        ]);

        if ($validador->fails()) {
            return RespuestaApi::validacion($validador->errors()->toArray());
        }

        $datos = $validador->validated();

        // Verificar que la venta existe si se proporciona
        if (! empty($datos['venta_id'])) {
            $ventaExiste = DB::table('ventas')->where('id', $datos['venta_id'])->exists();

            if (!$ventaExiste) {
                return RespuestaApi::error(
                    'venta_no_encontrada',
                    'La venta especificada no existe.',
                    404
                );
            }
        }

        // Verificar que la mesa existe si se proporciona
        if (! empty($datos['mesa_id'])) {
            $mesaExiste = DB::table('mesas')->where('id', $datos['mesa_id'])->exists();

            if (!$mesaExiste) {
                return RespuestaApi::error(
                    'mesa_no_encontrada',
                    'La mesa especificada no existe.',
                    404
                );
            }
        }

        // Verificar que el cliente existe si se proporciona
        if (! empty($datos['cliente_id'])) {
            $clienteExiste = DB::table('clientes')->where('id', $datos['cliente_id'])->where('activo', true)->exists();

            if (!$clienteExiste) {
                return RespuestaApi::error(
                    'cliente_no_encontrado',
                    'El cliente especificado no existe o está inactivo.',
                    404
                );
            }
        }

        $ahora = now();

        $cuentaId = DB::table('cuentas')->insertGetId([
            'venta_id' => $datos['venta_id'] ?? null,
            'cliente_id' => $datos['cliente_id'] ?? null,
            'mesa_id' => $datos['mesa_id'] ?? null,
            'nombre' => $datos['nombre'] ?? 'Cuenta #' . uniqid(),
            'metodo_pago' => $datos['metodo_pago'] ?? null,
            'banco' => $datos['banco'] ?? null,
            'total' => 0,
            'descuento' => 0,
            'descuento_motivo' => null,
            'propina' => 0,
            'estado' => 'ABIERTA',
            'monto_recibido' => 0,
            'cambio' => 0,
            'usuario_cobro' => auth()->id() ?? null,
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ]);

        return RespuestaApi::created(
            'cuenta_creada',
            'Cuenta abierta correctamente.',
            ['id' => $cuentaId, 'estado' => 'ABIERTA', 'nombre' => 'Cuenta #' . uniqid()]
        );
    }

    /**
     * PUT /api/v1/cuentas/{id}
     *
     * Actualizar una cuenta (agregar productos, aplicar descuento/propina, cobrar, cancelar).
     * Permisos: ADMIN, GERENTE, CAJERO y MESERO.
     *
     * Las operaciones disponibles:
     * - Agregar productos al detalle (via venta_detalle_id)
     * - Aplicar descuento y propina
     * - Cobrar la cuenta
     * - Cancelar la cuenta
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $cuenta = DB::table('cuentas')->where('id', $id)->first();

        if ($cuenta === null) {
            return RespuestaApi::error(
                'cuenta_no_encontrada',
                'La cuenta con el identificador especificado no existe.',
                404
            );
        }

        // Validar que la cuenta no esté ya en un estado terminal
        if (in_array($cuenta->estado, ['CANCELADA', 'ANULADA'])) {
            return RespuestaApi::error(
                'estado_cuenta_no_modificable',
                'No se puede modificar una cuenta cancelada o anulada.',
                409
            );
        }

        $validador = Validator::make($request->all(), [
            'accion' => ['required', 'string', 'in:agregar_producto,ap_descuento_y_propina,cobrar,cancelar'],
            'venta_detalle_id' => ['sometimes', 'integer', 'min:1'],
            'cantidad' => ['sometimes', 'integer', 'min:1'],
            'descuento' => ['sometimes', 'numeric', 'min:0', 'max:999999'],
            'descuento_motivo' => ['sometimes', 'string', 'max:100'],
            'propina' => ['sometimes', 'numeric', 'min:0'],
            'metodo_pago' => ['sometimes', 'string', 'max:50'],
            'banco' => ['sometimes', 'string', 'max:50'],
            'monto_recibido' => ['sometimes', 'numeric', 'min:0'],
        ], [
            'accion.required' => 'La acción es obligatoria.',
            'accion.in' => 'Acción no válida. Use: agregar_producto, ap_descuento_y_propina, cobrar o cancelar.',
            'venta_detalle_id.integer' => 'El ID de detalle de venta debe ser un número entero.',
            'cantidad.integer' => 'La cantidad debe ser un número entero.',
            'cantidad.min' => 'La cantidad debe ser al menos 1.',
            'descuento.min' => 'El descuento no puede ser negativo.',
            'propina.min' => 'La propina no puede ser negativa.',
        ]);

        if ($validador->fails()) {
            return RespuestaApi::validacion($validador->errors()->toArray());
        }

        $datos = $validador->validated();
        $ahora = now();

        // Agregar producto a la cuenta
        if ($datos['accion'] === 'agregar_producto') {
            $ventaDetalleId = $datos['venta_detalle_id'];
            $cantidad = $datos['cantidad'] ?? 1;

            if (is_null($ventaDetalleId)) {
                return RespuestaApi::error(
                    'venta_detalle_id_requerido',
                    'El ID de detalle de venta es requerido para agregar un producto.',
                    422
                );
            }

            // Verificar que el detalle de venta existe
            $detalleVenta = DB::table('venta_detalles')->where('id', $ventaDetalleId)->first();

            if ($detalleVenta === null) {
                return RespuestaApi::error(
                    'venta_detalle_no_encontrado',
                    'El detalle de venta especificado no existe.',
                    404
                );
            }

            // Agregar el producto al detalle de la cuenta
            $existente = DB::table('cuenta_detalles')
                ->where('cuenta_id', $cuenta->id)
                ->where('venta_detalle_id', $ventaDetalleId)
                ->first();

            if ($existente) {
                // Ya existe: incrementar la cantidad
                DB::table('cuenta_detalles')
                    ->where('cuenta_id', $cuenta->id)
                    ->where('venta_detalle_id', $ventaDetalleId)
                    ->increment('cantidad', $cantidad);
            } else {
                // Crear nuevo registro
                DB::table('cuenta_detalles')->insert([
                    'cuenta_id' => $cuenta->id,
                    'venta_id' => $cuenta->venta_id,
                    'venta_detalle_id' => $ventaDetalleId,
                    'cantidad' => $cantidad,
                    'subtotal' => $detalleVenta->precio_unitario * $cantidad,
                    'eliminado' => 0,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);
            }

            // Recalcular el total de la cuenta
            $totalActual = DB::table('cuenta_detalles')
                ->where('cuenta_id', $cuenta->id)
                ->where('eliminado', 0)
                ->sum(DB::raw('subtotal'));

            DB::table('cuentas')->where('id', $cuenta->id)->update([
                'total' => $totalActual,
                'updated_at' => $ahora,
            ]);

            $cuentaActualizado = DB::table('cuentas')->where('id', $cuenta->id)->first();

            return RespuestaApi::ok(
                'producto_agregado',
                'Producto agregado a la cuenta correctamente.',
                ['cuenta' => ['total_a_cobrar' => $this->calcularTotalACobrar($cuentaActualizado)]]
            );
        }

        // Aplicar descuento y propina
        if ($datos['accion'] === 'ap_descuento_y_propina') {
            $descuento = $datos['descuento'] ?? 0;
            $descuentoMotivo = $datos['descuento_motivo'] ?? '';
            $propina = $datos['propina'] ?? 0;

            // Validaciones
            if ($descuento < 0) {
                return RespuestaApi::error(
                    'descuento_invalido',
                    'El descuento no puede ser negativo.',
                    422
                );
            }

            if ($propina < 0) {
                return RespuestaApi::error(
                    'propina_invalida',
                    'La propina no puede ser negativa.',
                    422
                );
            }

            // Actualizar la cuenta con el descuento y propina
            DB::table('cuentas')->where('id', $cuenta->id)->update([
                'descuento' => $descuento,
                'descuento_motivo' => $descuentoMotivo,
                'propina' => $propina,
                'updated_at' => $ahora,
            ]);

            $cuentaActualizado = DB::table('cuentas')->where('id', $cuenta->id)->first();

            return RespuestaApi::ok(
                'descuento_y_propina_aplicada',
                'Descuento y propina aplicados correctamente.',
                ['cuenta' => ['total_a_cobrar' => $this->calcularTotalACobrar($cuentaActualizado)]]
            );
        }

        // Cobrar la cuenta
        if ($datos['accion'] === 'cobrar') {
            $montoRecibido = $datos['monto_recibido'] ?? $cuenta->total;

            // Validar que el monto recibido sea suficiente
            if ($montoRecibido < $cuenta->total) {
                return RespuestaApi::error(
                    'monto_insuficiente',
                    'El monto recibido es insuficiente para cubrir el total de la cuenta.',
                    422
                );
            }

            $cambio = round($montoRecibido - $cuenta->total, 2);

            // Actualizar la cuenta como pagada
            DB::table('cuentas')->where('id', $cuenta->id)->update([
                'estado' => 'PAGADA',
                'monto_recibido' => $montoRecibido,
                'cambio' => $cambio,
                'metodo_pago' => $cuenta->metodo_pago, // Mantener el método de pago original o nulo
                'banco' => $cuenta->banco,
                'updated_at' => $ahora,
            ]);

            // Cerrar la venta asociada si existe
            if (! is_null($cuenta->venta_id)) {
                DB::table('ventas')->where('id', $cuenta->venta_id)->update([
                    'estado' => 'PAGADA',
                    'updated_at' => $ahora,
                ]);
            }

            return RespuestaApi::ok(
                'cuenta_cobrada',
                'Cuenta cobrada correctamente.',
                ['cuenta' => [
                    'id' => $cuenta->id,
                    'total_a_cobrar' => 0,
                    'cambio' => $cambio,
                    'estado' => 'PAGADA',
                ]]
            );
        }

        // Cancelar la cuenta
        if ($datos['accion'] === 'cancelar') {
            // Motivo de cancelación
            $motivo = $datos['descuento_motivo'] ?? 'Cancelada';

            // Actualizar la cuenta como cancelada
            DB::table('cuentas')->where('id', $cuenta->id)->update([
                'estado' => 'CANCELADA',
                'descuento_motivo' => $motivo,
                'updated_at' => $ahora,
            ]);

            // Cerrar la venta asociada si existe
            if (! is_null($cuenta->venta_id)) {
                DB::table('ventas')->where('id', $cuenta->venta_id)->update([
                    'estado' => 'CANCELADA',
                    'updated_at' => $ahora,
                ]);
            }

            return RespuestaApi::ok(
                'cuenta_cancelada',
                'Cuenta cancelada correctamente.',
                ['cuenta' => ['id' => $cuenta->id, 'estado' => 'CANCELADA']]
            );
        }

        return RespuestaApi::error(
            'accion_no_identificada',
            'No se pudo identificar la acción a realizar.',
            400
        );
    }
}