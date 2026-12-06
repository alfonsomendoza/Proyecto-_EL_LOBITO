<?php

/*
 * ==========================================================================
 * API v1 (Flutter)
 * ==========================================================================
 *
 * Solo la usan usuarios con rol ADMIN o GERENTE. La autorización real vive
 * en el middleware del servidor, no en la app Flutter.
 */

return [
    /*
     * Minutos de vida del token de acceso. El token es un bearer de Sanctum y
     * NO crea sesión PHP. Cuando vence, el cliente debe volver a autenticarse.
     *
     * La inactividad de 10 minutos NO cierra el token por sí sola: permite
     * que otro equipo reclame la sesión global. Es el mismo criterio que usa
     * el flujo web.
     */
    'token_ttl_minutos' => (int) env('API_TOKEN_TTL_MINUTOS', 720),

    /*
     * Minutos que vive un desafío 2FA pendiente de la API. Es más corto que
     * la ventana de inactividad para reducir el tiempo en que una reserva
     * abandonada ocupa la sesión global.
     */
    'desafio_ttl_minutos' => (int) env('API_2FA_TTL_MINUTOS', 5),

    /*
     * Intentos máximos de código 2FA por desafío. Se complementa con el
     * bloqueo de IntentoAccesoService (3 fallos -> 30 segundos).
     */
    'desafio_max_intentos' => (int) env('API_2FA_MAX_INTENTOS', 5),
];
