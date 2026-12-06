<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Panel /admin/api (estado de la API v1).
 *
 * Pruebas aisladas en SQLite :memory:, con esquema creado a mano. NUNCA tocan
 * MySQL ni la base operativa. Se comprueba:
 *  - invitados redirigidos al login;
 *  - ADMIN y GERENTE pueden entrar;
 *  - roles no autorizados reciben 403;
 *  - la vista usa el registro real de rutas (nombres reales de rutas API);
 *  - no se exponen secretos.
 */
class AdminApiEstadoPanelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', (string) config('database.connections.sqlite.database'));

        $this->crearEsquema();
    }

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
            $t->string('username', 50)->unique();
            $t->string('password_hash', 255);
            $t->integer('rol_id');
            $t->boolean('activo')->default(true);
            $t->integer('dispositivo_id')->nullable();
            $t->text('two_factor_secret')->nullable();
            $t->text('two_factor_recovery_codes')->nullable();
            $t->timestamp('two_factor_confirmed_at')->nullable();
            $t->boolean('two_factor_enabled')->default(false);
        });

        Schema::create('configuraciones', function (Blueprint $t) {
            $t->increments('id');
            $t->string('clave', 100)->unique();
            $t->string('valor', 255)->nullable();
        });
    }

    private function usuario(string $username, string $rol): User
    {
        $rolId = DB::table('roles')->insertGetId([
            'nombre' => $rol,
            'activo' => 1,
        ]);

        $id = DB::table('usuarios')->insertGetId([
            'nombre' => $rol.' de prueba',
            'username' => $username,
            'password_hash' => Hash::make('secret123'),
            'rol_id' => $rolId,
            'activo' => 1,
        ]);

        return User::findOrFail($id);
    }

    public function test_invitado_es_redirigido_al_login(): void
    {
        $this->get('/admin/api')->assertRedirect(route('login'));
    }

    public function test_admin_puede_ver_el_panel_con_rutas_reales(): void
    {
        $admin = $this->usuario('admin_api_panel', 'ADMIN');

        $respuesta = $this->actingAs($admin)->get('/admin/api');

        $respuesta->assertOk();
        $respuesta->assertSee('CENTRO DE CONTROL API');
        $respuesta->assertSee('api.v1.ping');
        $respuesta->assertSee('api.v1.mesas.index');
        $respuesta->assertSee('api.v1.productos.index');
        // Fase 2: los nuevos módulos aparecen en el registro real.
        $respuesta->assertSee('api.v1.clientes.index');
        $respuesta->assertSee('api.v1.ventas.index');
        $respuesta->assertSee('api.v1.cuentas.index');
        // Fase 3: Comandas y Cocina también forman parte del registro real.
        $respuesta->assertSee('api.v1.comandas.index');
        $respuesta->assertSee('api.v1.cocina.pendientes');
        // Fase 4: Facturación (solo consulta).
        $respuesta->assertSee('api.v1.facturas.index');
        $respuesta->assertSee('api.v1.facturas.show');
        // Consola interactiva de pruebas (misma vista, sin secretos).
        $respuesta->assertSee('CONSOLA DE PRUEBAS API');
        $respuesta->assertDontSee('Bearer eyJ', false);
        $respuesta->assertSee('PROBADO — PRUEBAS OK');
        $respuesta->assertSee('PROBAR CONEXIÓN API');
        // El enlace del menú debe estar presente para ADMIN.
        $respuesta->assertSee(route('admin.api.estado'), false);
        // No debe exponer secretos ni credenciales.
        $respuesta->assertDontSee('APP_KEY');
        $respuesta->assertDontSee('password_hash');
        $respuesta->assertDontSee('DB_PASSWORD');
    }

    public function test_consola_api_incluye_controles_y_restricciones_de_seguridad(): void
    {
        $admin = $this->usuario('admin_consola_api', 'ADMIN');

        $respuesta = $this->actingAs($admin)->get('/admin/api');

        $respuesta->assertOk();
        $respuesta->assertSee('CONSOLA DE PRUEBAS API');
        $respuesta->assertSee('id="consola-endpoint"', false);
        $respuesta->assertSee('id="consola-metodo"', false);
        $respuesta->assertSee('id="consola-url"', false);
        $respuesta->assertSee('type="password" id="consola-token"', false);
        $respuesta->assertSee("const METODOS_EJECUTABLES = ['GET'];", false);
        $respuesta->assertSee("credentials: 'omit'", false);
        $respuesta->assertSee('mantiene solo en memoria de esta página', false);
        $respuesta->assertDontSee('localStorage.setItem', false);
        $respuesta->assertDontSee('sessionStorage.setItem', false);
        $respuesta->assertDontSee('Bearer eyJ', false);
    }

    public function test_menu_api_visible_para_gerente_y_oculto_para_mesero(): void
    {
        $gerente = $this->usuario('gerente_menu_api', 'GERENTE');

        $this->actingAs($gerente)->get(route('inicio'))
            ->assertOk()
            ->assertSee(route('admin.api.estado'), false)
            ->assertSee('API REST');

        // Se cierra la sesión simulada para comprobar otro rol en la misma prueba.
        $this->app['auth']->forgetGuards();

        $mesero = $this->usuario('mesero_menu_api', 'MESERO');

        $this->actingAs($mesero)->get(route('inicio'))
            ->assertOk()
            ->assertDontSee(route('admin.api.estado'), false);
    }

    public function test_gerente_puede_ver_el_panel(): void
    {
        $gerente = $this->usuario('gerente_api_panel', 'GERENTE');

        $this->actingAs($gerente)->get('/admin/api')->assertOk();
    }

    public function test_rol_no_autorizado_recibe_403(): void
    {
        $mesero = $this->usuario('mesero_api_panel', 'MESERO');

        $this->actingAs($mesero)->get('/admin/api')->assertForbidden();
    }
}
