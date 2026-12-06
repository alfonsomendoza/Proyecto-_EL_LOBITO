<?php

namespace App\Services;

use App\Models\SesionGlobal;
use App\Models\TokenAcceso;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\NewAccessToken;

/**
 * ==========================================================================
 * SESIÓN GLOBAL ÚNICA (WEB + FLUTTER)
 * ==========================================================================
 *
 * Fuente de verdad en MySQL: `sesiones_globales`. Una sola fila con
 * `vigente = 1` por usuario, sin importar si el acceso es Blade, Flutter
 * Desktop, Android o tablet.
 *
 * Reglas:
 *  - Un login NUEVO solo puede reclamar la sesión si la anterior está libre,
 *    expiró su desafío 2FA o lleva más de MINUTOS_INACTIVIDAD sin actividad.
 *    Igual que el flujo web ya existente: la inactividad NO cierra la sesión
 *    por sí sola; solo permite que otro equipo la reclame.
 *  - Al reclamar, la sesión anterior pasa a EXPIRADA y sus tokens se borran.
 *  - Logout cierra la sesión y borra sus tokens.
 *  - Cambio de contraseña, cuenta desactivada o rol desactivado: la huella
 *    del hash deja de coincidir y la sesión se revoca en la siguiente
 *    petición.
 *
 * Esta clase NO crea sesiones PHP ni llama a Auth::attempt()/Auth::login().
 * La integración con el login web se hace desde AuthController; la API usa
 * tokens de Sanctum, que no abren sesión de navegador.
 */
class SesionGlobalService
{
    /** Minutos sin actividad tras los cuales otro equipo puede reclamar. */
    public const MINUTOS_INACTIVIDAD = 10;

    public const ESTADO_PENDIENTE = 'PENDIENTE_2FA';

    public const ESTADO_ACTIVA = 'ACTIVA';

    public const ESTADO_CERRADA = 'CERRADA';

    public const ESTADO_EXPIRADA = 'EXPIRADA';

    public const ESTADO_REVOCADA = 'REVOCADA';

    public function tablaDisponible(): bool
    {
        return Schema::hasTable('sesiones_globales');
    }

    /**
     * La API necesita, además de la tabla, la columna que vincula el token
     * de Sanctum con la sesión global.
     */
    public function tokensDisponibles(): bool
    {
        return Schema::hasTable('personal_access_tokens')
            && Schema::hasColumn('personal_access_tokens', 'sesion_global_id');
    }

    public function apiDisponible(): bool
    {
        return $this->tablaDisponible() && $this->tokensDisponibles();
    }

    public function huellaPassword(User $user): string
    {
        return hash('sha256', (string) $user->getAuthPassword());
    }

