<?php

namespace App\Http\Controllers\Api\Facturas;

use App\Http\Controllers\Controller;
use App\Support\PaginacionApi;
use App\Support\RespuestaApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Consulta de facturas para la API v1 (solo lectura).
 *
 * No emite, no anula, no modifica, no genera correlativos ni toca pagos o
 * caja. Las rutas están protegidas por `auth:sanctum` + `api.autenticado`
 * (ADMIN y GERENTE).
 *
 * FUENTE DE VERDAD
 * ----------------
 * Se leen las columnas reales de `facturas`:
 *   numero_factura, venta_id, cuenta_id, mesa, detalle_consumo, total,
 *   fecha_emision, usuario_id, estado.
 *
 * `facturas.mesa` es una etiqueta histórica (varchar) guardada al emitir.
 * La relación real con la mesa es `ventas.mesa_id -> mesas.id`; se devuelven
 * ambas para no alterar el dato histórico ni perder la referencia actual.
 *
 * `detalle_consumo` es JSON en las facturas del POS Laravel, pero el
 * histórico puede tener otros formatos. Se valida antes de transformarlo y,
 * si no es JSON, se devuelve como texto sin inventar líneas.
 */
class FacturasController extends Controller
{
    /** Tope de elementos por página exigido por el contrato de la API. */
    private const MAX_POR_PAGINA = 100;

    /** Valores reales del enum `facturas.estado`. */
    private const ESTADOS = ['EMITIDA', 'ANULADA'];

    /**
     * Columnas comunes del listado y del detalle.
     *
     * @var array<int, string>
     */
    private const COLUMNAS = [
        'f.id',
        'f.numero_factura',
        'f.venta_id',
        'f.cuenta_id',
        'c.nombre as cuenta_nombre',
        'f.mesa',
        'f.total',
        'f.fecha_emision',
        'f.usuario_id',
        'u.nombre as usuario_nombre',
        'f.estado',
        'v.mesa_id',
        'm.numero as mesa_numero',
    ];

