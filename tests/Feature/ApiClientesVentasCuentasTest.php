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
 * API v1 — Clientes, Ventas y Cuentas (solo consulta).
 *
 * Pruebas aisladas en SQLite :memory: con esquema creado a mano. NUNCA tocan
 * MySQL ni la base operativa. Se autentica con un token Sanctum real vinculado
 * a una sesión global ACTIVA, igual que lo haría Flutter.
 *
 * Cubre: 401 sin token, 403 con rol no autorizado, 200 en consultas válidas,
 * 404 en registros inexistentes, 422 en filtros inválidos, paginación,
 * relaciones compuestas y ausencia de datos sensibles.
 */
class ApiClientesVentasCuentasTest extends TestCase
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
     | ESQUEMA MANUAL (replica las columnas reales usadas por la API)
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
            $t->string('telefono_normalizado', 30)->nullable();
            $t->string('identificacion', 50)->nullable();
            $t->string('identificacion_normalizada', 50)->nullable();
            $t->text('direccion')->nullable();
            $t->boolean('activo')->nullable()->default(true);
            $t->boolean('sujeto_retenciones')->default(false);
            $t->timestamp('creado_en')->nullable();
        });

        Schema::create('mesas', function (Blueprint $t) {
            $t->increments('id');
            $t->string('numero', 20);
            $t->integer('capacidad')->nullable();
            $t->string('estado', 20)->default('LIBRE');
        });

        Schema::create('categorias', function (Blueprint $t) {
            $t->increments('id');
            $t->string('nombre', 100);
            $t->boolean('activa')->default(true);
        });

        Schema::create('productos', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('categoria_id');
            $t->string('nombre', 100);
            $t->decimal('precio', 12, 2);
            $t->boolean('requiere_cocina')->default(false);
            $t->boolean('controla_stock')->default(false);
            $t->boolean('activo')->default(true);
        });

        // Columnas reales de `ventas` (usa `monto`, no `total`; sin timestamps).
        Schema::create('ventas', function (Blueprint $t) {
            $t->increments('id');
            $t->unsignedBigInteger('mesa_id')->nullable();
            $t->unsignedBigInteger('cliente_id')->nullable();
            $t->integer('apertura_id')->nullable();
            $t->string('descripcion', 255);
            $t->decimal('monto', 12, 2);
            $t->string('metodo_pago', 255)->nullable();
            $t->string('banco', 30)->nullable();
            $t->decimal('monto_recibido', 10, 2)->nullable();
            $t->decimal('tasa_cambio', 10, 4)->nullable();
            $t->decimal('cambio', 10, 2)->nullable();
            $t->dateTime('fecha')->nullable();
            $t->string('estado', 20)->default('ACTIVA');
            $t->integer('usuario_id')->nullable();
            $t->integer('mesero_responsable_id')->nullable();
            $t->decimal('descuento_porcentaje', 5, 2)->nullable()->default(0);
        });

        Schema::create('venta_detalles', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->integer('venta_id');
            $t->integer('producto_id');
            $t->integer('cantidad');
            $t->decimal('precio_unitario', 10, 2);
            $t->decimal('subtotal', 10, 2);
            $t->integer('comanda_id')->nullable();
            $t->integer('cuenta_id')->nullable();
            $t->string('estado', 255)->default('ACTIVO');
            $t->text('notas')->nullable();
            $t->string('estado_preparacion', 20)->nullable();
            $t->timestamps();
        });

        Schema::create('cuentas', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->integer('venta_id');
            $t->integer('cliente_id')->nullable();
            $t->unsignedBigInteger('cuenta_origen_id')->nullable();
            $t->string('nombre', 255);
            $t->decimal('total', 10, 2)->default(0);
            $t->string('estado', 255)->default('ABIERTA');
            $t->integer('apertura_id')->nullable();
            $t->string('metodo_pago', 255)->nullable();
            $t->string('banco', 255)->nullable();
            $t->decimal('monto_recibido', 10, 2)->nullable();
            $t->decimal('cambio', 10, 2)->nullable();
            $t->integer('usuario_cobro')->nullable();
            $t->timestamps();
            $t->decimal('descuento', 12, 2)->default(0);
            $t->string('descuento_motivo', 255)->nullable();
            $t->integer('descuento_usuario_id')->nullable();
            $t->decimal('propina', 12, 2)->default(0);
        });

        Schema::create('cuenta_detalles', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->integer('venta_id');
            $t->unsignedBigInteger('cuenta_id');
            $t->unsignedBigInteger('venta_detalle_id');
            $t->unsignedInteger('cantidad');
            $t->decimal('subtotal', 10, 2);
            $t->boolean('eliminado')->default(false);
            $t->integer('eliminado_por')->nullable();
            $t->timestamp('eliminado_en')->nullable();
            $t->timestamps();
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
            ['id' => 1, 'numero' => '1', 'capacidad' => 4, 'estado' => 'OCUPADA'],
            ['id' => 2, 'numero' => '2', 'capacidad' => 2, 'estado' => 'LIBRE'],
        ]);

        DB::table('categorias')->insert(['id' => 1, 'nombre' => 'General', 'activa' => 1]);

        DB::table('productos')->insert([
            ['id' => 1, 'categoria_id' => 1, 'nombre' => 'Café', 'precio' => 10.00, 'requiere_cocina' => 0, 'controla_stock' => 0, 'activo' => 1],
            ['id' => 2, 'categoria_id' => 1, 'nombre' => 'Sandwich', 'precio' => 20.00, 'requiere_cocina' => 1, 'controla_stock' => 0, 'activo' => 1],
            ['id' => 3, 'categoria_id' => 1, 'nombre' => 'Jugo', 'precio' => 50.00, 'requiere_cocina' => 0, 'controla_stock' => 0, 'activo' => 1],
        ]);

        DB::table('clientes')->insert([
            [
                'id' => 1,
                'nombre' => 'Ana Pérez',
                'telefono' => '8888-1111',
                'telefono_normalizado' => '88881111',
                'identificacion' => '001-010190-0001A',
                'identificacion_normalizada' => '0010101900001A',
                'direccion' => 'Managua',
                'activo' => 1,
                'sujeto_retenciones' => 0,
                'creado_en' => now(),
            ],
            [
                'id' => 2,
                'nombre' => 'Bruno López',
                'telefono' => '7777-2222',
                'telefono_normalizado' => '77772222',
                'identificacion' => '002-020290-0002B',
                'identificacion_normalizada' => '0020202900002B',
                'direccion' => 'Masaya',
                'activo' => 1,
                'sujeto_retenciones' => 1,
                'creado_en' => now(),
            ],
            [
                'id' => 3,
                'nombre' => 'Carlos Inactivo',
                'telefono' => '6666-3333',
                'telefono_normalizado' => '66663333',
                'identificacion' => '003-030390-0003C',
                'identificacion_normalizada' => '0030303900003C',
                'direccion' => null,
                'activo' => 0,
                'sujeto_retenciones' => 0,
                'creado_en' => now(),
            ],
        ]);

        DB::table('ventas')->insert([
            [
                'id' => 1, 'mesa_id' => 1, 'cliente_id' => 1, 'apertura_id' => 1,
                'descripcion' => 'Mesa 1', 'monto' => 30.00, 'metodo_pago' => 'Efectivo',
                'banco' => null, 'monto_recibido' => null, 'tasa_cambio' => null, 'cambio' => null,
                'fecha' => '2026-12-01 12:00:00', 'estado' => 'ACTIVA',
                'usuario_id' => $this->admin->id, 'mesero_responsable_id' => $this->mesero->id,
                'descuento_porcentaje' => 0,
            ],
            [
                'id' => 2, 'mesa_id' => 2, 'cliente_id' => 2, 'apertura_id' => 1,
                'descripcion' => 'Mesa 2', 'monto' => 50.00, 'metodo_pago' => 'Tarjeta',
                'banco' => 'BAC', 'monto_recibido' => 50.00, 'tasa_cambio' => null, 'cambio' => 0,
                'fecha' => '2026-12-02 13:00:00', 'estado' => 'PAGADA',
                'usuario_id' => $this->gerente->id, 'mesero_responsable_id' => $this->admin->id,
                'descuento_porcentaje' => 0,
            ],
            [
                'id' => 3, 'mesa_id' => null, 'cliente_id' => null, 'apertura_id' => 1,
                'descripcion' => 'Venta anulada', 'monto' => 10.00, 'metodo_pago' => null,
                'banco' => null, 'monto_recibido' => null, 'tasa_cambio' => null, 'cambio' => null,
                'fecha' => '2026-12-03 09:00:00', 'estado' => 'ANULADA',
                'usuario_id' => $this->admin->id, 'mesero_responsable_id' => null,
                'descuento_porcentaje' => 0,
            ],
            [
                'id' => 4, 'mesa_id' => 1, 'cliente_id' => 1, 'apertura_id' => 1,
                'descripcion' => 'Venta cancelada', 'monto' => 15.00, 'metodo_pago' => null,
                'banco' => null, 'monto_recibido' => null, 'tasa_cambio' => null, 'cambio' => null,
                'fecha' => '2026-12-03 10:00:00', 'estado' => 'CANCELADA',
                'usuario_id' => $this->admin->id, 'mesero_responsable_id' => null,
                'descuento_porcentaje' => 0,
            ],
        ]);

        DB::table('venta_detalles')->insert([
            ['id' => 1, 'venta_id' => 1, 'producto_id' => 1, 'cantidad' => 1, 'precio_unitario' => 10.00, 'subtotal' => 10.00, 'cuenta_id' => 1, 'estado' => 'ACTIVO', 'estado_preparacion' => 'LISTO', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'venta_id' => 1, 'producto_id' => 2, 'cantidad' => 1, 'precio_unitario' => 20.00, 'subtotal' => 20.00, 'cuenta_id' => 1, 'estado' => 'ACTIVO', 'estado_preparacion' => 'PENDIENTE', 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'venta_id' => 2, 'producto_id' => 3, 'cantidad' => 1, 'precio_unitario' => 50.00, 'subtotal' => 50.00, 'cuenta_id' => 3, 'estado' => 'ACTIVO', 'estado_preparacion' => null, 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('cuentas')->insert([
            ['id' => 1, 'venta_id' => 1, 'cliente_id' => 1, 'nombre' => 'Cuenta 1', 'total' => 30.00, 'estado' => 'ABIERTA', 'descuento' => 0, 'propina' => 0, 'metodo_pago' => null, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'venta_id' => 1, 'cliente_id' => 1, 'nombre' => 'Cuenta vacía', 'total' => 0.00, 'estado' => 'CANCELADA', 'descuento' => 0, 'propina' => 0, 'metodo_pago' => null, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'venta_id' => 2, 'cliente_id' => 2, 'nombre' => 'Cuenta pagada', 'total' => 50.00, 'estado' => 'PAGADA', 'descuento' => 5.00, 'propina' => 3.00, 'metodo_pago' => 'Tarjeta', 'created_at' => now(), 'updated_at' => now()],
        ]);

        DB::table('cuenta_detalles')->insert([
            ['id' => 1, 'cuenta_id' => 1, 'venta_id' => 1, 'venta_detalle_id' => 1, 'cantidad' => 1, 'subtotal' => 10.00, 'eliminado' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 2, 'cuenta_id' => 1, 'venta_id' => 1, 'venta_detalle_id' => 2, 'cantidad' => 1, 'subtotal' => 20.00, 'eliminado' => 0, 'created_at' => now(), 'updated_at' => now()],
            ['id' => 3, 'cuenta_id' => 3, 'venta_id' => 2, 'venta_detalle_id' => 3, 'cantidad' => 1, 'subtotal' => 50.00, 'eliminado' => 0, 'created_at' => now(), 'updated_at' => now()],
            // Fila "trampa" con la misma cuenta pero otra venta: la consulta de
            // la cuenta 1 debe excluirla por filtrar cuenta_id Y venta_id.
            ['id' => 4, 'cuenta_id' => 1, 'venta_id' => 2, 'venta_detalle_id' => 3, 'cantidad' => 1, 'subtotal' => 50.00, 'eliminado' => 0, 'created_at' => now(), 'updated_at' => now()],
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

    public function test_sin_token_los_tres_modulos_responden_401(): void
    {
        foreach (['/api/v1/clientes', '/api/v1/ventas', '/api/v1/cuentas'] as $uri) {
            $this->getJson($uri)
                ->assertStatus(401)
                ->assertJsonPath('ok', false)
                ->assertJsonPath('code', 'no_autenticado');
        }
    }

    public function test_rol_no_autorizado_responde_403(): void
    {
        $token = $this->tokenPara($this->mesero);

        foreach (['/api/v1/clientes', '/api/v1/ventas', '/api/v1/cuentas'] as $uri) {
            $this->withToken($token)->getJson($uri)
                ->assertStatus(403)
                ->assertJsonPath('ok', false)
                ->assertJsonPath('code', 'rol_no_autorizado');
        }
    }

    public function test_gerente_puede_consultar_los_tres_modulos(): void
    {
        $token = $this->tokenPara($this->gerente);

        $this->withToken($token)->getJson('/api/v1/clientes')->assertOk()->assertJsonPath('ok', true);
        $this->withToken($token)->getJson('/api/v1/ventas')->assertOk()->assertJsonPath('ok', true);
        $this->withToken($token)->getJson('/api/v1/cuentas')->assertOk()->assertJsonPath('ok', true);
    }

    /* ==================================================================
     | CLIENTES
     | ================================================================== */

    public function test_clientes_listado_paginado_y_sin_datos_sensibles(): void
    {
        $respuesta = $this->comoAdmin()->getJson('/api/v1/clientes');

        $respuesta->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('code', 'clientes_obtenidos')
            ->assertJsonPath('meta.total', 2)          // solo activos por defecto
            ->assertJsonPath('meta.por_pagina', 20)
            ->assertJsonPath('meta.pagina_actual', 1)
            ->assertJsonCount(2, 'data.clientes');

        // No se publican hashes, secretos ni credenciales.
        $respuesta->assertDontSee('password_hash', false);
        $respuesta->assertDontSee('two_factor_secret', false);
        $respuesta->assertDontSee('APP_KEY', false);
    }

    public function test_clientes_busqueda_por_nombre_telefono_e_identificacion(): void
    {
        $this->comoAdmin()->getJson('/api/v1/clientes?buscar=Ana')
            ->assertOk()
            ->assertJsonCount(1, 'data.clientes')
            ->assertJsonPath('data.clientes.0.nombre', 'Ana Pérez');

        $this->getJson('/api/v1/clientes?buscar=7777')
            ->assertOk()
            ->assertJsonCount(1, 'data.clientes')
            ->assertJsonPath('data.clientes.0.nombre', 'Bruno López');

        $this->getJson('/api/v1/clientes?identificacion=001-010')
            ->assertOk()
            ->assertJsonCount(1, 'data.clientes')
            ->assertJsonPath('data.clientes.0.nombre', 'Ana Pérez');

        $this->getJson('/api/v1/clientes?telefono=8888-1111')
            ->assertOk()
            ->assertJsonCount(1, 'data.clientes')
            ->assertJsonPath('data.clientes.0.nombre', 'Ana Pérez');
    }

    public function test_clientes_filtro_activo_y_paginacion(): void
    {
        $this->comoAdmin()->getJson('/api/v1/clientes?activo=0')
            ->assertOk()
            ->assertJsonCount(1, 'data.clientes')
            ->assertJsonPath('data.clientes.0.nombre', 'Carlos Inactivo');

        $this->getJson('/api/v1/clientes?activo=todos')
            ->assertOk()
            ->assertJsonPath('meta.total', 3);

        $this->getJson('/api/v1/clientes?activo=todos&per_page=1&page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data.clientes')
            ->assertJsonPath('meta.pagina_actual', 2)
            ->assertJsonPath('meta.total_paginas', 3)
            ->assertJsonPath('meta.por_pagina', 1);
    }

    public function test_clientes_detalle_y_404(): void
    {
        $this->comoAdmin()->getJson('/api/v1/clientes/1')
            ->assertOk()
            ->assertJsonPath('code', 'cliente_obtenido')
            ->assertJsonPath('data.cliente.id', 1)
            ->assertJsonPath('data.cliente.nombre', 'Ana Pérez');

        $this->getJson('/api/v1/clientes/9999')
            ->assertStatus(404)
            ->assertJsonPath('code', 'cliente_no_encontrado');
    }

    public function test_clientes_filtros_invalidos_responden_422(): void
    {
        $this->comoAdmin()->getJson('/api/v1/clientes?activo=quizas')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');

        $this->getJson('/api/v1/clientes?per_page=101')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');
    }

    /* ==================================================================
     | VENTAS
     | ================================================================== */

    public function test_ventas_listado_y_filtros(): void
    {
        $this->comoAdmin()->getJson('/api/v1/ventas')
            ->assertOk()
            ->assertJsonPath('code', 'ventas_obtenidas')
            ->assertJsonPath('meta.total', 4)
            ->assertJsonPath('data.ventas.0.id', 4); // fecha desc: 2026-12-03

        $this->getJson('/api/v1/ventas?estado=PAGADA')
            ->assertOk()
            ->assertJsonCount(1, 'data.ventas')
            ->assertJsonPath('data.ventas.0.id', 2)
            ->assertJsonPath('data.ventas.0.cliente_nombre', 'Bruno López')
            ->assertJsonPath('data.ventas.0.mesa_numero', '2');

        $this->getJson('/api/v1/ventas?fecha_desde=2026-12-01&fecha_hasta=2026-12-02')
            ->assertOk()
            ->assertJsonCount(2, 'data.ventas');

        $this->getJson('/api/v1/ventas?mesa_id=1')
            ->assertOk()
            ->assertJsonCount(2, 'data.ventas');

        $this->getJson('/api/v1/ventas?cliente_id=2')
            ->assertOk()
            ->assertJsonCount(1, 'data.ventas')
            ->assertJsonPath('data.ventas.0.id', 2);

        $this->getJson('/api/v1/ventas?usuario_id='.$this->gerente->id)
            ->assertOk()
            ->assertJsonCount(1, 'data.ventas')
            ->assertJsonPath('data.ventas.0.id', 2);

        $this->getJson('/api/v1/ventas?mesero_responsable_id='.$this->mesero->id)
            ->assertOk()
            ->assertJsonCount(1, 'data.ventas')
            ->assertJsonPath('data.ventas.0.id', 1);
    }

    public function test_ventas_detalle_incluye_sus_productos_y_404(): void
    {
        $respuesta = $this->comoAdmin()->getJson('/api/v1/ventas/1');

        $respuesta->assertOk()
            ->assertJsonPath('code', 'venta_obtenida')
            ->assertJsonPath('data.venta.id', 1)
            ->assertJsonPath('data.venta.monto', 30)
            ->assertJsonCount(2, 'data.detalles')
            ->assertJsonPath('data.detalles.0.producto_nombre', 'Café')
            ->assertJsonPath('data.detalles.1.producto_nombre', 'Sandwich');

        // La venta 1 no debe incluir el producto de la venta 2.
        $respuesta->assertDontSee('Jugo', false);

        $this->getJson('/api/v1/ventas/9999')
            ->assertStatus(404)
            ->assertJsonPath('code', 'venta_no_encontrada');
    }

    public function test_ventas_filtros_invalidos_responden_422(): void
    {
        $this->comoAdmin()->getJson('/api/v1/ventas?estado=FINALIZADA')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');

        $this->getJson('/api/v1/ventas?fecha_desde=2026-13-01')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');

        $this->getJson('/api/v1/ventas?fecha_desde=2026-12-05&fecha_hasta=2026-12-01')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');

        $this->getJson('/api/v1/ventas?per_page=101')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');
    }

    /* ==================================================================
     | CUENTAS
     | ================================================================== */

    public function test_cuentas_listado_y_total_a_cobrar(): void
    {
        $this->comoAdmin()->getJson('/api/v1/cuentas')
            ->assertOk()
            ->assertJsonPath('code', 'cuentas_obtenidas')
            ->assertJsonPath('meta.total', 3)
            ->assertJsonCount(3, 'data.cuentas');

        // Cuenta 3: consumo 50 − descuento 5 + propina 3 = 48.
        $this->getJson('/api/v1/cuentas?estado=PAGADA')
            ->assertOk()
            ->assertJsonCount(1, 'data.cuentas')
            ->assertJsonPath('data.cuentas.0.id', 3)
            ->assertJsonPath('data.cuentas.0.total', 50)
            ->assertJsonPath('data.cuentas.0.descuento', 5)
            ->assertJsonPath('data.cuentas.0.propina', 3)
            ->assertJsonPath('data.cuentas.0.total_a_cobrar', 48);
    }

    public function test_cuentas_detalle_respeta_la_relacion_compuesta(): void
    {
        $respuesta = $this->comoAdmin()->getJson('/api/v1/cuentas/1');

        $respuesta->assertOk()
            ->assertJsonPath('code', 'cuenta_obtenida')
            ->assertJsonPath('data.cuenta.id', 1)
            ->assertJsonPath('data.cuenta.venta.id', 1)
            ->assertJsonPath('data.cuenta.venta.mesa_numero', '1')
            ->assertJsonPath('data.cuenta.total_a_cobrar', 30)
            ->assertJsonCount(2, 'data.cuenta.detalles')
            ->assertJsonPath('data.cuenta.detalles.0.producto_nombre', 'Café')
            ->assertJsonPath('data.cuenta.detalles.1.producto_nombre', 'Sandwich');

        // No se mezclan productos de la venta 2 (la fila trampa id=4 queda fuera).
        $respuesta->assertDontSee('Jugo', false);
        $respuesta->assertDontSee('password_hash', false);

        $this->getJson('/api/v1/cuentas/9999')
            ->assertStatus(404)
            ->assertJsonPath('code', 'cuenta_no_encontrada');
    }

    public function test_cuentas_filtros_invalidos_responden_422(): void
    {
        $this->comoAdmin()->getJson('/api/v1/cuentas?estado=FINALIZADA')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');

        $this->getJson('/api/v1/cuentas?venta_id=abc')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');
    }
}