    /**
     * Reclama una sesión global para un acceso ya autenticado.
     *
     * @param  string|null  $sessionIdWeb  id de sesión PHP (solo web); null en API.
     * @param  bool  $pendiente2fa  true si aún falta completar el segundo factor.
     * @param  int|null  $ttlMinutos  vigencia de la reserva pendiente.
     * @return SesionGlobal|null  null si otro acceso sigue activo.
     */
    public function reclamar(
        int $usuarioId,
        string $plataforma,
        ?string $sessionIdWeb,
        Request $request,
        bool $pendiente2fa = false,
        ?int $ttlMinutos = null
    ): ?SesionGlobal {
        if (! $this->tablaDisponible()) {
            return null;
        }

        $ahora = now();
        $limite = $ahora->copy()->subMinutes(self::MINUTOS_INACTIVIDAD);

        return DB::transaction(function () use (
            $usuarioId,
            $plataforma,
            $sessionIdWeb,
            $request,
            $pendiente2fa,
            $ttlMinutos,
            $ahora,
            $limite
        ) {
            // Bloqueo de la fila del usuario: serializa este reclamo con el
            // login web clásico (que también bloquea `usuarios`) y con otros
            // reclamos de API del mismo usuario.
            $usuario = DB::table('usuarios')
                ->where('id', $usuarioId)
                ->lockForUpdate()
                ->first();

            if ($usuario === null) {
                return null;
            }

            // ¿Existe ya una sesión vigente?
            $vigente = SesionGlobal::query()
                ->where('usuario_id', $usuarioId)
                ->where('vigente', 1)
                ->lockForUpdate()
                ->first();

            if ($vigente !== null) {
                $mismaSesionWeb = $sessionIdWeb !== null
                    && $vigente->session_id_web !== null
                    && hash_equals((string) $vigente->session_id_web, $sessionIdWeb);

                // La misma sesión web vuelve a reclamar su propio registro.
                if ($mismaSesionWeb) {
                    $this->renovar($vigente, $ahora);

                    return $vigente;
                }

                if (! $this->estaReclamable($vigente, $ahora, $limite)) {
                    return null;
                }

                // Se libera la sesión anterior y se revocan sus tokens.
                $this->cerrarFila($vigente, self::ESTADO_EXPIRADA, 'Reclamada por otro acceso', $ahora);
            }

            /*
             * Compatibilidad con instalaciones donde la tabla global acaba de
             * crearse y todavía hay una sesión web antigua registrada solo en
             * `usuarios.session_id`. Para la API, esa sesión también cuenta:
             * si sigue activa, no se permite entrar por otro canal.
             */
            if ($sessionIdWeb === null && property_exists($usuario, 'session_id')) {
                $legacy = $usuario->session_id === null ? null : (string) $usuario->session_id;
                $ultima = $usuario->ultima_actividad ?? null;

                if ($legacy !== null && $legacy !== '') {
                    $legacyVencida = $ultima === null
                        || Carbon::parse($ultima)->lte($limite);

                    if (! $legacyVencida) {
                        return null;
                    }

                    DB::table('usuarios')
                        ->where('id', $usuarioId)
                        ->update([
                            'session_id' => null,
                            'ultima_actividad' => null,
                        ]);
                }
            }

            $ttl = $pendiente2fa
                ? ($ttlMinutos ?? self::MINUTOS_INACTIVIDAD)
                : null;

            return SesionGlobal::create([
                'usuario_id' => $usuarioId,
                'estado' => $pendiente2fa ? self::ESTADO_PENDIENTE : self::ESTADO_ACTIVA,
                'plataforma' => $plataforma,
                'dispositivo' => $this->nombreDispositivo($request),
                'session_id_web' => $sessionIdWeb,
                'ip_origen' => $request->ip(),
                'user_agent' => $this->recortar($request->userAgent(), 1000),
                'creada_en' => $ahora,
                'actualizada_en' => $ahora,
                'ultima_actividad' => $ahora,
                'expira_en' => $ttl !== null ? $ahora->copy()->addMinutes($ttl) : null,
                'password_hash_fingerprint' => $this->huellaPassword(
                    User::query()->findOrFail($usuarioId)
                ),
                'vigente' => 1,
            ]);
        });
    }

    /**
     * ¿La sesión vigente puede ser reclamada por otro equipo?
     */
    private function estaReclamable(SesionGlobal $sesion, Carbon $ahora, Carbon $limite): bool
    {
        if ($sesion->estado === self::ESTADO_PENDIENTE) {
            $expira = $sesion->expira_en;

            // Una reserva 2FA sin fecha se considera vencida por seguridad.
            if ($expira === null || $expira->lte($ahora)) {
                return true;
            }
        }

        // Inactividad: la sesión NO se cierra sola; solo se vuelve reclamable.
        return $sesion->ultima_actividad === null
            || $sesion->ultima_actividad->lte($limite);
    }

    /**
     * Renueva la actividad de una sesión web ya autorizada.
     */
    public function renovar(SesionGlobal $sesion, ?Carbon $ahora = null): void
    {
        $ahora ??= now();

        $sesion->ultima_actividad = $ahora;
        $sesion->actualizada_en = $ahora;
        $sesion->save();
    }

