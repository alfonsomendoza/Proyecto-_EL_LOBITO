<?php

namespace Tests\Feature;

use App\Models\SesionGlobal;
use App\Models\User;
use App\Services\SesionGlobalService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * API v1 — Mesas (solo consulta).
 *
 * Pruebas aisladas en SQLite :memory: con esquema creado a mano. NUNCA tocan
 * MySQL ni la base operativa. Se autentica con un token Sanctum real vinculado
 * a una sesión global ACTIVA, igual que lo haría Flutter.
 *
 * Cubre: 401 sin token, 403 con CAJERO/MESERO, 200 con ADMIN/GERENTE, listado
 * ordenado, filtro por estado, paginación, tope de 100 por página, detalle,
 * 404 en mesa inexistente y contrato JSON estándar. Todas las pruebas son GET:
 * la API no abre, ocupa, libera ni cobra mesas.
 */
class ApiMesasTest extends TestCase
{
    private User $admin;

    private User $gerente;

    private User $cajero;

    private User $mesero;

    private User $cocinero;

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

        // Réplica de la tabla real: id, numero, capacidad, estado. Sin timestamps.
        Schema::create('mesas', function (Blueprint $t) {
            $t->increments('id');
            $t->string('numero', 20);
            $t->integer('capacidad')->nullable();
            $t->string('estado', 20)->default('LIBRE');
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
            ['id' => 3, 'nombre' => 'CAJERO', 'activo' => 1],
            ['id' => 4, 'nombre' => 'MESERO', 'activo' => 1],
            ['id' => 5, 'nombre' => 'COCINERO', 'activo' => 1],
        ]);

        $this->admin = $this->crearUsuario('api_admin', 'ADMIN', 1);
        $this->gerente = $this->crearUsuario('api_gerente', 'GERENTE', 2);
        $this->cajero = $this->crearUsuario('api_cajero', 'CAJERO', 3);
        $this->mesero = $this->crearUsuario('api_mesero', 'MESERO', 4);
        $this->cocinero = $this->crearUsuario('api_cocinero', 'COCINERO', 5);

