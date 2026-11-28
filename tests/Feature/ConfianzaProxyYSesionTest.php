<?php

namespace Tests\Feature;

use App\Http\Middleware\TrustProxies;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Endurecimiento de sesiones y confianza de proxy.
 *
 * Comprueba la política confirmada por el usuario: la sesión original NUNCA se
 * cierra automáticamente por inactividad; solo puede ser reclamada por otro
 * equipo cuando han pasado 10 minutos. También verifica que los encabezados
 * X-Forwarded-* solo se interpretan cuando vienen de un proxy configurado.
 *
 * Como el resto de la suite, usa SQLite :memory: y construye su esquema a mano.
 */
class ConfianzaProxyYSesionTest extends TestCase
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

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function crearEsquema(): void
    {
        foreach (['usuarios', 'roles'] as $tabla) {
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
            $t->string('session_id', 100)->nullable();
            $t->timestamp('ultima_actividad')->nullable();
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

    private function nuevoDispositivo(): void
    {
        $this->defaultCookies = [];
        $this->withCredentials = false;
        $this->app['auth']->forgetGuards();
        $this->app['session']->flush();
    }

    private function usarDispositivo(string $sesionId): void
    {
        $this->nuevoDispositivo();
        $this->withCookie(config('session.cookie'), $sesionId);
        $this->withCredentials();
    }

    private function cookieDe(TestResponse $respuesta): string
    {
        $cookie = $respuesta->getCookie(config('session.cookie'), true);

        $this->assertNotNull($cookie, 'La respuesta no incluyó cookie de sesión.');

        return $cookie->getValue();
    }

    private function iniciarSesion(string $username): TestResponse
    {
        return $this->post(route('login.post'), [
            'usuario' => $username,
            'password' => 'secret123',
        ]);
    }

    private function sesionRegistrada(int $usuarioId): ?string
    {
        $valor = DB::table('usuarios')->where('id', $usuarioId)->value('session_id');

        return $valor === null ? null : (string) $valor;
    }

    private function actividadRegistrada(int $usuarioId): ?Carbon
    {
        $valor = DB::table('usuarios')->where('id', $usuarioId)->value('ultima_actividad');

        return $valor === null ? null : Carbon::parse((string) $valor);
    }

    private function fijarActividad(int $usuarioId, Carbon $fecha): void
    {
        DB::table('usuarios')->where('id', $usuarioId)->update([
            'ultima_actividad' => $fecha,
        ]);
    }

    /**
     * Ejecuta una petición a través del middleware de proxies y devuelve la
     * petición ya normalizada.
     */
    private function pasarPorTrustProxies(Request $request): Request
    {
        $resultado = null;

        (new TrustProxies())->handle($request, function (Request $peticion) use (&$resultado) {
            $resultado = $peticion;

            return $peticion;
        });

        $this->assertInstanceOf(Request::class, $resultado);

        return $resultado;
    }

    /* ==================================================================
     | Sesión: regeneración, invalidación y sesión única
     | ================================================================== */

    public function test_login_regenera_el_identificador_de_sesion(): void
    {
        $usuario = $this->usuario('ADMIN', 'admin_regenera');

        $this->get(route('login'))->assertOk();
        $idAntes = (string) $this->app['session']->getId();

        $respuesta = $this->iniciarSesion('admin_regenera');
        $respuesta->assertRedirect(route('inicio'));

        $idDespues = $this->cookieDe($respuesta);

        $this->assertNotSame($idAntes, $idDespues);
        $this->assertSame($idDespues, $this->sesionRegistrada($usuario->id));
    }

    public function test_logout_invalida_la_sesion_y_regenera_el_token_csrf(): void
    {
        $usuario = $this->usuario('GERENTE', 'gerente_logout');
        $cookie = $this->cookieDe($this->iniciarSesion('gerente_logout'));

        $this->usarDispositivo($cookie);
        $idAntes = (string) $this->app['session']->getId();
        $tokenAntes = (string) $this->app['session']->token();

        $this->post(route('logout'))->assertRedirect(route('login'));

        $this->assertGuest();
        $this->assertNotSame($idAntes, (string) $this->app['session']->getId());
        $this->assertNotSame($tokenAntes, (string) $this->app['session']->token());
        $this->assertNull($this->sesionRegistrada($usuario->id));
    }

    public function test_una_sesion_valida_conserva_el_acceso_y_renueva_actividad(): void
    {
        $inicio = Carbon::parse('2026-11-28 10:00:00');
        Carbon::setTestNow($inicio);

        $usuario = $this->usuario('CAJERO', 'cajero_actividad');
        $cookie = $this->cookieDe($this->iniciarSesion('cajero_actividad'));
        $sesion = $this->sesionRegistrada($usuario->id);

        $this->fijarActividad($usuario->id, $inicio->copy()->subMinutes(9));

        $siguiente = $inicio->copy()->addMinute();
        Carbon::setTestNow($siguiente);

        $this->usarDispositivo($cookie);
        $this->get(route('inicio'))->assertOk();

        $this->assertSame($sesion, $this->sesionRegistrada($usuario->id));
        $this->assertNotNull($this->actividadRegistrada($usuario->id));
        $this->assertTrue($this->actividadRegistrada($usuario->id)->equalTo($siguiente));
    }

    public function test_la_reclamacion_se_rechaza_antes_de_diez_minutos(): void
    {
        $inicio = Carbon::parse('2026-11-28 11:00:00');
        Carbon::setTestNow($inicio);

        $usuario = $this->usuario('MESERO', 'mesero_antes_diez');
        $cookieOriginal = $this->cookieDe($this->iniciarSesion('mesero_antes_diez'));
        $sesionOriginal = $this->sesionRegistrada($usuario->id);

        $this->fijarActividad(
            $usuario->id,
            $inicio->copy()->subMinutes(9)->subSeconds(30)
        );

        $this->nuevoDispositivo();
        $this->iniciarSesion('mesero_antes_diez')->assertSessionHasErrors('usuario');

        $this->assertSame($sesionOriginal, $this->sesionRegistrada($usuario->id));

        $this->usarDispositivo($cookieOriginal);
        $this->get(route('inicio'))->assertOk();
    }

    public function test_la_reclamacion_se_permite_exactamente_en_diez_minutos(): void
    {
        $inicio = Carbon::parse('2026-11-28 12:00:00');
        Carbon::setTestNow($inicio);

        $usuario = $this->usuario('COCINERO', 'cocinero_diez');
        $cookieVieja = $this->cookieDe($this->iniciarSesion('cocinero_diez'));
        $sesionVieja = $this->sesionRegistrada($usuario->id);

        $this->fijarActividad($usuario->id, $inicio->copy()->subMinutes(10));

        $this->nuevoDispositivo();
        $this->iniciarSesion('cocinero_diez')->assertRedirect(route('inicio'));

        $sesionNueva = $this->sesionRegistrada($usuario->id);
        $this->assertNotNull($sesionNueva);
        $this->assertNotSame($sesionVieja, $sesionNueva);

        // La sesión reclamada conserva la exclusividad: la antigua ya no opera.
        $this->usarDispositivo($cookieVieja);
        $this->getJson(route('inicio'))->assertStatus(401)->assertJson(['exito' => false]);

        $this->assertSame($sesionNueva, $this->sesionRegistrada($usuario->id));
    }

    public function test_la_inactividad_no_cierra_automaticamente_la_sesion_original(): void
    {
        $inicio = Carbon::parse('2026-11-28 13:00:00');
        Carbon::setTestNow($inicio);

        $usuario = $this->usuario('ADMIN', 'admin_no_auto_cierre');
        $cookieVieja = $this->cookieDe($this->iniciarSesion('admin_no_auto_cierre'));
        $sesionVieja = $this->sesionRegistrada($usuario->id);

        // Han pasado más de 10 minutos, pero nadie ha reclamado la sesión.
        $this->fijarActividad($usuario->id, $inicio->copy()->subMinutes(11));

        $this->usarDispositivo($cookieVieja);
        $this->get(route('inicio'))->assertOk();
        $this->assertSame($sesionVieja, $this->sesionRegistrada($usuario->id));

        // Solo ahora otro equipo reclama el acceso, sujeto al mismo umbral.
        $this->fijarActividad($usuario->id, $inicio->copy()->subMinutes(11));

        $this->nuevoDispositivo();
        $this->iniciarSesion('admin_no_auto_cierre')->assertRedirect(route('inicio'));

        $sesionNueva = $this->sesionRegistrada($usuario->id);
        $this->assertNotNull($sesionNueva);
        $this->assertNotSame($sesionVieja, $sesionNueva);

        $this->usarDispositivo($cookieVieja);
        $this->getJson(route('inicio'))->assertStatus(401)->assertJson(['exito' => false]);
    }

    /* ==================================================================
     | Confianza de proxy HTTPS
     | ================================================================== */

    public function test_encabezados_forwarded_falsificados_no_son_confiados(): void
    {
        config()->set('trustedproxy.proxies', []);

        $peticion = Request::create('http://pos.interno.test/login', 'GET', [], [], [], [
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'atacante.test',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.44',
            'REMOTE_ADDR' => '198.51.100.77',
        ]);

        $resultado = $this->pasarPorTrustProxies($peticion);

        $this->assertFalse($resultado->isSecure());
        $this->assertSame('pos.interno.test', $resultado->getHost());
        $this->assertSame('198.51.100.77', $resultado->getClientIp());
    }

    public function test_un_proxy_configurado_interpreta_protocolo_host_e_ip(): void
    {
        config()->set('trustedproxy.proxies', ['198.51.100.77']);

        $peticion = Request::create('http://pos.interno.test/login', 'GET', [], [], [], [
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_HOST' => 'pos.ejemplo.test',
            'HTTP_X_FORWARDED_PORT' => '443',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.44',
            'REMOTE_ADDR' => '198.51.100.77',
        ]);

        $resultado = $this->pasarPorTrustProxies($peticion);

        $this->assertTrue($resultado->isSecure());
        $this->assertSame('pos.ejemplo.test', $resultado->getHost());
        $this->assertSame('203.0.113.44', $resultado->getClientIp());
    }

    public function test_los_comodines_no_activan_confianza_de_proxy(): void
    {
        config()->set('trustedproxy.proxies', ['*']);

        $peticion = Request::create('http://pos.interno.test/login', 'GET', [], [], [], [
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'REMOTE_ADDR' => '198.51.100.77',
        ]);

        $resultado = $this->pasarPorTrustProxies($peticion);

        $this->assertFalse($resultado->isSecure());
        $this->assertSame('pos.interno.test', $resultado->getHost());
    }
}
