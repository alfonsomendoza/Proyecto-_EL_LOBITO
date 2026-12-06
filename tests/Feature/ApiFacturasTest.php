<?php

namespace Tests\Feature;

use App\Models\SesionGlobal;
use App\Models\User;
use App\Services\SesionGlobalService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * API v1 — Facturas (solo consulta).
 *
 * Pruebas aisladas en SQLite :memory: con esquema creado a mano. NUNCA tocan
 * MySQL ni la base operativa. Se autentica con un token Sanctum real vinculado
 * a una sesión global ACTIVA, igual que lo haría Flutter.
 *
 * Cubre: 401 sin token, 403 con rol no autorizado, 200 en listado y detalle,
 * 404 en factura inexistente, 422 en filtros inválidos, paginación, filtros,
 * relaciones con ventas/cuentas/usuarios/mesas, detalle de consumo JSON,
 * detalle histórico en texto, normalización defensiva y ausencia de secretos.
 *
 * La API NO emite, anula ni modifica facturas: todas las pruebas son GET.
 */
class ApiFacturasTest extends TestCase
{
    private User $admin;

    private User $gerente;

    private User $mesero;

    protected function setUp(): void
    {
        parent::setUp();

        // Verificación explícita de aislamiento: nunca MySQL operativo.
        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', (string) config('database.connections.sqlite.database'));

        $this->crearEsquema();
        $this->sembrarDatos();
    }

    /* ==================================================================
     | ESQUEMA MANUAL (réplica de las columnas reales usadas por la API)
     | ================================================================== */

    private function crearEsquema(): void
    {
        Schema::create('roles', function (Blueprint $t) {
            $t->increments('id');
            $t->string('nombre', 30)->unique();
            $t->boolean('activo')->default(true);
        });

        Schema::create('usuarios', function (Blueprint $t) {
            $t->increments('id');
            $t->string('nombre', 100)->nullable();
            $t->string('username', 50)->nullable();
            $t->string('password_hash', 255)->nullable();
            $t->integer('rol_id')->nullable();
            $t->boolean('activo')->default(true);
        });

        Schema::create('clientes', function (Blueprint $t) {
            $t->increments('id');
            $t->string('nombre', 150);
            $t->string('telefono', 20)->nullable();
            $t->string('identificacion', 50)->nullable();
            $t->boolean('activo')->nullable()->default(true);
        });

        Schema::create('mesas', function (Blueprint $t) {
            $t->increments('id');
            $t->string('numero', 20);
            $t->integer('capacidad')->nullable();
            $t->string('estado', 20)->default('LIBRE');
        });

        // Columnas reales de `ventas` (usa `monto`, no `total`; sin timestamps).
        Schema::create('ventas', function (Blueprint $t) {
            $t->increments('id');
            $t->unsignedBigInteger('mesa_id')->nullable();
            $t->unsignedBigInteger('cliente_id')->nullable();
            $t->string('descripcion', 255);
            $t->decimal('monto', 12, 2);
            $t->string('metodo_pago', 255)->nullable();
            $t->dateTime('fecha')->nullable();
            $t->string('estado', 20)->default('ACTIVA');
            $t->integer('usuario_id')->nullable();
        });

        // Columnas reales de `cuentas` usadas por los joins.
        Schema::create('cuentas', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('venta_id');
            $t->integer('cliente_id')->nullable();
            $t->string('nombre', 255);
            $t->decimal('total', 10, 2)->nullable();
            $t->string('estado', 255)->nullable();
            $t->string('metodo_pago', 255)->nullable();
        });

        // Columnas reales de `facturas` (fecha de negocio = fecha_emision).
        Schema::create('facturas', function (Blueprint $t) {
            $t->increments('id');
            $t->string('numero_factura', 20)->unique();
            $t->integer('venta_id');
            $t->integer('cuenta_id')->nullable();
            $t->string('mesa', 50);
            $t->text('detalle_consumo');
            $t->decimal('total', 10, 2);
            $t->dateTime('fecha_emision')->nullable();
            $t->integer('usuario_id');
            $t->string('estado', 10)->nullable()->default('EMITIDA');
        });

