<?php

/*
 * PROXIES DE CONFIANZA
 *
 * Esta configuración solo se usa si la infraestructura real define
 * explícitamente qué IP o redes pueden reenviar encabezados X-Forwarded-*.
 *
 * Se lee la variable TRUSTED_PROXIES como una lista separada por comas, por
 * ejemplo:
 *
 *   TRUSTED_PROXIES="172.24.0.6,198.51.100.5"
 *
 * Si la variable no está definida o está vacía, la lista queda VACÍA: Laravel
 * ignorará X-Forwarded-Proto, X-Forwarded-Host y X-Forwarded-For aunque un
 * cliente los envíe directamente. No se admiten comodines porque equivaldrían
 * a confiar en cualquier proxy.
 */

$configurados = env('TRUSTED_PROXIES');

$proxies = [];

if (is_string($configurados) && trim($configurados) !== '') {
    $proxies = array_values(array_filter(
        array_map('trim', explode(',', $configurados)),
        static function (string $proxy): bool {
            $valor = strtolower($proxy);

            return $proxy !== ''
                && ! in_array($valor, ['*', '**', '0.0.0.0/0', '::/0', 'remote_addr'], true);
        }
    ));
}

return [
    'proxies' => $proxies,
];
