<?php

namespace App\Models;

use Laravel\Sanctum\PersonalAccessToken;

/**
 * Token de Sanctum con la relación explícita a la sesión global.
 *
 * Sanctum sigue gestionando el hash del token, las habilidades y la
 * expiración. Aquí solo se añade `sesion_global_id` para poder revocar todos
 * los tokens de una sesión cerrada.
 */
class TokenAcceso extends PersonalAccessToken
{
    protected $table = 'personal_access_tokens';

    protected $fillable = [
        'tokenable_type',
        'tokenable_id',
        'name',
        'token',
        'abilities',
        'expires_at',
        'sesion_global_id',
    ];
}
