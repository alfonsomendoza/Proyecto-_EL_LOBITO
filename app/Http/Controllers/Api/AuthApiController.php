<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SesionGlobal;
use App\Models\User;
use App\Services\AuditService;
use App\Services\IntentoAccesoService;
use App\Services\SesionGlobalService;
use App\Services\TwoFactorPolicyService;
use App\Services\TwoFactorService;
use App\Support\RespuestaApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

/**
 * Autenticación de la API v1 para Flutter.
 *
 * Solo ADMIN y GERENTE. No usa Auth::attempt() ni Auth::login(): el login por
 * contraseña se valida con Hash::check() y la autorización se representa con
 * un token de Sanctum. Por tanto, una petición a /api/v1 NUNCA crea ni
 * modifica la sesión PHP del navegador.
 *
 * Reutiliza los sistemas existentes:
 *  - IntentoAccesoService: bloqueo progresivo por fallos y límite 2FA.
 *  - TwoFactorPolicyService: política global/individual de 2FA.
 *  - TwoFactorService: TOTP con anti-replay y códigos de recuperación.
 *  - AuditService: auditoría de seguridad.
 */
class AuthApiController extends Controller
{
    public function __construct(
        private SesionGlobalService $sesiones,
        private IntentoAccesoService $intentos,
        private TwoFactorPolicyService $politica2fa,
        private TwoFactorService $twoFactor,
        private AuditService $auditoria
    ) {}

    /**
     * GET /api/v1/ping
     *
     * Comprobación de conectividad sin credenciales ni datos de negocio.
     */
    public function ping(): JsonResponse
    {
        return RespuestaApi::ok('ping', 'API disponible.', [
            'api' => 'v1',
            'hora' => now()->toIso8601String(),
        ]);
    }

