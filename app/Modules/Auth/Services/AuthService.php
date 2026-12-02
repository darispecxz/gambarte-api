<?php

namespace App\Modules\Auth\Services;

use App\Modules\Auth\Repositories\AuthRepository;
use App\Modules\Auth\Repositories\SessionRepository;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;

class AuthService
{
    private AuthRepository $repo;
    private SessionRepository $sessions;
    private string $secret;
    private int    $ttl;
    private int    $refreshTtl;
    private int    $absoluteTtl;
    private int    $idleTtl;
    private string $algo;
    private string $issuer;

    public function __construct(AuthRepository $repo, SessionRepository $sessions)
    {
        $this->repo        = $repo;
        $this->sessions    = $sessions;
        $this->secret      = config('jwt.secret');
        $this->ttl         = (int) config('jwt.ttl');
        $this->refreshTtl  = (int) config('jwt.refresh_ttl');
        $this->absoluteTtl = (int) config('jwt.absolute_ttl');
        $this->idleTtl     = (int) config('jwt.idle_ttl');
        $this->algo        = config('jwt.algo');
        $this->issuer      = config('jwt.issuer');
    }

    public function authenticate(string $login, string $password, int $idAgencia, string $ip = '', string $userAgent = ''): array
    {
        $user = $this->repo->findActiveUser(strtolower(trim($login)));
        if (!$user) {
            return ['error' => 'Credenciales inválidas.', 'status' => 401];
        }

        if (md5($password) !== $user['clave_usu']) {
            return ['error' => 'Credenciales inválidas.', 'status' => 401];
        }

        $access = $this->repo->userHasAgencyAccess((int) $user['cod_usuario'], $idAgencia);
        if (!$access) {
            return ['error' => 'No tiene acceso a la agencia seleccionada.', 'status' => 403];
        }

        $role = $this->repo->getUserActiveRole((int) $user['cod_usuario']);
        if (!$role) {
            return ['error' => 'Usuario sin rol activo asignado.', 'status' => 403];
        }

        $identity = $this->buildIdentity($user, $access, $role);

        // Nueva familia de sesión.
        $sid = $this->uuid();
        $jti = $this->uuid();
        $now = time();
        $absoluteExpires = $now + $this->absoluteTtl;

        $this->sessions->create([
            'sid'              => $sid,
            'jti'              => $jti,
            'cod_usuario'      => (int) $user['cod_usuario'],
            'id_agencia'       => (int) $access['id_agencia'],
            'id_rol'           => (int) $role['id_rol'],
            'fec_cambio_clave' => $user['fec_ult_cambio_clave'] ?? null,
            'ip'               => substr($ip, 0, 45),
            'user_agent'       => $userAgent ? substr($userAgent, 0, 255) : null,
            'expira_absoluto'  => date('Y-m-d H:i:s', $absoluteExpires),
        ]);

        return $this->issueTokens($identity, $sid, $jti, $absoluteExpires);
    }

    /**
     * Renueva la sesión a partir del refresh token (cookie). Aplica rotación,
     * detección de reutilización, inactividad y tope absoluto. Devuelve null si
     * la sesión ya no es válida (el controlador limpia la cookie).
     */
    public function refresh(string $refreshToken, string $ip = '', string $userAgent = ''): ?array
    {
        try {
            $decoded = JWT::decode($refreshToken, new Key($this->secret, $this->algo));
            $claims = json_decode(json_encode($decoded), true);
        } catch (\Exception $e) {
            return null;
        }

        if (($claims['type'] ?? null) !== 'refresh' || empty($claims['sid']) || empty($claims['jti'])) {
            return null;
        }
        if (($claims['iss'] ?? null) !== $this->issuer) {
            return null;
        }

        $sid = (string) $claims['sid'];
        $jti = (string) $claims['jti'];

        $session = $this->sessions->findBySid($sid);
        if (!$session || $session['revocado_en'] !== null) {
            return null;
        }

        // Reutilización: se presentó un refresh token ya rotado -> compromiso.
        if (!hash_equals((string) $session['jti'], $jti)) {
            $this->sessions->revoke($sid, 'reuse');
            return null;
        }

        $now = time();

        // Tope absoluto (8 h), aunque haya actividad.
        if ($now >= strtotime($session['expira_absoluto'])) {
            $this->sessions->revoke($sid, 'absoluto');
            return null;
        }

        // Inactividad: sin renovar dentro de la ventana -> bloquear.
        if (($now - strtotime($session['ultima_actividad'])) > $this->idleTtl) {
            $this->sessions->revoke($sid, 'idle');
            return null;
        }

        // Revalidar que usuario, agencia, rol (y acceso a caja) sigan activos.
        $user = $this->repo->findActiveUserById((int) $session['cod_usuario']);
        if (!$user) {
            $this->sessions->revoke($sid, 'baja');
            return null;
        }

        // Cambio de clave -> revocar.
        if ((string) ($user['fec_ult_cambio_clave'] ?? '') !== (string) ($session['fec_cambio_clave'] ?? '')) {
            $this->sessions->revoke($sid, 'clave');
            return null;
        }

        $access = $this->repo->userHasAgencyAccess((int) $user['cod_usuario'], (int) $session['id_agencia']);
        if (!$access) {
            $this->sessions->revoke($sid, 'baja');
            return null;
        }

        $role = $this->repo->getUserActiveRole((int) $user['cod_usuario']);
        if (!$role || (int) $role['id_rol'] !== (int) $session['id_rol']) {
            $this->sessions->revoke($sid, 'rol');
            return null;
        }

        // Rotación: nuevo jti; el refresh anterior queda inválido.
        $newJti = $this->uuid();
        $this->sessions->rotate($sid, $newJti);

        $identity = $this->buildIdentity($user, $access, $role);
        $absoluteExpires = strtotime($session['expira_absoluto']); // NO se extiende.

        return $this->issueTokens($identity, $sid, $newJti, $absoluteExpires);
    }

