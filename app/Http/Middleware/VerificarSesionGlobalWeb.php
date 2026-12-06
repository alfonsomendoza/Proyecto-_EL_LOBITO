<?php

namespace App\Http\Middleware;

use App\Models\SesionGlobal;
use App\Services\SesionGlobalService;
use App\Services\TwoFactorService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Puente entre la sesión PHP y la sesión global única.
 *
 * La sesión PHP sigue siendo la que autentica el navegador. Esta capa solo
 * comprueba que su fila en `sesiones_globales` siga vigente. Así, si un equipo
 * Flutter reclama la sesión tras la inactividad, la sesión web anterior se
 * cierra en su siguiente petición.
 *
 * Si la tabla todavía no existe, no se bloquea nada (compatibilidad con
 * instalaciones sin migrar y con las pruebas que crean su propio esquema).
 */
class VerificarSesionGlobalWeb
{
    public function __construct(
        private SesionGlobalService $sesiones,
        private TwoFactorService $twoFactor
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->sesiones->tablaDisponible()) {
            return $next($request);
        }

        $usuario = $request->user();

        if ($usuario === null) {
            return $next($request);
        }

        $sesionPhp = $request->session();

        if (! $sesionPhp) {
            return $next($request);
        }

        $sesionId = $sesionPhp->get('sesion_global_id');

        // Sesión web creada antes de existir la tabla global: se adopta la
        // fila que tenga su mismo session_id, si existe.
        if (! is_numeric($sesionId)) {
            $adoptada = SesionGlobal::query()
                ->where('session_id_web', (string) $sesionPhp->getId())
                ->where('vigente', 1)
                ->first();

            if ($adoptada === null) {
                return $next($request);
            }

            $sesionPhp->put('sesion_global_id', (int) $adoptada->id);
            $sesionId = (int) $adoptada->id;
        }

        $sesion = SesionGlobal::query()->find((int) $sesionId);

        if ($sesion === null
            || ! $this->sesiones->validarWeb($sesion, (string) $sesionPhp->getId(), $usuario)) {
            return $this->cerrarSesionWeb($request);
        }

        // El segundo factor ya se validó (o no se exige): la reserva pasa a
        // ACTIVA. Hasta ese momento la sesión web funciona, pero no se emite
        // ningún token de API.
        if ($sesion->estado === SesionGlobalService::ESTADO_PENDIENTE
            && $this->twoFactor->sesionVerificada($sesionPhp, $usuario)) {
            $this->sesiones->activarWeb($sesion);
        }

        $this->sesiones->renovar($sesion);

        return $next($request);
    }

    private function cerrarSesionWeb(Request $request): Response
    {
        $sesionPhp = $request->session();
        $usuarioId = Auth::id();

        if ($usuarioId !== null && $sesionPhp !== null) {
            // Liberar SOLO el registro legacy de esta misma sesión.
            DB::table('usuarios')
                ->where('id', $usuarioId)
                ->where('session_id', (string) $sesionPhp->getId())
                ->update([
                    'session_id' => null,
                    'ultima_actividad' => null,
                ]);
        }

        Auth::logout();

        if ($sesionPhp !== null) {
            $sesionPhp->forget('sesion_global_id');
            $sesionPhp->invalidate();
            $sesionPhp->regenerateToken();
        }

        if ($request->expectsJson()) {
            return response()->json([
                'exito' => false,
                'error' => 'Tu sesión se cerró porque otro equipo inició sesión. Vuelve a entrar.',
            ], 401);
        }

        return redirect()
            ->route('login')
            ->withErrors([
                'usuario' => 'Tu sesión se cerró porque otro equipo inició sesión. Vuelve a entrar.',
            ]);
    }
}
