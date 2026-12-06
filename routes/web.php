<?php

use App\Http\Controllers\Admin\ApiEstadoController;
use App\Http\Controllers\AdminCodigo2FAController;
use App\Http\Controllers\AdminTwoFactorController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BackupController;
use App\Http\Controllers\CajaAperturaController;
use App\Http\Controllers\CajaCierreController;
use App\Http\Controllers\CatalogoController;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\CocinaController;
use App\Http\Controllers\ComandaController;
use App\Http\Controllers\ConfiguracionController;
use App\Http\Controllers\ConfiguracionFiscalController;
use App\Http\Controllers\DeviceController;
use App\Http\Controllers\FacturaController;
use App\Http\Controllers\GastoController;
use App\Http\Controllers\InventarioController;
use App\Http\Controllers\MesaController;
use App\Http\Controllers\ResumenDiarioController;
use App\Http\Controllers\ResumenPropinasController;
use App\Http\Controllers\RolController;
use App\Http\Controllers\TwoFactorController;
use App\Http\Controllers\UsuarioController;
use App\Http\Controllers\VentaController;
use App\Http\Controllers\VerificarCodigo2FAController;
use Illuminate\Support\Facades\Route;

Route::middleware(['guest'])->group(function () {
    Route::get('/login', [AuthController::class, 'showLoginForm'])
        ->name('login');

    Route::post('/login', [AuthController::class, 'login'])
        ->name('login.post');
});

// Verificación del agente de dispositivos: pública porque es el mecanismo de
// autenticación del propio equipo mediante identificador + token.
Route::post('/dispositivo/verificar', [DeviceController::class, 'verificar'])->name('dispositivo.verificar');

