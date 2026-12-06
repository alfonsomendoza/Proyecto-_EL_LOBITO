<?php

use App\Http\Controllers\Api\AuthApiController;
use App\Http\Controllers\Api\Clientes\ClientesController;
use App\Http\Controllers\Api\Cocina\CocinaController;
use App\Http\Controllers\Api\Comandas\ComandasController;
use App\Http\Controllers\Api\Cuentas\CuentasController;
use App\Http\Controllers\Api\Facturas\FacturasController;
use App\Http\Controllers\Api\Mesas\MesasController;
use App\Http\Controllers\Api\Productos\ProductosController;
use App\Http\Controllers\Api\Ventas\VentasController;
use Illuminate\Support\Facades\Route;

/*
 * ==========================================================================
 * API v1 — Flutter
 * ==========================================================================
 *
 * Estas rutas NO usan el grupo `web`: no inician sesión PHP, no generan
 * cookie de sesión y no aplican CSRF. La autenticación es un token Bearer de
 * Sanctum.
 *
 * Endpoints públicos (sin token):
 *   GET  /api/v1/ping
 *   POST /api/v1/auth/login
 *   POST /api/v1/auth/2fa/verify
 *   POST /api/v1/auth/2fa/recovery
 *
 * Endpoints protegidos:
 *   GET  /api/v1/auth/me
 *   POST /api/v1/auth/logout
 *   POST /api/v1/auth/logout-all
 *
 * Solo ADMIN y GERENTE pasan el middleware `api.autenticado`; el rol se
 * valida en el servidor, nunca solo en Flutter.
 */

Route::prefix('v1')->group(function () {
    Route::get('/ping', [AuthApiController::class, 'ping'])->name('api.v1.ping');

    Route::post('/auth/login', [AuthApiController::class, 'login'])
        ->middleware('throttle:api-login')
        ->name('api.v1.auth.login');

    Route::post('/auth/2fa/verify', [AuthApiController::class, 'verificarDosFactores'])
        ->middleware('throttle:api-2fa')
        ->name('api.v1.auth.2fa.verify');

    Route::post('/auth/2fa/recovery', [AuthApiController::class, 'verificarRecuperacion'])
        ->middleware('throttle:api-2fa')
        ->name('api.v1.auth.2fa.recovery');

    Route::middleware(['auth:sanctum', 'api.autenticado'])->group(function () {
        Route::get('/auth/me', [AuthApiController::class, 'me'])->name('api.v1.auth.me');
        Route::post('/auth/logout', [AuthApiController::class, 'logout'])->name('api.v1.auth.logout');
        Route::post('/auth/logout-all', [AuthApiController::class, 'logoutAll'])->name('api.v1.auth.logout-all');
    });

    // MÓDULO MESAS
    Route::middleware(['auth:sanctum', 'api.autenticado'])->group(function () {
        Route::get('mesas', [MesasController::class, 'index'])->name('api.v1.mesas.index');
        Route::get('mesas/{id}', [MesasController::class, 'show'])->name('api.v1.mesas.show');
    });

    // MÓDULO PRODUCTOS
    Route::middleware(['auth:sanctum', 'api.autenticado'])->group(function () {
        Route::get('productos', [ProductosController::class, 'index'])->name('api.v1.productos.index');
        Route::get('productos/{id}', [ProductosController::class, 'show'])->name('api.v1.productos.show');
        Route::get('categorias', [ProductosController::class, 'categorias'])->name('api.v1.categorias.index');
    });

    // MÓDULO CLIENTES (solo consulta)
    Route::middleware(['auth:sanctum', 'api.autenticado'])->group(function () {
        Route::get('clientes', [ClientesController::class, 'index'])->name('api.v1.clientes.index');
        Route::get('clientes/{id}', [ClientesController::class, 'show'])->whereNumber('id')->name('api.v1.clientes.show');
    });

    // MÓDULO VENTAS (solo consulta: no crea, cobra ni anula)
    Route::middleware(['auth:sanctum', 'api.autenticado'])->group(function () {
        Route::get('ventas', [VentasController::class, 'index'])->name('api.v1.ventas.index');
        Route::get('ventas/{id}', [VentasController::class, 'show'])->whereNumber('id')->name('api.v1.ventas.show');
    });

    // MÓDULO CUENTAS (solo consulta: no divide, traslada ni cobra)
    Route::middleware(['auth:sanctum', 'api.autenticado'])->group(function () {
        Route::get('cuentas', [CuentasController::class, 'index'])->name('api.v1.cuentas.index');
        Route::get('cuentas/{id}', [CuentasController::class, 'show'])->whereNumber('id')->name('api.v1.cuentas.show');
    });

    // MÓDULO COMANDAS (solo consulta: no crea, imprime ni cambia estados)
    Route::middleware(['auth:sanctum', 'api.autenticado'])->group(function () {
        Route::get('comandas', [ComandasController::class, 'index'])->name('api.v1.comandas.index');
        Route::get('comandas/{id}', [ComandasController::class, 'show'])->whereNumber('id')->name('api.v1.comandas.show');
    });

    // MÓDULO COCINA (solo consulta: no avanza ni retrocede preparación)
    Route::middleware(['auth:sanctum', 'api.autenticado'])->group(function () {
        Route::get('cocina/pendientes', [CocinaController::class, 'pendientes'])->name('api.v1.cocina.pendientes');
    });

    // MÓDULO FACTURAS (solo consulta: no emite, anula ni genera correlativos)
    Route::middleware(['auth:sanctum', 'api.autenticado'])->group(function () {
        Route::get('facturas', [FacturasController::class, 'index'])->name('api.v1.facturas.index');
        Route::get('facturas/{id}', [FacturasController::class, 'show'])->whereNumber('id')->name('api.v1.facturas.show');
    });
});
