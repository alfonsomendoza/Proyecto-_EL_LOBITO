<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * ==========================================================================
 * SESIÓN GLOBAL ÚNICA POR USUARIO
 * ==========================================================================
 *
 * Una sola fila "vigente" por usuario, sin importar si el acceso es Blade,
 * Flutter Desktop, Android o tablet.
 *
 * Estados:
 *   PENDIENTE_2FA -> reserva temporal mientras se completa el segundo factor.
 *   ACTIVA        -> sesión autenticada y utilizable.
 *   CERRADA       -> logout normal.
 *   EXPIRADA      -> abandonada o reclamada por otro acceso tras inactividad.
 *   REVOCADA      -> cierre forzado (seguridad, intentos 2FA, etc.).
 *
 * `vigente` vale 1 mientras la sesión está PENDIENTE_2FA o ACTIVA y NULL al
 * cerrarse. El índice único (usuario_id, vigente) impide dos sesiones
 * vigentes del mismo usuario; MySQL permite varios NULL en un índice único.
 *
 * No se guardan tokens ni secretos en esta tabla.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('sesiones_globales')) {
            return;
        }

        Schema::create('sesiones_globales', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->integer('usuario_id');
            $table->string('estado', 20)->default('PENDIENTE_2FA');

            // web | flutter_desktop | flutter_android | flutter_tablet | api
            $table->string('plataforma', 30)->default('web');

            // Nombre lógico del equipo (sin secretos).
            $table->string('dispositivo', 100)->nullable();

            // Solo para sesiones web: id de la sesión PHP asociada.
            $table->string('session_id_web', 100)->nullable();

            $table->string('ip_origen', 45)->nullable();
            $table->text('user_agent')->nullable();

            $table->timestamp('creada_en')->useCurrent();
            $table->timestamp('actualizada_en')->nullable();
            $table->timestamp('ultima_actividad')->nullable();

            // Reserva 2FA: pasado este instante la fila puede reclamarse.
            $table->timestamp('expira_en')->nullable();

            $table->timestamp('cerrada_en')->nullable();
            $table->string('motivo_cierre', 100)->nullable();

            // Huella del hash de contraseña vigente al abrir la sesión. Si el
            // administrador cambia la contraseña, la huella deja de coincidir
            // y la sesión (y sus tokens) se revocan en la siguiente petición.
            // Es un SHA-256 del hash bcrypt, nunca la contraseña.
            $table->char('password_hash_fingerprint', 64)->nullable();

            // Desafío 2FA de la API: se guarda SOLO el SHA-256 de un valor
            // aleatorio de un solo uso. El valor en claro se entrega una vez al
            // cliente y nunca se persiste.
            $table->char('desafio_hash', 64)->nullable();
            $table->timestamp('desafio_expira_en')->nullable();
            $table->unsignedTinyInteger('desafio_intentos')->default(0);

            // 1 = PENDIENTE_2FA/ACTIVA; NULL = cerrada/expirada/revocada.
            $table->tinyInteger('vigente')->nullable();

            $table->index(['usuario_id', 'estado']);
            $table->index('session_id_web');
            $table->unique('desafio_hash');
            $table->unique(['usuario_id', 'vigente'], 'ux_sesiones_globales_vigente');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sesiones_globales');
    }
};
