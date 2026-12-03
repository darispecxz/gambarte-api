<?php

namespace App\Modules\Auth\Controllers;

use App\Modules\Auth\Repositories\LoginThrottleRepository;
use App\Modules\Auth\Services\AuthService;
use App\Modules\Shared\Http\ApiController;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

class AuthController extends ApiController
{
    private AuthService $auth;
    private LoginThrottleRepository $throttle;

    public function __construct(AuthService $auth, LoginThrottleRepository $throttle)
    {
        $this->auth = $auth;
        $this->throttle = $throttle;
    }

    public function login(Request $request): JsonResponse
    {
        $login     = $request->input('usuario', '');
        $password  = $request->input('password', '');
        $idAgencia = (int) $request->input('id_agencia', -1);
        $ip        = (string) $request->ip();
        $ua        = (string) $request->userAgent();

        if (!$login || !$password || $idAgencia < 0) {
            return $this->error('Debe ingresar usuario, contraseña y agencia.', 422);
        }

        // Límite por IP/usuario: respuesta genérica para no revelar nada.
        if ($this->throttle->bloqueado($ip, (string) $login)) {
            $this->throttle->registrar($ip, (string) $login, false, true, $ua);
            return $this->error('Demasiados intentos. Intente nuevamente en unos minutos.', 429);
        }

        $result = $this->auth->authenticate($login, $password, $idAgencia, $ip, $ua);

        if (isset($result['error'])) {
            $this->throttle->registrar($ip, (string) $login, false, false, $ua);
            // Mensaje de credenciales genérico (no distingue usuario inexistente vs clave).
            return $this->error($result['error'], $result['status']);
        }

        $this->throttle->registrar($ip, (string) $login, true, false, $ua);
        $this->throttle->limpiar($ip, (string) $login);

        return $this->withRefreshCookie($this->ok($this->publicBody($result), 'Inicio de sesión exitoso.'), $result);
    }

    public function agencies(Request $request): JsonResponse
    {
        $login = trim($request->query('usuario', ''));
        if (!$login) {
            return $this->error('Debe enviar el parámetro usuario.', 422);
        }

        $agencies = $this->auth->getAgenciesByLogin($login);
        return $this->ok($agencies);
    }

    public function refresh(Request $request): JsonResponse
    {
        // El refresh token viaja en la cookie HttpOnly. Se acepta el cuerpo solo
        // como transición para sesiones anteriores al cambio.
        $cookieName   = config('jwt.cookie.name');
        $refreshToken = (string) ($request->cookie($cookieName) ?: $request->input('refresh_token', ''));

        $result = $refreshToken
            ? $this->auth->refresh($refreshToken, (string) $request->ip(), (string) $request->userAgent())
            : null;

        if (!$result) {
            return $this->clearRefreshCookie(
                $this->error('La sesión de renovación es inválida o expiró.', 401)
            );
        }

        return $this->withRefreshCookie($this->ok($this->publicBody($result), 'Token renovado.'), $result);
    }

    public function logout(Request $request): JsonResponse
    {
        $cookieName   = config('jwt.cookie.name');
        $refreshToken = (string) ($request->cookie($cookieName) ?: $request->input('refresh_token', ''));
        $this->auth->logout($refreshToken);

        return $this->clearRefreshCookie($this->ok(null, 'Sesión cerrada.'));
    }

    public function me(Request $request): JsonResponse
    {
        $claims = $request->attributes->get('jwt_claims');
        return $this->ok([
            'user'    => $claims['user'] ?? null,
            'agencia' => $claims['agencia'] ?? null,
            'rol'     => $claims['rol'] ?? null,
        ]);
    }

    /** Quita las claves internas antes de devolver el cuerpo al cliente. */
    private function publicBody(array $result): array
    {
        unset($result['_refresh_token'], $result['_refresh_max_age']);
        return $result;
    }

    private function withRefreshCookie(JsonResponse $response, array $result): JsonResponse
    {
        $cfg = config('jwt.cookie');
        $cookie = Cookie::create(
            $cfg['name'],
            $result['_refresh_token'],
            time() + (int) $result['_refresh_max_age'],
            $cfg['path'],
            $cfg['domain'] ?: null,
            (bool) $cfg['secure'],
            true,                 // HttpOnly
            false,                // raw
            $cfg['same_site']     // lax | none
        );
        return $response->withCookie($cookie);
    }

    private function clearRefreshCookie(JsonResponse $response): JsonResponse
    {
        $cfg = config('jwt.cookie');
        $cookie = Cookie::create(
            $cfg['name'],
            '',
            1, // expira en el pasado
            $cfg['path'],
            $cfg['domain'] ?: null,
            (bool) $cfg['secure'],
            true,
            false,
            $cfg['same_site']
        );
        return $response->withCookie($cookie);
    }
}
