<?php

namespace App\Http\Controllers\Api\Productos;

use App\Http\Controllers\Controller;
use App\Models\Producto;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductosController extends Controller
{
    /**
     * GET /api/v1/productos
     *
     * Listado de productos activos con paginación.
     */
    public function index(Request $request)
    {
        $page = $request->query('page', 1);
        $perPage = $request->query('per_page', 20);
        $maxPerPage = 100;
        $perPage = min($perPage, $maxPerPage);

        $activo = $request->query('activo', true);
        $requiere_cocina = $request->query('requiere_cocina');

        $query = Producto::query();

        if ($activo !== null) {
            $query->where('activo', $activo ? 1 : 0);
        }

        if ($requiere_cocina !== null) {
            $query->where('requiere_cocina', $requiere_cocina);
        }

        $productos = $query->where('activo', 1)
            ->orderBy('nombre')
            ->paginate($perPage, ['id', 'nombre', 'precio', 'requiere_cocina', 'controla_stock', 'activo'], 'page', $page);

        return response()->json([
            'ok' => true,
            'code' => 'productos_obtenidos',
            'message' => 'Productos consultados correctamente',
            'data' => [
                'productos' => $productos->items(),
                'total' => $productos->total(),
                'por_pagina' => $productos->perPage(),
                'pagina_actual' => $productos->currentPage(),
                'total_paginas' => $productos->lastPage(),
            ]
        ]);
    }

    /**
     * GET /api/v1/productos/{id}
     *
     * Obtener datos de un producto específico.
     *
     * @param int $id
     */
    public function show($id)
    {
        $producto = Producto::find($id);

        if (!$producto) {
            return response()->json([
                'ok' => false,
                'code' => 'producto_no_encontrado',
                'message' => 'El producto con el identificador especificado no existe.',
                'errors' => [],
            ], 404);
        }

        return response()->json([
            'ok' => true,
            'code' => 'producto_obtenido',
            'message' => 'Producto consultado correctamente',
            'data' => [
                'producto' => [
                    'id' => $producto->id,
                    'nombre' => $producto->nombre,
                    'precio' => $producto->precio,
                    'requiere_cocina' => $producto->requiere_cocina,
                    'controla_stock' => $producto->controla_stock,
                    'activo' => $producto->activo,
                ]
            ]
        ]);
    }
}