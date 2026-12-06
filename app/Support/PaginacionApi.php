<?php

namespace App\Support;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;

/**
 * Metadatos de paginación comunes a los listados de la API v1.
 *
 * Se devuelven dentro de `meta` (contrato de RespuestaApi) para que Flutter
 * pueda construir el paginador sin depender de campos duplicados en `data`.
 */
final class PaginacionApi
{
    /**
     * @return array<string, int|null>
     */
    public static function meta(LengthAwarePaginator $pagina): array
    {
        return [
            'total' => $pagina->total(),
            'por_pagina' => $pagina->perPage(),
            'pagina_actual' => $pagina->currentPage(),
            'total_paginas' => $pagina->lastPage(),
            'desde' => $pagina->firstItem(),
            'hasta' => $pagina->lastItem(),
        ];
    }
}
