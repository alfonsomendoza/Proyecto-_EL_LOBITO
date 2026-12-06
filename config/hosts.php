<?php

/*
 * ==========================================================================
 * HOSTS PERMITIDOS
 * ==========================================================================
 *
 * Laravel rechaza cualquier Host que no esté en esta lista explícita. No se
 * aceptan comodines ni "cualquier IP privada": para usar una IP de la red
 * local (por ejemplo, un Android conectado por Wi-Fi) hay que añadirla a
 * APP_HOSTS_PERMITIDOS.
 *
 * El host de APP_URL (ngrok) y los nombres loopback (localhost, 127.0.0.1,
 * ::1) se aceptan siempre desde AppServiceProvider; esta lista añade los
 * nombres locales del restaurante.
 *
 * Ejemplo de APP_HOSTS_PERMITIDOS:
 *   APP_HOSTS_PERMITIDOS="el-lobito.test,192.168.1.50,pos.restaurante.local"
 *
 * No se guardan secretos aquí: son solo nombres de host.
 */

return [
    'permitidos' => array_values(array_filter(
        array_map(
            static fn (string $host): string => strtolower(trim($host)),
            explode(',', (string) env('APP_HOSTS_PERMITIDOS', 'el-lobito.test'))
        ),
        static fn (string $host): bool => $host !== ''
            && ! in_array($host, ['*', '**.test', '*.test'], true)
    )),
];