    /**
     * POST /api/v1/auth/login
     */
    public function login(Request $request): JsonResponse
    {
        return $this->responder(function () use ($request) {
            if (! $this->sesiones->apiDisponible()) {
                return RespuestaApi::error(
                    'migracion_pendiente',
                    'La API todavía no está habilitada en este servidor.',
                    503
                );
            }

            $validador = Validator::make($request->all(), [
                'usuario' => ['nullable', 'string', 'max:50'],
                'username' => ['nullable', 'string', 'max:50'],
                'password' => ['required', 'string', 'max:255'],
                'plataforma' => ['nullable', 'string', 'max:30'],
            ]);

            if ($validador->fails()) {
                return RespuestaApi::validacion($validador->errors()->toArray());
            }

            $nombreUsuario = trim((string) ($request->input('usuario') ?? $request->input('username') ?? ''));

            if ($nombreUsuario === '') {
                return RespuestaApi::validacion([
                    'usuario' => ['El usuario es obligatorio.'],
                ]);
            }

            $password = (string) $request->input('password');
            $ip = $request->ip();

            // Bloqueo progresivo ANTES de consultar la base: mismo criterio
            // que el login web, sin revelar si la cuenta existe.
            $segundosBloqueo = $this->intentos->segundosBloqueoLogin($nombreUsuario, $ip);

            if ($segundosBloqueo > 0) {
                $this->auditoria->log('api_login_bloqueado', null, 'Demasiados intentos fallidos', [
                    'username' => $nombreUsuario,
                    'segundos_restantes' => $segundosBloqueo,
                ], $request);

                return RespuestaApi::error(
                    'demasiados_intentos',
                    "Demasiados intentos fallidos. Espera {$segundosBloqueo} segundos.",
                    429,
                    [],
                    ['segundos_restantes' => $segundosBloqueo]
                );
            }

            $user = User::query()->where('username', $nombreUsuario)->first();

            // Hash ficticio para que una cuenta inexistente tarde un tiempo
            // comparable a una existente (evita enumeración por tiempos).
            $hash = $user?->getAuthPassword();

            if (! is_string($hash) || $hash === '') {
                $hash = '$2y$12$C6UzMDM.H6dfI/f/IKcEe.7l3Q0f5Q5Q5Q5Q5Q5Q5Q5Q5Q5Q5Q5Q';
            }

            $passwordValida = Hash::check($password, $hash);

            if ($user === null || ! $passwordValida) {
                $resultado = $this->intentos->registrarFalloLogin($nombreUsuario, $ip);

                $this->auditoria->log('api_login_rechazado', $user?->id, 'Credenciales incorrectas', [
                    'username' => $nombreUsuario,
                ], $request);

                if ($resultado['bloqueado']) {
                    return RespuestaApi::error(
                        'demasiados_intentos',
                        "Demasiados intentos fallidos. Espera {$resultado['segundos']} segundos.",
                        429,
                        [],
                        ['segundos_restantes' => $resultado['segundos']]
                    );
                }

                return RespuestaApi::error(
                    'credenciales_invalidas',
                    'Las credenciales proporcionadas no son correctas.',
                    401
                );
            }

            if ((int) $user->activo !== 1) {
                $this->auditoria->log('api_login_rechazado', (int) $user->id, 'Usuario desactivado', [], $request);

                return RespuestaApi::error('cuenta_desactivada', 'Tu cuenta está desactivada.', 403);
            }

            $rol = strtoupper((string) ($user->rol?->nombre ?? ''));

            if (! in_array($rol, ['ADMIN', 'GERENTE'], true)) {
                $this->auditoria->log('api_login_rechazado', (int) $user->id, 'Rol sin permiso de API', [
                    'rol' => $rol,
                ], $request);

                return RespuestaApi::error('rol_no_autorizado', 'Tu rol no tiene acceso a la API.', 403);
            }

            if (\Illuminate\Support\Facades\Schema::hasColumn('roles', 'activo')
                && (int) ($user->rol?->activo ?? 1) !== 1) {
                $this->auditoria->log('api_login_rechazado', (int) $user->id, 'Rol desactivado', [], $request);

                return RespuestaApi::error('rol_desactivado', 'Tu rol está desactivado.', 403);
            }

            $requiere2fa = $this->politica2fa->debeExigirTwoFactor($user);

            // La API no hace enrolle de 2FA: si la política lo exige y el
            // usuario aún no lo configuró, debe hacerlo una vez desde la web.
            if ($requiere2fa && ! $user->hasTwoFactorEnabled()) {
                $this->auditoria->log('api_login_rechazado', (int) $user->id, '2FA requerido sin configurar', [], $request);

                return RespuestaApi::error(
                    'configuracion_2fa_requerida',
                    'Debes configurar la verificación en dos pasos desde la web antes de usar la app.',
                    403
                );
            }

            $plataforma = $this->plataforma($request);
            $ttlDesafio = (int) config('api.desafio_ttl_minutos', 5);

            $sesion = $this->sesiones->reclamar(
                (int) $user->id,
                $plataforma,
                null,
                $request,
                $requiere2fa,
                $requiere2fa ? $ttlDesafio : null
            );

            if ($sesion === null) {
                $this->auditoria->log('api_login_rechazado', (int) $user->id, 'Sesión activa en otro equipo', [
                    'plataforma' => $plataforma,
                ], $request);

                return RespuestaApi::error(
                    'sesion_activa',
                    'Este usuario ya tiene una sesión activa en otro equipo. Primero cierra esa sesión.',
                    409
                );
            }

            $this->intentos->limpiarLogin($nombreUsuario, $ip);

            if ($requiere2fa) {
                $desafio = $this->sesiones->crearDesafio($sesion, $ttlDesafio);

                $this->auditoria->log('api_2fa_desafiado', (int) $user->id, null, [
                    'plataforma' => $plataforma,
                ], $request);

                return RespuestaApi::ok('2fa_requerido', 'Introduce el código de verificación en dos pasos.', [
                    'requiere_2fa' => true,
                    'desafio' => $desafio,
                    'expira_en' => $sesion->desafio_expira_en?->toIso8601String(),
                    'metodo' => 'totp',
                ]);
            }

            $token = $this->sesiones->crearToken($user, $sesion);

            $this->auditoria->log('api_login_exitoso', (int) $user->id, null, [
                'plataforma' => $plataforma,
            ], $request);

            return RespuestaApi::ok(
                'login_ok',
                'Inicio de sesión correcto.',
                $this->datosDeSesion($user, $sesion, $token->plainTextToken)
            );
        });
    }

    /**
     * POST /api/v1/auth/2fa/verify
     */
    public function verificarDosFactores(Request $request): JsonResponse
    {
        return $this->responder(function () use ($request) {
            $validador = Validator::make($request->all(), [
                'desafio' => ['required', 'string', 'max:200'],
                'codigo' => ['required', 'string', 'max:20'],
            ]);

            if ($validador->fails()) {
                return RespuestaApi::validacion($validador->errors()->toArray());
            }

            return $this->completarDesafio(
                $request,
                (string) $request->input('desafio'),
                (string) $request->input('codigo'),
                false
            );
        });
    }

