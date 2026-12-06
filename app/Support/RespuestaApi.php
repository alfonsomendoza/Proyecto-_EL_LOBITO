<?php

namespace App\Support;

use Illuminate\Http\JsonResponse;

/**
 * Contrato JSON único de la API v1.
 *
 * Todas las respuestas (éxito y error) tienen la misma forma:
 *
 *   {
 *     "ok": true|false,
 *     "code": "cadena_estable",
 *     "message": "texto para el usuario",
 *     "data": {...}|null,
 *     "errors": {...}|[],
 *     "meta": {...}
 *   }
 *
 * `code` es estable para que Flutter decida sin depender del texto. Nunca se
 * devuelven excepciones internas, hashes, secretos 2FA, tokens de otros
 * usuarios ni la APP_KEY.
 */
final class RespuestaApi
{
    public static function ok(
        string $code,
        string $message,
        array|object|null $data = null,
        array $meta = [],
        int $status = 200
    ): JsonResponse {
        return self::respuesta(true, $code, $message, $data, [], $meta, $status);
    }

    public static function error(
        string $code,
        string $message,
        int $status = 400,
        array $errors = [],
        array $meta = []
    ): JsonResponse {
        return self::respuesta(false, $code, $message, null, $errors, $meta, $status);
    }

    public static function validacion(array $errors, string $message = 'Los datos enviados no son válidos.'): JsonResponse
    {
        return self::error('datos_invalidos', $message, 422, $errors);
    }

    private static function respuesta(
        bool $ok,
        string $code,
        string $message,
        array|object|null $data,
        array $errors,
        array $meta,
        int $status
    ): JsonResponse {
        $respuesta = response()->json([
            'ok' => $ok,
            'code' => $code,
            'message' => $message,
            'data' => $data,
            'errors' => (object) $errors,
            'meta' => (object) $meta,
        ], $status);

        // Las respuestas de autenticación nunca deben quedar en caché.
        $respuesta->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
        $respuesta->headers->set('Pragma', 'no-cache');

        return $respuesta;
    }
}
