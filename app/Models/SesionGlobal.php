<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Una fila por acceso autorizado. La sesión "vigente" de cada usuario es la
 * única con `vigente = 1` (PENDIENTE_2FA o ACTIVA).
 *
 * No se guardan tokens, contraseñas ni secretos TOTP en esta tabla. El hash
 * de contraseña solo se usa para calcular la huella de revocación.
 */
class SesionGlobal extends Model
{
    protected $table = 'sesiones_globales';

    public $timestamps = false;

    protected $fillable = [
        'usuario_id',
        'estado',
        'plataforma',
        'dispositivo',
        'session_id_web',
        'ip_origen',
        'user_agent',
        'creada_en',
        'actualizada_en',
        'ultima_actividad',
        'expira_en',
        'cerrada_en',
        'motivo_cierre',
        'password_hash_fingerprint',
        'desafio_hash',
        'desafio_expira_en',
        'desafio_intentos',
        'vigente',
    ];

    protected $casts = [
        'creada_en' => 'datetime',
        'actualizada_en' => 'datetime',
        'ultima_actividad' => 'datetime',
        'expira_en' => 'datetime',
        'cerrada_en' => 'datetime',
        'desafio_expira_en' => 'datetime',
        'desafio_intentos' => 'integer',
        'vigente' => 'integer',
    ];

    public function usuario()
    {
        return $this->belongsTo(User::class, 'usuario_id');
    }

    public function tokens()
    {
        return $this->hasMany(TokenAcceso::class, 'sesion_global_id');
    }

    public function estaVigente(): bool
    {
        return (int) $this->vigente === 1
            && in_array($this->estado, ['PENDIENTE_2FA', 'ACTIVA'], true);
    }
}