    /**
     * Valida que la sesión global siga perteneciendo a esta sesión PHP.
     * No cierra por inactividad: igual que antes, la sesión sigue trabajando
     * hasta que otro equipo la reclame o el usuario salga.
     */
    public function validarWeb(SesionGlobal $sesion, string $sessionIdWeb, User $user): bool
    {
        if ((int) $sesion->vigente !== 1
            || ! in_array($sesion->estado, [self::ESTADO_PENDIENTE, self::ESTADO_ACTIVA], true)
            || $sesion->session_id_web === null
            || ! hash_equals((string) $sesion->session_id_web, $sessionIdWeb)) {
            return false;
        }

        if ($sesion->estado === self::ESTADO_PENDIENTE
            && $sesion->expira_en !== null
            && $sesion->expira_en->lte(now())) {
            return false;
        }

        if ($sesion->password_hash_fingerprint !== null
            && ! hash_equals((string) $sesion->password_hash_fingerprint, $this->huellaPassword($user))) {
            return false;
        }

        return true;
    }

    /**
     * Cierra la sesión global asociada a una sesión PHP (logout web).
     */
    public function cerrarPorWeb(string $sessionIdWeb, string $motivo = 'logout'): void
    {
        if (! $this->tablaDisponible()) {
            return;
        }

        $sesion = SesionGlobal::query()
            ->where('session_id_web', $sessionIdWeb)
            ->where('vigente', 1)
            ->first();

        if ($sesion !== null) {
            $this->cerrarFila($sesion, self::ESTADO_CERRADA, $motivo);
        }
    }

    /**
     * Cierra una sesión concreta y revoca sus tokens.
     */
    public function cerrarPorId(int $sesionId, string $estado = self::ESTADO_CERRADA, string $motivo = 'logout'): void
    {
        if (! $this->tablaDisponible()) {
            return;
        }

        $sesion = SesionGlobal::query()->find($sesionId);

        if ($sesion !== null) {
            $this->cerrarFila($sesion, $estado, $motivo);
        }
    }

    /**
     * Cierra TODAS las sesiones vigentes del usuario (logout-all).
     */
    public function cerrarTodas(int $usuarioId, string $estado = self::ESTADO_CERRADA, string $motivo = 'logout_all'): int
    {
        if (! $this->tablaDisponible()) {
            return 0;
        }

        $sesiones = SesionGlobal::query()
            ->where('usuario_id', $usuarioId)
            ->where('vigente', 1)
            ->get();

        foreach ($sesiones as $sesion) {
            $this->cerrarFila($sesion, $estado, $motivo);
        }

        return $sesiones->count();
    }

    /**
     * Cierra una fila y borra de inmediato los tokens vinculados.
     */
    public function cerrarFila(SesionGlobal $sesion, string $estado, string $motivo, ?Carbon $ahora = null): void
    {
        $ahora ??= now();

        $sesion->estado = $estado;
        $sesion->vigente = null;
        $sesion->cerrada_en = $ahora;
        $sesion->motivo_cierre = $this->recortar($motivo, 100);
        $sesion->desafio_hash = null;
        $sesion->desafio_expira_en = null;
        $sesion->actualizada_en = $ahora;
        $sesion->save();

        $this->revocarTokens((int) $sesion->id);
    }

    /**
     * Borra los tokens de Sanctum vinculados a una sesión global.
     */
    public function revocarTokens(int $sesionGlobalId): int
    {
        if (! $this->tokensDisponibles()) {
            return 0;
        }

        return TokenAcceso::query()
            ->where('sesion_global_id', $sesionGlobalId)
            ->delete();
    }

    public function revocarTokensDeUsuario(int $usuarioId): int
    {
        if (! $this->tokensDisponibles()) {
            return 0;
        }

        return TokenAcceso::query()
            ->where('tokenable_type', User::class)
            ->where('tokenable_id', $usuarioId)
            ->delete();
    }

    /* ------------------------------------------------------------------
     | Desafío 2FA de la API
     | ------------------------------------------------------------------ */

