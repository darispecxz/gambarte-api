<?php

namespace App\Modules\Auth\Repositories;

use App\Modules\Shared\Database\RawConnection;

/**
 * Persistencia de sesiones de autenticación de cajeros (pos_sesion_auth).
 *
 * Una fila por "familia" de sesión (sid). El refresh token vigente se
 * identifica por `jti`, que rota en cada renovación. Permite rotación,
 * detección de reutilización y revocación desde el servidor.
 */
class SessionRepository
{
    public function create(array $s): void
    {
        RawConnection::execute(
            "INSERT INTO pos_sesion_auth
                (sid, jti, cod_usuario, id_agencia, id_rol, fec_cambio_clave,
                 ip, user_agent, creado, ultima_actividad, expira_absoluto)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW(), ?)",
            [
                $s['sid'], $s['jti'], $s['cod_usuario'], $s['id_agencia'], $s['id_rol'],
                $s['fec_cambio_clave'], $s['ip'], $s['user_agent'], $s['expira_absoluto'],
            ]
        );
    }

    public function findBySid(string $sid): ?array
    {
        return RawConnection::selectOne(
            "SELECT * FROM pos_sesion_auth WHERE sid = ? LIMIT 1",
            [$sid]
        );
    }

    /** Rota el jti vigente y actualiza la última actividad. */
    public function rotate(string $sid, string $newJti): void
    {
        RawConnection::execute(
            "UPDATE pos_sesion_auth
                SET jti = ?, ultima_actividad = NOW()
              WHERE sid = ? AND revocado_en IS NULL",
            [$newJti, $sid]
        );
    }

    /** Marca actividad. Devuelve true si tocó una fila vigente. */
    public function touch(string $sid): bool
    {
        return RawConnection::execute(
            "UPDATE pos_sesion_auth
                SET ultima_actividad = NOW()
              WHERE sid = ? AND revocado_en IS NULL",
            [$sid]
        ) > 0;
    }

    public function revoke(string $sid, string $motivo): void
    {
        RawConnection::execute(
            "UPDATE pos_sesion_auth
                SET revocado_en = NOW(), revocado_motivo = ?
              WHERE sid = ? AND revocado_en IS NULL",
            [$motivo, $sid]
        );
    }

    /** Revoca todas las sesiones vigentes de un usuario (clave/rol/baja/incidente). */
    public function revokeByUser(int $codUsuario, string $motivo): int
    {
        return RawConnection::execute(
            "UPDATE pos_sesion_auth
                SET revocado_en = NOW(), revocado_motivo = ?
              WHERE cod_usuario = ? AND revocado_en IS NULL",
            [$motivo, $codUsuario]
        );
    }
}