        Schema::create('sesiones_globales', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->integer('usuario_id');
            $t->string('estado', 20)->default('PENDIENTE_2FA');
            $t->string('plataforma', 30)->default('api');
            $t->string('dispositivo', 100)->nullable();
            $t->string('session_id_web', 100)->nullable();
            $t->string('ip_origen', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->timestamp('creada_en')->nullable();
            $t->timestamp('actualizada_en')->nullable();
            $t->timestamp('ultima_actividad')->nullable();
            $t->timestamp('expira_en')->nullable();
            $t->timestamp('cerrada_en')->nullable();
            $t->string('motivo_cierre', 100)->nullable();
            $t->char('password_hash_fingerprint', 64)->nullable();
            $t->char('desafio_hash', 64)->nullable();
            $t->timestamp('desafio_expira_en')->nullable();
            $t->unsignedTinyInteger('desafio_intentos')->default(0);
            $t->tinyInteger('vigente')->nullable();
        });

        Schema::create('personal_access_tokens', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('sesion_global_id')->nullable();
            $t->morphs('tokenable');
            $t->text('name');
            $t->string('token', 64)->unique();
            $t->text('abilities')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamps();
        });
    }

    /* ==================================================================
     | DATOS DE PRUEBA
     | ================================================================== */

    private function sembrarDatos(): void
    {
        DB::table('roles')->insert([
            ['id' => 1, 'nombre' => 'ADMIN', 'activo' => 1],
            ['id' => 2, 'nombre' => 'GERENTE', 'activo' => 1],
            ['id' => 3, 'nombre' => 'MESERO', 'activo' => 1],
        ]);

        $this->admin = $this->crearUsuario('api_admin', 'ADMIN', 1);
        $this->gerente = $this->crearUsuario('api_gerente', 'GERENTE', 2);
        $this->mesero = $this->crearUsuario('api_mesero', 'MESERO', 3);

        DB::table('mesas')->insert([
            ['id' => 1, 'numero' => 'Mesa 1', 'capacidad' => 4, 'estado' => 'OCUPADA'],
            ['id' => 2, 'numero' => 'Mesa 2', 'capacidad' => 2, 'estado' => 'LIBRE'],
        ]);

        DB::table('clientes')->insert([
            ['id' => 1, 'nombre' => 'Ana Pérez', 'telefono' => '8888-1111', 'identificacion' => '001-010101-0001A', 'activo' => 1],
            ['id' => 2, 'nombre' => 'Bruno López', 'telefono' => '7777-2222', 'identificacion' => '002-020202-0002B', 'activo' => 1],
        ]);

        DB::table('ventas')->insert([
            ['id' => 1, 'mesa_id' => 1, 'cliente_id' => 1, 'descripcion' => 'Mesa 1', 'monto' => 30.00, 'metodo_pago' => 'Efectivo', 'fecha' => '2026-12-01 12:00:00', 'estado' => 'ACTIVA', 'usuario_id' => $this->admin->id],
            ['id' => 2, 'mesa_id' => 2, 'cliente_id' => 2, 'descripcion' => 'Mesa 2', 'monto' => 20.00, 'metodo_pago' => 'Tarjeta', 'fecha' => '2026-12-02 13:00:00', 'estado' => 'PAGADA', 'usuario_id' => $this->gerente->id],
        ]);

        DB::table('cuentas')->insert([
            ['id' => 1, 'venta_id' => 1, 'cliente_id' => 1, 'nombre' => 'Cuenta 1', 'total' => 30.00, 'estado' => 'PAGADA', 'metodo_pago' => 'Efectivo'],
            ['id' => 2, 'venta_id' => 2, 'cliente_id' => 2, 'nombre' => 'Cuenta 2', 'total' => 20.00, 'estado' => 'PAGADA', 'metodo_pago' => 'Tarjeta'],
        ]);

        // JSON real emitido por FacturaService: nota, lineas, cuenta y snapshot.
        $detalleJson = json_encode([
            'nota' => 'Consumo en Mesa 1: Café x1, Sandwich x1',
            'lineas' => [
                ['producto' => 'Café', 'cantidad' => 1, 'precio' => 10.00, 'subtotal' => 10.00, 'requiere_cocina' => true],
                ['producto' => 'Sandwich', 'cantidad' => 1, 'precio' => 20.00, 'subtotal' => 20.00, 'requiere_cocina' => true],
            ],
            'cuenta' => 'Cuenta 1',
            'cliente_snapshot' => [
                'nombre' => 'Ana Pérez',
                'identificacion' => '001-010101-0001A',
                'telefono' => '8888-1111',
            ],
        ], JSON_UNESCAPED_UNICODE);

        // JSON parcial: claves y tipos distintos a los emitidos hoy. Debe
        // normalizarse sin inventar líneas ni aceptar tipos basura.
        $detalleParcial = json_encode([
            'nota' => 123,
            'lineas' => [
                ['producto' => 'Agua', 'cantidad' => '2', 'precio' => '2.50', 'subtotal' => '5.00', 'requiere_cocina' => 1],
                'fila-invalida',
            ],
        ], JSON_UNESCAPED_UNICODE);

        DB::table('facturas')->insert([
            ['id' => 1, 'numero_factura' => 'FAC-0001', 'venta_id' => 1, 'cuenta_id' => 1, 'mesa' => 'Mesa 1', 'detalle_consumo' => $detalleJson, 'total' => 30.00, 'fecha_emision' => '2026-12-01 12:30:00', 'usuario_id' => $this->admin->id, 'estado' => 'EMITIDA'],
            ['id' => 2, 'numero_factura' => 'FAC-0002', 'venta_id' => 2, 'cuenta_id' => 2, 'mesa' => 'Mesa 2', 'detalle_consumo' => $detalleJson, 'total' => 20.00, 'fecha_emision' => '2026-12-02 13:30:00', 'usuario_id' => $this->gerente->id, 'estado' => 'EMITIDA'],
            // Factura histórica: cuenta_id NULL y detalle de consumo en texto.
            ['id' => 3, 'numero_factura' => 'FAC-0003', 'venta_id' => 1, 'cuenta_id' => null, 'mesa' => 'Mesa 1', 'detalle_consumo' => 'Consumo histórico sin JSON', 'total' => 10.00, 'fecha_emision' => '2026-12-03 09:00:00', 'usuario_id' => $this->admin->id, 'estado' => 'ANULADA'],
            ['id' => 4, 'numero_factura' => 'FAC-0004', 'venta_id' => 2, 'cuenta_id' => 2, 'mesa' => 'Mesa 2', 'detalle_consumo' => $detalleParcial, 'total' => 5.00, 'fecha_emision' => '2026-12-04 10:00:00', 'usuario_id' => $this->admin->id, 'estado' => 'EMITIDA'],
        ]);
    }

    private function crearUsuario(string $username, string $rol, int $rolId): User
    {
        $id = DB::table('usuarios')->insertGetId([
            'nombre' => $rol.' API',
            'username' => $username,
            'password_hash' => Hash::make('secret123'),
            'rol_id' => $rolId,
            'activo' => 1,
        ]);

        return User::findOrFail($id);
    }

    /**
     * Crea una sesión global ACTIVA y un token Sanctum real vinculado.
     */
    private function tokenPara(User $usuario): string
    {
        $sesion = SesionGlobal::create([
            'usuario_id' => $usuario->id,
            'estado' => SesionGlobalService::ESTADO_ACTIVA,
            'plataforma' => 'api',
            'dispositivo' => 'prueba-http',
            'creada_en' => now(),
            'ultima_actividad' => now(),
            'password_hash_fingerprint' => hash('sha256', (string) $usuario->getAuthPassword()),
            'vigente' => 1,
        ]);

        return app(SesionGlobalService::class)
            ->crearToken($usuario, $sesion)
            ->plainTextToken;
    }

    private function comoAdmin(): static
    {
        return $this->withToken($this->tokenPara($this->admin));
    }

    /* ==================================================================
     | SEGURIDAD
     | ================================================================== */

    public function test_sin_token_facturas_responden_401(): void
    {
        foreach (['/api/v1/facturas', '/api/v1/facturas/1'] as $uri) {
            $this->getJson($uri)
                ->assertStatus(401)
                ->assertJsonPath('ok', false)
                ->assertJsonPath('code', 'no_autenticado');
        }
    }

    public function test_rol_no_autorizado_responde_403(): void
    {
        $token = $this->tokenPara($this->mesero);

        foreach (['/api/v1/facturas', '/api/v1/facturas/1'] as $uri) {
            $this->withToken($token)->getJson($uri)
                ->assertStatus(403)
                ->assertJsonPath('ok', false)
                ->assertJsonPath('code', 'rol_no_autorizado');
        }
    }

    public function test_gerente_puede_consultar_facturas(): void
    {
        $token = $this->tokenPara($this->gerente);

        $this->withToken($token)->getJson('/api/v1/facturas')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('code', 'facturas_obtenidas');

        $this->withToken($token)->getJson('/api/v1/facturas/1')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('code', 'factura_obtenida');
    }

    /* ==================================================================
     | LISTADO
     | ================================================================== */

    public function test_listado_paginado_y_sin_datos_sensibles(): void
    {
        $respuesta = $this->comoAdmin()->getJson('/api/v1/facturas');

        $respuesta->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('code', 'facturas_obtenidas')
            ->assertJsonPath('message', 'Facturas consultadas correctamente.')
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('meta.por_pagina', 20)
            ->assertJsonPath('meta.pagina_actual', 1)
            ->assertJsonPath('meta.total_paginas', 1)
            ->assertJsonCount(4, 'data.facturas')
            // Orden: fecha_emision descendente.
            ->assertJsonPath('data.facturas.0.id', 4)
            ->assertJsonPath('data.facturas.1.id', 3)
            ->assertJsonPath('data.facturas.2.id', 2)
            ->assertJsonPath('data.facturas.3.id', 1)
            ->assertJsonPath('data.facturas.0.numero_factura', 'FAC-0004')
            ->assertJsonPath('data.facturas.0.venta_id', 2)
            ->assertJsonPath('data.facturas.0.cuenta_id', 2)
            ->assertJsonPath('data.facturas.0.cuenta_nombre', 'Cuenta 2')
            ->assertJsonPath('data.facturas.0.mesa', 'Mesa 2')
            ->assertJsonPath('data.facturas.0.usuario_id', $this->admin->id)
            ->assertJsonPath('data.facturas.0.usuario_nombre', 'ADMIN API')
            ->assertJsonPath('data.facturas.0.estado', 'EMITIDA');

        // La cuenta histórica (cuenta_id NULL) sigue siendo válida.
        $this->assertNull($respuesta->json('data.facturas.1.cuenta_id'));
        $this->assertSame('FAC-0003', $respuesta->json('data.facturas.1.numero_factura'));
        $this->assertSame('ANULADA', $respuesta->json('data.facturas.1.estado'));

        // El listado no arrastra el JSON completo ni secretos.
        $this->assertArrayNotHasKey('detalle_consumo', $respuesta->json('data.facturas.0'));
        $respuesta->assertDontSee('password_hash', false);
        $respuesta->assertDontSee('APP_KEY', false);
        $respuesta->assertDontSee('two_factor_secret', false);
    }

    public function test_filtros_por_estado_fechas_venta_cuenta_y_usuario(): void
    {
        $this->comoAdmin()->getJson('/api/v1/facturas?estado=ANULADA')
            ->assertOk()
            ->assertJsonCount(1, 'data.facturas')
            ->assertJsonPath('data.facturas.0.id', 3)
            ->assertJsonPath('data.facturas.0.estado', 'ANULADA');

        $this->getJson('/api/v1/facturas?estado=EMITIDA')
            ->assertOk()
            ->assertJsonCount(3, 'data.facturas'); // ids 4, 2 y 1

        $this->getJson('/api/v1/facturas?fecha_desde=2026-12-02&fecha_hasta=2026-12-03')
            ->assertOk()
            ->assertJsonCount(2, 'data.facturas') // ids 3 y 2
            ->assertJsonPath('data.facturas.0.id', 3)
            ->assertJsonPath('data.facturas.1.id', 2);

        $this->getJson('/api/v1/facturas?venta_id=1')
            ->assertOk()
            ->assertJsonCount(2, 'data.facturas') // ids 3 y 1
            ->assertJsonPath('data.facturas.0.id', 3)
            ->assertJsonPath('data.facturas.1.id', 1);

        $this->getJson('/api/v1/facturas?cuenta_id=2')
            ->assertOk()
            ->assertJsonCount(2, 'data.facturas') // ids 4 y 2
            ->assertJsonPath('data.facturas.0.id', 4)
            ->assertJsonPath('data.facturas.1.id', 2);

        $this->getJson('/api/v1/facturas?usuario_id='.$this->gerente->id)
            ->assertOk()
            ->assertJsonCount(1, 'data.facturas')
            ->assertJsonPath('data.facturas.0.id', 2)
            ->assertJsonPath('data.facturas.0.usuario_nombre', 'GERENTE API');

        $this->getJson('/api/v1/facturas?venta_id=1&estado=EMITIDA')
            ->assertOk()
            ->assertJsonCount(1, 'data.facturas')
            ->assertJsonPath('data.facturas.0.id', 1);
    }

    public function test_paginacion_respeta_per_page_y_limites(): void
    {
        $respuesta = $this->comoAdmin()->getJson('/api/v1/facturas?per_page=2&page=2');

        $respuesta->assertOk()
            ->assertJsonCount(2, 'data.facturas')
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('meta.por_pagina', 2)
            ->assertJsonPath('meta.pagina_actual', 2)
            ->assertJsonPath('meta.total_paginas', 2)
            ->assertJsonPath('data.facturas.0.id', 2)
            ->assertJsonPath('data.facturas.1.id', 1);

        // Fuera de rango: página válida sin resultados, sin error.
        $this->getJson('/api/v1/facturas?per_page=2&page=9')
            ->assertOk()
            ->assertJsonCount(0, 'data.facturas')
            ->assertJsonPath('meta.total', 4);
    }

    /* ==================================================================
     | DETALLE
     | ================================================================== */

    public function test_detalle_con_json_de_consumo_y_relaciones(): void
    {
        $respuesta = $this->comoAdmin()->getJson('/api/v1/facturas/1');

        $respuesta->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('code', 'factura_obtenida')
            ->assertJsonPath('message', 'Factura consultada correctamente.')
            ->assertJsonPath('data.factura.id', 1)
            ->assertJsonPath('data.factura.numero_factura', 'FAC-0001')
            ->assertJsonPath('data.factura.venta_id', 1)
            ->assertJsonPath('data.factura.cuenta_id', 1)
            ->assertJsonPath('data.factura.cuenta_nombre', 'Cuenta 1')
            ->assertJsonPath('data.factura.mesa', 'Mesa 1')
            ->assertJsonPath('data.factura.mesa_id', 1)
            ->assertJsonPath('data.factura.mesa_numero', 'Mesa 1')
            ->assertJsonPath('data.factura.usuario_id', $this->admin->id)
            ->assertJsonPath('data.factura.usuario_nombre', 'ADMIN API')
            ->assertJsonPath('data.factura.estado', 'EMITIDA')
            ->assertJsonPath('data.factura.venta.id', 1)
            ->assertJsonPath('data.factura.venta.estado', 'ACTIVA')
            ->assertJsonPath('data.factura.cliente.nombre', 'Ana Pérez')
            ->assertJsonPath('data.factura.cliente.identificacion', '001-010101-0001A')
            // Detalle JSON validado y normalizado.
            ->assertJsonPath('data.detalle_consumo.formato', 'json')
            ->assertJsonPath('data.detalle_consumo.cuenta', 'Cuenta 1')
            ->assertJsonPath('data.detalle_consumo.texto', null)
            ->assertJsonCount(2, 'data.detalle_consumo.lineas')
            ->assertJsonPath('data.detalle_consumo.lineas.0.producto', 'Café')
            ->assertJsonPath('data.detalle_consumo.lineas.0.cantidad', 1)
            ->assertJsonPath('data.detalle_consumo.lineas.0.requiere_cocina', true)
            ->assertJsonPath('data.detalle_consumo.lineas.1.producto', 'Sandwich')
            ->assertJsonPath('data.detalle_consumo.lineas.1.requiere_cocina', true);

        // Importes históricos: se devuelven tal cual, sin recalcular.
        $this->assertEquals(10.0, (float) $respuesta->json('data.detalle_consumo.lineas.0.precio'));
        $this->assertEquals(10.0, (float) $respuesta->json('data.detalle_consumo.lineas.0.subtotal'));
        $this->assertEquals(20.0, (float) $respuesta->json('data.detalle_consumo.lineas.1.subtotal'));
        $this->assertEquals(30.0, (float) $respuesta->json('data.factura.total'));

        // No se expone el teléfono del snapshot ni secretos del usuario.
        $this->assertArrayNotHasKey('telefono', $respuesta->json('data.factura.cliente'));
        $respuesta->assertDontSee('8888-1111', false);
        $respuesta->assertDontSee('password_hash', false);
        $respuesta->assertDontSee('APP_KEY', false);
    }

    public function test_detalle_historico_en_texto_no_se_inventan_lineas(): void
    {
        $respuesta = $this->comoAdmin()->getJson('/api/v1/facturas/3');

        $respuesta->assertOk()
            ->assertJsonPath('data.factura.id', 3)
            ->assertJsonPath('data.factura.cuenta_id', null)
            ->assertJsonPath('data.factura.cuenta_nombre', null)
            ->assertJsonPath('data.factura.estado', 'ANULADA')
            // El cliente se resuelve desde la venta cuando no hay snapshot.
            ->assertJsonPath('data.factura.cliente.nombre', 'Ana Pérez')
            ->assertJsonPath('data.detalle_consumo.formato', 'texto')
            ->assertJsonCount(0, 'data.detalle_consumo.lineas')
            ->assertJsonPath('data.detalle_consumo.texto', 'Consumo histórico sin JSON');

        $this->assertEquals(10.0, (float) $respuesta->json('data.factura.total'));
    }

    public function test_detalle_json_parcial_se_normaliza_sin_romper(): void
    {
        $respuesta = $this->comoAdmin()->getJson('/api/v1/facturas/4');

        $respuesta->assertOk()
            ->assertJsonPath('data.detalle_consumo.formato', 'json')
            ->assertJsonPath('data.detalle_consumo.nota', '123')
            ->assertJsonCount(1, 'data.detalle_consumo.lineas') // la fila basura se ignora
            ->assertJsonPath('data.detalle_consumo.lineas.0.producto', 'Agua')
            ->assertJsonPath('data.detalle_consumo.lineas.0.cantidad', 2)
            ->assertJsonPath('data.detalle_consumo.lineas.0.requiere_cocina', true);

        $this->assertEquals(2.5, (float) $respuesta->json('data.detalle_consumo.lineas.0.precio'));
        $this->assertEquals(5.0, (float) $respuesta->json('data.detalle_consumo.lineas.0.subtotal'));
    }

    public function test_factura_inexistente_responde_404(): void
    {
        $this->comoAdmin()->getJson('/api/v1/facturas/9999')
            ->assertStatus(404)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('code', 'factura_no_encontrada');

        // El id no numérico no debe alcanzar el controlador.
        $this->getJson('/api/v1/facturas/abc')
            ->assertStatus(404);
    }

    /* ==================================================================
     | VALIDACIÓN
     | ================================================================== */

    public function test_filtros_invalidos_responden_422(): void
    {
        $this->comoAdmin()->getJson('/api/v1/facturas?estado=PAGADA')
            ->assertStatus(422)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('code', 'datos_invalidos');

        $this->getJson('/api/v1/facturas?fecha_desde=2026-13-01')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');

        $this->getJson('/api/v1/facturas?fecha_desde=2026-12-05&fecha_hasta=2026-12-01')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');

        $this->getJson('/api/v1/facturas?venta_id=abc')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');

        $this->getJson('/api/v1/facturas?cuenta_id=0')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');

        $this->getJson('/api/v1/facturas?per_page=101')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');

        $this->getJson('/api/v1/facturas?per_page=0')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');
    }
}
