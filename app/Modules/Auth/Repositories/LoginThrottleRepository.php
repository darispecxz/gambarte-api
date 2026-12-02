<?php

namespace App\Modules\Auth\Repositories;

use App\Modules\Shared\Database\RawConnection;

/**
 * Límite de intentos de login por IP y por usuario, con registro de bloqueos.
 * Ventana y máximo configurables (por defecto 5 fallos en 15 minutos).
 */
class LoginThrottleRepository
{
    private int $maxIntentos;
    private int $ventanaMin;

    public function __construct()
    {
        $this->maxIntentos = (int) env('LOGIN_MAX_INTENTOS', 5);
        $this->ventanaMin  = (int) env('LOGIN_VENTANA_MIN', 15);
    }

    /** ¿La IP o el usuario superaron el límite de fallos en la ventana? */
    public function bloqueado(string $ip, string $usuario): bool
    {
        $porIp = (int) RawConnection::scalar(
            "SELECT COUNT(*) FROM pos_login_intento
              WHERE ip = ? AND exito = 0 AND bloqueado = 0
                AND creado >= (NOW() - INTERVAL ? MINUTE)",
            [$ip, $this->ventanaMin]
        );
        $porUsuario = (int) RawConnection::scalar(
            "SELECT COUNT(*) FROM pos_login_intento
              WHERE usuario = ? AND exito = 0 AND bloqueado = 0
                AND creado >= (NOW() - INTERVAL ? MINUTE)",
            [$usuario, $this->ventanaMin]
        );
        return $porIp >= $this->maxIntentos || $porUsuario >= $this->maxIntentos;
    }

    public function registrar(string $ip, string $usuario, bool $exito, bool $bloqueado, string $userAgent = ''): void
    {
        RawConnection::execute(
            "INSERT INTO pos_login_intento (ip, usuario, exito, bloqueado, user_agent)
             VALUES (?, ?, ?, ?, ?)",
            [substr($ip, 0, 45), substr(strtolower(trim($usuario)), 0, 100), $exito ? 1 : 0, $bloqueado ? 1 : 0, $userAgent ? substr($userAgent, 0, 255) : null]
        );
    }

    /** Tras un login exitoso, limpia solo los fallos del mismo usuario desde la misma IP. */
    public function limpiar(string $ip, string $usuario): void
    {
        RawConnection::execute(
            "DELETE FROM pos_login_intento WHERE ip = ? AND usuario = ? AND exito = 0",
            [$ip, substr(strtolower(trim($usuario)), 0, 100)]
        );
    }
}
