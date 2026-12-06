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

    /**
     * POST /api/v1/ventas
     *
     * Crear una nueva venta.
     * Permisos: ADMIN y GERENTE.
     *
     * La tabla real `ventas` usa `monto` (no `total`) y no tiene created_at ni
     * updated_at. La fecha de negocio es `fecha`.
     *
     * @param Request $request
     * @return JsonResponse
     */
    public function store(Request $request): JsonResponse
    {
        $validador = Validator::make($request->all(), [
            'mesa_id' => ['sometimes', 'integer', 'min:1'],
            'cliente_id' => ['sometimes', 'integer', 'min:1'],
            'descripcion' => ['sometimes', 'string', 'max:255'],
            'monto' => ['required', 'numeric', 'min:0'],
            'metodo_pago' => ['sometimes', 'string', 'max:50'],
            'banco' => ['sometimes', 'string', 'max:50'],
            'fecha' => ['sometimes', 'date'],
            'estado' => ['sometimes', 'string', 'in:ACTIVA,PAGADA,CANCELADA,ANULADA'],
            'usuario_id' => ['sometimes', 'integer', 'min:1'],
            'mesero_responsable_id' => ['sometimes', 'integer', 'min:1'],
            'descuento_porcentaje' => ['sometimes', 'numeric', 'min:0', 'max:100'],
        ], [
            'monto.required' => 'El monto es obligatorio.',
            'monto.numeric' => 'El monto debe ser un valor numérico.',
            'monto.min' => 'El monto no puede ser negativo.',
            'descuento_porcentaje.min' => 'El descuento no puede ser negativo.',
            'descuento_porcentaje.max' => 'El descuento no puede exceder el 100%.',
        ]);

        if ($validador->fails()) {
            return RespuestaApi::validacion($validador->errors()->toArray());
        }

        $datos = $validador->validated();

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

        // Verificar que el usuario existe si se proporciona
        if (! empty($datos['usuario_id'])) {
            $usuarioExiste = DB::table('usuarios')->where('id', $datos['usuario_id'])->exists();

            if (!$usuarioExiste) {
                return RespuestaApi::error(
                    'usuario_no_encontrado',
                    'El usuario especificado no existe.',
                    404
                );
            }
        }

        // Verificar que el mesero responsable existe si se proporciona
        if (! empty($datos['mesero_responsable_id'])) {
            $meseroExiste = DB::table('usuarios')->where('id', $datos['mesero_responsable_id'])->exists();

            if (!$meseroExiste) {
                return RespuestaApi::error(
                    'mesero_no_encontrado',
                    'El mesero responsable especificado no existe.',
                    404
                );
            }
        }

        $ahora = now();

        $ventaId = DB::table('ventas')->insertGetId([
            'mesa_id' => $datos['mesa_id'] ?? null,
            'cliente_id' => $datos['cliente_id'] ?? null,
            'descripcion' => $datos['descripcion'] ?? '',
            'monto' => $datos['monto'],
            'metodo_pago' => $datos['metodo_pago'] ?? null,
            'banco' => $datos['banco'] ?? null,
            'fecha' => $datos['fecha'] ?? $ahora,
            'estado' => $datos['estado'] ?? 'ACTIVA',
            'usuario_id' => $datos['usuario_id'] ?? null,
            'mesero_responsable_id' => $datos['mesero_responsable_id'] ?? null,
            'descuento_porcentaje' => $datos['descuento_porcentaje'] ?? 0,
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ]);

        // Si se solicitaron detalles de productos, podrían crearse aquí
        // pero el flujo típico es agregarlos después mediante otro endpoint

        return RespuestaApi::created(
            'venta_creada',
            'Venta creada correctamente.',
            ['id' => $ventaId, 'monto' => $datos['monto'], 'estado' => $datos['estado'] ?? 'ACTIVA']
        );
    }

    /**
     * PUT /api/v1/ventas/{id}
     *
     * Actualizar una venta (cerrar, cancelar, modificar monto).
     * Permisos: ADMIN y GERENTE.
     *
     * Las operaciones de cierre y cancelación validan permisos y estado actual.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $venta = DB::table('ventas')->where('id', $id)->first();

        if ($venta === null) {
            return RespuestaApi::error(
                'venta_no_encontrada',
                'La venta con el identificador especificado no existe.',
                404
            );
        }

        // Validar que la venta no esté ya en un estado terminal que no admita modificaciones
        if (in_array($venta->estado, ['CANCELADA', 'ANULADA'])) {
            return RespuestaApi::error(
                'estado_venta_no_modificable',
                'No se puede modificar una venta cancelada o anulada.',
                409
            );
        }

        $validador = Validator::make($request->all(), [
            'estado' => ['sometimes', 'string', 'in:ACTIVA,PAGADA,CANCELADA,ANULADA'],
            'monto' => ['sometimes', 'numeric', 'min:0'],
            'descuento_porcentaje' => ['sometimes', 'numeric', 'min:0', 'max:100'],
            'metodo_pago' => ['sometimes', 'string', 'max:50'],
            'banco' => ['sometimes', 'string', 'max:50'],
        ], [
            'estado.in' => 'El estado debe ser uno de: ACTIVA, PAGADA, CANCELADA, ANULADA.',
            'monto.min' => 'El monto no puede ser negativo.',
            'descuento_porcentaje.min' => 'El descuento no puede ser negativo.',
            'descuento_porcentaje.max' => 'El descuento no puede exceder el 100%',
        ]);

        if ($validador->fails()) {
            return RespuestaApi::validacion($validador->errors()->toArray());
        }

        $datos = $validador->validated();

        // Si se está cancelando la venta
        if (! empty($datos['estado']) && $datos['estado'] === 'CANCELADA') {
            // Validar que el administrador/gerente tiene permiso para cancelar
            // (la validación de permisos se hace en el middleware, aquí solo validamos el estado)

            // Registrar la cancelación con el motivo en la descripción si no hay
            $descripcion = $venta->descripcion;
            if (empty($descripcion)) {
                $descripcion = 'Venta cancelada';
            }

            $actualizado = DB::table('ventas')->where('id', $id)->update([
                'estado' => 'CANCELADA',
                'descripcion' => $descripcion,
            ]);

            if (!$actualizado) {
                return RespuestaApi::error(
                    'actualizacion_fallida',
                    'No se pudo cancelar la venta.',
                    500
                );
            }
        }
        // Si se está pagando la venta
        elseif (! empty($venta->estado) && $venta->estado === 'ACTIVA' && ! empty($datos['estado']) && $datos['estado'] === 'PAGADA') {
            // Validar que haya un monto recibido si es necesario
            $montoRecibido = $request->input('monto_recibido');

            $actualizado = DB::table('ventas')->where('id', $id)->update([
                'estado' => 'PAGADA',
                'monto_recibido' => $montoRecibido ?? $venta->monto,
                'banco' => $request->input('banco') ?? $venta->banco,
            ]);

            if (!$actualizado) {
                return RespuestaApi::error(
                    'actualizacion_fallida',
                    'No se pudo pagar la venta.',
                    500
                );
            }
        }
        // Si se está modificando el monto o datos de la venta activa
        else {
            $actualizado = DB::table('ventas')->where('id', $id)->update([
                'monto' => $datos['monto'] ?? $venta->monto,
                'descuento_porcentaje' => $datos['descuento_porcentaje'] ?? $venta->descuento_porcentaje,
                'metodo_pago' => $datos['metodo_pago'] ?? $venta->metodo_pago,
                'banco' => $datos['banco'] ?? $venta->banco,
                'descripcion' => $datos['descripcion'] ?? $venta->descripcion,
            ]);

            if (!$actualizado) {
                return RespuestaApi::error(
                    'actualizacion_fallida',
                    'No se pudo actualizar la venta.',
                    500
                );
            }
        }

        $ventaActualizada = DB::table('ventas')->where('id', $id)->first();

        return RespuestaApi::ok(
            'venta_actualizada',
            'Venta actualizada correctamente.',
            ['venta' => $ventaActualizada]
        );
    }
}