        // Números con ceros a la izquierda para que el orden lexicográfico
        // por `numero` (el que usa la API) sea determinista en las pruebas.
        DB::table('mesas')->insert([
            ['id' => 1, 'numero' => '001', 'capacidad' => 4, 'estado' => 'LIBRE'],
            ['id' => 2, 'numero' => '002', 'capacidad' => 2, 'estado' => 'OCUPADA'],
            ['id' => 3, 'numero' => '003', 'capacidad' => 6, 'estado' => 'COBRANDO'],
            ['id' => 4, 'numero' => '004', 'capacidad' => 4, 'estado' => 'LIBRE'],
            ['id' => 5, 'numero' => '005', 'capacidad' => 4, 'estado' => 'LIBRE'],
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

    public function test_sin_token_mesas_responden_401(): void
    {
        foreach (['/api/v1/mesas', '/api/v1/mesas/1'] as $uri) {
            $this->getJson($uri)
                ->assertStatus(401)
                ->assertJsonPath('ok', false)
                ->assertJsonPath('code', 'no_autenticado');
        }
    }

    public function test_admin_puede_consultar_mesas(): void
    {
        $token = $this->tokenPara($this->admin);

        $this->withToken($token)->getJson('/api/v1/mesas')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('code', 'mesas_obtenidas');

        $this->withToken($token)->getJson('/api/v1/mesas/1')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('code', 'mesa_obtenida');
    }

    public function test_gerente_puede_consultar_mesas(): void
    {
        $token = $this->tokenPara($this->gerente);

        $this->withToken($token)->getJson('/api/v1/mesas')
            ->assertOk()
            ->assertJsonPath('code', 'mesas_obtenidas');

        $this->withToken($token)->getJson('/api/v1/mesas/2')
            ->assertOk()
            ->assertJsonPath('code', 'mesa_obtenida');
    }

    public function test_cajero_no_puede_consultar_mesas(): void
    {
        $token = $this->tokenPara($this->cajero);

        foreach (['/api/v1/mesas', '/api/v1/mesas/1'] as $uri) {
            $this->withToken($token)->getJson($uri)
                ->assertStatus(403)
                ->assertJsonPath('ok', false)
                ->assertJsonPath('code', 'rol_no_autorizado');
        }
    }

    public function test_mesero_no_puede_consultar_mesas(): void
    {
        $token = $this->tokenPara($this->mesero);

        foreach (['/api/v1/mesas', '/api/v1/mesas/1'] as $uri) {
            $this->withToken($token)->getJson($uri)
                ->assertStatus(403)
                ->assertJsonPath('ok', false)
                ->assertJsonPath('code', 'rol_no_autorizado');
        }
    }

    public function test_cocinero_no_puede_consultar_mesas(): void
    {
        $token = $this->tokenPara($this->cocinero);

        foreach (['/api/v1/mesas', '/api/v1/mesas/1'] as $uri) {
            $this->withToken($token)->getJson($uri)
                ->assertStatus(403)
                ->assertJsonPath('ok', false)
                ->assertJsonPath('code', 'rol_no_autorizado');
        }
    }

    /**
     * La autorización NO depende de la vista ni del cliente: la impone el
     * middleware del backend. Si alguien quitara `api.autenticado` de la ruta,
     * este test falla aunque los permisos de los controladores sigan igual.
     */
    public function test_rutas_de_mesas_exigen_sanctum_y_autorizacion_backend(): void
    {
        foreach (['api.v1.mesas.index', 'api.v1.mesas.show'] as $nombre) {
            $ruta = Route::getRoutes()->getByName($nombre);

            $this->assertNotNull($ruta, "La ruta {$nombre} debe existir.");
            $this->assertContains('auth:sanctum', $ruta->gatherMiddleware());
            $this->assertContains('api.autenticado', $ruta->gatherMiddleware());
        }
    }

    /* ==================================================================
     | LISTADO
     | ================================================================== */

    public function test_listado_ordenado_y_con_columnas_exactas(): void
    {
        $respuesta = $this->comoAdmin()->getJson('/api/v1/mesas');

        $respuesta->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('code', 'mesas_obtenidas')
            ->assertJsonPath('message', 'Mesas consultadas correctamente.')
            ->assertJsonPath('meta.total', 5)
            ->assertJsonPath('meta.por_pagina', 20)
            ->assertJsonPath('meta.pagina_actual', 1)
            ->assertJsonPath('meta.total_paginas', 1)
            ->assertJsonCount(5, 'data.mesas')
            ->assertJsonPath('data.mesas.0.id', 1)
            ->assertJsonPath('data.mesas.0.numero', '001')
            ->assertJsonPath('data.mesas.0.capacidad', 4)
            ->assertJsonPath('data.mesas.0.estado', 'LIBRE')
            ->assertJsonPath('data.mesas.4.numero', '005');

        // Solo se publican las cuatro columnas reales de `mesas`.
        $claves = array_keys($respuesta->json('data.mesas.0'));
        sort($claves);
        $this->assertSame(['capacidad', 'estado', 'id', 'numero'], $claves);
    }

    public function test_filtro_por_estado(): void
    {
        $this->comoAdmin()->getJson('/api/v1/mesas?estado=LIBRE')
            ->assertOk()
            ->assertJsonPath('meta.total', 3)
            ->assertJsonCount(3, 'data.mesas')
            ->assertJsonPath('data.mesas.0.numero', '001')
            ->assertJsonPath('data.mesas.1.numero', '004')
            ->assertJsonPath('data.mesas.2.numero', '005');

        $this->getJson('/api/v1/mesas?estado=OCUPADA')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonCount(1, 'data.mesas')
            ->assertJsonPath('data.mesas.0.numero', '002');

        $this->getJson('/api/v1/mesas?estado=COBRANDO')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonCount(1, 'data.mesas')
            ->assertJsonPath('data.mesas.0.numero', '003');

        // Un estado inventado se ignora: no filtra ni rompe el listado.
        $this->getJson('/api/v1/mesas?estado=INVENTADO')
            ->assertOk()
            ->assertJsonPath('meta.total', 5)
            ->assertJsonCount(5, 'data.mesas');
    }

    public function test_paginacion(): void
    {
        $this->comoAdmin()->getJson('/api/v1/mesas?per_page=2&page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data.mesas')
            ->assertJsonPath('meta.total', 5)
            ->assertJsonPath('meta.por_pagina', 2)
            ->assertJsonPath('meta.pagina_actual', 2)
            ->assertJsonPath('meta.total_paginas', 3)
            ->assertJsonPath('data.mesas.0.numero', '003')
            ->assertJsonPath('data.mesas.1.numero', '004');

        // Un `per_page` no numérico cae al valor por defecto y no rompe.
        $this->getJson('/api/v1/mesas?per_page=abc')
            ->assertOk()
            ->assertJsonPath('meta.por_pagina', 20)
            ->assertJsonCount(5, 'data.mesas');
    }

    public function test_tope_maximo_de_cien_por_pagina(): void
    {
        // 5 mesas base + 100 adicionales = 105.
        $filas = [];
        for ($i = 6; $i <= 105; $i++) {
            $filas[] = [
                'id' => $i,
                'numero' => str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                'capacidad' => 4,
                'estado' => 'LIBRE',
            ];
        }
        DB::table('mesas')->insert($filas);

        // Aunque se pida 500, el tope duro es 100.
        $this->comoAdmin()->getJson('/api/v1/mesas?per_page=500')
            ->assertOk()
            ->assertJsonCount(100, 'data.mesas')
            ->assertJsonPath('meta.total', 105)
            ->assertJsonPath('meta.por_pagina', 100)
            ->assertJsonPath('meta.pagina_actual', 1)
            ->assertJsonPath('meta.total_paginas', 2);

        $this->getJson('/api/v1/mesas?per_page=500&page=2')
            ->assertOk()
            ->assertJsonCount(5, 'data.mesas')
            ->assertJsonPath('meta.pagina_actual', 2);
    }

    /* ==================================================================
     | DETALLE
     | ================================================================== */

    public function test_detalle_de_mesa_existente(): void
    {
        $respuesta = $this->comoAdmin()->getJson('/api/v1/mesas/2');

        $respuesta->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('code', 'mesa_obtenida')
            ->assertJsonPath('message', 'Mesa consultada correctamente.')
            ->assertJsonPath('data.mesa.id', 2)
            ->assertJsonPath('data.mesa.numero', '002')
            ->assertJsonPath('data.mesa.capacidad', 2)
            ->assertJsonPath('data.mesa.estado', 'OCUPADA');

        $claves = array_keys($respuesta->json('data.mesa'));
        sort($claves);
        $this->assertSame(['capacidad', 'estado', 'id', 'numero'], $claves);

        // La consulta es de solo lectura: el estado no cambia.
        $this->assertSame('OCUPADA', DB::table('mesas')->where('id', 2)->value('estado'));
    }

    public function test_mesa_inexistente_responde_404(): void
    {
        $this->comoAdmin()->getJson('/api/v1/mesas/999')
            ->assertStatus(404)
            ->assertJsonPath('ok', false)
            ->assertJsonPath('code', 'mesa_no_encontrada')
            ->assertJsonPath('message', 'La mesa con el identificador especificado no existe.')
            ->assertJsonPath('data', null)
            ->assertJsonPath('errors', [])
            ->assertJsonPath('meta', []);
    }

    /* ==================================================================
     | CONTRATO
     | ================================================================== */

    public function test_contrato_json_estandar_en_exito_y_error(): void
    {
        $exito = $this->comoAdmin()->getJson('/api/v1/mesas');
        $exito->assertOk();

        // Mismo contrato que el resto de la API v1: ok, code, message, data,
        // errors y meta. La paginación vive en `meta`.
        $this->assertSame(
            ['ok', 'code', 'message', 'data', 'errors', 'meta'],
            array_keys($exito->json())
        );
        $this->assertSame([], $exito->json('errors'));
        $this->assertIsArray($exito->json('meta'));
        $this->assertArrayHasKey('total', $exito->json('meta'));

        $error = $this->getJson('/api/v1/mesas/999');
        $error->assertStatus(404);

        $this->assertSame(
            ['ok', 'code', 'message', 'data', 'errors', 'meta'],
            array_keys($error->json())
        );
        $this->assertNull($error->json('data'));
        $this->assertSame([], $error->json('errors'));
        $this->assertSame([], $error->json('meta'));
    }
}
