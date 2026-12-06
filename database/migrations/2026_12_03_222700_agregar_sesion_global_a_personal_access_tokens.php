<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * ==========================================================================
 * TOKEN DE API VINCULADO A LA SESIÓN GLOBAL
 * ==========================================================================
 *
 * Sanctum guarda los tokens en `personal_access_tokens`. Esta columna añade
 * la relación explícita token -> `sesiones_globales` para poder revocar de
 * inmediato todos los tokens de una sesión cuando:
 *
 *   - el usuario cierra sesión (logout);
 *   - otro equipo reclama la sesión tras la inactividad;
 *   - se agotan los intentos 2FA;
 *   - cambia la contraseña o se desactiva la cuenta/rol.
 *
 * Es NULLABLE porque una fila antigua o creada fuera del flujo API no tiene
 * por qué estar vinculada. La columna es solo un id interno: no contiene
 * tokens ni secretos.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('personal_access_tokens')
            || Schema::hasColumn('personal_access_tokens', 'sesion_global_id')) {
            return;
        }

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->unsignedBigInteger('sesion_global_id')->nullable()->after('id');
            $table->index('sesion_global_id');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('personal_access_tokens')
            || ! Schema::hasColumn('personal_access_tokens', 'sesion_global_id')) {
            return;
        }

        Schema::table('personal_access_tokens', function (Blueprint $table) {
            $table->dropIndex(['sesion_global_id']);
            $table->dropColumn('sesion_global_id');
        });
    }
};
