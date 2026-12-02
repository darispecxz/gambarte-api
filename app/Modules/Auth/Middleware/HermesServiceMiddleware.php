<?php

namespace App\Modules\Auth\Middleware;

use Closure;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Http\Request;

class HermesServiceMiddleware
{
    public function handle(Request $request, Closure $next, string $requiredScope = 'documents:read')
    {
        $serviceKey = (string) config('hermes.service_key');
        $jwtSecret = (string) config('hermes.jwt_secret');
        $header = (string) $request->header('Authorization', '');

        if (!$serviceKey || !$jwtSecret || !hash_equals($serviceKey, (string) $request->header('X-Hermes-Service-Key', '')) || strpos($header, 'Bearer ') !== 0) {
            return response()->json(['success' => false, 'data' => null, 'message' => 'Credenciales de servicio Hermes inválidas.', 'errors' => []], 401);
        }

        try {
            $claims = (array) JWT::decode(substr($header, 7), new Key($jwtSecret, 'HS256'));
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'data' => null, 'message' => 'Token de servicio Hermes inválido.', 'errors' => []], 401);
        }

        $scopes = $claims['scope'] ?? [];
        $scopes = is_string($scopes) ? preg_split('/\s+/', trim($scopes)) : $scopes;
        if (($claims['iss'] ?? '') !== config('hermes.jwt_issuer') || !is_array($scopes) || !in_array($requiredScope, $scopes, true)) {
            return response()->json(['success' => false, 'data' => null, 'message' => "Scope {$requiredScope} requerido.", 'errors' => []], 403);
        }

        $request->attributes->set('hermes_claims', $claims);
        return $next($request);
    }
}
