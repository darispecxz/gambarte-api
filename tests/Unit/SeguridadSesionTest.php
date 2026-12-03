<?php

namespace Tests\Unit;

use App\Modules\Auth\Repositories\AuthRepository;
use App\Modules\Auth\Repositories\SessionRepository;
use App\Modules\Auth\Services\AuthService;
use App\Modules\Cajero\Services\CajeroMovimientosService;
use Firebase\JWT\JWT;
use Tests\TestCase;

/**
 * Pruebas que NO requieren base de datos: validación de token (iss/firma) y
 * formato de la clave de idempotencia. Sirven de puerta rápida en CI.
 */
class SeguridadSesionTest extends TestCase
{
    private const SECRET = 'clave-de-prueba-suficientemente-larga-para-hs256-0123456789';

    private function freshAuthService(): AuthService
    {
        config([
            'jwt.secret'   => self::SECRET,
            'jwt.ttl'      => 1800,
            'jwt.refresh_ttl' => 28800,
            'jwt.absolute_ttl' => 28800,
            'jwt.idle_ttl' => 1800,
            'jwt.algo'     => 'HS256',
            'jwt.issuer'   => 'cgrapi',
        ]);
        return new AuthService(new AuthRepository(), new SessionRepository());
    }

    public function test_uuid_valido_reconoce_v4(): void
    {
        $this->assertTrue(CajeroMovimientosService::esUuidValido('3f1c8e2a-1b2c-4d5e-8f90-abcdef012345'));
        $this->assertFalse(CajeroMovimientosService::esUuidValido('no-es-uuid'));
        $this->assertFalse(CajeroMovimientosService::esUuidValido(''));
        $this->assertFalse(CajeroMovimientosService::esUuidValido('3f1c8e2a1b2c4d5e8f90abcdef012345'));
    }

    public function test_valida_token_rechaza_emisor_distinto(): void
    {
        $auth = $this->freshAuthService();
        $now  = time();
        $token = JWT::encode([
            'iss' => 'otro-emisor',          // ← emisor incorrecto
            'iat' => $now,
            'exp' => $now + 1800,
            'sub' => 1,
        ], self::SECRET, 'HS256');

        $this->assertNull($auth->validateToken($token), 'Un token con iss distinto debe rechazarse.');
    }

    public function test_valida_token_rechaza_firma_invalida(): void
    {
        $auth = $this->freshAuthService();
        $now  = time();
        $token = JWT::encode([
            'iss' => 'cgrapi', 'iat' => $now, 'exp' => $now + 1800, 'sub' => 1,
        ], self::SECRET . '-otra', 'HS256'); // firmado con otra clave

        $this->assertNull($auth->validateToken($token), 'Un token con firma inválida debe rechazarse.');
    }

    public function test_valida_token_acepta_emisor_correcto(): void
    {
        $auth = $this->freshAuthService();
        $now  = time();
        $token = JWT::encode([
            'iss' => 'cgrapi', 'iat' => $now, 'exp' => $now + 1800, 'sub' => 7,
        ], self::SECRET, 'HS256');

        $claims = $auth->validateToken($token);
        $this->assertIsArray($claims);
        $this->assertSame(7, (int) $claims['sub']);
    }
}