    /**
     * POST /api/v1/auth/2fa/recovery
     */
    public function verificarRecuperacion(Request $request): JsonResponse
    {
        return $this->responder(function () use ($request) {
            $validador = Validator::make($request->all(), [
                'desafio' => ['required', 'string', 'max:200'],
                'codigo' => ['required', 'string', 'max:50'],
            ]);

            if ($validador->fails()) {
                return RespuestaApi::validacion($validador->errors()->toArray());
            }

            return $this->completarDesafio(
                $request,
                (string) $request->input('desafio'),
                (string) $request->input('codigo'),
                true
            );
        });
    }

    /**
     * GET /api/v1/auth/me
     */
    public function me(Request $request): JsonResponse
    {
        return $this->responder(function () use ($request) {
            $user = $request->user();
            $sesion = $this->sesionDelRequest($request);
            $token = $user?->currentAccessToken();

            return RespuestaApi::ok('sesion_actual', 'Sesión válida.', [
                'usuario' => $this->datosDeUsuario($user),
                'sesion' => [
                    'plataforma' => $sesion?->plataforma,
                    'ultima_actividad' => $sesion?->ultima_actividad?->toIso8601String(),
                ],
                'token' => [
                    'expira_en' => $token?->expires_at?->toIso8601String(),
                ],
            ]);
        });
    }

    /**
     * POST /api/v1/auth/logout
     */
    public function logout(Request $request): JsonResponse
    {
        return $this->responder(function () use ($request) {
            $sesion = $this->sesionDelRequest($request);

            if ($sesion !== null) {
                $this->sesiones->cerrarFila(
                    $sesion,
                    SesionGlobalService::ESTADO_CERRADA,
                    'logout_api'
                );
            }

            $this->auditoria->log('api_logout', (int) $request->user()?->id, null, [], $request);

            return RespuestaApi::ok('logout_ok', 'Sesión cerrada.');
        });
    }

    /**
     * POST /api/v1/auth/logout-all
     */
    public function logoutAll(Request $request): JsonResponse
    {
        return $this->responder(function () use ($request) {
            $user = $request->user();

            if ($user === null) {
                return RespuestaApi::error('no_autenticado', 'Debes iniciar sesión.', 401);
            }

            $cerradas = $this->sesiones->cerrarTodas((int) $user->id, SesionGlobalService::ESTADO_CERRADA, 'logout_all');
            $this->sesiones->revocarTokensDeUsuario((int) $user->id);

            $this->auditoria->log('api_logout_all', (int) $user->id, null, [
                'sesiones_cerradas' => $cerradas,
            ], $request);

            return RespuestaApi::ok('logout_all_ok', 'Se cerraron todas las sesiones.', [
                'sesiones_cerradas' => $cerradas,
            ]);
        });
    }

    /* ------------------------------------------------------------------
     | Internos
     | ------------------------------------------------------------------ */

