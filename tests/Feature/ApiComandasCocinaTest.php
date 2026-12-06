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
 * API v1 — Comandas y Cocina (solo consulta).
 *
 * Pruebas aisladas en SQLite :memory: con esquema creado a mano. NUNCA tocan
 * MySQL ni la base operativa. Se autentica con un token Sanctum real vinculado
 * a una sesión global ACTIVA, igual que lo haría Flutter.
 *
 * Cubre: 401 sin token, 403 con rol no autorizado, 200 en consultas válidas,
 * 404 en comanda inexistente, 422 en filtros inválidos, paginación,
 * relaciones, fuente de verdad de cocina, exclusiones y ausencia de datos
 * sensibles.
 */
class ApiComandasCocinaTest extends TestCase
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
            $t->unsignedBigInteger('trasladado_desde_id')->nullable();
        });

        // Columnas reales de `comandas` (fecha de negocio = `creado_en`).
        Schema::create('comandas', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('mesa_id');
            $t->integer('venta_id')->nullable();
            $t->integer('numero_ticket')->nullable();
            $t->integer('usuario_id');
            $t->integer('cliente_id')->nullable();
            $t->text('descripcion')->nullable();
            $t->string('estado', 20)->nullable()->default('ABIERTA');
            $t->decimal('total', 10, 2)->nullable();
            $t->timestamp('creado_en')->nullable();
            $t->integer('conteo_impresiones')->nullable()->default(0);
        });

        // Estructura heredada: se crea solo para demostrar que la API NO la usa.
        Schema::create('comanda_detalles', function (Blueprint $t) {
            $t->increments('id');
            $t->integer('comanda_id');
            $t->integer('producto_id');
            $t->integer('cantidad');
            $t->decimal('precio_unitario', 12, 2);
            $t->decimal('subtotal', 12, 2);
            $t->string('estado', 20)->nullable()->default('ACTIVO');
            $t->integer('eliminado_por')->nullable();
            $t->timestamp('eliminado_en')->nullable();
            $t->string('notas', 255)->nullable();
            $t->boolean('impreso_cocina')->default(false);
            $t->string('estado_pago', 20)->nullable()->default('PENDIENTE');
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
            ['id' => 1, 'categoria_id' => 1, 'nombre' => 'Café', 'precio' => 10.00, 'requiere_cocina' => 1, 'controla_stock' => 0, 'activo' => 1],
            ['id' => 2, 'categoria_id' => 1, 'nombre' => 'Sandwich', 'precio' => 20.00, 'requiere_cocina' => 1, 'controla_stock' => 0, 'activo' => 1],
            ['id' => 3, 'categoria_id' => 1, 'nombre' => 'Jugo', 'precio' => 5.00, 'requiere_cocina' => 0, 'controla_stock' => 0, 'activo' => 1],
            ['id' => 4, 'categoria_id' => 1, 'nombre' => 'Postre', 'precio' => 7.00, 'requiere_cocina' => 1, 'controla_stock' => 0, 'activo' => 1],
        ]);

        DB::table('clientes')->insert([
            ['id' => 1, 'nombre' => 'Ana Pérez', 'telefono' => '8888-1111', 'telefono_normalizado' => '88881111', 'activo' => 1, 'sujeto_retenciones' => 0, 'creado_en' => now()],
            ['id' => 2, 'nombre' => 'Bruno López', 'telefono' => '7777-2222', 'telefono_normalizado' => '77772222', 'activo' => 1, 'sujeto_retenciones' => 0, 'creado_en' => now()],
        ]);

        DB::table('ventas')->insert([
            ['id' => 1, 'mesa_id' => 1, 'cliente_id' => 1, 'apertura_id' => 1, 'descripcion' => 'Mesa 1', 'monto' => 42.00, 'metodo_pago' => 'Efectivo', 'fecha' => '2026-12-01 12:00:00', 'estado' => 'ACTIVA', 'usuario_id' => $this->admin->id, 'mesero_responsable_id' => $this->mesero->id, 'descuento_porcentaje' => 0],
            ['id' => 2, 'mesa_id' => 2, 'cliente_id' => 2, 'apertura_id' => 1, 'descripcion' => 'Mesa 2', 'monto' => 20.00, 'metodo_pago' => 'Tarjeta', 'fecha' => '2026-12-02 13:00:00', 'estado' => 'ACTIVA', 'usuario_id' => $this->gerente->id, 'mesero_responsable_id' => $this->admin->id, 'descuento_porcentaje' => 0],
            ['id' => 3, 'mesa_id' => 1, 'cliente_id' => 1, 'apertura_id' => 1, 'descripcion' => 'Venta anulada', 'monto' => 10.00, 'metodo_pago' => null, 'fecha' => '2026-12-03 09:00:00', 'estado' => 'ANULADA', 'usuario_id' => $this->admin->id, 'mesero_responsable_id' => null, 'descuento_porcentaje' => 0],
            ['id' => 4, 'mesa_id' => 1, 'cliente_id' => 1, 'apertura_id' => 1, 'descripcion' => 'Comanda cancelada', 'monto' => 7.00, 'metodo_pago' => null, 'fecha' => '2026-12-04 10:00:00', 'estado' => 'ACTIVA', 'usuario_id' => $this->admin->id, 'mesero_responsable_id' => null, 'descuento_porcentaje' => 0],
        ]);

        DB::table('comandas')->insert([
            ['id' => 1, 'mesa_id' => 1, 'venta_id' => 1, 'numero_ticket' => 1, 'usuario_id' => $this->admin->id, 'cliente_id' => 1, 'descripcion' => null, 'estado' => 'ABIERTA', 'total' => 30.00, 'creado_en' => '2026-12-01 12:00:00', 'conteo_impresiones' => 1],
            ['id' => 2, 'mesa_id' => 2, 'venta_id' => 2, 'numero_ticket' => 1, 'usuario_id' => $this->gerente->id, 'cliente_id' => 2, 'descripcion' => null, 'estado' => 'ABIERTA', 'total' => 20.00, 'creado_en' => '2026-12-02 13:00:00', 'conteo_impresiones' => 1],
            ['id' => 3, 'mesa_id' => 1, 'venta_id' => 4, 'numero_ticket' => 1, 'usuario_id' => $this->admin->id, 'cliente_id' => 1, 'descripcion' => null, 'estado' => 'CANCELADA', 'total' => 7.00, 'creado_en' => '2026-12-04 10:00:00', 'conteo_impresiones' => 1],
            ['id' => 4, 'mesa_id' => 1, 'venta_id' => 1, 'numero_ticket' => 2, 'usuario_id' => $this->mesero->id, 'cliente_id' => null, 'descripcion' => 'Sin cliente', 'estado' => 'ABIERTA', 'total' => 7.00, 'creado_en' => '2026-12-01 12:10:00', 'conteo_impresiones' => 1],
            ['id' => 5, 'mesa_id' => 1, 'venta_id' => 3, 'numero_ticket' => 1, 'usuario_id' => $this->admin->id, 'cliente_id' => 1, 'descripcion' => null, 'estado' => 'ABIERTA', 'total' => 10.00, 'creado_en' => '2026-12-03 09:00:00', 'conteo_impresiones' => 1],
        ]);

        DB::table('venta_detalles')->insert([
            // Comanda 1: un pendiente y un listo.
            ['id' => 1, 'venta_id' => 1, 'producto_id' => 1, 'cantidad' => 1, 'precio_unitario' => 10.00, 'subtotal' => 10.00, 'comanda_id' => 1, 'estado' => 'ACTIVO', 'notas' => 'Sin azúcar', 'estado_preparacion' => 'PENDIENTE', 'created_at' => '2026-12-01 12:00:00', 'updated_at' => '2026-12-01 12:00:00'],
            ['id' => 2, 'venta_id' => 1, 'producto_id' => 2, 'cantidad' => 1, 'precio_unitario' => 20.00, 'subtotal' => 20.00, 'comanda_id' => 1, 'estado' => 'ACTIVO', 'notas' => null, 'estado_preparacion' => 'LISTO', 'created_at' => '2026-12-01 12:00:00', 'updated_at' => '2026-12-01 12:00:00'],
            // Barra: no requiere cocina y no tiene seguimiento.
            ['id' => 3, 'venta_id' => 1, 'producto_id' => 3, 'cantidad' => 1, 'precio_unitario' => 5.00, 'subtotal' => 5.00, 'comanda_id' => null, 'estado' => 'ACTIVO', 'notas' => null, 'estado_preparacion' => null, 'created_at' => '2026-12-01 12:05:00', 'updated_at' => '2026-12-01 12:05:00'],
            // Comanda 4: en preparación.
            ['id' => 4, 'venta_id' => 1, 'producto_id' => 4, 'cantidad' => 1, 'precio_unitario' => 7.00, 'subtotal' => 7.00, 'comanda_id' => 4, 'estado' => 'ACTIVO', 'notas' => null, 'estado_preparacion' => 'EN_PREPARACION', 'created_at' => '2026-12-01 12:10:00', 'updated_at' => '2026-12-01 12:10:00'],
            // Línea vaciada por traslado: cantidad 0, no debe aparecer.
            ['id' => 5, 'venta_id' => 1, 'producto_id' => 2, 'cantidad' => 0, 'precio_unitario' => 20.00, 'subtotal' => 0.00, 'comanda_id' => 1, 'estado' => 'ACTIVO', 'notas' => null, 'estado_preparacion' => 'PENDIENTE', 'created_at' => '2026-12-01 12:20:00', 'updated_at' => '2026-12-01 12:20:00'],
            // Venta 2: pendiente real.
            ['id' => 6, 'venta_id' => 2, 'producto_id' => 1, 'cantidad' => 2, 'precio_unitario' => 10.00, 'subtotal' => 20.00, 'comanda_id' => 2, 'estado' => 'ACTIVO', 'notas' => null, 'estado_preparacion' => 'PENDIENTE', 'created_at' => '2026-12-02 13:00:00', 'updated_at' => '2026-12-02 13:00:00'],
            // Producto anulado dentro de una comanda vigente: no es tarea.
            ['id' => 7, 'venta_id' => 2, 'producto_id' => 4, 'cantidad' => 1, 'precio_unitario' => 7.00, 'subtotal' => 7.00, 'comanda_id' => 2, 'estado' => 'ANULADO', 'notas' => null, 'estado_preparacion' => 'PENDIENTE', 'created_at' => '2026-12-02 13:00:00', 'updated_at' => '2026-12-02 13:00:00'],
            // Comanda CANCELADA: se excluye de cocina y de su detalle.
            ['id' => 8, 'venta_id' => 4, 'producto_id' => 4, 'cantidad' => 1, 'precio_unitario' => 7.00, 'subtotal' => 7.00, 'comanda_id' => 3, 'estado' => 'ACTIVO', 'notas' => null, 'estado_preparacion' => 'PENDIENTE', 'created_at' => '2026-12-04 10:00:00', 'updated_at' => '2026-12-04 10:00:00'],
            // Venta ANULADA: se excluye de cocina.
            ['id' => 9, 'venta_id' => 3, 'producto_id' => 1, 'cantidad' => 1, 'precio_unitario' => 10.00, 'subtotal' => 10.00, 'comanda_id' => 5, 'estado' => 'ACTIVO', 'notas' => null, 'estado_preparacion' => 'PENDIENTE', 'created_at' => '2026-12-03 09:00:00', 'updated_at' => '2026-12-03 09:00:00'],
            // Línea trasladada sin comanda: sigue siendo tarea de cocina.
            ['id' => 10, 'venta_id' => 1, 'producto_id' => 1, 'cantidad' => 1, 'precio_unitario' => 10.00, 'subtotal' => 10.00, 'comanda_id' => null, 'estado' => 'ACTIVO', 'notas' => 'Trasladado', 'estado_preparacion' => 'PENDIENTE', 'created_at' => '2026-12-01 12:15:00', 'updated_at' => '2026-12-01 12:15:00'],
        ]);

        // Estructura heredada con datos deliberadamente distintos: si la API la
        // usara, aparecerían productos y cantidades incorrectas.
        DB::table('comanda_detalles')->insert([
            ['id' => 1, 'comanda_id' => 1, 'producto_id' => 3, 'cantidad' => 99, 'precio_unitario' => 5.00, 'subtotal' => 495.00, 'estado' => 'ACTIVO', 'impreso_cocina' => 1, 'estado_pago' => 'PENDIENTE'],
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

    public function test_sin_token_comandas_y_cocina_responden_401(): void
    {
        foreach (['/api/v1/comandas', '/api/v1/comandas/1', '/api/v1/cocina/pendientes'] as $uri) {
            $this->getJson($uri)
                ->assertStatus(401)
                ->assertJsonPath('ok', false)
                ->assertJsonPath('code', 'no_autenticado');
        }
    }

    public function test_rol_no_autorizado_responde_403(): void
    {
        $token = $this->tokenPara($this->mesero);

        foreach (['/api/v1/comandas', '/api/v1/comandas/1', '/api/v1/cocina/pendientes'] as $uri) {
            $this->withToken($token)->getJson($uri)
                ->assertStatus(403)
                ->assertJsonPath('ok', false)
                ->assertJsonPath('code', 'rol_no_autorizado');
        }
    }

    public function test_gerente_puede_consultar_comandas_y_cocina(): void
    {
        $token = $this->tokenPara($this->gerente);

        $this->withToken($token)->getJson('/api/v1/comandas')->assertOk()->assertJsonPath('ok', true);
        $this->withToken($token)->getJson('/api/v1/comandas/1')->assertOk()->assertJsonPath('ok', true);
        $this->withToken($token)->getJson('/api/v1/cocina/pendientes')->assertOk()->assertJsonPath('ok', true);
    }

    /* ==================================================================
     | COMANDAS
     | ================================================================== */

    public function test_comandas_listado_paginado_y_filtros(): void
    {
        $respuesta = $this->comoAdmin()->getJson('/api/v1/comandas');

        $respuesta->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('code', 'comandas_obtenidas')
            ->assertJsonPath('meta.total', 5)
            ->assertJsonPath('meta.por_pagina', 20)
            ->assertJsonCount(5, 'data.comandas')
            ->assertJsonPath('data.comandas.0.id', 3) // creado_en desc
            ->assertJsonPath('data.comandas.0.mesa_numero', '1')
            ->assertJsonPath('data.comandas.0.cliente_nombre', 'Ana Pérez')
            ->assertJsonPath('data.comandas.0.usuario_nombre', 'ADMIN API');

        $respuesta->assertDontSee('password_hash', false);
        $respuesta->assertDontSee('two_factor_secret', false);
        $respuesta->assertDontSee('APP_KEY', false);

        $this->getJson('/api/v1/comandas?estado=ABIERTA')
            ->assertOk()
            ->assertJsonCount(4, 'data.comandas'); // ids 5, 4, 2 y 1

        $this->getJson('/api/v1/comandas?mesa_id=2')
            ->assertOk()
            ->assertJsonCount(1, 'data.comandas')
            ->assertJsonPath('data.comandas.0.id', 2);

        $this->getJson('/api/v1/comandas?venta_id=1')
            ->assertOk()
            ->assertJsonCount(2, 'data.comandas');

        $this->getJson('/api/v1/comandas?cliente_id=1')
            ->assertOk()
            ->assertJsonCount(3, 'data.comandas');

        $this->getJson('/api/v1/comandas?usuario_id='.$this->mesero->id)
            ->assertOk()
            ->assertJsonCount(1, 'data.comandas')
            ->assertJsonPath('data.comandas.0.id', 4);

        $this->getJson('/api/v1/comandas?fecha_desde=2026-12-02&fecha_hasta=2026-12-03')
            ->assertOk()
            ->assertJsonCount(2, 'data.comandas'); // ids 5 y 2

        $this->getJson('/api/v1/comandas?per_page=2&page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data.comandas')
            ->assertJsonPath('meta.pagina_actual', 2)
            ->assertJsonPath('meta.total_paginas', 3)
            ->assertJsonPath('meta.por_pagina', 2);
    }

    public function test_comanda_detalle_usa_venta_detalles_y_no_la_tabla_heredada(): void
    {
        $respuesta = $this->comoAdmin()->getJson('/api/v1/comandas/1');

        $respuesta->assertOk()
            ->assertJsonPath('code', 'comanda_obtenida')
            ->assertJsonPath('data.comanda.id', 1)
            ->assertJsonPath('data.comanda.numero_ticket', 1)
            ->assertJsonPath('data.comanda.mesa_numero', '1')
            ->assertJsonPath('data.comanda.venta_id', 1)
            ->assertJsonPath('data.comanda.cliente_nombre', 'Ana Pérez')
            ->assertJsonPath('data.comanda.usuario_nombre', 'ADMIN API')
            ->assertJsonPath('data.comanda.estado', 'ABIERTA')
            ->assertJsonCount(2, 'data.detalles')
            ->assertJsonPath('data.detalles.0.producto_nombre', 'Café')
            ->assertJsonPath('data.detalles.0.cantidad', 1)
            ->assertJsonPath('data.detalles.0.estado_preparacion', 'PENDIENTE')
            ->assertJsonPath('data.detalles.1.producto_nombre', 'Sandwich')
            ->assertJsonPath('data.detalles.1.estado_preparacion', 'LISTO');

        // La fila heredada de comanda_detalles (Jugo x99) no debe aparecer.
        $respuesta->assertDontSee('Jugo', false);
        $respuesta->assertDontSee('495', false);
        // La línea con cantidad 0 (traslado) tampoco se duplica.
        $respuesta->assertDontSee('"cantidad":0', false);

        $this->getJson('/api/v1/comandas/9999')
            ->assertStatus(404)
            ->assertJsonPath('code', 'comanda_no_encontrada');
    }

    public function test_comandas_filtros_invalidos_responden_422(): void
    {
        $this->comoAdmin()->getJson('/api/v1/comandas?estado=FINALIZADA')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');

        $this->getJson('/api/v1/comandas?fecha_desde=2026-13-01')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');

        $this->getJson('/api/v1/comandas?fecha_desde=2026-12-05&fecha_hasta=2026-12-01')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');

        $this->getJson('/api/v1/comandas?per_page=101')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');
    }

    /* ==================================================================
     | COCINA
     | ================================================================== */

    public function test_cocina_pendientes_por_defecto_excluye_listos_barra_anulados_y_vacias(): void
    {
        $respuesta = $this->comoAdmin()->getJson('/api/v1/cocina/pendientes');

        $respuesta->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('code', 'cocina_pendientes_obtenidos')
            ->assertJsonPath('meta.total', 4)
            ->assertJsonCount(4, 'data.lineas')
            // Orden de preparación: lo más antiguo primero.
            ->assertJsonPath('data.lineas.0.venta_detalle_id', 1)
            ->assertJsonPath('data.lineas.1.venta_detalle_id', 4)
            ->assertJsonPath('data.lineas.2.venta_detalle_id', 10)
            ->assertJsonPath('data.lineas.3.venta_detalle_id', 6);

        $ids = collect($respuesta->json('data.lineas'))->pluck('venta_detalle_id')->all();
        $this->assertSame([1, 4, 10, 6], $ids);

        // Excluye LISTO (2), barra (3), anulada (7 y 9), comanda cancelada (8)
        // y la línea vaciada por traslado (5).
        foreach ([2, 3, 5, 7, 8, 9] as $excluido) {
            $this->assertNotContains($excluido, $ids);
        }

        // La comanda es opcional: la línea 10 aparece sin ticket.
        $this->assertNull($respuesta->json('data.lineas.2.comanda_id'));
        $this->assertNull($respuesta->json('data.lineas.2.comanda_numero_ticket'));

        // Sin precios ni datos financieros.
        $linea = $respuesta->json('data.lineas.0');
        $this->assertArrayNotHasKey('precio_unitario', $linea);
        $this->assertArrayNotHasKey('subtotal', $linea);
        $this->assertArrayHasKey('estado_preparacion', $linea);
        $respuesta->assertDontSee('password_hash', false);
    }

    public function test_cocina_filtros_por_mesa_venta_comanda_estado_y_fecha(): void
    {
        $this->comoAdmin()->getJson('/api/v1/cocina/pendientes?estado=PENDIENTE')
            ->assertOk()
            ->assertJsonCount(3, 'data.lineas'); // ids 1, 10 y 6

        $this->getJson('/api/v1/cocina/pendientes?estado=EN_PREPARACION')
            ->assertOk()
            ->assertJsonCount(1, 'data.lineas')
            ->assertJsonPath('data.lineas.0.venta_detalle_id', 4);

        $this->getJson('/api/v1/cocina/pendientes?estado=LISTO')
            ->assertOk()
            ->assertJsonCount(1, 'data.lineas')
            ->assertJsonPath('data.lineas.0.venta_detalle_id', 2);

        $this->getJson('/api/v1/cocina/pendientes?estado=todos')
            ->assertOk()
            ->assertJsonCount(5, 'data.lineas'); // 1, 2, 4, 10 y 6

        $this->getJson('/api/v1/cocina/pendientes?mesa_id=2')
            ->assertOk()
            ->assertJsonCount(1, 'data.lineas')
            ->assertJsonPath('data.lineas.0.venta_detalle_id', 6)
            ->assertJsonPath('data.lineas.0.mesa_numero', '2');

        $this->getJson('/api/v1/cocina/pendientes?venta_id=1')
            ->assertOk()
            ->assertJsonCount(3, 'data.lineas'); // ids 1, 4 y 10

        $this->getJson('/api/v1/cocina/pendientes?comanda_id=1')
            ->assertOk()
            ->assertJsonCount(1, 'data.lineas') // solo el pendiente
            ->assertJsonPath('data.lineas.0.venta_detalle_id', 1);

        $this->getJson('/api/v1/cocina/pendientes?comanda_id=1&estado=todos')
            ->assertOk()
            ->assertJsonCount(2, 'data.lineas'); // pendiente + listo

        $this->getJson('/api/v1/cocina/pendientes?fecha_desde=2026-12-02&fecha_hasta=2026-12-02')
            ->assertOk()
            ->assertJsonCount(1, 'data.lineas')
            ->assertJsonPath('data.lineas.0.venta_detalle_id', 6);

        $this->getJson('/api/v1/cocina/pendientes?per_page=2&page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data.lineas')
            ->assertJsonPath('meta.pagina_actual', 2)
            ->assertJsonPath('meta.total_paginas', 2)
            ->assertJsonPath('meta.total', 4);
    }

    public function test_cocina_no_duplica_lineas_por_la_tabla_heredada(): void
    {
        // Aunque comanda_detalles tenga una fila extra para la comanda 1, la
        // fuente es venta_detalles: no se duplican ni se suman cantidades.
        $respuesta = $this->comoAdmin()->getJson('/api/v1/cocina/pendientes?comanda_id=1&estado=todos');

        $respuesta->assertOk()->assertJsonCount(2, 'data.lineas');

        $ids = collect($respuesta->json('data.lineas'))->pluck('venta_detalle_id')->all();
        $this->assertSame([1, 2], $ids);

        $respuesta->assertDontSee('Jugo', false);
        $respuesta->assertDontSee('99', false);
    }

    public function test_cocina_filtros_invalidos_responden_422(): void
    {
        $this->comoAdmin()->getJson('/api/v1/cocina/pendientes?estado=TERMINADO')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');

        $this->getJson('/api/v1/cocina/pendientes?mesa_id=abc')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');

        $this->getJson('/api/v1/cocina/pendientes?fecha_desde=2026-12-05&fecha_hasta=2026-12-01')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');

        $this->getJson('/api/v1/cocina/pendientes?per_page=101')
            ->assertStatus(422)
            ->assertJsonPath('code', 'datos_invalidos');
    }
}
