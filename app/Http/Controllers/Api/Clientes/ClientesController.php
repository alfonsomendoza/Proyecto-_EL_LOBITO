<?php

namespace App\Http\Controllers\Api\Clientes;

use App\Http\Controllers\Controller;
use App\Support\PaginacionApi;
use App\Support\RespuestaApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Consulta de clientes para la API v1.
 *
 * Solo lectura: no crea, modifica ni elimina clientes. Las rutas están
 * protegidas por `auth:sanctum` + `api.autenticado` (ADMIN y GERENTE).
 *
 * No se exponen hashes, secretos, tokens ni datos internos de autenticación.
 */
class ClientesController extends Controller
{
    /** Tope de elementos por página exigido por el contrato de la API. */
    private const MAX_POR_PAGINA = 100;

    /**
     * Columnas reales de `clientes` que se devuelven al cliente Flutter.
     *
     * `telefono_normalizado` e `identificacion_normalizada` son auxiliares de
     * búsqueda interna y no se publican. `direccion` y `sujeto_retenciones` se
     * incluyen porque son datos operativos del cliente, no secretos.
     *
     * @var array<int, string>
     */
    private const COLUMNAS = [
        'id',
        'nombre',
        'telefono',
        'identificacion',
        'direccion',
        'activo',
        'sujeto_retenciones',
        'creado_en',
    ];

    /**
     * GET /api/v1/clientes
     *
     * Filtros: buscar, nombre, telefono, identificacion, activo,
     * page y per_page.
     */
    public function index(Request $request): JsonResponse
    {
        $validador = Validator::make($request->query(), [
            'buscar' => ['nullable', 'string', 'max:100'],
            'nombre' => ['nullable', 'string', 'max:150'],
            'telefono' => ['nullable', 'string', 'max:30'],
            'identificacion' => ['nullable', 'string', 'max:50'],
            'activo' => ['nullable', 'in:0,1,todos'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_POR_PAGINA],
        ], [
            'activo.in' => 'El filtro activo solo admite 0, 1 o todos.',
            'per_page.max' => 'El máximo de elementos por página es '.self::MAX_POR_PAGINA.'.',
        ]);

        if ($validador->fails()) {
            return RespuestaApi::validacion($validador->errors()->toArray());
        }

        $datos = $validador->validated();

        // Por defecto solo se listan clientes activos; `activo=todos` permite
        // consultar también los dados de baja lógica.
        $activo = (string) ($datos['activo'] ?? '1');
        $buscar = trim((string) ($datos['buscar'] ?? ''));

        $consulta = DB::table('clientes')->select(self::COLUMNAS);

        if ($activo !== 'todos') {
            $consulta->where('activo', (int) $activo);
        }

        // Búsqueda libre: nombre, teléfono (normalizado o no) e identificación.
        if ($buscar !== '') {
            $comodin = '%'.$buscar.'%';

            $consulta->where(function ($sub) use ($comodin) {
                $sub->where('nombre', 'like', $comodin)
                    ->orWhere('telefono', 'like', $comodin)
                    ->orWhere('telefono_normalizado', 'like', $comodin)
                    ->orWhere('identificacion', 'like', $comodin)
                    ->orWhere('identificacion_normalizada', 'like', $comodin);
            });
        }

        if (! empty($datos['nombre'])) {
            $consulta->where('nombre', 'like', '%'.trim((string) $datos['nombre']).'%');
        }

        if (! empty($datos['telefono'])) {
            $telefono = trim((string) $datos['telefono']);

            $consulta->where(function ($sub) use ($telefono) {
                $sub->where('telefono', 'like', '%'.$telefono.'%')
                    ->orWhere('telefono_normalizado', 'like', '%'.$telefono.'%');
            });
        }

        if (! empty($datos['identificacion'])) {
            $identificacion = trim((string) $datos['identificacion']);

            $consulta->where(function ($sub) use ($identificacion) {
                $sub->where('identificacion', 'like', '%'.$identificacion.'%')
                    ->orWhere('identificacion_normalizada', 'like', '%'.$identificacion.'%');
            });
        }

        $porPagina = (int) ($datos['per_page'] ?? 20);
        $pagina = (int) ($datos['page'] ?? 1);

        $clientes = $consulta->orderBy('nombre')
            ->paginate($porPagina, ['*'], 'page', $pagina);

        return RespuestaApi::ok(
            'clientes_obtenidos',
            'Clientes consultados correctamente.',
            ['clientes' => $clientes->items()],
            PaginacionApi::meta($clientes)
        );
    }

    /**
     * GET /api/v1/clientes/{id}
     */
    public function show(int $id): JsonResponse
    {
        $cliente = DB::table('clientes')
            ->select(self::COLUMNAS)
            ->where('id', $id)
            ->first();

        if ($cliente === null) {
            return RespuestaApi::error(
                'cliente_no_encontrado',
                'El cliente con el identificador especificado no existe.',
                404
            );
        }

        return RespuestaApi::ok(
            'cliente_obtenido',
            'Cliente consultado correctamente.',
            ['cliente' => $cliente]
        );
    }

