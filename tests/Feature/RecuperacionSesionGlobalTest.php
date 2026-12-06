<?php

namespace Tests\Feature;

use App\Models\SesionGlobal;
use App\Models\User;
use App\Services\SesionGlobalService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * Regresión de la sesión global única frente a sesiones abandonadas.
 *
 * Cubre el fallo corregido en AuthController::sesionGlobalBloqueaNuevoLogin():
 * antes, cualquier fila `vigente = 1` bloqueaba un login nuevo aunque llevara
 * horas inactiva. Ahora una sesión realmente en uso (< 10 min) sigue
 * bloqueando, pero una abandonada (> 10 min) deja reclamar y expira la
 * anterior, sin tocar a otros usuarios.
 *
 * SQLite :memory: con esquema manual; nunca MySQL operativo.
 */
class RecuperacionSesionGlobalTest extends TestCase
{
    private const MENSAJE_SEGUNDO_EQUIPO = 'Este usuario ya tiene una sesión activa en otro equipo. '
        . 'Primero cierra esa sesión para poder entrar.';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::connection()->getDriverName());
        $this->assertSame(':memory:', (string) config('database.connections.sqlite.database'));

        $this->crearEsquema();
    }

    private function crearEsquema(): void
    {
        foreach (['sesiones_globales', 'usuarios', 'roles'] as $tabla) {
            Schema::dropIfExists($tabla);
        }

        Schema::create('roles', function (Blueprint $t) {
            $t->increments('id');
            $t->string('nombre', 30)->unique();
            $t->boolean('activo')->default(1);
        });

        Schema::create('usuarios', function (Blueprint $t) {
            $t->increments('id');
            $t->string('nombre', 100);
            $t->string('username', 50)->unique();
            $t->string('password_hash', 255);
            $t->integer('rol_id');
            $t->boolean('activo')->default(1);

            // Columnas de la política de sesión única (legacy).
            $t->string('session_id', 100)->nullable();
            $t->timestamp('ultima_actividad')->nullable();
        });

        // Réplica del esquema real de la migración de sesiones_globales.
        Schema::create('sesiones_globales', function (Blueprint $t) {
            $t->bigIncrements('id');
            $t->integer('usuario_id');
            $t->string('estado', 20)->default('PENDIENTE_2FA');
            $t->string('plataforma', 30)->default('web');
            $t->string('dispositivo', 100)->nullable();
            $t->string('session_id_web', 100)->nullable();
            $t->string('ip_origen', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->timestamp('creada_en')->useCurrent();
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

            $t->unique(['usuario_id', 'vigente'], 'ux_sesiones_globales_vigente');
        });
    }

    private function rolId(string $nombre): int
    {
        $id = DB::table('roles')->where('nombre', $nombre)->value('id');

        if ($id !== null) {
            return (int) $id;
        }

        return (int) DB::table('roles')->insertGetId([
            'nombre' => $nombre,
            'activo' => 1,
        ]);
    }

    private function usuario(string $rol, string $username): User
    {
        $id = DB::table('usuarios')->insertGetId([
            'nombre' => $rol.' Test',
            'username' => $username,
            'password_hash' => Hash::make('secret123'),
            'rol_id' => $this->rolId($rol),
            'activo' => 1,
        ]);

        return User::findOrFail($id);
    }

    /**
     * Crea una fila vigente en sesiones_globales para simular un acceso previo.
     */
    private function crearSesionGlobal(User $usuario, array $sobrescribir = []): SesionGlobal
    {
        $base = [
            'usuario_id' => $usuario->id,
            'estado' => SesionGlobalService::ESTADO_ACTIVA,
            'plataforma' => 'web',
            'session_id_web' => 'web-'.$usuario->id.'-'.uniqid(),
            'creada_en' => now()->subMinutes(30),
            'actualizada_en' => now()->subMinutes(30),
            'ultima_actividad' => now()->subMinutes(30),
            'vigente' => 1,
        ];

        return SesionGlobal::create(array_merge($base, $sobrescribir));
    }

    private function iniciarSesion(string $username, string $password = 'secret123')
    {
        return $this->post(route('login.post'), [
            'usuario' => $username,
            'password' => $password,
        ]);
    }

    private function peticionWeb(string $uri = '/login'): Request
    {
        return Request::create($uri, 'POST');
    }

    /* ==================================================================
     | 1. Sesión ACTIVA con actividad reciente: debe bloquear el login
     | ================================================================== */

    public function test_sesion_global_con_actividad_reciente_bloquea_un_nuevo_login(): void
    {
        $usuario = $this->usuario('ADMIN', 'admin_reciente');

        $vigente = $this->crearSesionGlobal($usuario, [
            'ultima_actividad' => now()->subMinutes(1),
        ]);

        $respuesta = $this->iniciarSesion('admin_reciente');

        $respuesta->assertSessionHasErrors('usuario');
        $this->assertSame(
            self::MENSAJE_SEGUNDO_EQUIPO,
            session('errors')->first('usuario')
        );

        // La sesión en uso no se expira ni se reemplaza.
        $fila = SesionGlobal::query()->findOrFail($vigente->id);
        $this->assertSame(SesionGlobalService::ESTADO_ACTIVA, $fila->estado);
        $this->assertSame(1, (int) $fila->vigente);
        $this->assertNull($fila->cerrada_en);
    }

    /* ==================================================================
     | 2. Sesión inactiva > 10 min: el login NO se bloquea
     | ================================================================== */

    public function test_sesion_global_inactiva_permite_iniciar_sesion(): void
    {
        $usuario = $this->usuario('ADMIN', 'admin_inactivo');

        $this->crearSesionGlobal($usuario, [
            'ultima_actividad' => now()->subMinutes(16),
        ]);

        $respuesta = $this->iniciarSesion('admin_inactivo');

        $respuesta->assertRedirect(route('inicio'));
        $respuesta->assertSessionHasNoErrors();

        // El login completó el registro legacy (la puerta ya no bloquea).
        $this->assertNotNull(
            DB::table('usuarios')->where('id', $usuario->id)->value('session_id')
        );
    }

    /* ==================================================================
     | 3. reclamar(): expira la anterior y crea una ACTIVA y vigente
     | ================================================================== */

    public function test_reclamar_una_sesion_inactiva_la_expira_y_crea_una_activa(): void
    {
        $usuario = $this->usuario('ADMIN', 'admin_reclama');

        $vieja = $this->crearSesionGlobal($usuario, [
            'session_id_web' => 'web-vieja',
            'ultima_actividad' => now()->subMinutes(16),
        ]);

        $servicio = app(SesionGlobalService::class);

        $nueva = $servicio->reclamar(
            $usuario->id,
            'web',
            'web-nueva',
            $this->peticionWeb()
        );

        $this->assertNotNull($nueva);

        // La anterior queda EXPIRADA, sin vigencia y con fecha/motivo.
        $viejaFresca = SesionGlobal::query()->findOrFail($vieja->id);
        $this->assertSame(SesionGlobalService::ESTADO_EXPIRADA, $viejaFresca->estado);
        $this->assertNull($viejaFresca->vigente);
        $this->assertNotNull($viejaFresca->cerrada_en);
        $this->assertStringContainsString('Reclamada', (string) $viejaFresca->motivo_cierre);

        // La nueva queda ACTIVA y vigente.
        $nuevaFresca = SesionGlobal::query()->findOrFail($nueva->id);
        $this->assertSame(SesionGlobalService::ESTADO_ACTIVA, $nuevaFresca->estado);
        $this->assertSame(1, (int) $nuevaFresca->vigente);
        $this->assertSame('web-nueva', $nuevaFresca->session_id_web);

        // El registro histórico NO se elimina.
        $this->assertDatabaseHas('sesiones_globales', ['id' => $vieja->id]);

        // Y solo hay una vigente para ese usuario.
        $this->assertSame(
            1,
            SesionGlobal::query()->where('usuario_id', $usuario->id)->where('vigente', 1)->count()
        );
    }

    /* ==================================================================
     | 4. reclamar() no cierra sesiones de otros usuarios
     | ================================================================== */

    public function test_reclamar_no_afecta_sesiones_de_otros_usuarios(): void
    {
        $admin = $this->usuario('ADMIN', 'admin_otros');
        $gerente = $this->usuario('GERENTE', 'gerente_otros');

        $viejaAdmin = $this->crearSesionGlobal($admin, [
            'session_id_web' => 'web-admin-vieja',
            'ultima_actividad' => now()->subMinutes(16),
        ]);

        $vigenteGerente = $this->crearSesionGlobal($gerente, [
            'session_id_web' => 'web-gerente',
            'ultima_actividad' => now()->subMinutes(1),
        ]);

        app(SesionGlobalService::class)->reclamar(
            $admin->id,
            'web',
            'web-admin-nueva',
            $this->peticionWeb()
        );

        // La sesión del gerente sigue intacta.
        $gerenteFresco = SesionGlobal::query()->findOrFail($vigenteGerente->id);
        $this->assertSame(SesionGlobalService::ESTADO_ACTIVA, $gerenteFresco->estado);
        $this->assertSame(1, (int) $gerenteFresco->vigente);
        $this->assertNull($gerenteFresco->cerrada_en);

        // La vieja del admin quedó expirada.
        $adminFresco = SesionGlobal::query()->findOrFail($viejaAdmin->id);
        $this->assertSame(SesionGlobalService::ESTADO_EXPIRADA, $adminFresco->estado);
    }

    /* ==================================================================
     | 5. Extra: reclamar() NO reemplaza una sesión con actividad reciente
     | ================================================================== */

    public function test_reclamar_no_reemplaza_una_sesion_con_actividad_reciente(): void
    {
        $usuario = $this->usuario('CAJERO', 'cajero_activo');

        $activa = $this->crearSesionGlobal($usuario, [
            'session_id_web' => 'web-activa',
            'ultima_actividad' => now()->subMinutes(1),
        ]);

        $resultado = app(SesionGlobalService::class)->reclamar(
            $usuario->id,
            'web',
            'web-intrusa',
            $this->peticionWeb()
        );

        $this->assertNull($resultado);

        $fila = SesionGlobal::query()->findOrFail($activa->id);
        $this->assertSame(SesionGlobalService::ESTADO_ACTIVA, $fila->estado);
        $this->assertSame(1, (int) $fila->vigente);
    }
}