Route::middleware(['auth', 'caja.abierta'])->group(function () {
    // El alta de dispositivos exige sesión y rol ADMIN (se valida también en el
    // controlador). El token se entrega una única vez al crear el dispositivo.
    Route::post('/dispositivo/registrar', [DeviceController::class, 'registrar'])->name('dispositivo.registrar');

    Route::post('/logout', [AuthController::class, 'logout'])
        ->name('logout');

    // 2FA con códigos administrados
    Route::get('/2fa/verificar', [VerificarCodigo2FAController::class, 'mostrar'])->name('2fa.verificar.mostrar');
    Route::post('/2fa/verificar', [VerificarCodigo2FAController::class, 'verificar'])->name('2fa.verificar');

    // 2FA TOTP - Configuración inicial y verificación
    Route::get('/2fa/setup', [TwoFactorController::class, 'setup'])->name('2fa.setup');
    Route::post('/2fa/confirm', [TwoFactorController::class, 'confirm'])->name('2fa.confirm');
    Route::get('/2fa/challenge', [TwoFactorController::class, 'challenge'])->name('2fa.challenge');
    Route::post('/2fa/verify', [TwoFactorController::class, 'verify'])->name('2fa.verify');
    Route::get('/2fa/recovery', [TwoFactorController::class, 'recovery'])->name('2fa.recovery');

    // Administración 2FA - Solo ADMIN y GERENTE
    Route::get('/admin/2fa/codigos', [AdminCodigo2FAController::class, 'index'])->name('admin.2fa.codigos.index');
    Route::post('/admin/2fa/codigos/generar/{usuarioId}', [AdminCodigo2FAController::class, 'generar'])->name('admin.2fa.codigos.generar');
    Route::get('/admin/2fa/codigos/historial', [AdminCodigo2FAController::class, 'historial'])->name('admin.2fa.codigos.historial');
    Route::post('/admin/2fa/codigos/revocar/{id}', [AdminCodigo2FAController::class, 'revocar'])->name('admin.2fa.codigos.revocar');

    Route::get('/admin/2fa', [AdminTwoFactorController::class, 'index'])->name('admin.2fa.index');
    Route::post('/admin/2fa/configurar', [AdminTwoFactorController::class, 'configurarGlobal'])->name('admin.2fa.configurar');
    Route::post('/admin/2fa/activar/{id}', [AdminTwoFactorController::class, 'activar'])->name('admin.2fa.activar');
    Route::post('/admin/2fa/desactivar/{id}', [AdminTwoFactorController::class, 'desactivar'])->name('admin.2fa.desactivar');
    Route::post('/admin/2fa/reset/{id}', [AdminTwoFactorController::class, 'reset'])->name('admin.2fa.reset');
    Route::get('/admin/auditoria', [AdminTwoFactorController::class, 'auditoria'])->name('admin.auditoria');

    Route::get('/', function () {
        return view('inicio');
    })->name('inicio');

    Route::get('/inicio', function () {
        return view('inicio');
    })->name('inicio');

    Route::get('/caja/apertura', function () {
        // Autorización en servidor: la pantalla de caja muestra montos.
        $rol = strtoupper((string) (auth()->user()->rol->nombre ?? ''));

        if (! in_array($rol, ['ADMIN', 'GERENTE', 'CAJERO'], true)) {
            abort(403, 'No tienes permiso para acceder a la caja.');
        }

        return view('caja.apertura');
    })->name('caja.apertura');

    Route::post('/caja/apertura', [CajaAperturaController::class, 'registrarApertura'])
        ->name('caja.abrir');

    Route::post('/caja/aperturas/{id}/anular', [CajaAperturaController::class, 'anular'])
        ->name('caja.apertura.anular');

    Route::get('/caja/ticket-apertura', [CajaAperturaController::class, 'imprimirTicketApertura'])
        ->name('caja.ticket_apertura');

    Route::get('/caja/historial', [CajaAperturaController::class, 'historial'])
        ->name('caja.historial');

    // ------------------------------------------------------------------
    // CIERRE DE CAJA (arqueo del turno).
    // ADMIN, GERENTE y CAJERO cierran e imprimen; solo ADMIN y GERENTE
    // anulan un cierre. El rol se valida SIEMPRE en CajaCierreController.
    // ------------------------------------------------------------------
    Route::get('/caja/cierre', [CajaCierreController::class, 'index'])
        ->name('caja.cierre');

    Route::post('/caja/cierre', [CajaCierreController::class, 'registrar'])
        ->name('caja.cierre.registrar');

    Route::get('/caja/cierre/ticket', [CajaCierreController::class, 'ticket'])
        ->name('caja.cierre.ticket');

    Route::post('/caja/cierres/{id}/anular', [CajaCierreController::class, 'anular'])
        ->whereNumber('id')
        ->name('caja.cierre.anular');

    // ------------------------------------------------------------------
    // OPERACIONES — RESUMEN DEL DÍA (varios turnos de una fecha).
    // Solo ADMIN y GERENTE consultan e imprimen; el rol se valida SIEMPRE
    // en ResumenDiarioController. Es de SOLO LECTURA.
    // ------------------------------------------------------------------
    Route::get('/reportes/resumen', [ResumenDiarioController::class, 'index'])
        ->name('reportes.resumen');

    Route::get('/reportes/resumen/ticket', [ResumenDiarioController::class, 'ticket'])
        ->name('reportes.resumen.ticket');

    // ------------------------------------------------------------------
    // RESUMEN DE PROPINAS DEL DÍA (consulta administrativa de recapitulación).
    // Solo ADMIN y GERENTE; el rol se valida SIEMPRE en el controlador.
    // Es de SOLO LECTURA: no paga ni marca propinas.
    // ------------------------------------------------------------------
    Route::get('/reportes/propinas', [ResumenPropinasController::class, 'index'])
        ->name('reportes.propinas');

    // Exportación CSV y vista imprimible. MISMOS filtros y MISMOS importes que
    // la pantalla (comparten ResumenPropinasController::calcular). La
    // autorización (ADMIN/GERENTE) se valida también aquí en el backend.
    Route::get('/reportes/propinas/exportar', [ResumenPropinasController::class, 'exportarCsv'])
        ->name('reportes.propinas.csv');

    Route::get('/reportes/propinas/imprimir', [ResumenPropinasController::class, 'imprimir'])
        ->name('reportes.propinas.imprimir');

    // Pendientes de atribución: vista mínima para atribuir UNA propina a su
    // MESERO real. Acceso ADMIN, GERENTE y CAJERO (CAJERO no ve los totales
    // ni el reporte financiero). El POST de atribución vive en
    // `cuentas.propina.atribuir` y valida la caja/apertura en el backend.
    Route::get('/reportes/propinas/pendientes', [ResumenPropinasController::class, 'pendientes'])
        ->name('reportes.propinas.pendientes');

    // ------------------------------------------------------------------
    // HISTORIAL DE FACTURAS.
    // ADMIN y GERENTE listan, imprimen y anulan; CAJERO solo imprime.
    // El rol se valida SIEMPRE en FacturaController.
    // ------------------------------------------------------------------
    Route::get('/facturas', [FacturaController::class, 'index'])
        ->name('facturas.index');

    Route::get('/facturas/ticket', [FacturaController::class, 'ticket'])
        ->name('facturas.ticket');

    // Imprimible de una factura específica (SOLO LECTURA). Reutiliza el ticket
    // actual y añade el snapshot de cliente cuando esté disponible; las
    // facturas históricas sin snapshot conservan su comportamiento.
    Route::get('/facturas/{factura}', [FacturaController::class, 'show'])
        ->name('facturas.show');

    // Anulación de factura (solo ADMIN y GERENTE, motivo obligatorio,
    // dentro de transacción). No es solo lectura: marca la factura ANULADA,
    // reabre su cuenta para corregir el cobro y registra auditoría.
    Route::post('/facturas/{factura}/anular', [FacturaController::class, 'anular'])
        ->name('facturas.anular');

    Route::get('/clientes', [ClienteController::class, 'index'])
        ->name('clientes.index');

    Route::post('/clientes/api', [ClienteController::class, 'storeOrUpdate'])
        ->name('clientes.api');

    Route::get('/catalogo', [CatalogoController::class, 'index'])
        ->name('catalogo.index');

    Route::post('/catalogo/api', [CatalogoController::class, 'storeOrUpdate'])
        ->name('catalogo.api');

    // Importación de productos por CSV en dos pasos: primero se analiza el
    // archivo (sin escribir) y después se confirma la vista previa. La
    // autorización real (ADMIN/GERENTE) se valida en el controlador.
    Route::get('/catalogo/importar/plantilla', [CatalogoController::class, 'plantillaImportacion'])
        ->name('catalogo.importar.plantilla');

    Route::post('/catalogo/importar/previsualizar', [CatalogoController::class, 'previsualizarImportacion'])
        ->name('catalogo.importar.previsualizar');

    Route::post('/catalogo/importar/confirmar', [CatalogoController::class, 'confirmarImportacion'])
        ->name('catalogo.importar.confirmar');

    // Módulo de Ventas: cuentas pendientes de cobro e historial de pagadas.
    // La autorización real (ADMIN/GERENTE/CAJERO) se valida en el controlador;
    // el MESERO trabaja desde el Monitor y no accede al cobro.
    Route::get('/ventas', [VentaController::class, 'panelVentas'])
        ->name('ventas.index');

    Route::get('/usuarios', [UsuarioController::class, 'index'])
        ->name('usuarios.index');

    Route::post('/usuarios/api', [UsuarioController::class, 'api'])
        ->name('usuarios.api');

    // Catálogo oficial de roles: solo ADMIN consulta y crea roles faltantes.
    Route::get('/roles', [RolController::class, 'index'])
        ->name('roles.index');

    Route::post('/roles/api', [RolController::class, 'api'])
        ->name('roles.api');

    Route::get('/mesas', [MesaController::class, 'index'])
        ->name('mesas.index');

    Route::post('/mesas/api', [MesaController::class, 'api'])
        ->name('mesas.api');

    // Lista de meseros activos (para el selector del encargado de mesa).
    Route::get('/mesas/meseros-disponibles', [MesaController::class, 'meserosDisponibles'])
        ->name('mesas.meseros');

    // Cambiar el encargado de una mesa/venta (solo ADMIN, GERENTE y CAJERO).
    Route::post('/mesas/{mesaId}/asignar-mesero', [MesaController::class, 'asignarMesero'])
        ->name('mesas.asignar-mesero');

    // Panel de subcuentas de una mesa: muestra SOLO las cuentas de su venta
    // activa (no crea nada, es de lectura).
    Route::get('/mesas/{mesaId}/cuentas', [VentaController::class, 'panelCuentas'])
        ->name('mesas.cuentas');

    // Asignar/cambiar el mesero encargado de una cuenta (ADMIN, GERENTE y
    // CAJERO). La asignación se guarda en `cuentas.mesero_responsable_id` y
    // queda registrada en `mesa_asignaciones` y `auditoria_seguridad`.
    Route::post('/cuentas/{cuentaId}/mesero', [VentaController::class, 'asignarMeseroCuenta'])
        ->name('cuentas.mesero.asignar');

    // Atribuir la propina de una cuenta COBRADA a un MESERO real (nunca
    // automático). Motivo obligatorio + auditoría. ADMIN, GERENTE y CAJERO
    // antes del cierre de la caja; después del cierre, solo ADMIN/GERENTE.
    Route::post('/cuentas/{cuentaId}/propina/atribuir', [VentaController::class, 'atribuirPropina'])
        ->name('cuentas.propina.atribuir');

    // Crear una subcuenta vacía en la venta activa de la mesa.
    // Autorizan ADMIN, GERENTE, CAJERO y MESERO (solo CREAR).
    Route::post('/mesas/{mesaId}/cuentas', [VentaController::class, 'crearSubcuenta'])
        ->name('mesas.cuentas.crear');

    // Cambiar el cliente de una cuenta ABIERTA (solo ADMIN, GERENTE y CAJERO).
    // No permite cambiar cuentas PAGADA o CANCELADA.
    Route::post('/mesas/{mesaId}/cuentas/{cuentaId}/cliente', [VentaController::class, 'cambiarClienteCuenta'])
        ->name('mesas.cuentas.cliente');

    /*
    |--------------------------------------------------------------------------
    | VENTAS Y DIVISIÓN DE CUENTAS
    |--------------------------------------------------------------------------
    */

    // Tipo de cambio vigente para cobros en USD (solo lectura). IMPORTANTE:
    // DEBE registrarse ANTES de /pos/{id}, porque esa ruta captura cualquier
    // segmento de dos componentes y "tipo-cambio" llegaría como {id}.
    Route::get('/pos/tipo-cambio', [VentaController::class, 'tipoCambio'])
        ->name('pos.tipoCambio');

    Route::get('/pos/{id}', [VentaController::class, 'pos'])
        ->name('pos.index');

    Route::post('/pos/api', [VentaController::class, 'api'])
        ->name('pos.api');

    Route::get('/pos/{mesaId}/cuentas', [VentaController::class, 'cuentas'])
        ->name('pos.cuentas');

    Route::post('/pos/{mesaId}/cuentas/dividir', [VentaController::class, 'guardarDivision'])
        ->name('pos.cuentas.dividir');

    Route::post('/pos/cuentas/{cuentaId}/pagar', [VentaController::class, 'pagarCuenta'])
        ->name('pos.cuentas.pagar');

    // Prefactura imprimible (SOLO LECTURA): no marca nada como pagado,
    // no emite factura y no toca la mesa ni la venta. Acepta ?descuento=&propina=
    // para previsualizar los ajustes capturados en el modal de cobro.
    Route::get('/pos/cuentas/{cuentaId}/prefactura', [VentaController::class, 'prefactura'])
        ->name('pos.cuentas.prefactura');

    // Traslado de cuentas entre mesas (ADMIN, GERENTE y CAJERO).
    //  - Traslado de la MESA COMPLETA (mueve toda la venta):
    Route::post('/pos/cuentas/{cuentaId}/trasladar', [VentaController::class, 'trasladarCuenta'])
        ->name('pos.cuentas.trasladar');

    //  - Traslado INDIVIDUAL de una subcuenta (mueve solo su consumo a
    //    otra mesa). Implementado de verdad esta vez: el método existe,
    //    valida permisos, cocina y trazabilidad (ver trasladarConsumoCuenta).
    Route::post('/pos/cuentas/{cuentaId}/trasladar-consumo', [VentaController::class, 'trasladarConsumoCuenta'])
        ->name('pos.cuentas.trasladoConsumo');

    // (Eliminada) POST /pos/cuentas/{cuentaId}/dividir.
    //
    // Apuntaba a VentaController@dividirCuenta, un método que NO existe:
    // cualquier petición a esa ruta terminaba en un error 500.
    //
    // Las operaciones reales disponibles son:
    //  - Traslado de la mesa completa -> pos.cuentas.trasladar (trasladarCuenta)
    //  - Traslado de una subcuenta     -> pos.cuentas.trasladoConsumo (trasladarConsumoCuenta)
    //  - División de cuentas          -> pos.cuentas.dividir (guardarDivision)

    // Anulación lógica de un producto individual (solo ADMIN y GERENTE).
    Route::post('/pos/detalle/{detalleId}/anular', [VentaController::class, 'anularDetalle'])
        ->name('pos.detalle.anular');

    // Ruta de la Etapa 4 - División de cuentas interactiva
    /*
    |--------------------------------------------------------------------------
    | COMANDAS (Usando tu ComandaController original)
    |--------------------------------------------------------------------------
    */
    // (Eliminada) POST /pos/comanda/api -> ComandaController@api
    // Apuntaba a un método inexistente. El envío real va por pos.api (VentaController@api).

    Route::get('/pos/comanda/{id}', [ComandaController::class, 'imprimir'])
        ->name('pos.comanda.print');

    Route::get('/pos/comandas/{ventaId}', [ComandaController::class, 'imprimirTodas'])
        ->name('pos.comandas.print');

    // Reimpresión por plato individual: recibe el id de venta_detalles.
    Route::get('/pos/comanda-detalle/{detalleId}', [ComandaController::class, 'imprimirPlato'])
        ->name('pos.comanda.plato');

    Route::get('/pos/comanda-completa/{ventaId}', [ComandaController::class, 'imprimirCompleta'])
        ->name('pos.comanda.completa');

    // ------------------------------------------------------------------
    // MÓDULO DE COPIAS DE SEGURIDAD (solo ADMIN y GERENTE).
    // No hay restauración operativa en producción: se documenta y se prueba
    // únicamente en un entorno aislado.
    // ------------------------------------------------------------------
    Route::get('/backups', [BackupController::class, 'index'])
        ->name('backups.index');

    Route::post('/backups', [BackupController::class, 'crear'])
        ->name('backups.crear');

    Route::get('/backups/{id}/descargar', [BackupController::class, 'descargar'])
        ->name('backups.descargar');

    Route::delete('/backups/{id}', [BackupController::class, 'eliminar'])
        ->name('backups.eliminar');

    // ------------------------------------------------------------------
    // MÓDULO DE GASTOS (salidas de dinero).
    // ADMIN, GERENTE y CAJERO registran, consultan e imprimen.
    // Solo ADMIN y GERENTE anulan; el rol se valida en el backend.
    // ------------------------------------------------------------------
    Route::get('/gastos', [GastoController::class, 'index'])
        ->name('gastos.index');

    Route::post('/gastos', [GastoController::class, 'store'])
        ->name('gastos.store');

    Route::post('/gastos/{id}/anular', [GastoController::class, 'anular'])
        ->name('gastos.anular');

    Route::get('/gastos/ticket', [GastoController::class, 'ticket'])
        ->name('gastos.ticket');

    // Ticket imprimible de un gasto individual (activo o anulado).
    Route::get('/gastos/ticket/{id}', [GastoController::class, 'ticketGasto'])
        ->whereNumber('id')
        ->name('gastos.ticket.gasto');

    // ------------------------------------------------------------------
    // MÓDULO DE INVENTARIO (informativo; nunca bloquea la venta).
    // ADMIN, GERENTE y CAJERO consultan; solo ADMIN y GERENTE administran
    // (control, carga inicial, mínimo y ajustes). El rol se valida en backend.
    // ------------------------------------------------------------------
    Route::get('/inventario', [InventarioController::class, 'index'])
        ->name('inventario.index');

    // El historial se declara antes de las rutas con {producto} para evitar
    // que "historial" se interprete como un id de producto.
    Route::get('/inventario/historial', [InventarioController::class, 'historial'])
        ->name('inventario.historial');

    Route::post('/inventario/{producto}/control', [InventarioController::class, 'cambiarControl'])
        ->whereNumber('producto')
        ->name('inventario.control');

    Route::post('/inventario/{producto}/carga-inicial', [InventarioController::class, 'cargaInicial'])
        ->whereNumber('producto')
        ->name('inventario.cargaInicial');

    Route::post('/inventario/{producto}/minimo', [InventarioController::class, 'configurarMinimo'])
        ->whereNumber('producto')
        ->name('inventario.minimo');

    Route::post('/inventario/{producto}/ajuste', [InventarioController::class, 'ajuste'])
        ->whereNumber('producto')
        ->name('inventario.ajuste');

    // ------------------------------------------------------------------
    // MONITOR DIGITAL DE COCINA (función OPCIONAL).
    // COCINERO, ADMIN y GERENTE consultan y actualizan estados; CAJERO y
    // MESERO reciben 403. Si la cocina digital está deshabilitada, todos los
    // endpoints rechazan el acceso. El rol y el interruptor se validan SIEMPRE
    // en el backend (CocinaController), no en la vista.
    // Rutas HTML y JSON separadas.
    // ------------------------------------------------------------------
    Route::get('/cocina', [CocinaController::class, 'index'])
        ->name('cocina.index');

    Route::get('/cocina/api/panel', [CocinaController::class, 'panel'])
        ->name('cocina.api.panel');

    Route::post('/cocina/api/detalles/{detalle}/estado', [CocinaController::class, 'cambiarEstado'])
        ->whereNumber('detalle')
        ->name('cocina.api.estado');

    // ------------------------------------------------------------------
    // CONFIGURACIÓN DE MÓDULOS (EXCLUSIVA de ADMIN).
    // Habilita/deshabilita cocina digital e inventario de forma independiente.
    // El rol se valida en el backend (ConfiguracionController).
    // ------------------------------------------------------------------
    Route::get('/configuracion', [ConfiguracionController::class, 'index'])
        ->name('configuracion.index');

    Route::post('/configuracion/api', [ConfiguracionController::class, 'actualizar'])
        ->name('configuracion.api');

    // ------------------------------------------------------------------
    // CONFIGURACIÓN FISCAL Y COMERCIAL (ADMIN y GERENTE).
    // ------------------------------------------------------------------
    Route::get('/configuracion-fiscal', [ConfiguracionFiscalController::class, 'index'])
        ->name('configuracion.fiscal.index');

    Route::post('/configuracion-fiscal/api', [ConfiguracionFiscalController::class, 'actualizar'])
        ->name('configuracion.fiscal.api');
});

/*
|--------------------------------------------------------------------------
| PANEL TEMPORAL DE ESTADO DE LA API v1
|--------------------------------------------------------------------------
| Solo lectura y solo para ADMIN/GERENTE (validado en el controlador).
| Se registra fuera de `caja.abierta` para poder revisar el estado de la API
| aunque la caja esté cerrada. No crea tokens ni inicia sesión de API.
*/
Route::middleware(['auth'])->group(function () {
    Route::get('/admin/api', [ApiEstadoController::class, 'index'])
        ->name('admin.api.estado');
});
