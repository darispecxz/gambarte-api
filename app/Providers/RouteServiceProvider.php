<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::prefix('api')
                ->middleware('api')
                ->group(base_path('routes/api.php'));
        });
    }

    /**
     * Límites de peticiones (throttle).
     *
     * 'api'  — límite general de todas las rutas. Cuenta POR USUARIO (token JWT),
     *          no por IP, para que varios cajeros detrás de la misma IP pública
     *          (NAT de la oficina) no compartan el mismo cupo y se bloqueen entre
     *          sí. Las peticiones sin token (p. ej. login) caen a por-IP.
     * 'auth' — rutas previas a autenticarse (login, lista de agencias). No hay
     *          token todavía, así que es por-IP, pero con un tope holgado para
     *          soportar varios cajeros en la misma IP.
     *
     * Ambos topes son configurables por .env sin tocar código.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request) {
            $porMinuto = (int) env('THROTTLE_API_PER_MIN', 300);
            $clave = $request->bearerToken()
                ? 'u:' . sha1($request->bearerToken())
                : 'ip:' . $request->ip();

            return Limit::perMinute($porMinuto)->by($clave);
        });

        RateLimiter::for('auth', function (Request $request) {
            return Limit::perMinute((int) env('THROTTLE_AUTH_PER_MIN', 120))->by($request->ip());
        });
    }
}