    private function completarDesafio(
        Request $request,
        string $desafio,
        string $codigo,
        bool $esRecuperacion
    ): JsonResponse {
        $sesion = $this->sesiones->buscarPorDesafio($desafio);

        if ($sesion === null) {
            return RespuestaApi::error('desafio_invalido', 'El desafío no es válido o ya fue usado.', 401);
        }

        if ($this->sesiones->desafioExpirado($sesion)) {
            $this->sesiones->cerrarFila(
                $sesion,
                SesionGlobalService::ESTADO_REVOCADA,
                'Desafío 2FA expirado'
            );

            return RespuestaApi::error('desafio_expirado', 'El desafío expiró. Inicia sesión nuevamente.', 401);
        }

        $user = User::query()->find($sesion->usuario_id);

        if ($user === null) {
            $this->sesiones->cerrarFila($sesion, SesionGlobalService::ESTADO_REVOCADA, 'Usuario inexistente');

            return RespuestaApi::error('desafio_invalido', 'El desafío no es válido.', 401);
        }

        if ((int) $user->activo !== 1) {
            $this->sesiones->cerrarFila($sesion, SesionGlobalService::ESTADO_REVOCADA, 'Usuario desactivado');

            return RespuestaApi::error('cuenta_desactivada', 'Tu cuenta está desactivada.', 403);
        }

        $rol = strtoupper((string) ($user->rol?->nombre ?? ''));

        if (! in_array($rol, ['ADMIN', 'GERENTE'], true)) {
            $this->sesiones->cerrarFila($sesion, SesionGlobalService::ESTADO_REVOCADA, 'Rol sin permiso de API');

            return RespuestaApi::error('rol_no_autorizado', 'Tu rol no tiene acceso a la API.', 403);
        }

        $maxIntentos = max(1, (int) config('api.desafio_max_intentos', 5));

        if ((int) $sesion->desafio_intentos >= $maxIntentos) {
            $this->sesiones->cerrarFila($sesion, SesionGlobalService::ESTADO_REVOCADA, 'Intentos 2FA agotados');

            return RespuestaApi::error('2fa_bloqueado', 'Agotaste los intentos. Inicia sesión nuevamente.', 429);
        }

        $segundosBloqueo = $this->intentos->segundosBloqueoDosFactores((int) $user->id, $request->ip());

        if ($segundosBloqueo > 0) {
            return RespuestaApi::error(
                '2fa_bloqueado',
                "Demasiados intentos. Espera {$segundosBloqueo} segundos.",
                429,
                [],
                ['segundos_restantes' => $segundosBloqueo]
            );
        }

        $valido = $esRecuperacion
            ? $this->twoFactor->consumirCodigoRecuperacion($user, $codigo)
            : $this->twoFactor->verifyCodeParaUsuario($user, $codigo);

        if (! $valido) {
            $intentosDesafio = $this->sesiones->registrarIntentoDesafio($sesion);
            $resultado = $this->intentos->registrarFalloDosFactores((int) $user->id, $request->ip());

            $this->auditoria->log('api_2fa_fallido', (int) $user->id, 'Código 2FA inválido', [
                'recuperacion' => $esRecuperacion,
                'intentos_desafio' => $intentosDesafio,
            ], $request);

            if ($resultado['bloqueado'] || $intentosDesafio >= $maxIntentos) {
                $this->sesiones->cerrarFila($sesion, SesionGlobalService::ESTADO_REVOCADA, 'Intentos 2FA agotados');

                return RespuestaApi::error(
                    '2fa_bloqueado',
                    'Agotaste los intentos. Inicia sesión nuevamente.',
                    429,
                    [],
                    ['segundos_restantes' => $resultado['segundos']]
                );
            }

            return RespuestaApi::error(
                'codigo_invalido',
                'El código no es válido.',
                401,
                [],
                ['intentos_restantes' => max(0, $maxIntentos - $intentosDesafio)]
            );
        }

        // Consumo atómico: un desafío solo puede canjearse una vez.
        if (! $this->sesiones->consumirDesafio($sesion, $desafio)) {
            return RespuestaApi::error('desafio_usado', 'El desafío ya fue usado.', 401);
        }

        $this->intentos->limpiarDosFactores((int) $user->id, $request->ip());

        $token = $this->sesiones->crearToken($user, $sesion);

        $this->auditoria->log('api_2fa_verificado', (int) $user->id, null, [
            'recuperacion' => $esRecuperacion,
        ], $request);

        return RespuestaApi::ok(
            '2fa_verificado',
            'Verificación correcta.',
            $this->datosDeSesion($user, $sesion, $token->plainTextToken)
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function datosDeSesion(User $user, SesionGlobal $sesion, string $tokenPlano): array
    {
        return [
            'token' => $tokenPlano,
            'token_type' => 'Bearer',
            'expira_en' => now()->addMinutes((int) config('api.token_ttl_minutos', 720))->toIso8601String(),
            'usuario' => $this->datosDeUsuario($user),
            'sesion' => [
                'estado' => $sesion->estado,
                'plataforma' => $sesion->plataforma,
                'ultima_actividad' => $sesion->ultima_actividad?->toIso8601String(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function datosDeUsuario(User $user): array
    {
        return [
            'id' => (int) $user->id,
            'nombre' => $user->nombre,
            'username' => $user->username,
            'rol' => strtoupper((string) ($user->rol?->nombre ?? '')),
            'two_factor_enabled' => $user->hasTwoFactorEnabled(),
        ];
    }

    private function sesionDelRequest(Request $request): ?SesionGlobal
    {
        $sesion = $request->attributes->get('sesion_global');

        return $sesion instanceof SesionGlobal ? $sesion : null;
    }

    private function plataforma(Request $request): string
    {
        $valor = strtolower(trim((string) ($request->header('X-Plataforma') ?? $request->input('plataforma') ?? 'flutter')));

        $permitidas = ['flutter', 'flutter_desktop', 'flutter_android', 'flutter_tablet', 'api'];

        return in_array($valor, $permitidas, true) ? $valor : 'flutter';
    }

    /**
     * Envuelve el controlador para que ninguna excepción interna llegue al
     * cliente con trazas, rutas o credenciales.
     */
    private function responder(callable $accion): JsonResponse
    {
        try {
            return $accion();
        } catch (\Throwable $e) {
            report($e);

            return RespuestaApi::error(
                'error_interno',
                'Ocurrió un error en el servidor. Inténtalo de nuevo.',
                500
            );
        }
    }
}