    /**
     * GET /api/v1/facturas
     *
     * Filtros: estado, fecha_desde, fecha_hasta, venta_id, cuenta_id,
     * usuario_id, page y per_page.
     */
    public function index(Request $request): JsonResponse
    {
        $validador = Validator::make($request->query(), [
            'estado' => ['nullable', 'in:'.implode(',', self::ESTADOS)],
            'fecha_desde' => ['nullable', 'date_format:Y-m-d'],
            'fecha_hasta' => ['nullable', 'date_format:Y-m-d'],
            'venta_id' => ['nullable', 'integer', 'min:1'],
            'cuenta_id' => ['nullable', 'integer', 'min:1'],
            'usuario_id' => ['nullable', 'integer', 'min:1'],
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

        $consulta = DB::table('facturas as f')
            ->leftJoin('ventas as v', 'v.id', '=', 'f.venta_id')
            ->leftJoin('cuentas as c', 'c.id', '=', 'f.cuenta_id')
            ->leftJoin('usuarios as u', 'u.id', '=', 'f.usuario_id')
            ->leftJoin('mesas as m', 'm.id', '=', 'v.mesa_id')
            ->select(self::COLUMNAS);

        if (! empty($datos['estado'])) {
            $consulta->where('f.estado', $datos['estado']);
        }

        // Se usa la fecha REAL de emisión, no created_at.
        if (! empty($datos['fecha_desde'])) {
            $consulta->where('f.fecha_emision', '>=', $datos['fecha_desde'].' 00:00:00');
        }

        if (! empty($datos['fecha_hasta'])) {
            $consulta->where('f.fecha_emision', '<=', $datos['fecha_hasta'].' 23:59:59');
        }

        if (! empty($datos['venta_id'])) {
            $consulta->where('f.venta_id', (int) $datos['venta_id']);
        }

        if (! empty($datos['cuenta_id'])) {
            $consulta->where('f.cuenta_id', (int) $datos['cuenta_id']);
        }

        if (! empty($datos['usuario_id'])) {
            $consulta->where('f.usuario_id', (int) $datos['usuario_id']);
        }

        $porPagina = (int) ($datos['per_page'] ?? 20);
        $pagina = (int) ($datos['page'] ?? 1);

        $facturas = $consulta->orderByDesc('f.fecha_emision')
            ->orderByDesc('f.id')
            ->paginate($porPagina, ['*'], 'page', $pagina);

        return RespuestaApi::ok(
            'facturas_obtenidas',
            'Facturas consultadas correctamente.',
            ['facturas' => $facturas->items()],
            PaginacionApi::meta($facturas)
        );
    }

    /**
     * GET /api/v1/facturas/{id}
     *
     * Incluye los datos históricos de la factura y el detalle de consumo
     * validado. No recalcula importes ni consulta pagos.
     */
    public function show(int $id): JsonResponse
    {
        $factura = DB::table('facturas as f')
            ->leftJoin('ventas as v', 'v.id', '=', 'f.venta_id')
            ->leftJoin('cuentas as c', 'c.id', '=', 'f.cuenta_id')
            ->leftJoin('usuarios as u', 'u.id', '=', 'f.usuario_id')
            ->leftJoin('mesas as m', 'm.id', '=', 'v.mesa_id')
            ->leftJoin('clientes as cl', 'cl.id', '=', DB::raw('COALESCE(c.cliente_id, v.cliente_id)'))
            ->select([
                ...self::COLUMNAS,
                'f.detalle_consumo',
                'v.fecha as venta_fecha',
                'v.estado as venta_estado',
                'cl.nombre as cliente_nombre',
                'cl.identificacion as cliente_identificacion',
            ])
            ->where('f.id', $id)
            ->first();

        if ($factura === null) {
            return RespuestaApi::error(
                'factura_no_encontrada',
                'La factura con el identificador especificado no existe.',
                404
            );
        }

        $detalle = $this->normalizarDetalleConsumo($factura->detalle_consumo);

        // El snapshot del cliente guardado en el JSON es histórico; si no
        // existe, se usa el cliente actual de la venta/cuenta. Se omite el
        // teléfono del snapshot: no es necesario para el comprobante.
        $cliente = $detalle['cliente_snapshot'];

        if ($cliente === null && $factura->cliente_nombre !== null) {
            $cliente = [
                'nombre' => $factura->cliente_nombre,
                'identificacion' => $factura->cliente_identificacion,
            ];
        }

        return RespuestaApi::ok(
            'factura_obtenida',
            'Factura consultada correctamente.',
            [
                'factura' => [
                    'id' => (int) $factura->id,
                    'numero_factura' => $factura->numero_factura,
                    'venta_id' => (int) $factura->venta_id,
                    'cuenta_id' => $factura->cuenta_id !== null ? (int) $factura->cuenta_id : null,
                    'cuenta_nombre' => $factura->cuenta_nombre,
                    'mesa' => $factura->mesa,
                    'mesa_id' => $factura->mesa_id !== null ? (int) $factura->mesa_id : null,
                    'mesa_numero' => $factura->mesa_numero,
                    'total' => $factura->total,
                    'fecha_emision' => $factura->fecha_emision,
                    'usuario_id' => (int) $factura->usuario_id,
                    'usuario_nombre' => $factura->usuario_nombre,
                    'estado' => $factura->estado,
                    'venta' => [
                        'id' => (int) $factura->venta_id,
                        'fecha' => $factura->venta_fecha,
                        'estado' => $factura->venta_estado,
                        'mesa_id' => $factura->mesa_id !== null ? (int) $factura->mesa_id : null,
                        'mesa_numero' => $factura->mesa_numero,
                    ],
                    'cliente' => $cliente,
                ],
                'detalle_consumo' => $detalle['detalle'],
            ]
        );
    }

    /**
     * Valida y normaliza `detalle_consumo` sin inventar datos.
     *
     * Formatos reales:
     *  - POS Laravel: JSON {"nota","lineas","cuenta","ajustes","cliente_snapshot"}.
     *  - Histórico: texto plano o JSON parcial con otras claves.
     *
     * @return array{detalle: array<string, mixed>, cliente_snapshot: ?array{nombre: ?string, identificacion: ?string}}
     */
    private function normalizarDetalleConsumo(mixed $detalle): array
    {
        $vacio = [
            'formato' => 'vacio',
            'nota' => null,
            'lineas' => [],
            'cuenta' => null,
            'ajustes' => null,
            'texto' => null,
        ];

        if (! is_string($detalle) || trim($detalle) === '') {
            return ['detalle' => $vacio, 'cliente_snapshot' => null];
        }

        $decodificado = json_decode($detalle, true);

        // JSON inválido o escalar: es un texto histórico. Se devuelve tal cual,
        // sin fabricar líneas ni ajustes.
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decodificado)) {
            return [
                'detalle' => [
                    'formato' => 'texto',
                    'nota' => null,
                    'lineas' => [],
                    'cuenta' => null,
                    'ajustes' => null,
                    'texto' => $detalle,
                ],
                'cliente_snapshot' => null,
            ];
        }

        $lineas = [];

        if (isset($decodificado['lineas']) && is_array($decodificado['lineas'])) {
            foreach ($decodificado['lineas'] as $linea) {
                if (! is_array($linea)) {
                    continue;
                }

                // Solo se conservan las claves conocidas que existan realmente.
                $normalizada = [];

                foreach (['producto', 'cantidad', 'precio', 'subtotal', 'requiere_cocina'] as $campo) {
                    if (! array_key_exists($campo, $linea)) {
                        continue;
                    }

                    $valor = $linea[$campo];

                    $normalizada[$campo] = match ($campo) {
                        'producto' => is_scalar($valor) ? (string) $valor : null,
                        'cantidad' => is_numeric($valor) ? (int) $valor : null,
                        'precio', 'subtotal' => is_numeric($valor) ? (float) $valor : null,
                        'requiere_cocina' => is_bool($valor) ? $valor : (is_numeric($valor) ? (bool) $valor : null),
                    };
                }

                if ($normalizada !== []) {
                    $lineas[] = $normalizada;
                }
            }
        }

        $clienteSnapshot = null;

        if (isset($decodificado['cliente_snapshot']) && is_array($decodificado['cliente_snapshot'])) {
            $snapshot = $decodificado['cliente_snapshot'];

            $clienteSnapshot = [
                'nombre' => isset($snapshot['nombre']) && is_scalar($snapshot['nombre'])
                    ? (string) $snapshot['nombre']
                    : null,
                'identificacion' => isset($snapshot['identificacion']) && is_scalar($snapshot['identificacion'])
                    ? (string) $snapshot['identificacion']
                    : null,
            ];
        }

        return [
            'detalle' => [
                'formato' => 'json',
                'nota' => isset($decodificado['nota']) && is_scalar($decodificado['nota'])
                    ? (string) $decodificado['nota']
                    : null,
                'lineas' => $lineas,
                'cuenta' => isset($decodificado['cuenta']) && is_scalar($decodificado['cuenta'])
                    ? (string) $decodificado['cuenta']
                    : null,
                'ajustes' => isset($decodificado['ajustes']) && is_array($decodificado['ajustes'])
                    ? $decodificado['ajustes']
                    : null,
                'texto' => null,
            ],
            'cliente_snapshot' => $clienteSnapshot,
        ];
    }
}
