<?php

namespace App\Http\Middleware\Api;

use App\Models\SesionGlobal;
use App\Models\User;
use App\Services\AuditService;
use App\Services\SesionGlobalService;
use App\Support\RespuestaApi;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;

/**
 * Autorización de la API v1.
 *
 * Se ejecuta DESPUÉS de `auth:sanctum`, así que el token ya es válido y no
 * ha expirado. Aquí se comprueba lo que Sanctum no sabe:
 *
 *  - el usuario debe seguir ACTIVO;
 *  - su rol debe ser ADMIN o GERENTE (autorización real en backend);
 *  - el rol no debe estar desactivado;
 *  - el token debe pertenecer a la sesión global vigente y ACTIVA;
 *  - la contraseña no debe haber cambiado desde que se abrió la sesión;
 *  - cada petición renueva `ultima_actividad`.
 *
 * Si algo falla, se borran los tokens de esa sesión y se responde con el
 * contrato JSON único. No se crea ni se toca ninguna sesión PHP.
 */
class AutenticarApi
{
    public function __construct(
        private SesionGlobalService $sesiones,
        private AuditService $auditoria
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->sesiones->apiDisponible()) {
            return RespuestaApi::error(
                'migracion_pendiente',
                'La API todavía no está habilitada en este servidor.',
                503
            );
        }

        $user = $request->user();

        if (! $user instanceof User) {
            return RespuestaApi::error('no_autenticado', 'Debes iniciar sesión.', 401);
        }

        if ((int) $user->activo !== 1) {
            $this->auditoria->log('api_acceso_rechazado', (int) $user->id, 'Usuario desactivado', [], $request);

            return RespuestaApi::error('cuenta_desactivada', 'Tu cuenta está desactivada.', 403);
        }

        $rol = strtoupper((string) ($user->rol?->nombre ?? ''));

        if (! in_array($rol, ['ADMIN', 'GERENTE'], true)) {
            $this->auditoria->log('api_acceso_rechazado', (int) $user->id, 'Rol sin permiso de API', ['rol' => $rol], $request);

            return RespuestaApi::error('rol_no_autorizado', 'Tu rol no tiene acceso a la API.', 403);
        }

        if (Schema::hasColumn('roles', 'activo') && (int) ($user->rol?->activo ?? 1) !== 1) {
            return RespuestaApi::error('rol_desactivado', 'Tu rol está desactivado.', 403);
        }

        $token = $user->currentAccessToken();
        $sesionId = $token?->sesion_global_id ?? null;

        if ($sesionId === null) {
            return RespuestaApi::error('sesion_no_vinculada', 'El token no está vinculado a una sesión válida.', 401);
        }

        $sesion = SesionGlobal::query()->find((int) $sesionId);

        if ($sesion === null
            || (int) $sesion->usuario_id !== (int) $user->id
            || (int) $sesion->vigente !== 1
            || $sesion->estado !== SesionGlobalService::ESTADO_ACTIVA) {
            if ($sesion !== null) {
                $this->sesiones->revocarTokens((int) $sesion->id);
            }

            return RespuestaApi::error('sesion_no_valida', 'Tu sesión ya no es válida. Inicia sesión nuevamente.', 401);
        }

        if ($sesion->password_hash_fingerprint !== null
            && ! hash_equals((string) $sesion->password_hash_fingerprint, $this->sesiones->huellaPassword($user))) {
            $this->sesiones->cerrarFila($sesion, SesionGlobalService::ESTADO_REVOCADA, 'Contraseña cambiada');
            $this->auditoria->log('api_sesion_revocada', (int) $user->id, 'Contraseña cambiada', [], $request);

            return RespuestaApi::error('sesion_revocada', 'Tu contraseña cambió. Inicia sesión nuevamente.', 401);
        }

        // Renovación de actividad: la sesión sigue viva aunque pasen más de
        // 10 minutos; solo se vuelve reclamable si otro equipo intenta entrar.
        $this->sesiones->renovar($sesion);

        // Se guarda la sesión en el request para que el controlador no tenga
        // que volver a consultarla (sin exponerla en la respuesta).
        $request->attributes->set('sesion_global', $sesion);

        return $next($request);
    }
}