    /**
     * Genera un desafío opaco de un solo uso y guarda SOLO su hash.
     */
    public function crearDesafio(SesionGlobal $sesion, ?int $ttlMinutos = null): string
    {
        $desafio = bin2hex(random_bytes(32));
        $ahora = now();
        $expira = $ahora->copy()->addMinutes($ttlMinutos ?? (int) config('api.desafio_ttl_minutos', 5));

        $sesion->desafio_hash = hash('sha256', $desafio);
        $sesion->desafio_expira_en = $expira;
        $sesion->desafio_intentos = 0;

        // La reserva global puede reclamarse cuando expire el desafío.
        $sesion->expira_en = $expira;
        $sesion->actualizada_en = $ahora;
        $sesion->save();

        return $desafio;
    }

    public function buscarPorDesafio(string $desafio): ?SesionGlobal
    {
        if (! $this->tablaDisponible() || $desafio === '') {
            return null;
        }

        return SesionGlobal::query()
            ->where('desafio_hash', hash('sha256', $desafio))
            ->where('estado', self::ESTADO_PENDIENTE)
            ->where('vigente', 1)
            ->first();
    }

    public function desafioExpirado(SesionGlobal $sesion): bool
    {
        return $sesion->desafio_expira_en === null
            || $sesion->desafio_expira_en->lte(now());
    }

    public function registrarIntentoDesafio(SesionGlobal $sesion): int
    {
        $sesion->desafio_intentos = ((int) $sesion->desafio_intentos) + 1;
        $sesion->actualizada_en = now();
        $sesion->save();

        return (int) $sesion->desafio_intentos;
    }

    /**
     * Consume el desafío de forma atómica y activa la sesión.
     * Devuelve false si ya fue usado, expiró o el hash no coincide.
     */
    public function consumirDesafio(SesionGlobal $sesion, string $desafio): bool
    {
        $ahora = now();

        $afectadas = SesionGlobal::query()
            ->where('id', $sesion->id)
            ->where('desafio_hash', hash('sha256', $desafio))
            ->where('estado', self::ESTADO_PENDIENTE)
            ->where('vigente', 1)
            ->update([
                'estado' => self::ESTADO_ACTIVA,
                'desafio_hash' => null,
                'desafio_expira_en' => null,
                'desafio_intentos' => 0,
                'expira_en' => null,
                'ultima_actividad' => $ahora,
                'actualizada_en' => $ahora,
            ]);

        if ($afectadas !== 1) {
            return false;
        }

        $sesion->refresh();

        return true;
    }

    /**
     * Marca la sesión web como ACTIVA cuando el segundo factor ya se validó.
     * Se llama desde el middleware web, una vez que el flujo 2FA terminó.
     */
    public function activarWeb(SesionGlobal $sesion, ?Carbon $ahora = null): void
    {
        if ($sesion->estado !== self::ESTADO_PENDIENTE) {
            return;
        }

        $ahora ??= now();

        $sesion->estado = self::ESTADO_ACTIVA;
        $sesion->expira_en = null;
        $sesion->ultima_actividad = $ahora;
        $sesion->actualizada_en = $ahora;
        $sesion->save();
    }

    /* ------------------------------------------------------------------
     | Tokens
     | ------------------------------------------------------------------ */

    public function crearToken(User $user, SesionGlobal $sesion): NewAccessToken
    {
        $ttl = (int) config('api.token_ttl_minutos', 720);

        $token = $user->createToken(
            'api-sesion:'.$sesion->id,
            ['api'],
            $ttl > 0 ? now()->addMinutes($ttl) : null
        );

        // Vinculación explícita token -> sesión global.
        $token->accessToken->forceFill([
            'sesion_global_id' => $sesion->id,
        ])->save();

        return $token;
    }

    /* ------------------------------------------------------------------
     | Utilidades
     | ------------------------------------------------------------------ */

    private function nombreDispositivo(Request $request): ?string
    {
        $nombre = $request->header('X-Dispositivo')
            ?? $request->input('dispositivo')
            ?? null;

        if (! is_string($nombre) || trim($nombre) === '') {
            $nombre = $request->userAgent();
        }

        return $this->recortar($nombre, 100);
    }

    private function recortar(?string $valor, int $maximo): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        return mb_substr($valor, 0, $maximo);
    }
}