    public function logout(?string $refreshToken): void
    {
        if (!$refreshToken) {
            return;
        }
        try {
            $decoded = JWT::decode($refreshToken, new Key($this->secret, $this->algo));
            $claims = json_decode(json_encode($decoded), true);
            if (!empty($claims['sid'])) {
                $this->sessions->revoke((string) $claims['sid'], 'logout');
            }
        } catch (\Exception $e) {
            // token ilegible: nada que revocar.
        }
    }

    /** Revoca todas las sesiones de un usuario (cambio de clave/rol, baja, incidente). */
    public function revokeUserSessions(int $codUsuario, string $motivo = 'incidente'): int
    {
        return $this->sessions->revokeByUser($codUsuario, $motivo);
    }

    private function buildIdentity(array $user, array $access, array $role): array
    {
        return [
            'sub' => (int) $user['cod_usuario'],
            'user' => [
                'cod_usuario' => (int) $user['cod_usuario'],
                'login'       => $user['login_usu'],
                'nombre'      => trim($user['nombre_completo']),
                'email'       => $user['email_corp'],
            ],
            'agencia' => [
                'id_agencia'  => (int) $access['id_agencia'],
                'cod_agencia' => $access['cod_agencia'],
                'descripcion' => $access['agencia_descripcion'],
                'abreviatura' => $access['abreviatura'],
            ],
            'rol' => [
                'id_rol'      => (int) $role['id_rol'],
                'descripcion' => $role['rol_descripcion'],
            ],
        ];
    }

    private function issueTokens(array $identity, string $sid, string $jti, int $absoluteExpires): array
    {
        $now = time();
        $payload = array_merge($identity, [
            'iss' => $this->issuer,
            'iat' => $now,
            'exp' => $now + $this->ttl,
            'sid' => $sid,
        ]);
        $refreshPayload = array_merge($identity, [
            'iss'  => $this->issuer,
            'iat'  => $now,
            'exp'  => $absoluteExpires, // nunca más allá del tope absoluto
            'type' => 'refresh',
            'sid'  => $sid,
            'jti'  => $jti,
        ]);

        return [
            'token'      => JWT::encode($payload, $this->secret, $this->algo),
            'expires_in' => $this->ttl,
            'absolute_expires_at' => $absoluteExpires, // unix (seg): tope de 8 h, para el cliente
            'user'       => $identity['user'],
            'agencia'    => $identity['agencia'],
            'rol'        => $identity['rol'],
            // Claves internas: el controlador las mueve a la cookie HttpOnly y
            // NO las incluye en el cuerpo de la respuesta.
            '_refresh_token'   => JWT::encode($refreshPayload, $this->secret, $this->algo),
            '_refresh_max_age' => max(1, $absoluteExpires - $now),
        ];
    }

    public function validateToken(string $token): ?array
    {
        try {
            $decoded = JWT::decode($token, new Key($this->secret, $this->algo));
            $claims = json_decode(json_encode($decoded), true);
        } catch (\Exception $e) {
            return null;
        }
        // Exigir el emisor configurado (además de firma y expiración).
        if (($claims['iss'] ?? null) !== $this->issuer) {
            return null;
        }
        return $claims;
    }

    /** Estado de sesión por sid para el middleware (revocación/vencimiento). */
    public function sessionState(string $sid): ?array
    {
        return $this->sessions->findBySid($sid);
    }

    public function touchSession(string $sid): void
    {
        $this->sessions->touch($sid);
    }

    public function getAgenciesByLogin(string $login): array
    {
        $user = $this->repo->findActiveUser(strtolower(trim($login)));
        if (!$user) {
            return [];
        }
        return $this->repo->getUserAgencies((int) $user['cod_usuario']);
    }

    private function uuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
