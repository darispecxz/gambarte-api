<?php

namespace App\Modules\Auth\Middleware;

use App\Modules\Auth\Services\AuthService;
use Closure;
use Illuminate\Http\Request;

class JwtMiddleware
{
    private AuthService $auth;

    /**
     * Rutas que ejecutan una operación financiera. En estas, la validación de
     * sesión falla CERRADO: si no se puede consultar pos_sesion_auth, se rechaza
     * la operación (no se permite operar solo con un JWT aún vigente).
     */
    private const FINANCIAL = [
        'apertura', 'cierre', 'cierre-con-apertura',
        'registrar-cambio',
        'registrar-giro', 'pagar-giro', 'devolver-giro',
        'registrar-remesa', 'pagar-remesa', 'preprocesar-remesas', 'confirmar-preproceso',
        'egreso', 'ingreso',
        'traspaso-boveda', 'traspaso-cajero',
        'transferencia-boveda', 'transferencia-caja-agencia',
        'transaccion-bancaria', 'solicitar-fondos',
        'completar-egreso-autorizado', 'completar-ingreso-autorizado',
        'aprobar-egreso', 'rechazar-egreso',
    ];

    public function __construct(AuthService $auth)
    {
        $this->auth = $auth;
    }

    public function handle(Request $request, Closure $next)
    {
        $header = $request->header('Authorization', '');

        if (substr($header, 0, 7) !== 'Bearer ') {
            return $this->unauthorized('Token de autenticación requerido.');
        }

        $token  = substr($header, 7);
        $claims = $this->auth->validateToken($token);

        if (!$claims) {
            return $this->unauthorized('Token inválido o expirado.');
        }

        // Control de sesión del lado del servidor: revocación inmediata,
        // tope absoluto e inactividad. Solo aplica a tokens con `sid`.
        if (!empty($claims['sid'])) {
            $sid = (string) $claims['sid'];
            $financial = $this->isFinancial($request);

            try {
                $session = $this->auth->sessionState($sid);
            } catch (\Throwable $e) {
                // No se pudo validar la sesión contra la BD.
                if ($financial) {
                    // Fallo cerrado: no operar dinero con solo el JWT.
                    return $this->serviceUnavailable('No se pudo validar la sesión. Reintente en unos segundos.');
                }
                // Lecturas / acciones no financieras: tolerante (token aún válido).
                $request->attributes->set('jwt_claims', $claims);
                return $next($request);
            }

            $now = time();
            if (!$session || $session['revocado_en'] !== null) {
                return $this->unauthorized('La sesión fue cerrada o revocada.');
            }
            if ($now >= strtotime($session['expira_absoluto'])) {
                return $this->unauthorized('La sesión alcanzó su duración máxima.');
            }
            if (($now - strtotime($session['ultima_actividad'])) > (int) config('jwt.idle_ttl')) {
                return $this->unauthorized('Sesión bloqueada por inactividad.');
            }

            // Actividad real: solo acciones/transacciones del cajero (no GET de
            // consulta o polling), para que el bloqueo por inactividad siga siendo efectivo.
            if (!in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
                try { $this->auth->touchSession($sid); } catch (\Throwable $e) { /* no crítico */ }
            }
        }

        $request->attributes->set('jwt_claims', $claims);

        return $next($request);
    }

    private function isFinancial(Request $request): bool
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return false;
        }
        $path = $request->path();
        foreach (self::FINANCIAL as $seg) {
            if (str_contains($path, $seg)) {
                return true;
            }
        }
        return false;
    }

    private function unauthorized(string $message)
    {
        return response()->json([
            'success' => false, 'data' => null, 'message' => $message, 'errors' => [],
        ], 401);
    }

    private function serviceUnavailable(string $message)
    {
        return response()->json([
            'success' => false, 'data' => null, 'message' => $message, 'errors' => [],
        ], 503);
    }
}