    /**
     * POST /api/v1/clientes
     *
     * Crear un nuevo cliente.
     * Permisos: ADMIN y GERENTE.
     */
    public function store(Request $request): JsonResponse
    {
        $validador = Validator::make($request->all(), [
            'nombre' => ['required', 'string', 'max:150'],
            'telefono' => ['nullable', 'string', 'max:30'],
            'identificacion' => ['nullable', 'string', 'max:50'],
            'direccion' => ['nullable', 'string', 'max:255'],
            'activo' => ['nullable', 'boolean'],
            'sujeto_retenciones' => ['nullable', 'boolean'],
        ], [
            'nombre.required' => 'El nombre es obligatorio.',
            'nombre.max' => 'El nombre no puede exceder los 150 caracteres.',
        ]);

        if ($validador->fails()) {
            return RespuestaApi::validacion($validador->errors()->toArray());
        }

        $datos = $validador->validated();

        $cliente = DB::table('clientes')->insertGetId([
            'nombre' => $datos['nombre'],
            'telefono' => $datos['telefono'] ?? null,
            'identificacion' => $datos['identificacion'] ?? null,
            'direccion' => $datos['direccion'] ?? null,
            'activo' => $datos['activo'] ?? true,
            'sujeto_retenciones' => $datos['sujeto_retenciones'] ?? false,
            'creado_en' => now(),
        ]);

        return RespuestaApi::created(
            'cliente_creado',
            'Cliente creado correctamente.',
            ['id' => $cliente, 'nombre' => $datos['nombre']]
        );
    }

    /**
     * PUT /api/v1/clientes/{id}
     *
     * Actualizar un cliente existente.
     * Permisos: ADMIN y GERENTE.
     */
    public function update(Request $request, int $id): JsonResponse
    {
        $cliente = DB::table('clientes')->where('id', $id)->first();

        if ($cliente === null) {
            return RespuestaApi::error(
                'cliente_no_encontrado',
                'El cliente con el identificador especificado no existe.',
                404
            );
        }

        $validador = Validator::make($request->all(), [
            'nombre' => ['sometimes', 'string', 'max:150'],
            'telefono' => ['sometimes', 'nullable', 'string', 'max:30'],
            'identificacion' => ['sometimes', 'nullable', 'string', 'max:50'],
            'direccion' => ['sometimes', 'nullable', 'string', 'max:255'],
            'activo' => ['sometimes', 'boolean'],
            'sujeto_retenciones' => ['sometimes', 'boolean'],
        ], [
            'nombre.max' => 'El nombre no puede exceder los 150 caracteres.',
        ]);

        if ($validador->fails()) {
            return RespuestaApi::validacion($validador->errors()->toArray());
        }

        $datos = $validador->validated();

        $actualizado = DB::table('clientes')->where('id', $id)->update([
            'nombre' => $datos['nombre'] ?? $cliente->nombre,
            'telefono' => $datos['telefono'] ?? $cliente->telefono,
            'identificacion' => $datos['identificacion'] ?? $cliente->identificacion,
            'direccion' => $datos['direccion'] ?? $cliente->direccion,
            'activo' => $datos['activo'] ?? $cliente->activo,
            'sujeto_retenciones' => $datos['sujeto_retenciones'] ?? $cliente->sujeto_retenciones,
        ]);

        if (!$actualizado) {
            return RespuestaApi::error(
                'actualizacion_fallida',
                'No se pudo actualizar el cliente.',
                500
            );
        }

        $clienteActualizado = DB::table('clientes')->where('id', $id)->first();

        return RespuestaApi::ok(
            'cliente_actualizado',
            'Cliente actualizado correctamente.',
            ['cliente' => $clienteActualizado]
        );
    }

    /**
     * DELETE /api/v1/clientes/{id}
     *
     * Desactivar un cliente (cambio de estado a activo=false).
     * Permisos: ADMIN y GERENTE.
     */
    public function destroy(int $id): JsonResponse
    {
        $cliente = DB::table('clientes')->where('id', $id)->first();

        if ($cliente === null) {
            return RespuestaApi::error(
                'cliente_no_encontrado',
                'El cliente con el identificador especificado no existe.',
                404
            );
        }

        // Desactivar en lugar de eliminar (soft delete lógico)
        $actualizado = DB::table('clientes')->where('id', $id)->update(['activo' => false]);

        if (!$actualizado) {
            return RespuestaApi::error(
                'actualizacion_fallida',
                'No se pudo desactivar el cliente.',
                500
            );
        }

        return RespuestaApi::ok(
            'cliente_desactivado',
            'Cliente desactivado correctamente.',
            ['id' => $id]
        );
    }
}